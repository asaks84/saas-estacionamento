<?php

namespace App\Modulos\Estacionamento\Servicos;

use App\Models\ContratoServico;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Modulos\Estacionamento\Models\Tarifa;
use App\Support\Atividades;
use Illuminate\Validation\ValidationException;

/**
 * Valet de um contrato de serviço: uma modalidade com tag obrigatória ligada ao contrato (modalidades.contrato_servico_id).
 * A tabela de preço do motorista é a tabela dessa modalidade (o tarifador de sempre); a tela do contrato só junta tudo.
 * O contrato é do núcleo; ele chama este serviço pelos pontos de extensão (Modulos::contratoServico e
 * Modulos::contratoServicoAlterado). Ver docs/05-regras-de-negocio.md (Valet do contrato).
 */
class ValetContrato
{
    private static function erro(string $campo, string $msg): never
    {
        throw ValidationException::withMessages([$campo => $msg]);
    }

    public static function doContrato(ContratoServico $c): ?Modalidade
    {
        return Modalidade::where('contrato_servico_id', $c->id)->first();
    }

    /** dados para a tela do contrato: o valet com as tabelas e, sem valet, os valets livres para ligar */
    public static function tela(ContratoServico $c): array
    {
        $m = self::doContrato($c);
        $hoje = now()->startOfDay();

        return [
            'valet' => $m ? [
                'id' => $m->id, 'nome' => $m->nome, 'ativa' => $m->ativa,
                'tabelas' => Tarifa::with(['tipos:id,nome', 'unidade:id,nome', 'pacotes'])->where('modalidade_id', $m->id)
                    ->orderByDesc('vigencia_inicio')->get()->map(fn (Tarifa $t) => [
                        'id' => $t->id, 'nome' => $t->nome, 'resumo' => $t->resumo(), 'tipos' => $t->tipos->pluck('nome'), 'unidade' => $t->unidade?->nome,
                        'vigencia_inicio' => $t->vigencia_inicio->format('Y-m-d'), 'vigencia_fim' => $t->vigencia_fim?->format('Y-m-d'),
                        'situacao' => $t->vigencia_inicio->gt($hoje) ? 'futura' : ($t->vigencia_fim && $t->vigencia_fim->lt($hoje) ? 'encerrada' : 'vigente'),
                    ])->sortBy(fn ($t) => $t['situacao'] === 'encerrada' ? 1 : 0)->values(),
            ] : null,
            // para ligar o valet usando uma modalidade valet que já existe (com as tabelas dela)
            'modalidades_livres' => $m ? [] : Modalidade::where('pede_identificador', true)->whereNull('contrato_servico_id')->ordenadas()->get(['id', 'nome']),
        ];
    }

    /**
     * Liga o valet no contrato: cria a modalidade (tag obrigatória) ou usa uma modalidade valet que ainda não é de
     * outro contrato ($existente), com as tabelas que ela já tem.
     */
    public static function ligar(ContratoServico $c, ?string $nome = null, ?Modalidade $existente = null): Modalidade
    {
        if (self::doContrato($c)) {
            self::erro('valet', 'Este contrato já tem valet.');
        }
        if ($existente) {
            if ($existente->contrato_servico_id) {
                self::erro('modalidade_id', 'Esta modalidade já é o valet de outro contrato.');
            }
            $existente->update(['contrato_servico_id' => $c->id, 'pede_identificador' => true, 'ativa' => $c->ativo && $existente->ativa]);
            $m = $existente;
        } else {
            $nome = trim((string) $nome) ?: mb_substr('Valet '.$c->cliente?->nome, 0, 40);
            if (Modalidade::where('nome', $nome)->exists()) {
                self::erro('nome', 'Já existe uma modalidade com o nome "'.$nome.'". Escolha outro nome.');
            }
            $m = Modalidade::create(['nome' => $nome, 'ordem' => (int) Modalidade::max('ordem') + 1, 'ativa' => $c->ativo,
                'pede_identificador' => true, 'contrato_servico_id' => $c->id]);
        }
        Atividades::registrar('contrato_servico_valet', $c->cliente?->nome.': '.$c->descricao.' — valet '.$m->nome);

        return $m;
    }

    /** nome e ativo do valet do contrato (desligar = inativar: as estadias e tabelas ficam) */
    public static function alterar(ContratoServico $c, array $d): Modalidade
    {
        $m = self::doContrato($c) ?? self::erro('valet', 'Este contrato não tem valet.');
        $nome = trim((string) ($d['nome'] ?? $m->nome));
        if ($nome !== $m->nome && Modalidade::where('nome', $nome)->whereKeyNot($m->id)->exists()) {
            self::erro('nome', 'Já existe uma modalidade com esse nome.');
        }
        $ativa = (bool) ($d['ativa'] ?? $m->ativa);
        if ($ativa && ! $c->ativo) {
            self::erro('ativa', 'O contrato está inativo. Ative o contrato antes de ligar o valet.');
        }
        $m->update(['nome' => $nome, 'ativa' => $ativa]);
        Atividades::registrar('contrato_servico_valet', $c->cliente?->nome.': valet '.$m->nome.($ativa ? '' : ' (desligado)'));

        return $m;
    }

    /** contrato desativado: o valet dele sai do PDV junto (reativar o valet é na tela do contrato) */
    public static function contratoAlterado(ContratoServico $c): void
    {
        if (! $c->ativo && ($m = self::doContrato($c)) && $m->ativa) {
            $m->update(['ativa' => false]);
        }
    }
}
