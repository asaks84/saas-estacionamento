<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valet do contrato de serviço (decisão de 28/11/2026): a modalidade do valet pode pertencer a um contrato.
 * A tabela de preço do motorista continua sendo a tabela da modalidade (mesmo tarifador); só é mostrada no contrato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modalidades', function (Blueprint $t) {
            $t->foreignId('contrato_servico_id')->nullable()->after('pede_identificador')->constrained('contratos_servico')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('modalidades', function (Blueprint $t) {
            $t->dropConstrainedForeignId('contrato_servico_id');
        });
    }
};
