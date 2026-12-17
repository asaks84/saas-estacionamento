<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Modalidades de estadia (decisão de 27/11/2026): Cruzeiro, Viagem, Valet… com tabelas próprias de preço fechado.
// Tabela sem modalidade = Estadia normal. A estadia guarda a cópia do pacote escolhido (nome, valor, limite), para
// o preço de quem está no pátio não mudar se a tabela for editada.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modalidades', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas');
            $t->string('nome', 40);
            $t->unsignedSmallInteger('ordem')->default(0);
            $t->boolean('ativa')->default(true);
            $t->timestamp('criado_em')->nullable();
            $t->timestamp('atualizado_em')->nullable();
            $t->unique(['empresa_id', 'nome']);
        });

        Schema::table('tarifas', function (Blueprint $t) {
            $t->foreignId('modalidade_id')->nullable()->after('unidade_id')->constrained('modalidades'); // vazio = Estadia normal
        });

        Schema::table('tarifa_pacotes', function (Blueprint $t) {
            $t->unsignedSmallInteger('noites')->nullable()->after('duracao_min'); // pacote em noites (modalidades)
        });

        Schema::table('estadias', function (Blueprint $t) {
            $t->foreignId('modalidade_id')->nullable()->after('tarifa_id')->constrained('modalidades');
            $t->string('pacote_nome', 40)->nullable()->after('valor_pacote');
            $t->unsignedInteger('pacote_duracao_min')->nullable()->after('pacote_nome');
            $t->unsignedSmallInteger('pacote_noites')->nullable()->after('pacote_duracao_min');
            $t->index(['empresa_id', 'modalidade_id']);
        });

        // diárias marcadas que já existem: guarda o nome (o cálculo passa a usar a cópia, não o pacote da tabela)
        DB::table('estadias')->whereNotNull('pacote_id')->whereNull('pacote_nome')->orderBy('id')->each(function ($e) {
            $p = DB::table('tarifa_pacotes')->where('id', $e->pacote_id)->first();
            DB::table('estadias')->where('id', $e->id)->update(['pacote_nome' => $p ? mb_substr($p->nome, 0, 40) : 'Diária', 'pacote_duracao_min' => $p?->duracao_min]);
        });
    }

    public function down(): void
    {
        Schema::table('estadias', function (Blueprint $t) {
            $t->dropIndex(['empresa_id', 'modalidade_id']);
            $t->dropConstrainedForeignId('modalidade_id');
            $t->dropColumn(['pacote_nome', 'pacote_duracao_min', 'pacote_noites']);
        });
        Schema::table('tarifa_pacotes', function (Blueprint $t) {
            $t->dropColumn('noites');
        });
        Schema::table('tarifas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('modalidade_id');
        });
        Schema::dropIfExists('modalidades');
    }
};
