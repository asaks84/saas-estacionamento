<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Cobrança à parte (decisão de 30/11/2026): a do fechamento de convênio semanal ou a cada X dias não conta como
// "a do mês". Nas já emitidas, reconhece as de fechamento: só contas do convênio, vencendo 7 dias depois da emissão.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobrancas', function (Blueprint $t) {
            $t->boolean('a_parte')->default(false)->after('competencia');
        });
        DB::statement("UPDATE cobrancas c SET c.a_parte = 1
            WHERE c.vencimento = DATE_ADD(DATE(c.emitida_em), INTERVAL 7 DAY)
            AND EXISTS (SELECT 1 FROM convenios v WHERE v.cliente_id = c.cliente_id AND v.fechamento IN ('dias', 'semana'))
            AND EXISTS (SELECT 1 FROM cobranca_itens i WHERE i.cobranca_id = c.id)
            AND NOT EXISTS (SELECT 1 FROM cobranca_itens i LEFT JOIN ordens_servico o ON o.id = i.ordem_id
                LEFT JOIN convenios v ON v.id = o.convenio_id AND v.cliente_id = c.cliente_id
                WHERE i.cobranca_id = c.id AND v.id IS NULL)");
    }

    public function down(): void
    {
        Schema::table('cobrancas', function (Blueprint $t) {
            $t->dropColumn('a_parte');
        });
    }
};
