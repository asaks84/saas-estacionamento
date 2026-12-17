<?php

namespace App\Modulos\Estacionamento\Http\Controllers;

use App\Modulos\Estacionamento\Models\Estadia;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Modulos\Estacionamento\Models\Tarifa;
use App\Models\TipoVeiculo;
use App\Models\Unidade;
use App\Modulos\Estacionamento\Servicos\Tarifador;
use App\Support\Atividades;
use App\Support\EmpresaAtual;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use App\Http\Controllers\Controller;

/**
 * Tabelas de cobrança de estadia, com vigência (reajuste = nova versão) e simulador. Tabela com modalidade (Cruzeiro,
 * Valet…) só tem as opções de preço fechado; o excedente é cobrado pela tabela da Estadia normal.
 */
class TarifaController extends Controller
{
    public function index(): Response
    {
        $hoje = now()->startOfDay();

        return Inertia::render('Estacionamento/Pages/Configuracoes/Tarifas', [
            'tarifas' => Tarifa::with(['tipos:id,nome', 'unidade:id,nome', 'modalidade:id,nome', 'faixas', 'pacotes'])
                ->orderBy('nome')->orderByDesc('vigencia_inicio')->get()
                ->map(fn (Tarifa $t) => [
                    'id' => $t->id,
                    'nome' => $t->nome,
                    'unidade' => $t->unidade?->nome,
                    'modalidade_id' => $t->modalidade_id,
                    'modalidade' => $t->modalidade?->nome,
                    'tipos' => $t->tipos->pluck('nome'),
                    'vigencia_inicio' => $t->vigencia_inicio->format('Y-m-d'),
                    'vigencia_fim' => $t->vigencia_fim?->format('Y-m-d'),
                    'situacao' => $t->vigencia_inicio->gt($hoje) ? 'futura' : ($t->vigencia_fim && $t->vigencia_fim->lt($hoje) ? 'encerrada' : 'vigente'),
                    'resumo' => $this->resumo($t),
                ])
                // encerradas embaixo de todas as vigentes e futuras
                ->sortBy(fn ($t) => $t['situacao'] === 'encerrada' ? 1 : 0)->values(),
            'modalidades' => Modalidade::with('contrato.cliente:id,nome')->ordenadas()->withCount('tarifas')->get()
                ->map(fn (Modalidade $m) => $m->only(['id', 'nome', 'ordem', 'ativa', 'pede_identificador', 'aceita_parcial', 'tarifas_count'])
                    // valet de contrato: configurado na tela do contrato
                    + ['contrato' => $m->contrato ? ['id' => $m->contrato->id, 'nome' => $m->contrato->cliente?->nome.' · '.$m->contrato->descricao] : null]),
        ]);
    }

    private function resumo(Tarifa $t): string
    {
        return $t->resumo();
    }

    private function opcoes(): array
    {
        return [
            'tipos' => TipoVeiculo::where('ativo', true)->ordenados()->get(['id', 'nome']),
            'unidades' => Unidade::where('ativa', true)->orderBy('nome')->get(['id', 'nome']),
            'modalidades' => Modalidade::where('ativa', true)->ordenadas()->get(['id', 'nome']),
        ];
    }

    private function dados(Tarifa $t): array
    {
        return [
            ...$t->only(['id', 'nome', 'unidade_id', 'modalidade_id', 'tolerancia_min', 'fracao_min', 'restante']),
            'vigencia_inicio' => $t->vigencia_inicio->format('Y-m-d'),
            'vigencia_fim' => $t->vigencia_fim?->format('Y-m-d'),
            'tipos' => $t->tipos->pluck('id'),
            'faixas' => $t->faixas->map->only(['duracao_min', 'modo', 'bloco_min', 'valor'])->values(),
            'pacotes' => $t->pacotes->map->only(['id', 'nome', 'duracao_min', 'noites', 'valor', 'hora_inicio', 'hora_fim'])->values(),
        ];
    }

