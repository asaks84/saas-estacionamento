<?php

namespace App\Models;

use App\Models\Concerns\PertenceAEmpresa;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Nivel extends Modelo
{
    use PertenceAEmpresa;

    protected $table = 'niveis';

    protected $attributes = ['fixo' => false, 'permissoes' => '[]'];

    protected function casts(): array
    {
        return ['permissoes' => 'array', 'fixo' => 'boolean'];
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(Usuario::class);
    }

    /**
     * Só o nível fixo (acesso total) tem estas: quem cadastra usuários ou mexe nas configurações
     * (backup, níveis, credenciais) consegue virar acesso total, então dar a outro nível não faz sentido.
     * Ficam fora da tela de níveis e são ignoradas mesmo que estejam gravadas num nível comum.
     */
    public const SO_ACESSO_TOTAL = ['configuracoes', 'usuarios'];

    /** Todas as chaves do catálogo (config/permissoes.php), inclusive as de acesso total. */
    public static function todasChaves(): array
    {
        return collect(config('permissoes'))->flatMap(fn ($itens) => array_keys($itens))->values()->all();
    }

    /** Chaves que um nível comum pode receber (config/permissoes.php, menos as de acesso total). */
    public static function catalogoChaves(): array
    {
        return array_values(array_diff(self::todasChaves(), self::SO_ACESSO_TOTAL));
    }

    /** Permissões que valem neste nível comum (o que está gravado e ainda é permitido). */
    public function permissoesValidas(): array
    {
        return array_values(array_intersect($this->permissoes ?? [], self::catalogoChaves()));
    }

    public function permite(string $chave): bool
    {
        if ($this->fixo) {
            return true;
        }

        return in_array($chave, $this->permissoesValidas(), true);
    }
}
