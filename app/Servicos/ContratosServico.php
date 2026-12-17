<?php

namespace App\Servicos;

use App\Models\Cliente;
use App\Models\Cobranca;
use App\Models\ContratoServico;
use App\Models\ContratoServicoValor;
use App\Models\OrdemServico;
use App\Modulos\Modulos;
use App\Servicos\Inter\Boletos;
use App\Support\Atividades;
use App\Support\Formato;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Contrato de serviço fixo (decisão de 28/11/2026): valor combinado com um cliente, sem veículo e sem recorrência.
 * - Cada data marcada gera uma ordem tipo "contrato" (data e vencimento no dia), com o valor do contrato naquela data
 *   (ou outro, só daquela data).
 * - A cobrança de cada ordem é emitida à parte, com o vencimento escolhido na hora; essas ordens nunca entram na
 *   cobrança do mês do cliente.
 * - Reajuste: novo valor a partir de uma data; ordens já geradas não mudam sozinhas.
 */
class ContratosServico
{
    /** o que pode ir à frente: igual ao limite das cobranças (12 meses) */
    public const MESES_A_FRENTE = 12;

    private static function erro(string $campo, string $msg): never
    {
        throw ValidationException::withMessages([$campo => $msg]);
    }

    public static function criar(Cliente $cliente, array $d): ContratoServico
    {
        return DB::transaction(function () use ($cliente, $d) {
            $c = ContratoServico::create([
                'cliente_id' => $cliente->id, 'unidade_id' => $d['unidade_id'] ?? Ordens::unidadePadrao(),
                'descricao' => trim($d['descricao']), 'observacoes' => trim((string) ($d['observacoes'] ?? '')) ?: null, 'criado_por' => Auth::id(),
            ]);
            ContratoServicoValor::create(['contrato_id' => $c->id, 'valor' => round((float) $d['valor'], 2), 'a_partir' => now()->toDateString(), 'criado_por' => Auth::id()]);
            Atividades::registrar('contrato_servico_criado', $cliente->nome.': '.$c->descricao.' '.Formato::moeda((float) $d['valor']));

            return $c;
        });
    }

    /** descrição, unidade, observações e ativo (o valor só muda por reajuste) */
    public static function alterar(ContratoServico $c, array $d): void
    {
        $c->update([
            'descricao' => trim($d['descricao']), 'unidade_id' => $d['unidade_id'] ?? $c->unidade_id,
            'observacoes' => trim((string) ($d['observacoes'] ?? '')) ?: null, 'ativo' => (bool) ($d['ativo'] ?? true),
        ]);
        // módulos de ramo (ex.: contrato desativado desliga o valet dele)
        Modulos::contratoServicoAlterado($c);
        Atividades::registrar('contrato_servico_alterado', $c->cliente?->nome.': '.$c->descricao.($c->ativo ? '' : ' (inativo)'));
    }

    /**
     * Reajuste: o valor vale para as datas a partir de $aPartir (inclusive). Reajuste no mesmo dia de outro substitui.
     * Devolve quantas ordens em aberto, já geradas para depois dessa data, ficaram com o valor antigo.
     */
    public static function reajustar(ContratoServico $c, float $valor, string $aPartir): int
    {
        $valor = round($valor, 2);
        if ($valor <= 0) {
            self::erro('valor', 'O valor precisa ser maior que zero.');
        }
        $primeiro = $c->valores()->first();
        if ($primeiro && $aPartir < $primeiro->a_partir->toDateString()) {
            self::erro('a_partir', 'O reajuste precisa valer a partir de '.$primeiro->a_partir->format('d/m/Y').' (início do contrato) ou depois.');
        }
        $antes = $c->valorEm($aPartir);
        DB::transaction(function () use ($c, $valor, $aPartir) {
            ContratoServicoValor::updateOrCreate(['contrato_id' => $c->id, 'a_partir' => $aPartir], ['valor' => $valor, 'criado_por' => Auth::id()]);
        });
        $c->unsetRelation('valores');
        Atividades::registrar('contrato_servico_reajuste', $c->cliente?->nome.': '.$c->descricao.' '.Formato::moeda($antes).' → '.Formato::moeda($valor).' a partir de '.Carbon::parse($aPartir)->format('d/m/Y'));

        return OrdemServico::abertas()->where('contrato_servico_id', $c->id)->where('data', '>=', $aPartir)
            ->where('valor', '<>', $valor)->count();
    }

