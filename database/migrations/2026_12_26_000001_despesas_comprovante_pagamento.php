<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Conta a pagar com dois arquivos: "comprovante" segue sendo o documento da conta (boleto, nota, fatura, recibo)
// e "comprovante_pagamento" é o comprovante enviado ao pagar, que antes tomava o lugar do boleto.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despesas', function (Blueprint $t) {
            $t->string('comprovante_pagamento')->nullable()->after('comprovante_nome');
            $t->string('comprovante_pagamento_nome', 150)->nullable()->after('comprovante_pagamento');
        });
    }

    public function down(): void
    {
        Schema::table('despesas', function (Blueprint $t) {
            $t->dropColumn(['comprovante_pagamento', 'comprovante_pagamento_nome']);
        });
    }
};
