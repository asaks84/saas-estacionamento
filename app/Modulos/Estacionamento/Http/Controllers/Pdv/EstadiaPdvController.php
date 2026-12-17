<?php

namespace App\Modulos\Estacionamento\Http\Controllers\Pdv;

use App\Http\Controllers\ClienteController;
use App\Http\Controllers\Controller;
use App\Modulos\Estacionamento\Http\Controllers\EstadiaController;
use App\Models\Cliente;
use App\Modulos\Estacionamento\Models\Estadia;
use App\Models\FormaPagamento;
use App\Models\Pagamento;
use App\Modulos\Estacionamento\Servicos\Convenios;
use App\Modulos\Estacionamento\Servicos\Estadias;
use App\Servicos\FormasPagamento;
use App\Servicos\Pdv\Caixas;
use App\Servicos\Pdv\SemInternet;
use App\Modulos\Estacionamento\Servicos\Vendas;
use App\Support\Formato;
use App\Support\Placa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\Pdv\PdvController;

/** API do PDV, estadias (etapa 8.2): pátio, entrada, busca do ticket, cálculo, saída e cancelamento. */
class EstadiaPdvController extends Controller
{
    private const WITH = ['tipo:id,nome', 'cliente:id,nome', 'convenio.cliente:id,nome', 'convenio.regras.servico', 'pacote:id,nome', 'modalidade:id,nome,pede_identificador,contrato_servico_id', 'modalidade.contrato:id,cliente_id', 'modalidade.contrato.cliente:id,nome'];

    private static function achar(int $id): Estadia
    {
        return Estadia::with(self::WITH)->findOrFail($id);
    }

    /** o que as telas de estadia precisam: tamanhos (com diárias), formas de pagamento e convênios */
    public function opcoes(): JsonResponse
    {
        FormasPagamento::garantirPadrao();

        return response()->json([
            'tipos' => collect(Estadias::tiposComTabela())->filter(fn ($t) => $t['tabela'])->values(),
            'formas' => FormaPagamento::where('ativa', true)->orderBy('ordem')->get(['id', 'nome', 'tipo', 'parcelas_max']),
            'convenios' => Convenios::paraEscolher('estadia'),
        ]);
    }

    public function patio(): JsonResponse
    {
        return response()->json(Estadia::with(self::WITH)->where('situacao', 'patio')->orderByDesc('entrada')->get()
            ->map(fn ($e) => EstadiaController::linha($e)));
    }

    /** sugestão para a entrada: cadastro do veículo ou a última visita avulsa daquela placa */
    public function placa(string $placa): JsonResponse
    {
        $p = Placa::normalizar($placa);
        if (! $p) {
            return response()->json(['placa' => null]);
        }
        $noPatio = Estadia::where('situacao', 'patio')->where('placa', $p)->first();
        $v = Vendas::veiculoDaPlaca($p);
        $ultima = $v ? null : Estadias::ultimaVisita($p);

        return response()->json([
            'placa' => Placa::formatar($p),
            'no_patio' => $noPatio ? ['id' => $noPatio->id, 'numero' => $noPatio->numero, 'entrada' => $noPatio->entrada->format('d/m H:i')] : null,
            'veiculo' => $v ? ['modelo' => trim($v->marca.' '.$v->modelo) ?: null, 'tipo_id' => $v->tipo_veiculo_id, 'cliente' => $v->cliente?->nome,
                'mensalista' => (bool) Estadias::contratoVigente($v->id)] : null,
            'ultima' => $ultima,
        ]);
    }

    /** "na conta de": busca de cliente (mesma busca da gestão) */
    public function clientes(Request $r): JsonResponse
    {
        $texto = mb_substr(trim((string) $r->query('q')), 0, 80);
        if (mb_strlen($texto) < 2) {
            return response()->json([]);
        }

        return response()->json(ClienteController::busca($texto)->where('clientes.ativo', true)->orderBy('nome')->limit(8)->get()
            ->map(fn (Cliente $c) => ['id' => $c->id, 'nome' => $c->nome]));
    }

    public function entrar(Request $r): JsonResponse
    {
        $d = $r->validate([
            'placa' => ['nullable', 'string', 'max:10'],
            'identificacao' => ['nullable', 'string', 'max:40'],
            'tipo_veiculo_id' => ['required', 'integer'],
            'confirmar_mensalista' => ['nullable', 'boolean'],
            'acao_uuid' => ['nullable', 'uuid'],
            // código do QR gerado no celular (vale o mesmo se a entrada cair na fila do modo sem internet)
            'codigo' => ['nullable', 'string', 'size:16'],
        ] + EstadiaController::regrasEntrada(), ['tipo_veiculo_id.required' => 'Escolha o tamanho do veículo.']);
        // modo valet: o aparelho só dá entrada na modalidade dele
        $modo = Caixas::modalidadeDoAparelho();
        if ($modo && (int) ($d['modalidade_id'] ?? 0) !== $modo) {
            throw ValidationException::withMessages(['modalidade_id' => 'Este aparelho está no modo valet: só faz a entrada do valet.']);
        }
        PdvController::pessoa($r);
        // código da ação (8.7): se a resposta não chegar e o celular mandar de novo pela fila, não duplica
        $e = Estadias::entrar($d + ['uuid' => $d['acao_uuid'] ?? null]);
        SemInternet::registrarNaHora($d['acao_uuid'] ?? null, 'estadia_entrada', ['estadia_id' => $e->id]);

        return response()->json(['estadia' => EstadiaController::linha(self::achar($e->id)), 'recibo' => self::recibo($e->fresh(), $e->ordem_entrada_id)]);
    }

