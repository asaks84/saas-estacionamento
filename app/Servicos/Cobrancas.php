<?php

namespace App\Servicos;

use App\Models\Boleto;
use App\Models\Cliente;
use App\Models\Cobranca;
use App\Models\CobrancaItem;
use App\Models\OrdemServico;
use App\Servicos\Inter\Boletos;
use App\Servicos\Nfse\Notas;
use App\Support\Atividades;
use App\Support\Formato;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cobrança: agrupa as ordens em aberto de um cliente, com número e vencimento.
 * Emitida, não muda: guarda a cópia dos itens. O que não for pago continua em aberto e entra
 * na próxima cobrança como "saldo anterior"; a antiga fica como parcialmente paga.
 * Ver docs/06-modulos.md (Cobrança agrupando as ordens de serviço).
 */
class Cobrancas
{
    private static function erro(string $campo, string $msg): never
    {
        throw ValidationException::withMessages([$campo => $msg]);
    }

    /** vencimento sugerido: o da mensalidade do mês; sem ela, o dia do cliente no mês */
    public static function vencimentoSugerido(Cliente $cliente, string $competencia, Collection $ordens): string
    {
        $mens = $ordens->where('tipo', 'mensalidade')->where('competencia', $competencia)->whereNotNull('vencimento')->max(fn ($o) => $o->vencimento->toDateString());

        return $mens ?: Mensalidades::vencimentoNoMes((int) $cliente->dia_vencimento, $competencia)->toDateString();
    }

    /**
     * Ordem cobrada pela primeira vez (sem cobrança anterior) que venceria antes da cobrança passa a vencer junto com ela:
     * o cliente não fica inadimplente antes do vencimento do que recebeu. Ficam como estão: a mensalidade (o vencimento
     * dela decide o desconto de pontualidade), o crédito e o saldo trazido de outra cobrança (já venceu na anterior).
     */
    private static function venceComACobranca(OrdemServico $o, Cobranca $cob): bool
    {
        if ($o->cobranca_id || in_array($o->tipo, ['mensalidade', 'credito'], true)) {
            return false;
        }
        $atual = ($o->vencimento ?? $o->data)?->toDateString();

        return $atual === null || $atual < $cob->vencimento->toDateString();
    }

    /** cobranças do mês que valem como "a do mês": as à parte não contam (só de contrato de serviço; fechamento de convênio semanal ou a cada X dias) */
    private static function doMes(string $competencia): \Illuminate\Database\Eloquent\Builder
    {
        return Cobranca::where('competencia', $competencia)->where('situacao', '<>', 'cancelada')->where('a_parte', false)
            ->where(fn ($q) => $q->whereDoesntHave('itens')->orWhereHas('itens', fn ($i) => $i->where('tipo', '<>', 'contrato')));
    }

    /**
     * Ordens em aberto que entram na cobrança do mês. Ficam de fora: as de contrato de serviço, que têm cobrança
     * própria; as do convênio com fechamento semanal ou a cada X dias ainda sem cobrança (esperam o fechamento dele); e as
     * que já estão na cobrança desse fechamento, enquanto ela (ou o boleto dela) não vence.
     */
    private static function ordensDoMes(): \Illuminate\Database\Eloquent\Builder
    {
        $hoje = now()->toDateString();

        return OrdemServico::abertas()->where('tipo', '<>', 'contrato')
            ->where(fn ($q) => $q->whereNotNull('cobranca_id')->orWhereNull('convenio_id')
                ->orWhereNotExists(fn ($c) => $c->selectRaw('1')->from('convenios')->whereColumn('convenios.id', 'ordens_servico.convenio_id')
                    ->whereColumn('convenios.cliente_id', 'ordens_servico.cliente_id')->where('convenios.ativo', true)->whereIn('convenios.fechamento', ['dias', 'semana'])))
            ->where(fn ($q) => $q->whereNull('cobranca_id')
                ->orWhereNotIn('cobranca_id', Cobranca::select('id')->where('a_parte', true)->whereIn('situacao', ['aberta', 'parcial'])
                    ->where(fn ($c) => $c->where('vencimento', '>=', $hoje)
                        ->orWhereIn('id', Boleto::select('cobranca_id')->whereIn('situacao', Boleto::ATIVAS)->where('vencimento', '>=', $hoje)))));
    }

