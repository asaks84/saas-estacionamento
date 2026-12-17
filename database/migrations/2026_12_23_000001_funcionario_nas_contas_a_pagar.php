<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Conta a pagar ligada a um funcionário (decisão de 06/12/2026): vale-transporte, vale-refeição,
// adiantamento... Opcional e só em conta do grupo Pessoal. A conta fixa também guarda o funcionário
// (VT todo mês). As contas de salário (recibos) e de diárias que já existem ganham o funcionário.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despesas', function (Blueprint $t) {
            $t->foreignId('funcionario_id')->nullable()->after('fornecedor_id')->constrained('funcionarios');
        });
        Schema::table('despesas_recorrentes', function (Blueprint $t) {
            $t->foreignId('funcionario_id')->nullable()->after('fornecedor_id')->constrained('funcionarios');
        });

        foreach (['holerites', 'diarias'] as $tabela) {
            DB::statement("UPDATE despesas SET funcionario_id = (SELECT x.funcionario_id FROM {$tabela} x WHERE x.despesa_id = despesas.id LIMIT 1)
                WHERE funcionario_id IS NULL AND id IN (SELECT despesa_id FROM {$tabela} WHERE despesa_id IS NOT NULL)");
        }
    }

    public function down(): void
    {
        Schema::table('despesas', fn (Blueprint $t) => $t->dropConstrainedForeignId('funcionario_id'));
        Schema::table('despesas_recorrentes', fn (Blueprint $t) => $t->dropConstrainedForeignId('funcionario_id'));
    }
};