    /**
     * Marca datas: uma ordem por data, com o valor do contrato no dia (ou $valor, só destas datas).
     * $complemento entra na descrição (ex.: "Casamento"). Devolve as ordens geradas.
     */
    public static function marcarDatas(ContratoServico $c, array $datas, ?float $valor = null, ?string $complemento = null): array
    {
        if (! $c->ativo) {
            self::erro('datas', 'O contrato está inativo. Ative o contrato para marcar datas.');
        }
        $datas = collect($datas)->filter()->map(fn ($d) => Carbon::parse($d)->toDateString())->unique()->sort()->values();
        if ($datas->isEmpty()) {
            self::erro('datas', 'Escolha ao menos uma data.');
        }
        $limite = now()->addMonths(self::MESES_A_FRENTE)->endOfMonth()->toDateString();
        if ($datas->last() > $limite) {
            self::erro('datas', 'Dá para marcar até '.Carbon::parse($limite)->format('d/m/Y').' (12 meses à frente).');
        }
        if ($valor !== null && round($valor, 2) <= 0) {
            self::erro('valor', 'O valor precisa ser maior que zero.');
        }
        $ja = OrdemServico::where('contrato_servico_id', $c->id)->where('situacao', '<>', 'cancelada')
            ->whereIn('data', $datas->all())->pluck('data')->map(fn ($d) => $d->format('d/m/Y'));
        if ($ja->isNotEmpty()) {
            self::erro('datas', 'Já marcada: '.$ja->unique()->implode(', ').'. Cancele a data antes de marcar de novo.');
        }
        $complemento = trim((string) $complemento);
        $descricao = mb_substr($c->descricao.($complemento !== '' ? ' · '.$complemento : ''), 0, 80);

        return DB::transaction(function () use ($c, $datas, $valor, $descricao) {
            $ordens = [];
            foreach ($datas as $dia) {
                $ordens[] = Ordens::lancar([
                    'tipo' => 'contrato', 'cliente_id' => $c->cliente_id, 'unidade_id' => $c->unidade_id, 'contrato_servico_id' => $c->id,
                    'data' => $dia, 'vencimento' => $dia, 'valor' => $valor !== null ? round($valor, 2) : $c->valorEm($dia), 'descricao' => $descricao,
                ]);
            }
            Atividades::registrar('contrato_servico_datas', $c->cliente?->nome.': '.$c->descricao.' — '.collect($ordens)
                ->map(fn ($o) => '#'.$o->numero.' '.$o->data->format('d/m/Y').' '.Formato::moeda($o->valor))->implode(', '));

            return $ordens;
        });
    }

    /** cobrança só desta ordem, com o vencimento escolhido */
    public static function gerarCobranca(OrdemServico $o, string $vencimento): Cobranca
    {
        if ($o->tipo !== 'contrato' || ! $o->contrato_servico_id) {
            self::erro('ordem', 'Esta ordem não é de contrato de serviço.');
        }
        if ($o->situacao !== 'aberta') {
            self::erro('ordem', 'A ordem #'.$o->numero.' não está em aberto.');
        }
        if ($o->cobranca_id && Cobranca::whereKey($o->cobranca_id)->whereIn('situacao', ['aberta', 'parcial'])->exists()) {
            self::erro('ordem', 'A ordem #'.$o->numero.' já tem cobrança em aberto.');
        }
        if ($vencimento < now()->toDateString()) {
            self::erro('vencimento', 'O vencimento não pode ser no passado.');
        }
        $competencia = substr($vencimento, 0, 7);
        if (! Mensalidades::competenciaValida($competencia)) {
            self::erro('vencimento', 'Vencimento fora do prazo aceito (até 12 meses à frente).');
        }

        return Cobrancas::emitir($o->cliente, $competencia, $vencimento, true, [$o->id]);
    }

    /** cancela a data: a ordem (e a cobrança só dela, se houver e nada foi pago), com motivo */
    public static function cancelarData(OrdemServico $o, string $motivo): void
    {
        if ($o->tipo !== 'contrato' || ! $o->contrato_servico_id) {
            self::erro('motivo', 'Esta ordem não é de contrato de serviço.');
        }
        if ($o->situacao === 'paga') {
            self::erro('motivo', 'A ordem #'.$o->numero.' já foi paga: para desfazer, estorne o pagamento.');
        }
        DB::transaction(function () use ($o, $motivo) {
            $cob = $o->cobranca_id ? Cobranca::find($o->cobranca_id) : null;
            if ($cob && in_array($cob->situacao, ['aberta', 'parcial'], true)) {
                if (Boletos::ativo($cob)) {
                    self::erro('motivo', 'A cobrança Nº '.$cob->numero.' tem boleto. Cancele o boleto antes de cancelar a data.');
                }
                if ($cob->situacao === 'aberta') {
                    Cobrancas::cancelar($cob, 'Data do contrato cancelada: '.$motivo);
                    $o->refresh();
                }
            }
            Ordens::cancelar($o, $motivo);
        });
    }
}