    /**
     * Vencimento da ordem lançada na conta do cliente: o próximo dia de vencimento dele (de hoje ou da data da ordem
     * em diante) num mês que ainda não tem a cobrança emitida.
     */
    public static function proximoVencimento(Cliente $cliente, CarbonInterface|string|null $data = null): string
    {
        $dia = max(Carbon::parse($data ?? now())->toDateString(), now()->toDateString());
        $mes = Carbon::parse($dia)->startOfMonth();
        while (true) {
            $venc = Mensalidades::vencimentoNoMes((int) $cliente->dia_vencimento, $mes->format('Y-m'))->toDateString();
            if ($venc >= $dia && ! self::doMes($mes->format('Y-m'))->where('cliente_id', $cliente->id)->exists()) {
                return $venc;
            }
            $mes->addMonth();
        }
    }

    /** clientes com contas em aberto e sem cobrança no mês: prévia da emissão em lote */
    public static function previa(string $competencia): Collection
    {
        $comCobranca = self::doMes($competencia)->pluck('cliente_id')->all();
        $porCliente = self::ordensDoMes()->whereNotNull('cliente_id')->with('cliente', 'nfse:id,situacao')
            ->orderByRaw('COALESCE(vencimento, data)')->get()->groupBy('cliente_id');

        $linhas = collect();
        foreach ($porCliente as $clienteId => $ordens) {
            $total = round($ordens->sum(fn ($o) => $o->valorComSinal()), 2);
            if ($total <= 0) {
                continue;
            }
            $cliente = $ordens->first()->cliente;
            $ja = in_array((int) $clienteId, $comCobranca);
            $faltaNota = $cliente->retemImposto() ? self::semNotaEmitida($ordens)->count() : 0;
            $linhas->push([
                'cliente_id' => (int) $clienteId,
                'cliente' => $cliente->nome,
                'itens' => $ordens->where('tipo', '<>', 'credito')->count(),
                'mensalidade_do_mes' => $ordens->contains(fn ($o) => $o->tipo === 'mensalidade' && $o->competencia === $competencia),
                'saldo_anterior' => $ordens->contains(fn ($o) => $o->cobranca_id !== null),
                'total' => $total,
                'vencimento' => self::vencimentoSugerido($cliente, $competencia, $ordens),
                'ja_emitida' => $ja,
                // retém imposto na nota: a nota sai antes, para o valor retido ser descontado (emitir() recusa)
                'falta_nota' => $faltaNota,
                'marcar' => ! $ja && ! $faltaNota,
            ]);
        }

        return $linhas->sortBy('cliente')->values();
    }

    /**
     * Desconto negociado na cobrança (só a unitária): fica gravado com motivo e quem deu; o total das
     * ordens não muda. Vale para o boleto (total em aberto menos o desconto). 0 tira o desconto.
     */
    public static function definirDesconto(Cobranca $cob, float $desconto, ?string $motivo = null): void
    {
        $desconto = round(max(0, $desconto), 2);
        if ($desconto === round((float) $cob->desconto, 2) && ($desconto == 0 || $motivo === $cob->desconto_motivo)) {
            return;
        }
        if (! in_array($cob->situacao, ['aberta', 'parcial'], true)) {
            self::erro('desconto', 'Só dá para dar desconto em cobrança em aberto.');
        }
        if (Boletos::ativo($cob)) {
            self::erro('desconto', 'A cobrança já tem boleto. Cancele o boleto para mudar o desconto.');
        }
        if ($desconto > 0 && ! Auth::user()?->pode('desconto')) {
            self::erro('desconto', 'Seu nível de acesso não permite dar desconto.');
        }
        if ($desconto > 0 && ! trim((string) $motivo)) {
            self::erro('desconto_motivo', 'Informe o motivo do desconto (ex.: negociado com o cliente).');
        }
        $aberto = Boletos::valorEmAberto($cob);
        if ($desconto >= $aberto) {
            self::erro('desconto', 'O desconto precisa ser menor que o valor em aberto ('.Formato::moeda($aberto).').');
        }
        $cob->update(['desconto' => $desconto, 'desconto_motivo' => $desconto > 0 ? mb_substr(trim($motivo), 0, 120) : null, 'desconto_por' => $desconto > 0 ? Auth::id() : null]);
        Atividades::registrar('cobranca_desconto', 'cobrança '.$cob->numero.': '.($desconto > 0 ? 'desconto de '.Formato::moeda($desconto).' ('.$cob->desconto_motivo.')' : 'desconto retirado'));
    }

