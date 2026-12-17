<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Contrato de serviço fixo: valor combinado com um cliente, sem veículo e sem recorrência (ex.: taxa do restaurante
 * pelo valet). Cada data marcada vira uma ordem (tipo "contrato"). Regras em App\Servicos\ContratosServico.
 */
class ContratoServico extends Modelo
{
    use PertenceAEmpresa;

    protected $table = 'contratos_servico';

    protected $attributes = ['ativo' => true];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function valores(): HasMany
    {
        return $this->hasMany(ContratoServicoValor::class, 'contrato_id')->orderBy('a_partir');
    }

    public function ordens(): HasMany
    {
        return $this->hasMany(OrdemServico::class, 'contrato_servico_id');
    }

    /** valor que vale na data: o de maior "a partir" até ela; antes do primeiro, o primeiro */
    public function valorEm(CarbonInterface|string $data): float
    {
        $dia = is_string($data) ? $data : $data->toDateString();
        $lista = $this->relationLoaded('valores') ? $this->valores : $this->valores()->get();
        $v = $lista->filter(fn ($x) => $x->a_partir->toDateString() <= $dia)->last() ?? $lista->first();

        return round((float) $v?->valor, 2);
    }
}
