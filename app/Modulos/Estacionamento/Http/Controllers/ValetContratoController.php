<?php

namespace App\Modulos\Estacionamento\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ContratoServico;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Modulos\Estacionamento\Servicos\ValetContrato;
use App\Support\EmpresaAtual;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Valet do contrato de serviço (bloco "Valet" na tela do contrato, que é do núcleo). Regras em ValetContrato. */
class ValetContratoController extends Controller
{
    private const RESERVADOS = ['Estadia', 'estadia', 'ESTADIA', 'Lavagem', 'lavagem', 'LAVAGEM'];

    /** liga o valet no contrato: modalidade nova ou uma modalidade valet que já existe */
    public function ligar(Request $request, ContratoServico $contrato): RedirectResponse
    {
        $empresa = app(EmpresaAtual::class)->id();
        $d = $request->validate([
            'nome' => ['nullable', 'string', 'max:40', Rule::notIn(self::RESERVADOS)],
            'modalidade_id' => ['nullable', Rule::exists('modalidades', 'id')->where('empresa_id', $empresa)->where('pede_identificador', true)->whereNull('contrato_servico_id')],
        ], ['nome.not_in' => 'Estadia e Lavagem já existem na Entrada. Use outro nome.', 'modalidade_id.exists' => 'Escolha uma modalidade valet que ainda não é de outro contrato.']);
        $m = ValetContrato::ligar($contrato, $d['nome'] ?? null, ! empty($d['modalidade_id']) ? Modalidade::find($d['modalidade_id']) : null);

        return back()->with('sucesso', $m->tarifas()->exists()
            ? 'Valet ligado ("'.$m->nome.'"). Em Configurações › Aparelhos, ponha o celular do valet em "Só '.$m->nome.'".'
            : 'Valet ligado ("'.$m->nome.'"). Agora crie a tabela de preço do motorista.');
    }

    /** nome do valet e ligado/desligado */
    public function alterar(Request $request, ContratoServico $contrato): RedirectResponse
    {
        $d = $request->validate([
            'nome' => ['required', 'string', 'max:40', Rule::notIn(self::RESERVADOS)],
            'ativa' => ['boolean'],
        ], ['nome.not_in' => 'Estadia e Lavagem já existem na Entrada. Use outro nome.']);
        $m = ValetContrato::alterar($contrato, $d);

        return back()->with('sucesso', $m->ativa ? 'Valet salvo.' : 'Valet desligado: sai do PDV (as estadias e tabelas ficam).');
    }
}