    /**
     * Emite a cobrança do mês para um cliente com todas as ordens em aberto.
     * $extra: cobrança a mais no mês (fechamento de convênio a cada X dias ou semanal); $somenteOrdens: só essas ordens.
     */
    public static function emitir(Cliente $cliente, string $competencia, ?string $vencimento = null, bool $extra = false, ?array $somenteOrdens = null): Cobranca
    {
        if (! Mensalidades::competenciaValida($competencia)) {
            self::erro('competencia', 'Mês inválido.');
        }

        return DB::transaction(function () use ($cliente, $competencia, $vencimento, $extra, $somenteOrdens) {
            Cliente::whereKey($cliente->id)->lockForUpdate()->first();
            if (! $extra && self::doMes($competencia)->where('cliente_id', $cliente->id)->exists()) {
                self::erro('competencia', "{$cliente->nome} já tem cobrança de ".Carbon::parse($competencia.'-01')->format('m/Y').'. Cancele a anterior para emitir de novo.');
            }
            $ordens = ($somenteOrdens !== null ? OrdemServico::abertas()->whereIn('id', $somenteOrdens ?: [0]) : self::ordensDoMes())
                ->where('cliente_id', $cliente->id)
                ->orderByRaw('COALESCE(vencimento, data)')->orderBy('numero')->lockForUpdate()->get();
            if (! $ordens->contains(fn ($o) => $o->tipo !== 'credito')) {
                if ($somenteOrdens === null && OrdemServico::abertas()->where('cliente_id', $cliente->id)->where('tipo', 'contrato')->exists()) {
                    self::erro('cliente', "As contas em aberto de {$cliente->nome} são de contrato de serviço: gere a cobrança de cada uma pela tela do contrato.");
                }
                self::erro('cliente', "{$cliente->nome} não tem contas em aberto para cobrar.");
            }
            $total = round($ordens->sum(fn ($o) => $o->valorComSinal()), 2);
            if ($total <= 0) {
                self::erro('cliente', "O crédito de {$cliente->nome} cobre as contas em aberto; não há o que cobrar.");
            }
            if ($cliente->retemImposto() && ($falta = self::semNotaEmitida($ordens->load('nfse:id,situacao')))->isNotEmpty()) {
                $enviando = $falta->contains(fn ($o) => $o->nfse_id !== null);
                self::erro('cliente', "{$cliente->nome} tem Imposto Retido no Tomador na nota fiscal: emita a nota antes da cobrança, para o valor retido ser descontado ("
                    .$falta->count().' serviço(s) sem nota'.($enviando ? ', alguma ainda "Enviando": confira em Notas fiscais' : '').').');
            }

            $cob = Cobranca::create([
                'numero' => Numeracao::proximo('cobranca'),
                'cliente_id' => $cliente->id,
                'competencia' => $competencia,
                // fechamento de convênio a cada X dias ou semanal (o junto com a mensalidade é a do mês)
                'a_parte' => $extra && $somenteOrdens !== null,
                'emitida_em' => now(),
                'vencimento' => $vencimento ?: self::vencimentoSugerido($cliente, $competencia, $ordens),
                'total' => $total,
                'criado_por' => Auth::id(),
            ]);
            $anteriores = [];
            foreach ($ordens as $o) {
                CobrancaItem::create([
                    'cobranca_id' => $cob->id,
                    'ordem_id' => $o->id,
                    'grupo' => $o->cobranca_id ? 'saldo_anterior' : 'atual',
                    'numero' => $o->numero,
                    'tipo' => $o->tipo,
                    'descricao' => $o->descricao.($o->tipo === 'mensalidade' && $o->competencia ? ' '.Carbon::parse($o->competencia.'-01')->format('m/Y') : ''),
                    'placa' => $o->placa,
                    'data' => $o->data,
                    'vencimento' => $o->vencimento,
                    'valor' => $o->valorComSinal(),
                ]);
                if ($o->cobranca_id) {
                    $anteriores[] = $o->cobranca_id;
                }
                $o->update(['cobranca_id' => $cob->id] + (self::venceComACobranca($o, $cob) ? ['vencimento' => $cob->vencimento->toDateString()] : []));
            }
            self::atualizarSituacao($anteriores);
            Atividades::registrar('cobranca_emitida', 'cobrança '.$cob->numero.' de '.$cliente->nome.': '.Formato::moeda($total).', vencimento '.$cob->vencimento->format('d/m/Y'));

            return $cob;
        });
    }

