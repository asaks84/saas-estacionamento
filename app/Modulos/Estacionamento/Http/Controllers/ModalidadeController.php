<?php

namespace App\Modulos\Estacionamento\Http\Controllers;

use App\Modulos\Estacionamento\Models\Estadia;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Http\Controllers\Controller;
use App\Support\Atividades;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Modalidades de estadia (Cruzeiro, Viagem, Valet…), em Configurações › Tabelas de estadia. Cada modalidade aparece
 * como botão na Entrada do PDV e usa as próprias tabelas (criadas na tela de tabela, escolhendo a modalidade).
 */
class ModalidadeController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $m = Modalidade::create(['ordem' => (int) Modalidade::max('ordem') + 1] + $this->validar($request));
        Atividades::registrar('modalidade_criada', $m->nome);

        return back()->with('sucesso', 'Modalidade criada. Agora crie a tabela dela (Nova tabela, escolhendo "'.$m->nome.'").');
    }

    public function update(Request $request, Modalidade $modalidade): RedirectResponse
    {
        $d = $this->validar($request, $modalidade);
        if ($modalidade->contrato_servico_id) {
            $d['pede_identificador'] = true; // valet de contrato sempre pede a tag
        }
        $modalidade->update($d);
        Atividades::registrar('modalidade_alterada', $modalidade->nome.($modalidade->ativa ? '' : ' (inativa)'));

        return back()->with('sucesso', 'Modalidade salva.');
    }

    public function destroy(Modalidade $modalidade): RedirectResponse
    {
        if ($modalidade->contrato_servico_id) {
            return back()->with('erro', 'Esta modalidade é o valet de um contrato de serviço. Desligue o valet na tela do contrato.');
        }
        if ($modalidade->tarifas()->exists() || Estadia::where('modalidade_id', $modalidade->id)->exists()) {
            return back()->with('erro', 'Esta modalidade tem tabelas ou estadias. Desative em vez de excluir.');
        }
        Atividades::registrar('modalidade_excluida', $modalidade->nome);
        $modalidade->delete();

        return back()->with('sucesso', 'Modalidade excluída.');
    }

    private function validar(Request $request, ?Modalidade $m = null): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:40', Rule::unique('modalidades')->where('empresa_id', app(EmpresaAtual::class)->id())->ignore($m?->id),
                // "Estadia" e "Lavagem" já são botões da Entrada
                Rule::notIn(['Estadia', 'estadia', 'ESTADIA', 'Lavagem', 'lavagem', 'LAVAGEM'])],
            'ordem' => ['nullable', 'integer', 'min:0', 'max:999'],
            'ativa' => ['boolean'],
            // valet: a entrada pede o número da tag colocada no carro; placa e tamanho ficam opcionais
            'pede_identificador' => ['boolean'],
            // ex.: Cruzeiro: pode pagar só uma parte na entrada
            'aceita_parcial' => ['boolean'],
        ], ['nome.not_in' => 'Estadia e Lavagem já existem na Entrada. Use outro nome.', 'nome.unique' => 'Já existe uma modalidade com esse nome.']);
    }
}
