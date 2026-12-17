<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Servicos\Inter\Boletos;
use App\Support\EmpresaAtual;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Gera aos poucos os boletos pedidos na emissão em lote (fila guardada nas cobranças). */
class InterEmitir extends Command
{
    protected $signature = 'inter:emitir';

    protected $description = 'Gera no Banco Inter os boletos que estão na fila';

    public function handle(EmpresaAtual $empresaAtual): int
    {
        $ate = microtime(true) + 40; // o cron passa a cada minuto: o que sobrar fica para a próxima vez
        foreach (Empresa::where('ativa', true)->get() as $e) {
            [$gerados, $erros] = $empresaAtual->como($e->id, fn () => Boletos::processarFila(null, $ate));
            if ($gerados) {
                $this->info("{$e->nome}: {$gerados} boleto(s) gerado(s).");
            }
            foreach ($erros as $msg) {
                $this->warn($msg);
                Log::warning('inter:emitir · '.$e->nome.' · '.$msg);
            }
        }

        return self::SUCCESS;
    }
}