    /**
     * Serviços que entram pela primeira vez na cobrança e ainda não têm nota emitida (sem nota ou com ela "Enviando").
     * O saldo anterior não conta: já passou por outra cobrança.
     */
    private static function semNotaEmitida(Collection $ordens): Collection
    {
        return $ordens->filter(fn (OrdemServico $o) => $o->cobranca_id === null && in_array($o->tipo, Notas::TIPOS, true) && (float) $o->valor > 0
            && ($o->nfse_id === null || $o->nfse?->situacao !== 'emitida'))->values();
    }

    /**
     * Imposto retido que deixou a cobrança desatualizada. entrar: créditos de notas emitidas depois dela, dos serviços
     * dela, ainda fora de cobrança; sair: créditos que ela tem e foram cancelados (a nota foi cancelada).
     * Em aberto, sem nada pago, refazer() corrige; parcial ou paga, o crédito entra na próxima.
     *
     * @return array{entrar: Collection<int, OrdemServico>, sair: Collection<int, OrdemServico>}
     */
    public static function ajusteRetencao(Cobranca $cob): array
    {
        if (! in_array($cob->situacao, ['aberta', 'parcial'], true)) {
            return ['entrar' => collect(), 'sair' => collect()];
        }
        $ordens = CobrancaItem::where('cobranca_id', $cob->id)->whereNotNull('ordem_id')->pluck('ordem_id');
        $notas = OrdemServico::whereIn('id', $ordens)->whereNotNull('nfse_id')->distinct()->pluck('nfse_id');

        return [
            'entrar' => OrdemServico::abertas()->where('tipo', 'credito')->where('cliente_id', $cob->cliente_id)
                ->whereIn('retencao_nfse_id', $notas)->whereNull('cobranca_id')->orderBy('id')->get(),
            'sair' => OrdemServico::whereIn('id', $ordens)->where('tipo', 'credito')->whereNotNull('retencao_nfse_id')
                ->where('situacao', 'cancelada')->orderBy('id')->get(),
        ];
    }

    /**
     * Refaz uma cobrança em aberto (nada pago) para acertar o imposto retido: cancela o boleto no Inter, cancela a
     * cobrança e emite outra com as mesmas contas, o mesmo vencimento e o mesmo desconto negociado, mais os créditos
     * de imposto retido que faltavam (os cancelados saem). O boleto novo é gerado por quem refez, na tela da cobrança.
     */
    public static function refazer(Cobranca $cob): Cobranca
    {
        if ($cob->situacao !== 'aberta') {
            self::erro('cobranca', 'Só dá para refazer cobrança em aberto, sem nada pago. O Imposto Retido no Tomador entra na próxima cobrança.');
        }
        $ajuste = self::ajusteRetencao($cob);
        if ($ajuste['entrar']->isEmpty() && $ajuste['sair']->isEmpty()) {
            self::erro('cobranca', 'Esta cobrança já está com o Imposto Retido no Tomador certo.');
        }
        // nota cancelada: a cobrança nova também exige a nota (emitir() recusa), e o boleto não pode ser cancelado à toa
        if ($cob->cliente->retemImposto()) {
            $falta = OrdemServico::abertas()->where('cobranca_id', $cob->id)->whereIn('tipo', Notas::TIPOS)->where('valor', '>', 0)
                ->whereIn('id', CobrancaItem::where('cobranca_id', $cob->id)->where('grupo', 'atual')->select('ordem_id'))
                ->where(fn ($q) => $q->whereNull('nfse_id')->orWhereHas('nfse', fn ($n) => $n->where('situacao', '<>', 'emitida')))->count();
            if ($falta) {
                self::erro('cobranca', "Emita a nota fiscal de novo antes de refazer: {$falta} serviço(s) desta cobrança sem nota emitida.");
            }
        }
        // o Inter primeiro: se ele não cancelar, nada muda aqui
        if ($b = Boletos::ativo($cob)) {
            Boletos::cancelar($b, 'Cobrança refeita (imposto retido)');
        }

        return DB::transaction(function () use ($cob, $ajuste) {
            $ids = OrdemServico::abertas()->where('cobranca_id', $cob->id)->pluck('id')->merge($ajuste['entrar']->pluck('id'))->all();
            self::cancelar($cob, 'Refeita para acertar o Imposto Retido no Tomador');
            $nova = self::emitir($cob->cliente, $cob->competencia, $cob->vencimento->toDateString(), (bool) $cob->a_parte, $ids);
            if ((float) $cob->desconto > 0 && (float) $cob->desconto < (float) $nova->total) {
                $nova->update(['desconto' => $cob->desconto, 'desconto_motivo' => $cob->desconto_motivo, 'desconto_por' => $cob->desconto_por]);
            }
            Atividades::registrar('cobranca_refeita', 'cobrança '.$cob->numero.' refeita como '.$nova->numero.' (Imposto Retido no Tomador): '
                .Formato::moeda($cob->total).' → '.Formato::moeda($nova->total));

            return $nova;
        });
    }

