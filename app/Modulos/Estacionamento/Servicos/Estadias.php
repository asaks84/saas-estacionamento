<?php

namespace App\Modulos\Estacionamento\Servicos;

use App\Models\Cliente;
use App\Models\FormaPagamento;
use App\Models\MensalidadeContrato;
use App\Models\OrdemServico;
use App\Models\Pagamento;
use App\Models\TipoVeiculo;
use App\Modulos\Estacionamento\Models\Convenio;
use App\Modulos\Estacionamento\Models\Estadia;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Servicos\Baixa;
use App\Servicos\Cobrancas;
use App\Servicos\Numeracao;
use App\Servicos\Ordens;
use App\Support\Atividades;
use App\Support\Formato;
use App\Support\Placa;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Estadias (tickets): entrada, cálculo pela tabela de estadia do tipo do veículo (tarifador),
 * divisão com o convênio e saída. Na saída, a parte de quem usou é paga na hora ou vai para a
 * conta do cliente; a parte do convênio vai para a conta do convênio (entra na cobrança dele).
 */
class Estadias
{
    private static function erro(string $campo, string $msg): never
    {
        throw ValidationException::withMessages([$campo => $msg]);
    }

    /**
     * Última visita de uma placa avulsa (sem cadastro), seja estadia ou lavagem: modelo, tamanho e celular
     * da mais recente, completando o que faltar com a outra. Serve para preencher a entrada no PDV.
     */
    public static function ultimaVisita(string $placa): ?array
    {
        $e = Estadia::where('placa', $placa)->where('situacao', '<>', 'cancelada')->latest('entrada')->first(['modelo', 'tipo_veiculo_id', 'celular', 'entrada']);
        $o = OrdemServico::where('placa', $placa)->whereNull('cliente_id')->where('situacao', '<>', 'cancelada')->orderByDesc('id')
            ->first(['veiculo_descricao', 'tipo_veiculo_id', 'celular', 'data', 'criado_em']);
        $visitas = collect([
            $e ? ['quando' => $e->entrada, 'modelo' => $e->modelo, 'tipo_id' => $e->tipo_veiculo_id, 'celular' => $e->celular] : null,
            $o ? ['quando' => $o->criado_em ?? $o->data, 'modelo' => $o->veiculo_descricao, 'tipo_id' => $o->tipo_veiculo_id, 'celular' => $o->celular] : null,
        ])->filter()->sortByDesc(fn ($v) => $v['quando']->timestamp)->values();
        if ($visitas->isEmpty()) {
            return null;
        }
        $r = ['quando' => $visitas[0]['quando']->format('d/m/Y')];
        foreach (['modelo', 'tipo_id', 'celular'] as $k) {
            $r[$k] = $visitas->pluck($k)->first(fn ($v) => $v !== null && $v !== '');
        }

        return $r;
    }

    /** código do ticket (vai no QR): difícil de adivinhar */
    public static function novoCodigo(): string
    {
        do {
            $c = Str::lower(Str::random(16));
        } while (Estadia::withoutGlobalScopes()->where('codigo', $c)->exists());

        return $c;
    }

    private static function uuidValido(?string $u): ?string
    {
        return $u && Str::isUuid($u) ? mb_strtolower($u) : null;
    }

    /** código do QR gerado no celular sem internet: aceito se tem o formato e ninguém usa */
    private static function codigoDoCelular(?string $c): ?string
    {
        $c = mb_strtolower(trim((string) $c));

        return preg_match('/^[a-z0-9]{16}$/', $c) && ! ctype_digit($c) && ! Estadia::withoutGlobalScopes()->where('codigo', $c)->exists() ? $c : null;
    }

