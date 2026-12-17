<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// "Operador do PDV" (decisão de 30/11/2026): a chave passa a mandar no PIN. Quem já tem PIN ou é só do PDV fica marcado,
// para ninguém perder o PIN ao ter o cadastro salvo.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('usuarios')->where(fn ($q) => $q->whereNotNull('pin_hash')->orWhereNotNull('pin_codigo_hash')->orWhere('acessa_gestao', false))
            ->update(['operador_caixa' => true]);
    }

    public function down(): void
    {
        // nada a desfazer: antes a chave não tinha efeito
    }
};
