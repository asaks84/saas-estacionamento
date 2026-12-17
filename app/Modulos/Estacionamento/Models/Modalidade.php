<?php

namespace App\Modulos\Estacionamento\Models;

use App\Models\Concerns\PertenceAEmpresa;
use App\Models\ContratoServico;
use App\Models\Modelo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Modalidade de estadia (Cruzeiro, Viagem, Valet…): entrada com preço fechado, pelas tabelas da própria modalidade.
 * Com pede_identificador (ex.: valet), a entrada pede o número do identificador colocado no carro; placa e tamanho ficam opcionais.
 * Com aceita_parcial (ex.: Cruzeiro), o cliente pode pagar só uma parte na entrada; as outras pagam tudo ou na saída.
 * Valet de um contrato de serviço (contrato_servico_id): configurado na tela do contrato; a tabela continua sendo daqui.
 * A Estadia normal não é uma linha aqui: tabela e estadia sem modalidade = Estadia normal. Ver docs/05-regras-de-negocio.md.
 */
class Modalidade extends Modelo
{
    use PertenceAEmpresa;

    protected $table = 'modalidades';

    protected $attributes = ['ativa' => true, 'ordem' => 0, 'pede_identificador' => false, 'aceita_parcial' => false];

    protected function casts(): array
    {
        return ['ativa' => 'boolean', 'pede_identificador' => 'boolean', 'aceita_parcial' => 'boolean'];
    }

    /** parte na entrada: só na modalidade marcada, e nunca no valet (tag) */
    public function aceitaParte(): bool
    {
        return $this->aceita_parcial && ! $this->pede_identificador;
    }

    public function tarifas(): HasMany
    {
        return $this->hasMany(Tarifa::class);
    }

    /** valet de um contrato de serviço: na saída, "na conta de" já sugere o cliente do contrato */
    public function contrato(): BelongsTo
    {
        return $this->belongsTo(ContratoServico::class, 'contrato_servico_id');
    }

    public function scopeOrdenadas(Builder $q): Builder
    {
        return $q->orderBy('ordem')->orderBy('nome');
    }
}
