<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\ContratoServico;
use App\Models\OrdemServico;
use App\Models\Unidade;
use App\Modulos\Modulos;
use App\Servicos\ContratosServico;
use App\Servicos\Inter\Boletos;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Contratos de serviço fixo (decisão de 28/11/2026): valor combinado com um cliente, sem veículo e sem recorrência.
 * Cada data marcada gera uma ordem; a cobrança de cada ordem sai à parte, com o vencimento escolhido.
 * As regras ficam em App\Servicos\ContratosServico.
 */
class ContratoServicoController extends Controller
{
    public function index(): Response
    {
        $hoje = now()->toDateString();
        $contratos = ContratoServico::with(['cliente:id,nome', 'unidade:id,nome', 'valores'])->withCount(['ordens as abertas' => fn ($q) => $q->where('situacao', 'aberta')])
            ->get()->sortBy([['ativo', 'desc'], fn ($a, $b) => strcmp((string) $a->cliente?->nome, (string) $b->cliente?->nome)])->values();
        $proximas = OrdemServico::whereIn('contrato_servico_id', $contratos->pluck('id'))->where('situacao', '<>', 'cancelada')
            ->where('data', '>=', $hoje)->selectRaw('contrato_servico_id, MIN(data) AS data')->groupBy('contrato_servico_id')->pluck('data', 'contrato_servico_id');

        return Inertia::render('ContratosServico/Index', [
            'contratos' => $contratos->map(fn (ContratoServico $c) => [
                'id' => $c->id, 'cliente_id' => $c->cliente_id, 'cliente' => $c->cliente?->nome, 'descricao' => $c->descricao,
                'unidade' => $c->unidade?->nome, 'valor' => $c->valorEm($hoje), 'abertas' => $c->abertas,
                'proxima' => $proximas[$c->id] ?? null, 'ativo' => $c->ativo,
            ]),
        ]);
    }

