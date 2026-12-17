<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;

/** Saída do extrato que não vira conta a pagar: some das próximas conferências. */
class ExtratoSaidaIgnorada extends Modelo
{
    use PertenceAEmpresa;

    protected $table = 'extrato_saidas_ignoradas';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['data' => 'date:Y-m-d', 'valor' => 'decimal:2', 'criado_em' => 'datetime'];
    }
}
