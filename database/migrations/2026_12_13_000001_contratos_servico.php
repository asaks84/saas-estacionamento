<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Contrato de serviço fixo (decisão de 28/11/2026): valor combinado com um cliente (ex.: restaurante que tem o valet),
// sem veículo e sem recorrência. Cada data marcada gera uma ordem (tipo "contrato"); a cobrança de cada ordem é emitida
// à parte, com o vencimento escolhido na hora. Reajuste = novo valor a partir de uma data.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contratos_servico', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas');
            $t->foreignId('cliente_id')->constrained('clientes');
            $t->foreignId('unidade_id')->nullable()->constrained('unidades');
            $t->string('descricao', 60);
            $t->string('observacoes', 500)->nullable();
            $t->boolean('ativo')->default(true);
            $t->foreignId('criado_por')->nullable()->constrained('usuarios');
            $t->timestamp('criado_em')->nullable();
            $t->timestamp('atualizado_em')->nullable();
            $t->index(['empresa_id', 'cliente_id']);
        });

        // valores do contrato: o que vale numa data é o de maior "a_partir" até ela (o primeiro vale desde sempre)
        Schema::create('contrato_servico_valores', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas');
            $t->foreignId('contrato_id')->constrained('contratos_servico');
            $t->decimal('valor', 10, 2);
            $t->date('a_partir');
            $t->foreignId('criado_por')->nullable()->constrained('usuarios');
            $t->timestamp('criado_em')->nullable();
            $t->timestamp('atualizado_em')->nullable();
            $t->unique(['contrato_id', 'a_partir']);
        });

        Schema::table('ordens_servico', function (Blueprint $t) {
            $t->foreignId('contrato_servico_id')->nullable()->after('contrato_id')->constrained('contratos_servico');
        });
    }

    public function down(): void
    {
        Schema::table('ordens_servico', function (Blueprint $t) {
            $t->dropConstrainedForeignId('contrato_servico_id');
        });
        Schema::dropIfExists('contrato_servico_valores');
        Schema::dropIfExists('contratos_servico');
    }
};