    /** recebe na hora; em dinheiro, confere o valor recebido e anota o troco no pagamento */
    private static function receber(array $ordens, array $d): Pagamento
    {
        $total = round(collect($ordens)->sum(fn ($o) => (float) $o->valor), 2);
        $forma = FormaPagamento::find((int) ($d['forma_pagamento_id'] ?? 0));
        $recebido = isset($d['valor_recebido']) && $d['valor_recebido'] !== '' && $d['valor_recebido'] !== null ? round((float) $d['valor_recebido'], 2) : null;
        if ($forma?->tipo === 'dinheiro' && $recebido !== null && $recebido + 0.001 < $total) {
            self::erro('valor_recebido', 'O valor recebido é menor que o total ('.Formato::moeda($total).').');
        }
        $p = Baixa::receberNaHora($ordens, (int) ($d['forma_pagamento_id'] ?? 0), (int) ($d['parcelas'] ?? 1));
        if ($forma?->tipo === 'dinheiro' && $recebido !== null && $recebido > $total) {
            $p->update(['observacao' => 'Recebido '.Formato::moeda($recebido).' · troco '.Formato::moeda($recebido - $total)]);
        }

        return $p;
    }

    /** contrato de mensalidade vigente na data, se o veículo for mensalista */
    public static function contratoVigente(?int $veiculoId, ?CarbonInterface $quando = null): ?MensalidadeContrato
    {
        return $veiculoId ? MensalidadeContrato::where('veiculo_id', $veiculoId)->vigentes($quando ?? now())->orderByDesc('inicio')->first() : null;
    }

    /** diárias da tabela de estadia do tipo do veículo (para marcar na entrada) */
    public static function diarias(int $tipoId, ?CarbonInterface $quando = null): Collection
    {
        $t = Tarifas::vigente($tipoId, Ordens::unidadePadrao(), $quando ?? now());

        return $t ? $t->pacotes()->whereNotNull('duracao_min')->where('valor', '>', 0)->get() : collect();
    }

    /** opções (pacotes de preço fechado) de uma modalidade para o tipo do veículo */
    public static function opcoesModalidade(int $modalidadeId, int $tipoId, ?CarbonInterface $quando = null): Collection
    {
        $t = Tarifas::vigente($tipoId, Ordens::unidadePadrao(), $quando ?? now(), $modalidadeId);

        return $t ? $t->pacotes()->whereNull('hora_inicio')->where('valor', '>', 0)->reorder('id')->get() : collect(); // na ordem cadastrada
    }

    /**
     * Identificador do valet em uso: o mesmo número em outro carro que ainda está no pátio, na mesma modalidade e unidade.
     * Saiu, o número fica livre (ex.: teatro com duas sessões; outro dia; outra unidade).
     */
    public static function identificadorEmUso(string $identificador, int $modalidadeId, ?int $unidadeId, ?int $exceto = null): ?Estadia
    {
        return Estadia::where('situacao', 'patio')->where('identificador', $identificador)->where('modalidade_id', $modalidadeId)
            ->where(fn ($q) => $unidadeId ? $q->where('unidade_id', $unidadeId) : $q->whereNull('unidade_id'))
            ->when($exceto, fn ($q) => $q->whereKeyNot($exceto))->latest('id')->first();
    }

    /** texto da ordem: "Cruzeiro 7 noites" / "Diária 12h" */
    private static function nomeDoPacote(Estadia $e): string
    {
        return trim(($e->modalidade_id ? ($e->modalidade?->nome ?? '').' ' : '').($e->pacote_nome ?? $e->pacote?->nome ?? 'Diária'));
    }

