<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Saídas do extrato que não viram conta a pagar (transferência entre contas próprias, aplicação etc.):
// marcadas como ignoradas, não aparecem mais na conferência. Não é dinheiro do sistema: desfazer apaga a marca.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('extrato_saidas_ignoradas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas');
            $t->string('identificador', 64);
            $t->date('data');
            $t->decimal('valor', 10, 2);
            $t->string('descricao', 160)->nullable();
            $t->foreignId('usuario_id')->nullable()->constrained('usuarios');
            $t->string('usuario_nome', 80)->nullable();
            $t->timestamp('criado_em')->nullable();
            $t->unique(['empresa_id', 'identificador']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('extrato_saidas_ignoradas');
    }
};