    public function create(Request $request): Response
    {
        $base = $request->integer('copiar') ? Tarifa::with(['tipos', 'faixas', 'pacotes'])->findOrFail($request->integer('copiar')) : null;
        $tarifa = null;
        if ($base) {
            // nova versão (reajuste): mesmas regras, começando amanhã
            $tarifa = ['id' => null, 'anterior_id' => $base->id, 'vigencia_inicio' => now()->addDay()->toDateString()] + $this->dados($base);
            $tarifa['id'] = null;
            $tarifa['vigencia_inicio'] = now()->addDay()->toDateString();
            // tabela nova: pacotes novos (os da versão anterior continuam ligados às estadias dela)
            $tarifa['pacotes'] = $tarifa['pacotes']->map(fn ($p) => ['id' => null] + $p)->values();
        } elseif ($request->integer('modalidade')) {
            $tarifa = ['modalidade_id' => Modalidade::findOrFail($request->integer('modalidade'))->id];
        }

        return Inertia::render('Estacionamento/Pages/Configuracoes/TarifaForm', ['tarifa' => $tarifa, 'versao_de' => $base?->only(['id', 'nome']),
            'voltar' => $this->voltar($tarifa['modalidade_id'] ?? null)] + $this->opcoes());
    }

    public function edit(Tarifa $tarifa): Response
    {
        $tarifa->load(['tipos', 'faixas', 'pacotes']);

        return Inertia::render('Estacionamento/Pages/Configuracoes/TarifaForm', ['tarifa' => $this->dados($tarifa), 'versao_de' => null, 'voltar' => $this->voltar($tarifa->modalidade_id)] + $this->opcoes());
    }

    /** tabela do valet de um contrato: salvar, cancelar e excluir voltam para a tela do contrato */
    private function voltar(?int $modalidadeId): string
    {
        $contrato = $modalidadeId ? Modalidade::whereKey($modalidadeId)->value('contrato_servico_id') : null;

        return $contrato ? '/contratos-servico/'.$contrato : '/configuracoes/tarifas';
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $this->validar($request);
        $anterior = $request->integer('anterior_id') ? Tarifa::findOrFail($request->integer('anterior_id')) : null;

        DB::transaction(function () use ($d, $anterior) {
            if ($anterior) {
                // nova versão: a anterior termina na véspera
                $inicio = Carbon::parse($d['vigencia_inicio']);
                if ($inicio->lte($anterior->vigencia_inicio)) {
                    throw ValidationException::withMessages(['vigencia_inicio' => 'A nova versão precisa começar depois de '.$anterior->vigencia_inicio->format('d/m/Y').'.']);
                }
                $anterior->update(['vigencia_fim' => $inicio->copy()->subDay()->toDateString()]);
            }
            $this->conferirConflito($d, $anterior?->id);
            $t = Tarifa::create(collect($d)->except(['tipos', 'faixas', 'pacotes'])->all());
            $this->gravarRegras($t, $d);
            Atividades::registrar($anterior ? 'tarifa_nova_versao' : 'tarifa_criada', $t->nome.' a partir de '.$t->vigencia_inicio->format('d/m/Y'));
        });

        return redirect($this->voltar($d['modalidade_id'] ?? null))->with('sucesso', $anterior ? 'Nova versão salva. A atual vale até a véspera do início da nova.' : 'Tabela criada.');
    }

    public function update(Request $request, Tarifa $tarifa): RedirectResponse
    {
        $d = $this->validar($request);
        DB::transaction(function () use ($d, $tarifa) {
            $this->conferirConflito($d, $tarifa->id);
            $tarifa->update(collect($d)->except(['tipos', 'faixas', 'pacotes'])->all());
            $tarifa->faixas()->delete();
            $this->gravarRegras($tarifa, $d);
            Atividades::registrar('tarifa_alterada', $tarifa->nome);
        });

        return redirect($this->voltar($tarifa->modalidade_id))->with('sucesso', 'Tabela salva.');
    }

    public function destroy(Tarifa $tarifa): RedirectResponse
    {
        if (Estadia::where('tarifa_id', $tarifa->id)->exists() || Estadia::whereIn('pacote_id', $tarifa->pacotes()->pluck('id'))->exists()) {
            return redirect('/configuracoes/tarifas/'.$tarifa->id)->with('erro', 'Esta tabela já foi usada em estadias. Para parar de usar, coloque a data de fim (ou reajuste).');
        }
        Atividades::registrar('tarifa_excluida', $tarifa->nome);
        $tarifa->tipos()->detach();
        $voltar = $this->voltar($tarifa->modalidade_id);
        $tarifa->delete();

        return redirect($voltar)->with('sucesso', 'Tabela excluída.');
    }

