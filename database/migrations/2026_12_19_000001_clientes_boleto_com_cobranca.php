<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Gerar o boleto junto com a cobrança: opção da ficha do cliente, desativada por padrão (decisão de 01/12/2026).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $t) {
            $t->boolean('boleto_com_cobranca')->default(false)->after('regras_boleto');
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $t) {
            $t->dropColumn('boleto_com_cobranca');
        });
    }
};
