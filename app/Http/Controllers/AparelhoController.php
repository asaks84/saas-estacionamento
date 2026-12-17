<?php

namespace App\Http\Controllers;

use App\Models\Aparelho;
use App\Models\Empresa;
use App\Models\Unidade;
use App\Modulos\Modulos;
use App\Servicos\Pdv\Aparelhos;
use App\Support\Atividades;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Configurações › Aparelhos (PDV): cadastrar, gerar código de pareamento, desativar; memória do PIN. */
class AparelhoController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Configuracoes/Aparelhos', [
            'aparelhos' => Aparelho::with('unidade:id,nome')->orderByDesc('ativo')->orderBy('nome')->get()->map(fn (Aparelho $a) => [
                'id' => $a->id, 'nome' => $a->nome, 'unidade' => $a->unidade?->nome, 'situacao' => $a->situacao(),
                'modalidade_id' => $a->modalidade_id, 'modo' => Modulos::modoPdv($a->modalidade_id)['nome'] ?? null,
                'pareado_em' => $a->pareado_em?->format('Y-m-d H:i'), 'ultimo_acesso_em' => $a->ultimo_acesso_em?->format('Y-m-d H:i'),
                'versao_app' => $a->versao_app, 'codigo_expira_em' => $a->codigo_expira_em?->format('Y-m-d H:i'),
            ]),
            'unidades' => Unidade::orderBy('nome')->get(['id', 'nome']),
            // modos do aparelho que os módulos oferecem (no Estacionamento: os valets, modalidades que pedem o identificador)
            'modalidades' => array_values(array_filter(Modulos::modosPdv(), fn ($m) => $m['ativa'])),
            // código acabado de gerar: aparece uma vez só
            'codigo' => $request->session()->get('pdv_codigo'),
            'pin_memoria_min' => (int) (Empresa::atual()->config('pdv_pin_memoria_min') ?? 0),
            'endereco_pdv' => url('/pdv'),
        ]);
    }

    /** unidade só da própria empresa */
    private function regraUnidade(): array
    {
        return ['nullable', 'integer', Rule::exists('unidades', 'id')->where('empresa_id', app(EmpresaAtual::class)->id())];
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate(['nome' => ['required', 'string', 'max:60'], 'unidade_id' => $this->regraUnidade()],
            ['nome.required' => 'Dê um nome ao aparelho (ex.: Celular do balcão).']);
        $a = Aparelho::create($d + ['criado_por' => $request->user()->id]);
        Atividades::registrar('pdv_aparelho', 'aparelho '.$a->nome.' cadastrado');

        return $this->comCodigo($a);
    }

    /** novo código (pareia de novo; o token antigo para de valer) */
    public function codigo(Aparelho $aparelho): RedirectResponse
    {
        return $this->comCodigo($aparelho);
    }

    private function comCodigo(Aparelho $a): RedirectResponse
    {
        $codigo = Aparelhos::novoCodigo($a);

        return redirect('/configuracoes/aparelhos')->with('pdv_codigo', ['aparelho' => $a->nome, 'codigo' => $codigo, 'minutos' => Aparelhos::VALIDADE_CODIGO_MIN]);
    }

    public function update(Request $request, Aparelho $aparelho): RedirectResponse
    {
        $d = $request->validate(['nome' => ['required', 'string', 'max:60'], 'unidade_id' => $this->regraUnidade()]);
        $aparelho->update($d);

        return back()->with('sucesso', 'Aparelho salvo.');
    }

    /** modo do aparelho (ex.: só o valet X): só faz aquilo, com caixa próprio. Os modos vêm dos módulos (Modulos::modosPdv). */
    public function modo(Request $request, Aparelho $aparelho): RedirectResponse
    {
        $d = $request->validate(['modalidade_id' => ['nullable', 'integer']]);
        $modo = Modulos::modoPdv(isset($d['modalidade_id']) ? (int) $d['modalidade_id'] : null);
        if (! empty($d['modalidade_id']) && ! ($modo['ativa'] ?? false)) {
            throw ValidationException::withMessages(['modalidade_id' => 'Escolha uma modalidade ativa que pede o identificador.']);
        }
        $aparelho->update(['modalidade_id' => $modo['id'] ?? null]);
        Atividades::registrar('pdv_aparelho', 'aparelho '.$aparelho->nome.': '.($modo ? 'modo '.$modo['nome'] : 'PDV completo'));

        return back()->with('sucesso', $modo
            ? 'O aparelho '.$aparelho->nome.' agora só faz '.$modo['nome'].', com caixa próprio. Vale na próxima vez que o PDV voltar ao Início.'
            : 'O aparelho '.$aparelho->nome.' voltou a ser PDV completo.');
    }

    public function desativar(Aparelho $aparelho): RedirectResponse
    {
        Aparelhos::desativar($aparelho);

        return back()->with('sucesso', 'Aparelho desativado: ele não acessa mais o PDV. Para usar de novo, gere um código.');
    }

    public function config(Request $request): RedirectResponse
    {
        $d = $request->validate(['pin_memoria_min' => ['required', 'integer', 'in:0,1,2,5,10']]);
        $e = Empresa::atual();
        $e->configuracoes = array_merge($e->configuracoes ?? [], ['pdv_pin_memoria_min' => (int) $d['pin_memoria_min']]);
        $e->save();
        Atividades::registrar('pdv_config', 'memória do PIN: '.($d['pin_memoria_min'] ? $d['pin_memoria_min'].' min' : 'a cada ação'));

        return back()->with('sucesso', 'Configuração do PDV salva.');
    }
}