    /**
     * $d: placa (ou identificacao), modelo, tipo_veiculo_id (vem do cadastro se não informado; informado vale sobre o
     * cadastro), entrada, convenio_id, celular; pacote_id (diária marcada ou, com modalidade_id, a opção da modalidade)
     * e, com ele, pagar_agora + forma_pagamento_id (+ parcelas, valor_recebido; na modalidade, valor_entrada para pagar
     * só parte); confirmar_mensalista (o PDV avisa antes de abrir estadia de mensalista).
     * Modalidade que pede identificador (valet): identificador obrigatório (o número colocado no carro); placa opcional.
     * identificador_repetido_ok: a entrada feita sem internet sobe mesmo com número repetido (o carro já entrou).
     */
    public static function entrar(array $d): Estadia
    {
        // código único da ação (PDV): a mesma entrada mandada duas vezes (internet caiu no meio) não duplica
        $uuid = self::uuidValido($d['uuid'] ?? null);
        if ($uuid && ($ja = Estadia::where('uuid', $uuid)->first())) {
            return $ja;
        }
        $placa = Placa::normalizar($d['placa'] ?? null);
        $ident = trim((string) ($d['identificacao'] ?? '')) ?: null;
        $modalidade = null;
        if (! empty($d['modalidade_id'])) {
            $modalidade = Modalidade::where('ativa', true)->find((int) $d['modalidade_id'])
                ?? self::erro('modalidade_id', 'Modalidade não encontrada ou inativa.');
        }
        // valet: o número do identificador colocado no carro é obrigatório; placa e tamanho não importam
        $identificador = null;
        if ($modalidade?->pede_identificador) {
            $bruto = trim((string) ($d['identificador'] ?? ''));
            if ($bruto === '') {
                self::erro('identificador', 'Informe o número do identificador colocado no carro.');
            }
            $identificador = Estadia::normalizarIdentificador($bruto)
                ?? self::erro('identificador', 'O identificador tem até 10 letras ou números.');
        }
        if (! $placa && ! $ident && ! $identificador) {
            self::erro('placa', 'Informe a placa (ou, sem placa, uma identificação do veículo).');
        }
        $veiculo = $placa ? Vendas::veiculoDaPlaca($placa) : null;
        $tipoId = (int) ($d['tipo_veiculo_id'] ?? 0) ?: (int) $veiculo?->tipo_veiculo_id;
        $tipo = TipoVeiculo::where('ativo', true)->find($tipoId);
        if (! $tipo) {
            self::erro('tipo_veiculo_id', 'Escolha o tipo do veículo.');
        }
        $entrada = Carbon::parse($d['entrada'] ?? now())->seconds(0);
        // sem tabela de preço o valor não sai na saída: barra já na entrada
        if (! Tarifas::vigente($tipoId, Ordens::unidadePadrao(), $entrada)) {
            self::erro('tipo_veiculo_id', 'Não há tabela de estadia para '.$tipo->nome.'. Cadastre em Configurações › Tabelas de estadia.');
        }
        if ($entrada->isAfter(now()->addMinutes(5))) {
            self::erro('entrada', 'A entrada não pode ser no futuro.');
        }
        $convenio = ! empty($d['convenio_id']) ? Convenio::where('ativo', true)->whereHas('regras', fn ($q) => $q->whereNull('servico_id'))->find($d['convenio_id']) : null;
        if (! empty($d['convenio_id']) && ! $convenio) {
            self::erro('convenio_id', 'Convênio não encontrado, inativo ou sem estadias.');
        }
        // modalidade (Cruzeiro, Valet…): preço fechado de uma opção da tabela da modalidade para aquele tipo
        if ($modalidade && empty($d['pacote_id'])) {
            self::erro('pacote_id', 'Escolha a opção de '.$modalidade->nome.'.');
        }
        // diária marcada (Estadia normal) ou opção da modalidade: preço fechado do pacote da tabela daquele tipo
        $pacote = null;
        if (! empty($d['pacote_id'])) {
            $pacote = $modalidade
                ? (self::opcoesModalidade($modalidade->id, $tipoId, $entrada)->firstWhere('id', (int) $d['pacote_id'])
                    ?? self::erro('pacote_id', 'Opção não encontrada na tabela de '.$modalidade->nome.' para '.$tipo->nome.'.'))
                : (self::diarias($tipoId, $entrada)->firstWhere('id', (int) $d['pacote_id'])
                    ?? self::erro('pacote_id', 'Diária não encontrada na tabela deste tamanho de veículo.'));
        }
        $pagarAgora = $pacote && ! empty($d['pagar_agora']);
        $valorEntrada = null;
        if ($pagarAgora) {
            if (empty($d['forma_pagamento_id'])) {
                self::erro('forma_pagamento_id', 'Escolha a forma de pagamento.');
            }
            if ($convenio) {
                self::erro('convenio_id', 'Pago na entrada não leva convênio.');
            }
            $valorEntrada = round((float) $pacote->valor, 2);
            // só na modalidade dá para pagar parte na entrada; a diária marcada é paga inteira
            if ($modalidade && isset($d['valor_entrada']) && $d['valor_entrada'] !== '') {
                $valorEntrada = round((float) $d['valor_entrada'], 2);
                if ($valorEntrada <= 0 || $valorEntrada > (float) $pacote->valor + 0.001) {
                    self::erro('valor_entrada', 'O valor pago na entrada precisa ser maior que zero e no máximo '.Formato::moeda($pacote->valor).'.');
                }
                // parte só na modalidade que aceita (Cruzeiro); nas outras, paga tudo ou nada
                if (! $modalidade->aceitaParte() && abs($valorEntrada - (float) $pacote->valor) > 0.009) {
                    self::erro('valor_entrada', 'Em '.$modalidade->nome.', a entrada paga o valor inteiro ('.Formato::moeda($pacote->valor).') ou fica para a saída.');
                }
            }
        }
        // pelo PDV: placa de mensalista só abre estadia se o operador confirmar
        $mensalista = (bool) self::contratoVigente($veiculo?->id, $entrada);
        if ($mensalista && request()?->attributes->get('aparelho') && empty($d['confirmar_mensalista'])) {
            self::erro('mensalista', 'Mensalista: '.($veiculo?->cliente?->nome ?? Placa::formatar($placa)).'. Mensalista não registra entrada; confirme só se for preciso (ex.: veículo fora do contrato).');
        }

        return DB::transaction(function () use ($uuid, $placa, $ident, $identificador, $veiculo, $tipoId, $entrada, $convenio, $modalidade, $pacote, $pagarAgora, $valorEntrada, $mensalista, $d) {
            if ($placa && Estadia::where('situacao', 'patio')->where('placa', $placa)->lockForUpdate()->exists()) {
                self::erro('placa', Placa::formatar($placa).' já está no pátio.');
            }
            if ($identificador && empty($d['identificador_repetido_ok'])
                && ($usado = self::identificadorEmUso($identificador, $modalidade->id, Ordens::unidadePadrao()))) {
                self::erro('identificador', 'O identificador '.$identificador.' está em outro carro no pátio (ticket '.$usado->numero.'). Confira a tag.');
            }
            $e = Estadia::create([
                'unidade_id' => Ordens::unidadePadrao(),
                'uuid' => $uuid ?? (string) Str::uuid(),
                'numero' => $numero = Numeracao::proximo('estadia'),
                // sem internet (8.7) o celular gera o código do QR e um número provisório: o código vale; o número impresso fica guardado se mudou
                'codigo' => self::codigoDoCelular($d['codigo'] ?? null) ?? self::novoCodigo(),
                'numero_impresso' => ! empty($d['numero_impresso']) && (int) $d['numero_impresso'] !== $numero ? (int) $d['numero_impresso'] : null,
                'placa' => $placa,
                'identificacao' => $placa || ! $ident ? null : mb_substr($ident, 0, 40),
                'identificador' => $identificador,
                'modelo' => mb_substr(trim((string) ($d['modelo'] ?? '')), 0, 40) ?: ($veiculo?->modelo ? mb_substr($veiculo->modelo, 0, 40) : null),
                'modalidade_id' => $modalidade?->id,
                'pacote_id' => $pacote?->id,
                'valor_pacote' => $pacote?->valor,
                // cópia do pacote: editar a tabela não muda o preço de quem já está no pátio
                'pacote_nome' => $pacote ? mb_substr($pacote->nome, 0, 40) : null,
                'pacote_duracao_min' => $pacote?->duracao_min,
                'pacote_noites' => $modalidade ? $pacote?->noites : null,
                'veiculo_id' => $veiculo?->id,
                'cliente_id' => $veiculo?->cliente_id,
                'tipo_veiculo_id' => $tipoId,
                'celular' => $veiculo ? null : (preg_replace('/\D/', '', (string) ($d['celular'] ?? '')) ?: null),
                'entrada' => $entrada,
                'convenio_id' => $convenio?->id,
                'mensalista' => $mensalista,
                'criado_por' => Auth::id(),
            ]);
            if ($pagarAgora) {
                $parte = $valorEntrada < round((float) $pacote->valor, 2) - 0.001;
                $o = Ordens::lancar(['tipo' => 'estadia', 'unidade_id' => $e->unidade_id, 'estadia_id' => $e->id, 'veiculo_id' => $e->veiculo_id, 'placa' => $e->placa,
                    'tipo_veiculo_id' => $tipoId, 'cliente_id' => $veiculo?->cliente_id, 'celular' => $e->celular, 'valor' => $valorEntrada,
                    'data' => $entrada->toDateString(), 'vencimento' => $entrada->toDateString(),
                    'descricao' => mb_substr(self::nomeDoPacote($e).' '.$e->rotulo().($parte ? ' (parte paga na entrada)' : ' (paga na entrada)'), 0, 80)]);
                self::receber([$o], $d);
                $e->update(['ordem_entrada_id' => $o->id, 'pago_entrada' => $valorEntrada]);
            }
            Atividades::registrar('estadia_entrada', 'ticket '.$e->numero.' · '.$e->rotulo().' · '.$entrada->format('d/m H:i')
                .($pacote ? ' · '.self::nomeDoPacote($e).($pagarAgora ? ' · pago na entrada '.Formato::moeda($valorEntrada) : '') : ''));

            return $e;
        });
    }