    /** Emissão em lote. Devolve [emitidas, mensagens de quem ficou de fora]. */
    public static function emitirLote(string $competencia, array $clienteIds): array
    {
        $emitidas = [];
        $erros = [];
        foreach (Cliente::whereIn('id', array_map('intval', $clienteIds))->orderBy('nome')->get() as $c) {
            try {
                $emitidas[] = self::emitir($c, $competencia);
            } catch (ValidationException $e) {
                $erros[] = collect($e->errors())->flatten()->first();
            }
        }

        return [$emitidas, $erros];
    }

    /** Cancela uma cobrança sem nada pago desde a emissão; as ordens voltam para a cobrança anterior. */
    public static function cancelar(Cobranca $cob, string $motivo): void
    {
        if ($cob->situacao !== 'aberta') {
            self::erro('motivo', 'Só dá para cancelar uma cobrança em aberto, sem nada pago.');
        }
        DB::transaction(function () use ($cob, $motivo) {
            $cob->update(['situacao' => 'cancelada', 'cancelada_em' => now(), 'cancelada_por' => Auth::id(), 'motivo_cancelamento' => mb_substr($motivo, 0, 200)]);
            $afetadas = [];
            foreach (OrdemServico::where('cobranca_id', $cob->id)->get() as $o) {
                $anterior = CobrancaItem::where('ordem_id', $o->id)->where('cobranca_id', '<>', $cob->id)
                    ->whereHas('cobranca', fn ($q) => $q->where('situacao', '<>', 'cancelada'))->max('cobranca_id');
                // o vencimento que a emissão puxou para o da cobrança volta a ser o de antes (guardado no item)
                $item = CobrancaItem::where('cobranca_id', $cob->id)->where('ordem_id', $o->id)->first();
                $volta = $item && $item->grupo === 'atual' && $o->vencimento?->toDateString() === $cob->vencimento->toDateString()
                    && $item->vencimento?->toDateString() !== $o->vencimento?->toDateString();
                $o->update(['cobranca_id' => $anterior] + ($volta ? ['vencimento' => $item->vencimento?->toDateString()] : []));
                $afetadas[] = $anterior;
            }
            self::atualizarSituacao($afetadas);
        });
        Atividades::registrar('cobranca_cancelada', 'cobrança '.$cob->numero.' ('.Formato::moeda($cob->total).'): '.$motivo);
    }

    /**
     * Situação de cada cobrança pelas ordens que ela copiou (créditos não contam):
     * paga = tudo pago; parcial = parte paga e o resto levado para outra cobrança ou ainda em aberto;
     * levada = nada pago e tudo levado para a cobrança seguinte; aberta = nada pago ainda;
     * cancelada = todas as ordens canceladas.
     */
    public static function atualizarSituacao(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids)));
        foreach (Cobranca::whereIn('id', $ids)->where('situacao', '<>', 'cancelada')->get() as $cob) {
            $ordens = OrdemServico::whereIn('id', CobrancaItem::where('cobranca_id', $cob->id)->where('tipo', '<>', 'credito')->pluck('ordem_id'))->get();
            $pagas = $ordens->filter(fn ($o) => $o->situacao === 'paga' && $o->cobranca_id == $cob->id)->count();
            $pendentes = $ordens->filter(fn ($o) => $o->situacao === 'aberta' && $o->cobranca_id == $cob->id)->count();
            $levadas = $ordens->filter(fn ($o) => $o->cobranca_id != $cob->id && $o->situacao !== 'cancelada')->count();
            $nova = match (true) {
                $pendentes > 0 => $pagas > 0 || $levadas > 0 ? 'parcial' : 'aberta',
                $levadas > 0 => $pagas > 0 ? 'parcial' : 'levada',
                $pagas > 0 => 'paga',
                default => 'cancelada',
            };
            if ($cob->situacao !== $nova) {
                $cob->update(['situacao' => $nova]);
            }
        }
    }
}