    /** simulador: entrada e saída → valor e conta, com as regras que estão na tela (mesmo sem salvar) */
    public function simular(Request $request): JsonResponse
    {
        $d = $request->validate([
            'entrada' => ['required', 'date'],
            'saida' => ['required', 'date', 'after_or_equal:entrada'],
            'regras' => ['required', 'array'],
        ], ['saida.after_or_equal' => 'A saída precisa ser depois da entrada.']);
        $r = $d['regras'];
        $t = new Tarifador([
            'tolerancia' => $r['tolerancia_min'] ?? 0,
            'fracao' => $r['fracao_min'] ?? 0,
            'restante' => $r['restante'] ?? 'faixas',
            'faixas' => collect($r['faixas'] ?? [])->map(fn ($f) => ['duracao' => $f['duracao_min'] ?? null, 'modo' => $f['modo'] ?? 'bloco', 'bloco' => $f['bloco_min'] ?? 60, 'valor' => $f['valor'] ?? 0])->all(),
            'pacotes' => collect($r['pacotes'] ?? [])->map(fn ($p) => ['nome' => $p['nome'] ?? '', 'duracao' => $p['duracao_min'] ?? null, 'valor' => $p['valor'] ?? 0, 'hora_inicio' => $p['hora_inicio'] ?? null, 'hora_fim' => $p['hora_fim'] ?? null])->all(),
        ]);

        return response()->json($t->calcular($d['entrada'], $d['saida']));
    }

    private function validar(Request $request): array
    {
        $empresa = app(EmpresaAtual::class)->id();
        if ($request->filled('modalidade_id')) {
            // modalidade não tem faixas: a tela pode mandar as faixas padrão vazias, que não contam
            $request->merge(['faixas' => []]);
        }
        $d = $request->validate([
            'nome' => ['required', 'string', 'max:60'],
            'unidade_id' => ['nullable', Rule::exists('unidades', 'id')->where('empresa_id', $empresa)],
            'modalidade_id' => ['nullable', Rule::exists('modalidades', 'id')->where('empresa_id', $empresa)],
            'tolerancia_min' => ['required', 'integer', 'min:0', 'max:1440'],
            'fracao_min' => ['required', 'integer', 'min:0', 'max:1440'],
            'restante' => ['required', 'in:faixas,pacotes'],
            'vigencia_inicio' => ['required', 'date'],
            'vigencia_fim' => ['nullable', 'date', 'after_or_equal:vigencia_inicio'],
            'tipos' => ['array'],
            'tipos.*' => ['integer', Rule::exists('tipos_veiculo', 'id')->where('empresa_id', $empresa)],
            'faixas' => ['array'],
            'faixas.*.duracao_min' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'faixas.*.modo' => ['required', 'in:fixo,bloco'],
            'faixas.*.bloco_min' => ['required_if:faixas.*.modo,bloco', 'nullable', 'integer', 'min:1', 'max:1440'],
            'faixas.*.valor' => ['required', 'numeric', 'min:0', 'max:99999'],
            'pacotes' => ['array'],
            'pacotes.*.id' => ['nullable', 'integer'],
            'pacotes.*.nome' => ['required', 'string', 'max:40'],
            'pacotes.*.duracao_min' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'pacotes.*.noites' => ['nullable', 'integer', 'min:1', 'max:365'],
            'pacotes.*.valor' => ['required', 'numeric', 'min:0', 'max:99999'],
            'pacotes.*.hora_inicio' => ['nullable', 'date_format:H:i'],
            'pacotes.*.hora_fim' => ['nullable', 'date_format:H:i', 'required_with:pacotes.*.hora_inicio'],
        ], [
            'faixas.*.valor.required' => 'Informe o valor de cada faixa.',
            'pacotes.*.nome.required' => 'Dê um nome a cada pacote (ex.: Diária 12h).',
        ]);
        if (! empty($d['modalidade_id'])) {
            // modalidade: só as opções de preço fechado (horas, noites ou sem limite); o excedente vem da tabela normal
            if (empty($d['pacotes'])) {
                throw ValidationException::withMessages(['pacotes' => 'Cadastre ao menos uma opção (ex.: 7 noites, Valet Restaurante).']);
            }
            foreach ($d['pacotes'] as $i => $p) {
                if (! empty($p['duracao_min']) && ! empty($p['noites'])) {
                    throw ValidationException::withMessages(["pacotes.$i.noites" => 'Escolha horas ou noites, não os dois.']);
                }
                if ((float) $p['valor'] <= 0) {
                    throw ValidationException::withMessages(["pacotes.$i.valor" => 'Informe o preço da opção.']);
                }
                $d['pacotes'][$i]['hora_inicio'] = $d['pacotes'][$i]['hora_fim'] = null;
            }
            $d['faixas'] = [];
            $d['tolerancia_min'] = $d['fracao_min'] = 0;
            $d['restante'] = 'faixas';

            return $d;
        }
        $d['modalidade_id'] = null;
        foreach ($d['pacotes'] ?? [] as $i => $p) {
            if (empty($p['duracao_min']) && empty($p['hora_inicio'])) {
                throw ValidationException::withMessages(["pacotes.$i.duracao_min" => 'Informe a duração ou o horário (início e fim) do pacote.']);
            }
            $d['pacotes'][$i]['noites'] = null; // noites só nas modalidades
        }
        if (empty($d['faixas']) && empty($d['pacotes'])) {
            throw ValidationException::withMessages(['faixas' => 'Cadastre ao menos uma faixa ou um pacote.']);
        }

        return $d;
    }