    /**
     * Valor da estadia até a saída, já dividido com o convênio.
     *
     * @return array{saida: string, minutos: int, valor: float, detalhes: array, convenio: float, desconto: float, cliente: float, regra: string, tarifa_id: int, tarifa: string}
     */
    public static function calcular(Estadia $e, ?CarbonInterface $saida = null): array
    {
        $saida = ($saida ?? now())->copy()->seconds(0);
        if ($saida->lt($e->entrada)) {
            self::erro('saida', 'A saída precisa ser depois da entrada ('.$e->entrada->format('d/m/Y H:i').').');
        }
        $tarifa = Tarifas::vigente($e->tipo_veiculo_id, $e->unidade_id, $e->entrada)
            ?? self::erro('saida', 'Não há tabela de estadia para '.($e->tipo?->nome ?? 'este tipo de veículo').'. Cadastre em Configurações › Tabelas de estadia.');
        $t = new Tarifador($tarifa->regras());
        if ($e->modalidade_id && $e->temPacote()) {
            // modalidade: preço fechado + excedente pela tabela normal a partir do fim do pacote; o convênio "até X horas"
            // cobre o que a modalidade daria até X horas (o pacote, enquanto estiver dentro dele)
            $pacote = ['nome' => self::nomeDoPacote($e), 'valor' => (float) $e->valor_pacote, 'duracao' => $e->pacote_duracao_min, 'noites' => $e->pacote_noites];
            $r = Tarifador::pacoteFechado($pacote, $t, $e->entrada, $saida);
            $valorAte = fn (int $min) => Tarifador::pacoteFechado($pacote, $t, $e->entrada, $e->entrada->copy()->addMinutes($min))['valor'];
        } else {
            $r = $t->calcular($e->entrada, $saida);
            // diária marcada: preço fechado, mesmo saindo antes; passou da duração, vale o que a tabela der (regra do maior pacote)
            if ($e->temPacote() && (float) $e->valor_pacote > $r['valor']) {
                $r['valor'] = round((float) $e->valor_pacote, 2);
                $r['detalhes'] = array_merge((array) $r['detalhes'], ['Diária marcada na entrada: '.Formato::moeda($r['valor'])]);
            }
            $valorAte = fn (int $min) => $t->calcular($e->entrada, $e->entrada->copy()->addMinutes($min))['valor'];
        }
        $div = Convenios::dividir($e->convenio()->with('cliente', 'regras')->first(), 'estadia', $r['valor'], $r['minutos'], $valorAte);

        return [
            'saida' => $saida->format('Y-m-d H:i'),
            'minutos' => $r['minutos'],
            'tempo' => Formato::duracao($r['minutos']),
            'valor' => $r['valor'],
            'detalhes' => $r['detalhes'],
            'tarifa_id' => $tarifa->id,
            'tarifa' => $tarifa->nome,
            'pago_entrada' => (float) $e->pago_entrada,
            'a_pagar' => round(max(0, $div['cliente'] - (float) $e->pago_entrada), 2),
        ] + $div;
    }

