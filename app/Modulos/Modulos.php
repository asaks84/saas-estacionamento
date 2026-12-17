<?php

namespace App\Modulos;

use App\Models\Aparelho;
use App\Models\Cliente;
use App\Models\ContratoServico;
use App\Models\Usuario;
use Illuminate\Support\Collection;

/**
 * Os módulos de ramo ligados no sistema (config/modulos.php) e os pontos de extensão que o núcleo usa.
 * Ver App\Modulos\Modulo e docs/saas/04-multiplos-produtos.md.
 */
class Modulos
{
    /** @return Modulo[] */
    public static function todos(): array
    {
        return array_values(app()->getProviders(Modulo::class));
    }

    public static function chaves(): array
    {
        return array_map(fn (Modulo $m) => $m->chave(), self::todos());
    }

    public static function bloqueiosAnonimizar(Cliente $cliente): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->bloqueiosAnonimizar($cliente), self::todos()));
    }

    public static function dadosPessoais(Cliente $cliente): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->dadosPessoais($cliente), self::todos()));
    }

    public static function anonimizar(Cliente $cliente, Collection $veiculoIds): void
    {
        foreach (self::todos() as $m) {
            $m->anonimizar($cliente, $veiculoIds);
        }
    }

    public static function inicio(Usuario $usuario): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->inicio($usuario), self::todos()));
    }

    public static function compartilhado(?Usuario $usuario): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->compartilhado($usuario), self::todos()));
    }

    public static function contratoServico(ContratoServico $contrato): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->contratoServico($contrato), self::todos()));
    }

    public static function contratoServicoAlterado(ContratoServico $contrato): void
    {
        foreach (self::todos() as $m) {
            $m->contratoServicoAlterado($contrato);
        }
    }

    /** modos do aparelho de todos os módulos (ver Modulo::modosPdv) */
    public static function modosPdv(): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->modosPdv(), self::todos()));
    }

    /** um modo pelo id (null se vazio ou se não existe mais) */
    public static function modoPdv(?int $id): ?array
    {
        if (! $id) {
            return null;
        }
        foreach (self::modosPdv() as $m) {
            if ((int) $m['id'] === $id) {
                return $m;
            }
        }

        return null;
    }

    public static function pdvInicio(): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->pdvInicio(), self::todos()));
    }

    public static function pdvPacote(Aparelho $aparelho): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->pdvPacote($aparelho), self::todos()));
    }

    public static function pdvAcoes(): array
    {
        return array_merge([], ...array_map(fn (Modulo $m) => $m->pdvAcoes(), self::todos()));
    }
}
