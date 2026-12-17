<?php

namespace App\Modulos\Estacionamento\Models;

use App\Support\Formato;
use Illuminate\Database\Eloquent\Model;

/**
 * Pacote de uma tabela de estadia: diária/período (Estadia normal) ou opção de preço fechado de uma modalidade,
 * medida em horas (duracao_min), em noites (noites) ou sem limite (os dois vazios, só nas modalidades).
 */
class TarifaPacote extends Model
{
    public $timestamps = false;

    protected $table = 'tarifa_pacotes';

    protected $guarded = ['id'];

    /** "3 noites", "12h", "18:00 às 06:00" ou "sem limite" */
    public function limite(): string
    {
        return self::textoLimite($this->duracao_min, $this->noites, $this->hora_inicio, $this->hora_fim);
    }

    public static function textoLimite(?int $minutos, ?int $noites, ?string $ini = null, ?string $fim = null): string
    {
        return match (true) {
            (bool) $noites => $noites.' '.($noites === 1 ? 'noite' : 'noites'),
            $ini && $fim => $ini.' às '.$fim,
            (bool) $minutos => Formato::duracao($minutos),
            default => 'sem limite',
        };
    }
}
