<?php

namespace App\Modulos\Estacionamento\Http\Controllers\Pdv;

use App\Http\Controllers\Controller;
use App\Modulos\Estacionamento\Models\Estadia;
use App\Servicos\Pdv\Caixas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** API do PDV, visual novo (8.8): a saída que aceita qualquer ticket (estadia ou lavagem). */
class TicketPdvController extends Controller
{
    /**
     * Saída do Início: QR, número ou placa de qualquer ticket. Procura estadia no pátio e lavagem em andamento;
     * achou só uma, abre; achou as duas (ex.: busca pela placa de um carro com estadia e lavagem), pergunta.
     */
    public function ticket(Request $r): JsonResponse
    {
        $e = app(EstadiaPdvController::class)->buscar($r);
        $l = app(LavagemPdvController::class)->buscar($r);
        $achados = [];
        if ($e->status() === 200) {
            $x = $e->getData(true)['estadia'];
            $achados[] = ['tipo' => 'estadia', 'id' => $x['id'], 'numero' => $x['numero'], 'placa' => $x['rotulo'], 'detalhe' => 'Estadia · entrou '.substr((string) $x['entrada'], 11, 5)];
        }
        // o mesmo texto pode ser o número de um ticket e o identificador (tag) de um carro do valet: mostra os dois
        $idf = Estadia::normalizarIdentificador(trim((string) $r->query('q')));
        if ($idf && ! Caixas::modalidadeDoAparelho()) {
            Estadia::with('modalidade:id,nome')->where('situacao', 'patio')->where('identificador', $idf)->whereNotIn('id', array_column($achados, 'id'))
                ->orderByDesc('id')->limit(3)->get()
                ->each(function (Estadia $x) use (&$achados) {
                    $achados[] = ['tipo' => 'estadia', 'id' => $x->id, 'numero' => $x->numero, 'placa' => $x->rotulo(), 'detalhe' => $x->servico().' · entrou '.$x->entrada->format('H:i')];
                });
        }
        if ($l->status() === 200) {
            $x = $l->getData(true)['lavagem'];
            $achados[] = ['tipo' => 'lavagem', 'id' => $x['id'], 'numero' => $x['numero'], 'placa' => $x['placa'], 'detalhe' => 'Lavagem · '.($x['etapa_nome'] ?? '')];
        }
        if (! $achados) {
            // estadia já finalizada/cancelada diz isso; senão, a mensagem geral
            $msg = $e->getData(true)['erro'] ?? '';
            if (! str_starts_with($msg, 'Este ticket')) {
                $msg = 'Nenhum ticket aberto com esse QR, número, placa ou tag.';
            }

            return response()->json(['erro' => $msg], 404);
        }

        return response()->json(['achados' => $achados]);
    }
}