    /**
     * Saída. $destino: pago (quem usou paga agora), conta (vai para a conta de um cliente: conta_cliente_id, padrão o
     * dono do veículo; no valet de contrato, o cliente do contrato), mensalista (sem cobrança), sem_cobranca (só valet:
     * o carro sai sem valor, decidido carro a carro; fica registrado com quem finalizou).
     * A parte do convênio sempre vai para a conta do convênio. Valor zero (tolerância) não gera ordem.
     * Também: convenio_id (o convênio é escolhido na saída; vazio tira), perdido + retirada_nome/retirada_documento
     * (ticket perdido), valor_recebido (dinheiro: troco). Diária paga na entrada: só cobra o que passou dela.
     */
    public static function sair(Estadia $e, array $d): Estadia
    {
        if ($e->situacao !== 'patio') {
            self::erro('saida', 'Esta estadia já foi finalizada ou cancelada.');
        }
        $destino = $d['destino'] ?? 'pago';
        if ($destino === 'sem_cobranca') {
            if (! $e->modalidade?->pede_identificador) {
                self::erro('destino', 'Sem cobrança só vale no valet.');
            }
            if ((float) $e->pago_entrada > 0) {
                self::erro('destino', 'Já houve pagamento na entrada: não dá para sair sem cobrança.');
            }
            $d['convenio_id'] = null; // sem cobrança: ninguém paga, nem convênio
        }
        if (array_key_exists('convenio_id', $d)) {
            $novo = null;
            if (! empty($d['convenio_id'])) {
                if ((float) $e->pago_entrada > 0) {
                    self::erro('convenio_id', 'Já houve pagamento na entrada: não leva convênio.');
                }
                $novo = Convenio::where('ativo', true)->whereHas('regras', fn ($q) => $q->whereNull('servico_id'))->find($d['convenio_id'])
                    ?? self::erro('convenio_id', 'Convênio não encontrado, inativo ou sem estadias.');
            }
            if ((int) $e->convenio_id !== (int) $novo?->id) {
                $e->update(['convenio_id' => $novo?->id]);
                $e->unsetRelation('convenio');
            }
        }
        $retirada = null;
        if (! empty($d['perdido'])) {
            $nome = trim((string) ($d['retirada_nome'] ?? ''));
            $doc = trim((string) ($d['retirada_documento'] ?? ''));
            if (mb_strlen($nome) < 3 || mb_strlen($doc) < 4) {
                self::erro('retirada_nome', 'Ticket perdido: informe o nome e o número de um documento de quem está retirando.');
            }
            $retirada = ['retirada_nome' => mb_substr($nome, 0, 80), 'retirada_documento' => mb_substr($doc, 0, 30)];
        }
        $c = self::calcular($e, Carbon::parse($d['saida'] ?? now()));
        if ($destino === 'mensalista' && ! $e->mensalista) {
            self::erro('destino', 'Este veículo não tem mensalidade vigente.');
        }
        $contaDe = null;
        if ($destino === 'conta') {
            $contaDe = Cliente::find((int) ($d['conta_cliente_id'] ?? 0) ?: (int) ($e->cliente_id ?: $e->modalidade?->contrato?->cliente_id))
                ?? self::erro('conta_cliente_id', 'Escolha o cliente que vai pagar (na conta de quem).');
        }
        $semValor = in_array($destino, ['mensalista', 'sem_cobranca'], true);
        $cliente = $semValor ? 0.0 : $c['a_pagar'];
        // sem internet (8.7): vale o que o celular cobrou do cliente; a diferença para o cálculo daqui vira pendência
        if (! $semValor && isset($d['cobrado_no_celular']) && is_numeric($d['cobrado_no_celular'])) {
            $cliente = round(max(0, (float) $d['cobrado_no_celular']), 2);
        }
        if ($cliente > 0 && $destino === 'pago' && empty($d['forma_pagamento_id'])) {
            self::erro('forma_pagamento_id', 'Escolha a forma de pagamento.');
        }
        if (! in_array($destino, ['pago', 'conta', 'mensalista', 'sem_cobranca'], true)) {
            self::erro('destino', 'Escolha como fica o pagamento.');
        }

        return DB::transaction(function () use ($e, $c, $destino, $cliente, $contaDe, $retirada, $d) {
            $e = Estadia::whereKey($e->id)->lockForUpdate()->first();
            if ($e->situacao !== 'patio') {
                self::erro('saida', 'Esta estadia já foi finalizada.');
            }
            $saida = Carbon::parse($c['saida']);
            $periodo = $e->entrada->format('d/m H:i').' a '.($saida->isSameDay($e->entrada) ? $saida->format('H:i') : $saida->format('d/m H:i'));
            $base = ['tipo' => 'estadia', 'unidade_id' => $e->unidade_id, 'estadia_id' => $e->id, 'veiculo_id' => $e->veiculo_id,
                'placa' => $e->placa, 'tipo_veiculo_id' => $e->tipo_veiculo_id, 'data' => $saida->toDateString(), 'vencimento' => $saida->toDateString()];

            $ordemConv = null;
            if ($c['convenio'] > 0) {
                $conv = $e->convenio;
                $ordemConv = Ordens::lancar(['vencimento' => Convenios::vencimentoDaParte($conv)] + $base + ['cliente_id' => $conv->cliente_id, 'convenio_id' => $conv->id, 'valor' => $c['convenio'],
                    'descricao' => mb_substr(($e->modalidade_id ? self::nomeDoPacote($e) : 'Estadia').' '.$e->rotulo().' '.$periodo.' (convênio)', 0, 80)]);
            }
            $ordem = null;
            if ($cliente > 0) {
                $ordem = Ordens::lancar(($contaDe ? ['vencimento' => Cobrancas::proximoVencimento($contaDe, $saida)] : []) + $base + ['cliente_id' => $contaDe?->id ?? $e->cliente_id, 'convenio_id' => $e->convenio_id, 'celular' => $e->celular, 'valor' => $cliente,
                    'descricao' => mb_substr(($e->modalidade_id ? self::nomeDoPacote($e) : 'Estadia').' '.$periodo
                        .($c['pago_entrada'] > 0 ? ($e->modalidade_id ? ' (restante)' : ' (além da diária paga)') : '')
                        .($c['desconto'] > 0 ? ' (desc. convênio '.Formato::moeda($c['desconto']).')' : ''), 0, 80)]);
                if ($destino === 'pago') {
                    self::receber([$ordem], $d);
                }
            }
            $final = match (true) {
                $destino === 'mensalista' => 'mensalista',
                $destino === 'sem_cobranca' => 'sem_cobranca',
                $cliente > 0 => $destino,
                $c['convenio'] > 0 => 'convenio',
                $c['pago_entrada'] > 0 => 'pago_entrada',
                default => 'gratis',
            };
            $e->update([
                'saida' => $saida, 'minutos' => $c['minutos'], 'tarifa_id' => $c['tarifa_id'], 'valor_calculado' => $c['valor'],
                'valor_convenio' => $c['convenio'], 'desconto' => $c['desconto'], 'valor_cliente' => $cliente,
                'situacao' => 'finalizada', 'destino' => $final, 'detalhes' => $c['detalhes'],
                'ordem_id' => $ordem?->id, 'ordem_convenio_id' => $ordemConv?->id, 'finalizado_por' => Auth::id(),
            ] + ($retirada ?? []));
            Atividades::registrar('estadia_saida', 'ticket '.$e->numero.' · '.$e->rotulo().' · '.$c['tempo'].' · '.Formato::moeda($c['valor'])
                .($c['convenio'] > 0 ? ' (convênio '.Formato::moeda($c['convenio']).')' : '').' · '.Estadia::DESTINOS[$final]);

            return $e->fresh();
        });
    }