    /** um tipo de veículo não pode estar em duas tabelas que valem ao mesmo tempo, no mesmo nível (empresa ou unidade) e na mesma modalidade */
    private function conferirConflito(array $d, ?int $ignorar): void
    {
        if (empty($d['tipos'])) {
            return;
        }
        $fim = $d['vigencia_fim'] ?? '9999-12-31';
        $conflito = Tarifa::query()
            ->when($ignorar, fn ($q) => $q->where('id', '<>', $ignorar))
            ->where(fn ($q) => ($d['unidade_id'] ?? null) ? $q->where('unidade_id', $d['unidade_id']) : $q->whereNull('unidade_id'))
            ->where(fn ($q) => ($d['modalidade_id'] ?? null) ? $q->where('modalidade_id', $d['modalidade_id']) : $q->whereNull('modalidade_id'))
            ->where('vigencia_inicio', '<=', $fim)
            ->where(fn ($q) => $q->whereNull('vigencia_fim')->orWhere('vigencia_fim', '>=', $d['vigencia_inicio']))
            ->whereHas('tipos', fn ($q) => $q->whereIn('tipos_veiculo.id', $d['tipos']))
            ->with('tipos')->first();
        if ($conflito) {
            $tipos = $conflito->tipos->whereIn('id', $d['tipos'])->pluck('nome')->implode(', ');
            throw ValidationException::withMessages(['tipos' => "Os tipos {$tipos} já estão na tabela \"{$conflito->nome}\" nesse mesmo período."]);
        }
    }

    private function gravarRegras(Tarifa $t, array $d): void
    {
        foreach (array_values($d['faixas'] ?? []) as $i => $f) {
            $t->faixas()->create(['ordem' => $i, 'duracao_min' => $f['duracao_min'] ?? null, 'modo' => $f['modo'], 'bloco_min' => $f['bloco_min'] ?? 60, 'valor' => $f['valor']]);
        }
        // pacotes mantêm o id ao editar (a estadia aponta para a opção escolhida); o que saiu da tela é apagado
        $existentes = $t->pacotes()->get()->keyBy('id');
        $mantidos = [];
        foreach ($d['pacotes'] ?? [] as $p) {
            $campos = [
                'nome' => $p['nome'], 'duracao_min' => $p['duracao_min'] ?? null, 'noites' => $p['noites'] ?? null, 'valor' => $p['valor'],
                'hora_inicio' => $p['hora_inicio'] ?? null, 'hora_fim' => $p['hora_fim'] ?? null,
            ];
            if (! empty($p['id']) && ($ja = $existentes->get((int) $p['id']))) {
                $ja->update($campos);
                $mantidos[] = $ja->id;
            } else {
                $mantidos[] = $t->pacotes()->create($campos)->id;
            }
        }
        $t->pacotes()->whereNotIn('id', $mantidos)->delete();
        $t->tipos()->sync($d['tipos'] ?? []);
    }
}
