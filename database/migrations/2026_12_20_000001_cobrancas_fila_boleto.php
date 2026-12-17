<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Fila de boletos da emissão em lote (decisão de 01/12/2026): o pedido fica na cobrança e o inter:emitir gera aos poucos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobrancas', function (Blueprint $t) {
            $t->dateTime('boleto_pedido_em')->nullable()->index();       // preenchido = na fila
            $t->boolean('boleto_pedido_regras')->nullable();             // nulo = automático
            $t->foreignId('boleto_pedido_por')->nullable()->constrained('usuarios');
            $t->string('boleto_pedido_erro', 255)->nullable();           // por que o boleto da fila não saiu
        });
    }

    public function down(): void
    {
        Schema::table('cobrancas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('boleto_pedido_por');
            $t->dropColumn(['boleto_pedido_em', 'boleto_pedido_regras', 'boleto_pedido_erro']);
        });
    }
};