    /** Cancela uma estadia que ainda está no pátio (entrada lançada por engano), com motivo. */
    public static function cancelar(Estadia $e, string $motivo): void
    {
        if ($e->situacao !== 'patio') {
            self::erro('motivo', 'Só dá para cancelar estadia que ainda está no pátio. Depois da saída, cancele ou estorne a conta gerada.');
        }
        if ((float) $e->pago_entrada > 0) {
            self::erro('motivo', 'Houve pagamento na entrada: estorne esse pagamento em Recebimentos antes de cancelar a estadia.');
        }
        $e->update(['situacao' => 'cancelada', 'cancelada_em' => now(), 'cancelada_por' => Auth::id(), 'motivo_cancelamento' => mb_substr($motivo, 0, 200)]);
        Atividades::registrar('estadia_cancelada', 'ticket '.$e->numero.' · '.$e->rotulo().' ('.$motivo.')');
    }

    /** tipos de veículo com o resumo da tabela de estadia que vale hoje (vazio = sem tabela) */
    public static function tiposComTabela(): array
    {
        $unidade = Ordens::unidadePadrao();
        $modalidades = Modalidade::with('contrato.cliente:id,nome')->where('ativa', true)->ordenadas()->get(['id', 'nome', 'pede_identificador', 'aceita_parcial', 'contrato_servico_id']);

        return TipoVeiculo::where('ativo', true)->ordenados()->get(['id', 'nome'])->map(function ($t) use ($unidade, $modalidades) {
            $tarifa = Tarifas::vigente($t->id, $unidade);

            return ['id' => $t->id, 'nome' => $t->nome, 'tabela' => $tarifa ? $tarifa->nome.' · '.$tarifa->resumo() : null,
                'diarias' => $tarifa ? Estadias::diarias($t->id)->map(fn ($p) => ['id' => $p->id, 'nome' => $p->nome, 'valor' => (float) $p->valor])->values()->all() : [],
                // opções de cada modalidade para este tipo (só com a tabela normal, que cobra o excedente)
                'modalidades' => $tarifa ? $modalidades->map(fn ($m) => ['id' => $m->id, 'nome' => $m->nome, 'pede_identificador' => $m->pede_identificador, 'aceita_parcial' => $m->aceitaParte(),
                    'conta_padrao' => $m->contrato?->cliente?->only(['id', 'nome']),
                    'opcoes' => self::opcoesModalidade($m->id, $t->id)->map(fn ($p) => [
                        'id' => $p->id, 'nome' => $p->nome, 'valor' => (float) $p->valor, 'limite' => $p->limite(),
                        'duracao_min' => $p->duracao_min, 'noites' => $p->noites,
                    ])->values()->all()])->filter(fn ($m) => $m['opcoes'])->values()->all() : []];
        })->all();
    }
}
