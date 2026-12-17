<?php

namespace App\Servicos\WhatsApp;

use App\Models\Aviso;
use App\Models\Boleto;
use App\Models\Cobranca;
use App\Models\Empresa;
use App\Models\Integracao;
use App\Servicos\Atualizacoes;
use App\Servicos\Inter\Boletos;
use App\Support\Atividades;
use App\Support\Telefone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Régua de cobrança pelo WhatsApp: para cada cobrança em aberto, um aviso por passo (dias antes ou
 * depois do vencimento). Cada passo sai uma vez só; cobrança paga ou cancelada para de receber.
 * Envio manual (wa.me, pela tela "Avisos") ou automático (API oficial, rotina diária).
 */
class Regua
{
    public const PADRAO = [['dias' => -3, 'ativo' => true], ['dias' => 0, 'ativo' => true], ['dias' => 3, 'ativo' => true], ['dias' => 10, 'ativo' => true]];

    /** passo que passou do dia há mais tempo que isto não é mais enviado (não despeja avisos velhos) */
    public const TOLERANCIA_DIAS = 2;

    public static function passos(?Empresa $e = null): array
    {
        $p = ($e ?? Empresa::atual())->config('whatsapp_regua') ?: self::PADRAO;

        return collect($p)->map(fn ($x) => ['dias' => (int) $x['dias'], 'ativo' => (bool) ($x['ativo'] ?? true), 'grupo' => isset($x['grupo']) ? (int) $x['grupo'] : null])->sortBy('dias')->values()->all();
    }

    public static function hora(?Empresa $e = null): string
    {
        return (string) (($e ?? Empresa::atual())->config('whatsapp_hora') ?: '09:00');
    }

    public static function automatico(?Empresa $e = null): bool
    {
        return (bool) ($e ?? Empresa::atual())->config('whatsapp_automatico');
    }

    public static function ligado(): bool
    {
        $i = Integracao::whatsapp();

        return (bool) ($i && $i->ativo && WhatsAppCliente::completa($i));
    }

    /** link público da cobrança (cria o código na primeira vez) */
    public static function link(Cobranca $c): string
    {
        if (! $c->token) {
            do {
                $t = Str::lower(Str::random(24));
            } while (Cobranca::withoutGlobalScopes()->where('token', $t)->exists());
            $c->forceFill(['token' => $t])->save();
        }

        return url('/c/'.$c->token);
    }

    /** vencimento que vale para o cliente: o do boleto em aberto, se houver; senão o da cobrança */
    public static function vencimento(Cobranca $c, ?Boleto $b = null): Carbon
    {
        return ($b?->vencimento ?? $c->vencimento)->copy()->startOfDay();
    }

    /**
     * Cria os avisos que vencem hoje (e os atrasados dentro da tolerância). Por cobrança, só o passo mais
     * recente que já chegou: ligar a régua hoje não manda três avisos de uma vez. Devolve quantos criou.
     */
    public static function gerar(): int
    {
        $passos = collect(self::passos())->where('ativo', true)->pluck('dias');
        if ($passos->isEmpty()) {
            return 0;
        }
        $hoje = today();
        $todos = self::passos();
        $cobrancas = Cobranca::with('cliente')->whereIn('situacao', ['aberta', 'parcial'])->get();
        $boletos = Boleto::whereIn('cobranca_id', $cobrancas->pluck('id'))->whereIn('situacao', Boleto::ATIVAS)->orderBy('id')->get()->keyBy('cobranca_id');
        $feitos = Aviso::whereIn('cobranca_id', $cobrancas->pluck('id'))->get()->groupBy('cobranca_id');
        $n = 0;
        foreach ($cobrancas as $c) {
            $cli = $c->cliente;
            if (! $cli || ! $cli->ativo || $cli->nao_recebe_avisos) {
                continue;
            }
            $venc = self::vencimento($c, $boletos->get($c->id));
            // o passo mais recente cujo dia já chegou
            $dias = $passos->filter(fn ($d) => $venc->copy()->addDays($d)->lte($hoje))->max();
            if ($dias === null) {
                continue;
            }
            $dia = $venc->copy()->addDays($dias);
            $ja = $feitos->get($c->id, collect());
            // já tem este passo, ou um passo posterior (régua não volta), ou passou da tolerância
            if ($ja->contains(fn ($a) => $a->dias >= $dias) || $dia->diffInDays($hoje) > self::TOLERANCIA_DIAS) {
                continue;
            }
            $valor = round(Boletos::valorEmAberto($c) - (float) $c->desconto, 2);
            if ($valor <= 0) {
                continue;
            }
            $modelo = Modelos::ultima((int) Modelos::doPasso($dias, $todos));
            Aviso::create([
                'cobranca_id' => $c->id, 'cliente_id' => $cli->id, 'dias' => $dias, 'previsto_para' => $dia->toDateString(), 'vencimento' => $venc->toDateString(),
                'celular' => Telefone::celular($cli->celular), 'texto' => $modelo ? Modelos::texto($modelo, Modelos::valores($c, $venc), self::link($c)) : null,
            ]);
            $n++;
        }

        return $n;
    }

