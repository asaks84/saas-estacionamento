<?php

namespace App\Modulos\Estacionamento\Models;

use App\Models\Concerns\Maiusculas;
use App\Models\Concerns\PertenceAEmpresa;
use App\Support\Placa;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Aparelho;
use App\Models\Cliente;
use App\Models\Modelo;
use App\Models\TipoVeiculo;
use App\Models\Veiculo;

/**
 * Estadia (ticket): entrada e saída de um veículo no pátio. Na saída, o valor do tarifador
 * é dividido com o convênio (se houver) e vira ordem de serviço. Nunca é apagada: cancela com motivo.
 */
class Estadia extends Modelo
{
    use Maiusculas, PertenceAEmpresa;

    /** @var list<string> sempre em maiúsculas (Concerns\Maiusculas) */
    protected array $maiusculas = ['modelo', 'identificacao', 'identificador'];

    protected $table = 'estadias';

    protected $attributes = ['situacao' => 'patio', 'origem' => 'gestao', 'valor_convenio' => 0, 'desconto' => 0, 'mensalista' => false];

    public const DESTINOS = [
        'pago' => 'Pago na saída',
        'conta' => 'Na conta do cliente',
        'convenio' => 'Pago pelo convênio',
        'sem_cobranca' => 'Sem cobrança (valet)',
        'mensalista' => 'Mensalista',
        'gratis' => 'Sem cobrança (tolerância)',
        'pago_entrada' => 'Pago na entrada',
        'sem_receber' => 'Encerrada sem receber',
    ];

    protected static function booted(): void
    {
        static::creating(function (Estadia $e) {
            if ($a = request()?->attributes->get('aparelho')) {
                $e->aparelho_id = $a->id;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'entrada' => 'datetime',
            'saida' => 'datetime',
            'valor_calculado' => 'decimal:2',
            'valor_convenio' => 'decimal:2',
            'desconto' => 'decimal:2',
            'valor_cliente' => 'decimal:2',
            'valor_pacote' => 'decimal:2',
            'pacote_duracao_min' => 'integer',
            'pacote_noites' => 'integer',
            'pago_entrada' => 'decimal:2',
            'mensalista' => 'boolean',
            'detalhes' => 'array',
            'cancelada_em' => 'datetime',
        ];
    }

    public function veiculo(): BelongsTo
    {
        return $this->belongsTo(Veiculo::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoVeiculo::class, 'tipo_veiculo_id');
    }

    public function pacote(): BelongsTo
    {
        return $this->belongsTo(TarifaPacote::class, 'pacote_id');
    }

    /** vazio = Estadia normal */
    public function modalidade(): BelongsTo
    {
        return $this->belongsTo(Modalidade::class);
    }

    /** preço fechado escolhido na entrada (diária marcada ou opção de uma modalidade) */
    public function temPacote(): bool
    {
        return $this->valor_pacote !== null;
    }

    /** como a estadia aparece: "Estadia", o nome da diária marcada ou "Cruzeiro · 7 noites" */
    public function servico(): string
    {
        $pacote = $this->pacote_nome ?? $this->pacote?->nome;
        if ($this->modalidade_id) {
            return ($this->modalidade?->nome ?? 'Modalidade').($pacote ? ' · '.$pacote : '');
        }

        return $this->temPacote() ? ($pacote ?? 'Diária') : 'Estadia';
    }

    public function aparelho(): BelongsTo
    {
        return $this->belongsTo(Aparelho::class);
    }

    public function convenio(): BelongsTo
    {
        return $this->belongsTo(Convenio::class);
    }

    /** como o veículo aparece: placa, identificação ou, no valet, "TAG 200" (com a placa, se tiver) */
    public function rotulo(): string
    {
        $veiculo = $this->veiculoTexto();
        if ($this->identificador) {
            return 'TAG '.$this->identificador.($veiculo ? ' · '.$veiculo : '');
        }

        return $veiculo ?? 'Sem placa';
    }

    /** só a placa (formatada) ou a identificação de quem não tem placa; null se não tiver nenhuma */
    public function veiculoTexto(): ?string
    {
        return $this->placa ? Placa::formatar($this->placa) : ($this->identificacao ?: null);
    }

    /** identificador do valet: maiúsculas, sem espaço; letras, números e hífen, até 10 */
    public static function normalizarIdentificador(?string $v): ?string
    {
        $v = mb_strtoupper(preg_replace('/\s+/', '', (string) $v));

        return preg_match('/^[A-Z0-9-]{1,10}$/', $v) ? $v : null;
    }
}
