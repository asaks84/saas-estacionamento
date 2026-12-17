<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Cadastro do cliente (decisão de 01/12/2026):
// - nome_fantasia: só para CNPJ (o "nome" é a razão social, que vai na nota e no boleto); entra nas buscas.
// - nf_documento / nf_nome: dados de nota fiscal diferentes do cadastro (nota no nome do filho, da empresa que reembolsa...).
//   Vazios = a nota sai com o nome e o CPF/CNPJ do próprio cliente.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $t) {
            $t->string('nome_fantasia', 100)->nullable()->after('nome');
            $t->string('nf_documento', 14)->nullable()->after('nf_tomador');
            $t->string('nf_nome', 150)->nullable()->after('nf_documento');
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $t) {
            $t->dropColumn(['nome_fantasia', 'nf_documento', 'nf_nome']);
        });
    }
};