    public function create(Request $request): Response
    {
        $cliente = $request->integer('cliente') ? Cliente::find($request->integer('cliente')) : null;

        return Inertia::render('ContratosServico/Form', [
            'contrato' => null,
            'cliente' => $cliente?->only(['id', 'nome']),
            'unidades' => Unidade::where('ativa', true)->orderBy('nome')->get(['id', 'nome']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $empresa = app(EmpresaAtual::class)->id();
        $d = $request->validate([
            'cliente_id' => ['required', Rule::exists('clientes', 'id')->where('empresa_id', $empresa)],
            'valor' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ] + $this->regrasDados(), ['cliente_id.required' => 'Escolha o cliente do contrato.']);
        $c = ContratosServico::criar(Cliente::findOrFail($d['cliente_id']), $d);

        return redirect("/contratos-servico/{$c->id}")->with('sucesso', 'Contrato cadastrado. Marque as datas para gerar as ordens.');
    }

    public function show(ContratoServico $contrato): Response
    {
        $contrato->load(['cliente:id,nome', 'unidade:id,nome', 'valores']);
        $ordens = $contrato->ordens()->with('cobranca')->orderByDesc('data')->orderByDesc('id')->get();

        return Inertia::render('ContratosServico/Show', [
            'contrato' => [
                ...$contrato->only(['id', 'cliente_id', 'unidade_id', 'descricao', 'observacoes', 'ativo']),
                'cliente' => $contrato->cliente?->nome,
                'unidade' => $contrato->unidade?->nome,
                'valor' => $contrato->valorEm(now()),
                'valores' => $contrato->valores->map(fn ($v) => ['a_partir' => $v->a_partir->format('Y-m-d'), 'valor' => (float) $v->valor])->values(),
            ],
            'datas' => $ordens->map(function (OrdemServico $o) {
                $cob = $o->cobranca;

                return [
                    'id' => $o->id, 'numero' => $o->numero, 'data' => $o->data->format('Y-m-d'), 'valor' => (float) $o->valor,
                    'descricao' => $o->descricao, 'situacao' => $o->situacao, 'motivo' => $o->motivo_cancelamento,
                    'cobranca' => $cob && $cob->situacao !== 'cancelada' ? [
                        'id' => $cob->id, 'numero' => $cob->numero, 'vencimento' => $cob->vencimento->format('Y-m-d'), 'situacao' => $cob->situacao,
                        'boleto' => (bool) Boletos::ativo($cob),
                    ] : null,
                ];
            }),
            'unidades' => Unidade::where('ativa', true)->orderBy('nome')->get(['id', 'nome']),
            'hoje' => now()->toDateString(),
            // dados dos módulos de ramo (no Estacionamento: o valet do contrato e a tabela de preço do motorista)
            ...Modulos::contratoServico($contrato),
        ]);
    }

    public function update(Request $request, ContratoServico $contrato): RedirectResponse
    {
        $d = $request->validate($this->regrasDados() + ['ativo' => ['boolean']]);
        ContratosServico::alterar($contrato, $d);

        return back()->with('sucesso', 'Contrato salvo.');
    }

    public function reajustar(Request $request, ContratoServico $contrato): RedirectResponse
    {
        $d = $request->validate([
            'valor' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'a_partir' => ['required', 'date_format:Y-m-d'],
        ], ['a_partir.required' => 'Informe a partir de quando vale o novo valor.']);
        $antigas = ContratosServico::reajustar($contrato, (float) $d['valor'], $d['a_partir']);
        $msg = 'Reajuste salvo.'.($antigas ? " {$antigas} data(s) já gerada(s) depois dessa data continuam com o valor antigo: para mudar, cancele e marque de novo." : '');

        return back()->with($antigas ? 'aviso' : 'sucesso', $msg);
    }

    public function marcar(Request $request, ContratoServico $contrato): RedirectResponse
    {
        $d = $request->validate([
            'datas' => ['required', 'array', 'min:1', 'max:60'],
            'datas.*' => ['required', 'date_format:Y-m-d'],
            'valor' => ['nullable', 'numeric', 'gt:0', 'max:999999'],
            'complemento' => ['nullable', 'string', 'max:40'],
        ], ['datas.required' => 'Escolha ao menos uma data.', 'datas.max' => 'No máximo 60 datas de uma vez.']);
        $ordens = ContratosServico::marcarDatas($contrato, $d['datas'], isset($d['valor']) && $d['valor'] !== '' ? (float) $d['valor'] : null, $d['complemento'] ?? null);

        return back()->with('sucesso', count($ordens) === 1 ? 'Data marcada: ordem #'.$ordens[0]->numero.' gerada. Gere a cobrança dela.' : count($ordens).' datas marcadas (uma ordem por data). Gere a cobrança de cada uma.');
    }

    public function cobranca(Request $request, ContratoServico $contrato, OrdemServico $ordem): RedirectResponse
    {
        abort_unless($ordem->contrato_servico_id === $contrato->id, 404);
        $d = $request->validate(['vencimento' => ['required', 'date_format:Y-m-d']], ['vencimento.required' => 'Escolha o vencimento.']);
        $cob = ContratosServico::gerarCobranca($ordem, $d['vencimento']);

        return redirect("/cobrancas/{$cob->id}")->with('sucesso', 'Cobrança '.$cob->numero.' gerada para a ordem #'.$ordem->numero.'.');
    }

    public function cancelar(Request $request, ContratoServico $contrato, OrdemServico $ordem): RedirectResponse
    {
        abort_unless($ordem->contrato_servico_id === $contrato->id, 404);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:200']], ['motivo.required' => 'Informe o motivo.']);
        ContratosServico::cancelarData($ordem, $d['motivo']);

        return back()->with('sucesso', 'Data cancelada (ordem #'.$ordem->numero.').');
    }

    private function regrasDados(): array
    {
        $empresa = app(EmpresaAtual::class)->id();

        return [
            'descricao' => ['required', 'string', 'max:60'],
            'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('empresa_id', $empresa)],
            'observacoes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