    /** texto do aviso com a versão atual da mensagem (rascunho incluído) e os valores de agora */
    public static function textoAtual(Aviso $a): ?string
    {
        $c = $a->cobranca;
        $m = Modelos::ultima((int) Modelos::doPasso($a->dias));
        if (! $c || ! $m) {
            return $a->texto;
        }

        return Modelos::texto($m, Modelos::valores($c, $a->vencimento), self::link($c));
    }

    /** nome da mensagem usada no passo do aviso */
    public static function rotulo(Aviso $a): string
    {
        return Modelos::ultima((int) Modelos::doPasso($a->dias))?->rotulo ?? 'Aviso';
    }

    /** por que este aviso não pode sair (null = pode) */
    public static function impedimento(Aviso $a): ?string
    {
        $c = $a->cobranca;
        if (! $c || ! in_array($c->situacao, ['aberta', 'parcial'], true)) {
            return 'A cobrança não está mais em aberto.';
        }
        if ($a->cliente?->nao_recebe_avisos) {
            return 'O cliente está marcado como "não recebe avisos".';
        }
        if (! Telefone::celular($a->cliente?->celular)) {
            return 'Celular: '.mb_strtolower(Atualizacoes::problemaCelular($a->cliente?->celular) ?? 'inválido').'.';
        }
        // lembrete e "vence hoje" dizem que ainda vai vencer: depois do vencimento a mensagem fica errada
        if ($a->dias <= 0 && today()->gt($a->vencimento)) {
            return 'Já passou do vencimento e esta mensagem diz que ainda vai vencer. O aviso de atraso sai no passo de atraso da régua.';
        }

        return null;
    }

    /** o aviso é lembrete/"vence hoje" de cobrança em aberto que já venceu: cabe um aviso de atraso avulso */
    public static function cabeAtraso(Aviso $a): bool
    {
        return $a->dias <= 0 && today()->gt($a->vencimento) && in_array($a->cobranca?->situacao, ['aberta', 'parcial'], true);
    }

