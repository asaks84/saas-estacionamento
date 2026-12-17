<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Identificador do valet (decisão de 28/11/2026): a modalidade marcada pede, na entrada, o número do identificador
// colocado no carro (digitado à mão, aceita letra). Placa e tamanho ficam opcionais nela. A ordem de serviço não muda.
// Modo valet: a gestão prende um aparelho do PDV numa modalidade (aparelhos.modalidade_id); ele só faz aquela entrada
// e tem o próprio caixa (caixas.modalidade_id), separado do caixa do balcão.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modalidades', function (Blueprint $t) {
            $t->boolean('pede_identificador')->default(false)->after('ordem');
        });

        Schema::table('estadias', function (Blueprint $t) {
            $t->string('identificador', 10)->nullable()->after('identificacao'); // número do identificador no carro (valet)
            $t->index(['empresa_id', 'identificador']);
        });

        Schema::table('aparelhos', function (Blueprint $t) {
            $t->foreignId('modalidade_id')->nullable()->after('unidade_id')->constrained('modalidades'); // vazio = PDV completo
        });

        Schema::table('caixas', function (Blueprint $t) {
            $t->foreignId('modalidade_id')->nullable()->after('unidade_id')->constrained('modalidades'); // vazio = caixa do balcão
        });
    }

    public function down(): void
    {
        Schema::table('caixas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('modalidade_id');
        });
        Schema::table('aparelhos', function (Blueprint $t) {
            $t->dropConstrainedForeignId('modalidade_id');
        });
        Schema::table('estadias', function (Blueprint $t) {
            $t->dropIndex(['empresa_id', 'identificador']);
            $t->dropColumn('identificador');
        });
        Schema::table('modalidades', function (Blueprint $t) {
            $t->dropColumn('pede_identificador');
        });
    }
};
