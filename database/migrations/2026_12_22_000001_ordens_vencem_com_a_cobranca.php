<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Decisão de 02/12/2026: ordem cobrada pela primeira vez que venceria antes da cobrança passa a vencer junto com ela
// (Cobrancas::venceComACobranca). Acerta as cobranças em aberto emitidas antes da regra: estadia, lavagem e débito
// lançados com o vencimento no dia (regra antiga) apareciam vencidos antes do vencimento da cobrança que os contém.
// Não mexe em mensalidade, crédito, saldo trazido de outra cobrança, ordem paga ou cancelada.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE ordens_servico o
            JOIN cobrancas c ON c.id = o.cobranca_id
            JOIN cobranca_itens i ON i.cobranca_id = c.id AND i.ordem_id = o.id
            SET o.vencimento = c.vencimento
            WHERE c.situacao IN ('aberta', 'parcial') AND o.situacao = 'aberta' AND i.grupo = 'atual'
              AND o.tipo NOT IN ('mensalidade', 'credito') AND COALESCE(o.vencimento, o.data) < c.vencimento");
    }

    public function down(): void
    {
        // sem volta automática: o vencimento anterior de cada ordem continua guardado em cobranca_itens.vencimento
    }
};
