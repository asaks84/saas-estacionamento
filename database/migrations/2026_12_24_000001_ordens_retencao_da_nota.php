<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Imposto retido na NFS-e (ISS retido + federais retidos): vira um crédito na conta do cliente, descontado da
// cobrança. Se a nota for cancelada depois de o crédito ser usado, um débito do mesmo valor. As duas ordens
// apontam para a nota em retencao_nfse_id (nfse_id continua sendo "o serviço que entrou na nota").
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordens_servico', function (Blueprint $t) {
            $t->foreignId('retencao_nfse_id')->nullable()->after('nfse_id')->constrained('nfses');
        });
    }

    public function down(): void
    {
        Schema::table('ordens_servico', function (Blueprint $t) {
            $t->dropConstrainedForeignId('retencao_nfse_id');
        });
    }
};