    /**
     * Aviso de atraso avulso (botão na tela de avisos), para não esperar o passo de atraso da régua. Usa o passo de
     * atraso que já chegou (senão o primeiro), que então não sai de novo sozinho. Se esse passo ou um posterior já
     * existe, devolve ele (é só reenviar). Devolve [aviso, motivo de não ter].
     */
    public static function novoAtraso(Cobranca $c): array
    {
        if (! in_array($c->situacao, ['aberta', 'parcial'], true)) {
            return [null, 'A cobrança não está mais em aberto.'];
        }
        $hoje = today();
        $venc = self::vencimento($c, Boleto::where('cobranca_id', $c->id)->whereIn('situacao', Boleto::ATIVAS)->orderBy('id')->first());
        if ($hoje->lte($venc)) {
            return [null, 'A cobrança ainda não venceu.'];
        }
        $atraso = collect(self::passos())->where('ativo', true)->pluck('dias')->filter(fn ($d) => $d > 0);
        $dias = $atraso->filter(fn ($d) => $venc->copy()->addDays($d)->lte($hoje))->max() ?? $atraso->min() ?? (int) $venc->diffInDays($hoje);
        $ja = Aviso::where('cobranca_id', $c->id)->where('dias', '>=', $dias)->where('situacao', '!=', 'cancelado')->orderByDesc('dias')->first();
        if ($ja) {
            return [$ja, null];
        }
        if (round(Boletos::valorEmAberto($c) - (float) $c->desconto, 2) <= 0) {
            return [null, 'Não há valor em aberto nesta cobrança.'];
        }
        $cli = $c->cliente;
        $modelo = Modelos::ultima((int) Modelos::doPasso($dias));
        $a = Aviso::firstOrNew(['cobranca_id' => $c->id, 'dias' => $dias]); // pode existir cancelado (único por passo)
        $a->fill([
            'cliente_id' => $cli->id, 'previsto_para' => $hoje->toDateString(), 'vencimento' => $venc->toDateString(), 'situacao' => 'pendente',
            'celular' => Telefone::celular($cli->celular), 'texto' => $modelo ? Modelos::texto($modelo, Modelos::valores($c, $venc), self::link($c)) : null,
            'canal' => null, 'mensagem_id' => null, 'erro' => null, 'enviado_em' => null, 'enviado_por' => null,
        ])->save();

        return [$a, null];
    }

    /** cobranças resolvidas: os avisos pendentes delas são cancelados */
    public static function cancelarResolvidos(): int
    {
        $ids = Aviso::where('situacao', 'pendente')->whereHas('cobranca', fn ($q) => $q->whereNotIn('situacao', ['aberta', 'parcial']))->pluck('id');
        Aviso::whereIn('id', $ids)->update(['situacao' => 'cancelado']);

        return $ids->count();
    }

    /** situações de aviso que já saiu (dá para reenviar) */
    public const SAIU = ['enviado', 'entregue', 'lido'];

    /** envio manual: o operador abriu o WhatsApp com o texto pronto (também reenvio) */
    public static function marcarManual(Aviso $a): void
    {
        if (! in_array($a->situacao, ['pendente', 'falha', ...self::SAIU], true)) {
            return;
        }
        $a->update(['situacao' => 'enviado', 'canal' => 'manual', 'celular' => Telefone::celular($a->cliente->celular), 'enviado_em' => now(), 'enviado_por' => Auth::id(), 'erro' => null]);
    }

    /**
     * Envio pela API oficial (modelo aprovado). $reenviar: manda de novo um aviso que já saiu. Devolve true se saiu.
     * Trava curta por aviso: o agendador e o botão "Enviar todos" (ou um clique duplo) não mandam o mesmo aviso
     * duas vezes. Quem pega a trava relê o aviso; se o outro já mandou, a situação mudou e não sai de novo.
     */
    public static function enviar(Aviso $a, ?WhatsAppCliente $api = null, bool $reenviar = false): bool
    {
        $trava = Cache::lock('whatsapp-aviso-'.$a->id, 120);
        if (! $trava->get()) {
            return false;
        }
        try {
            $a->refresh();

            return self::enviarAgora($a, $api, $reenviar);
        } finally {
            $trava->release();
        }
    }