    /** acha o ticket pelo QR (código), pelo identificador do valet, pelo número ou pela placa; só quem está no pátio */
    public function buscar(Request $r): JsonResponse
    {
        $q = trim((string) $r->query('q'));
        // QR do ticket: pode vir a URL inteira (/t/codigo) ou só o código
        if (preg_match('~/t/([a-z0-9]{16})~i', $q, $m)) {
            $q = $m[1];
        }
        $base = Estadia::with(self::WITH)->where('situacao', 'patio');
        $e = null;
        if (preg_match('/^[a-z0-9]{16}$/i', $q) && ! ctype_digit($q)) {
            $e = (clone $base)->where('codigo', mb_strtolower($q))->first();
        }
        // modo valet: o número digitado é o da tag (identificador) daquele valet
        $idf = Estadia::normalizarIdentificador($q);
        $modo = Caixas::modalidadeDoAparelho();
        if (! $e && $modo && $idf) {
            $e = (clone $base)->where('modalidade_id', $modo)->where('identificador', $idf)->first();
        }
        if (! $e && ctype_digit($q) && $q !== '') {
            // número do papel: o definitivo ou o provisório impresso sem internet (8.7)
            $e = (clone $base)->where('numero', (int) $q)->first() ?? (clone $base)->where('numero_impresso', (int) $q)->first();
        }
        if (! $e && ($p = Placa::normalizar($q))) {
            $e = (clone $base)->where('placa', $p)->first();
        }
        if (! $e && $idf) {
            $e = (clone $base)->where('identificador', $idf)->latest('id')->first();
        }
        if (! $e) {
            // já saiu? avisa em vez de "não achei"
            $fora = Estadia::where('codigo', mb_strtolower($q))->orWhere(fn ($w) => ctype_digit($q) ? $w->where('numero', (int) $q) : $w->whereRaw('1=0'))->latest('id')->first();

            return response()->json(['erro' => $fora ? 'Este ticket já foi '.($fora->situacao === 'cancelada' ? 'cancelado.' : 'finalizado ('.$fora->saida?->format('d/m H:i').').') : 'Nenhum veículo no pátio com esse ticket ou placa.'], 404);
        }

        return response()->json(['estadia' => EstadiaController::linha($e)]);
    }

    public function calculo(Request $r, int $id): JsonResponse
    {
        $e = self::achar($id);
        try {
            $c = EstadiaController::calculoCom($e, $r);
        } catch (ValidationException $ex) {
            return response()->json(['erro' => collect($ex->errors())->flatten()->first()], 422);
        }

        return response()->json(['estadia' => EstadiaController::linha($e), 'calculo' => $c]);
    }

    public function sair(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(EstadiaController::regrasSaida() + ['saida_calculo' => ['nullable', 'date'], 'acao_uuid' => ['nullable', 'uuid']]);
        PdvController::pessoa($r);
        // a saída é a hora do cálculo mostrado na tela (o Pix pode levar uns minutos para cair)
        if ($m = PdvController::momento($d['saida_calculo'] ?? null)) {
            $d['saida'] = $m->format('Y-m-d H:i');
        }
        $e = Estadias::sair(self::achar($id), $d);
        SemInternet::registrarNaHora($d['acao_uuid'] ?? null, 'estadia_saida', ['estadia_id' => $e->id]);

        return response()->json(['estadia' => EstadiaController::linha(self::achar($e->id)), 'recibo' => self::recibo($e, $e->ordem_id),
            'mensagem' => 'Saída de '.$e->rotulo().': '.Formato::duracao((int) $e->minutos).' · '.Estadia::DESTINOS[$e->destino].'.']);
    }

    public function cancelar(Request $r, int $id): JsonResponse
    {
        $d = $r->validate(['motivo' => ['required', 'string', 'max:200']], ['motivo.required' => 'Informe o motivo.']);
        PdvController::gerente($r, 'Cancelar');
        $e = self::achar($id);
        Estadias::cancelar($e, $d['motivo']);

        return response()->json(['ok' => true, 'mensagem' => 'Estadia de '.$e->rotulo().' cancelada.']);
    }

    /** dados para o ticket/recibo impresso: o pagamento feito agora (se houve), com troco */
    private static function recibo(Estadia $e, ?int $ordemId): array
    {
        $pg = $ordemId ? Pagamento::with('forma:id,nome')->whereHas('itens', fn ($q) => $q->where('ordem_id', $ordemId))->where('situacao', 'confirmado')->latest('id')->first() : null;

        return [
            'numero' => $e->numero,
            'codigo' => $e->codigo,
            'placa' => $e->rotulo(),
            'identificador' => $e->identificador,
            'veiculo' => $e->veiculoTexto(), // só a placa (o ticket do valet mostra o identificador à parte)
            'modelo' => $e->modelo,
            'tipo' => $e->tipo?->nome,
            'servico' => $e->servico(),
            'entrada' => $e->entrada->format('d/m/Y H:i'),
            'saida' => $e->saida?->format('d/m/Y H:i'),
            'tempo' => $e->minutos !== null ? Formato::duracao((int) $e->minutos) : null,
            'valor' => $e->valor_calculado !== null ? (float) $e->valor_calculado : null,
            'convenio' => (float) $e->valor_convenio > 0 ? ['nome' => $e->convenio?->cliente?->nome, 'valor' => (float) $e->valor_convenio] : null,
            'pago_entrada' => (float) $e->pago_entrada,
            'pago' => $pg ? ['valor' => (float) $pg->valor, 'forma' => $pg->forma?->nome, 'observacao' => $pg->observacao] : null,
            'destino' => $e->destino ? Estadia::DESTINOS[$e->destino] : null,
        ];
    }
}
