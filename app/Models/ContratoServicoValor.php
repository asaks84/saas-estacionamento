<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;

/** Valor do contrato de serviço a partir de uma data (o reajuste é uma linha nova). */
class ContratoServicoValor extends Modelo
{
    use PertenceAEmpresa;

    protected $table = 'contrato_servico_valores';

    protected function casts(): array
    {
        return ['a_partir' => 'date:Y-m-d', 'valor' => 'decimal:2'];
    }
}
