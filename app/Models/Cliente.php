<?php

namespace App\Models;

use App\Models\Concerns\Maiusculas;
use App\Models\Concerns\PertenceAEmpresa;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Modulos\Estacionamento\Models\Convenio;

class Cliente extends Modelo
{
    use Maiusculas, PertenceAEmpresa;

    /** @var list<string> sempre em maiúsculas (Concerns\Maiusculas), venha de onde vier */
    protected array $maiusculas = ['nome', 'nome_fantasia', 'nf_nome', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf'];

    protected $table = 'clientes';

    protected $attributes = ['ativo' => true, 'nao_recebe_avisos' => false, 'origem' => 'gestao', 'nf_tomador' => false, 'nf_iss_retido' => false, 'nf_retem_federal' => false];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'nao_recebe_avisos' => 'boolean',
            'nf_tomador' => 'boolean',
            'nf_iss_retido' => 'boolean',
            'nf_retem_federal' => 'boolean',
            'regras_boleto' => 'array',
            'boleto_com_cobranca' => 'boolean',
            'campos_locais' => 'array',
            'cliente_desde' => 'date:Y-m-d',
            'dia_vencimento' => 'integer',
            'desconto_pontualidade' => 'decimal:2',
            'anonimizado_em' => 'datetime',
        ];
    }

    /**
     * O cadastro diz que o cliente retém imposto na nota (ISS ou federais): a nota sai antes da cobrança, para o
     * valor retido ser descontado dela (Cobrancas::emitir confere).
     */
    public function retemImposto(): bool
    {
        return $this->nf_tomador && ($this->nf_iss_retido || $this->nf_retem_federal);
    }

    public function veiculos(): HasMany
    {
        return $this->hasMany(Veiculo::class);
    }

    public function contratos(): HasMany
    {
        return $this->hasMany(MensalidadeContrato::class);
    }

    public function convenio(): HasOne
    {
        return $this->hasOne(Convenio::class);
    }

    public function pagadores(): HasMany
    {
        return $this->hasMany(PagadorVinculado::class);
    }
}