    private static function enviarAgora(Aviso $a, ?WhatsAppCliente $api, bool $reenviar): bool
    {
        if (! in_array($a->situacao, $reenviar ? ['pendente', 'falha', ...self::SAIU] : ['pendente', 'falha'], true)) {
            return false;
        }
        if ($motivo = self::impedimento($a)) {
            if (in_array($a->situacao, self::SAIU, true)) {
                $a->setAttribute('erro', $motivo);

                return false;
            }
            $a->update(['situacao' => in_array($a->cobranca?->situacao, ['aberta', 'parcial'], true) ? 'falha' : 'cancelado', 'erro' => mb_substr($motivo, 0, 255)]);

            return false;
        }
        $c = $a->cobranca;
        $celular = Telefone::celular($a->cliente->celular);
        $valores = Modelos::valores($c, $a->vencimento);
        self::link($c);
        try {
            [$modelo, $semModelo] = Modelos::paraApi((int) Modelos::doPasso($a->dias));
            if (! $modelo) {
                throw new WhatsAppErro($semModelo);
            }
            $api ??= new WhatsAppCliente(Integracao::whatsapp() ?? throw new WhatsAppErro('WhatsApp não configurado.'));
            $id = $api->enviarModelo($celular, $modelo->nome, Modelos::parametros($modelo, $valores), $modelo->botao && $modelo->finalidade === 'cobranca' ? $c->token : null, Modelos::parametroCabecalho($modelo, $valores));
        } catch (WhatsAppErro $e) {
            if (in_array($a->situacao, self::SAIU, true)) {
                $a->setAttribute('erro', mb_substr($e->getMessage(), 0, 255)); // reenvio falhou: o aviso já tinha saído, fica como estava

                return false;
            }
            $a->update(['situacao' => 'falha', 'canal' => 'api', 'celular' => $celular, 'erro' => mb_substr($e->getMessage(), 0, 255)]);

            return false;
        }
        $a->update(['situacao' => 'enviado', 'canal' => 'api', 'celular' => $celular, 'mensagem_id' => $id ?: null, 'texto' => Modelos::texto($modelo, $valores, self::link($c)),
            'enviado_em' => now(), 'enviado_por' => Auth::id(), 'erro' => null]);

        return true;
    }

    /**
     * Rotina (a cada 10 minutos): cancela avisos de cobranças resolvidas e cria os do dia. Com a API ligada,
     * o envio automático marcado e depois do horário escolhido, envia os pendentes. [criados, enviados, falhas]
     */
    public static function rotina(): array
    {
        self::cancelarResolvidos();
        $criados = self::gerar();
        $enviados = $falhas = 0;
        $agora = now();
        if (self::ligado() && self::automatico() && $agora->format('H:i') >= self::hora() && $agora->format('H:i') < '20:00') {
            $api = new WhatsAppCliente(Integracao::whatsapp());
            $prontos = [];
            foreach (Aviso::with(['cobranca', 'cliente'])->where('situacao', 'pendente')->where('previsto_para', '<=', today())->orderBy('id')->limit(200)->get() as $a) {
                // mensagem ainda sem aprovação da Meta: o aviso espera (não vira falha)
                $prontos[$a->dias] ??= (bool) Modelos::paraApi((int) Modelos::doPasso($a->dias))[0];
                if (! $prontos[$a->dias]) {
                    continue;
                }
                self::enviar($a, $api) ? $enviados++ : $falhas++;
            }
            if ($enviados || $falhas) {
                Atividades::registrar('whatsapp_regua', "régua de cobrança: {$enviados} aviso(s) enviado(s)".($falhas ? ", {$falhas} com falha" : ''));
            }
        }

        return [$criados, $enviados, $falhas];
    }

    /** status de entrega vindo do webhook da Meta */
    public static function atualizarStatus(string $mensagemId, string $status, ?string $erro = null): void
    {
        $a = Aviso::where('mensagem_id', $mensagemId)->first();
        if (! $a) {
            return;
        }
        $ordem = ['enviado' => 1, 'entregue' => 2, 'lido' => 3];
        $novo = ['sent' => 'enviado', 'delivered' => 'entregue', 'read' => 'lido', 'failed' => 'falha'][$status] ?? null;
        if ($novo === 'falha') {
            $a->update(['situacao' => 'falha', 'erro' => mb_substr((string) $erro, 0, 255) ?: 'A Meta não conseguiu entregar.']);
        } elseif ($novo && ($ordem[$novo] ?? 0) > ($ordem[$a->situacao] ?? 0)) {
            $a->update(['situacao' => $novo]);
        }
    }
}
