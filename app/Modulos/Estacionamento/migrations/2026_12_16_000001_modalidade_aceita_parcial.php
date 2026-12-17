<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Parte na entrada só no Cruzeiro (decisão de 30/11/2026): vira opção da modalidade. O nome só é usado aqui, uma vez,
// para ligar a opção nas modalidades que já existem.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modalidades', function (Blueprint $t) {
            $t->boolean('aceita_parcial')->default(false)->after('pede_identificador');
        });
        DB::table('modalidades')->where('nome', 'like', '%cruzeiro%')->where('pede_identificador', false)->update(['aceita_parcial' => true]);
    }

    public function down(): void
    {
        Schema::table('modalidades', function (Blueprint $t) {
            $t->dropColumn('aceita_parcial');
        });
    }
};
