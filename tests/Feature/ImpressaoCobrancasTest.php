<?php

namespace Tests\Feature;

use App\Models\Cobranca;
use App\Servicos\Cobrancas;
use App\Servicos\FormasPagamento;
use App\Servicos\Ordens;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** Aba "Imprimir cobranças": escolha das cobranças do mês para a via do cliente. */
class ImpressaoCobrancasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cobranca(object $e, string $nome, string $mes = '2026-11', string $situacao = 'aberta'): Cobranca
    {
        app(EmpresaAtual::class)->definir($e->empresa->id);
        Auth::login($e->admin);
        FormasPagamento::garantirPadrao();
        $c = $this->criarCliente($e, $nome, null)->cliente;
        Ordens::lancar(['tipo' => 'avulso', 'cliente_id' => $c->id, 'valor' => 50, 'descricao' => 'Lavagem', 'data' => '2026-11-10', 'vencimento' => '2026-11-20']);
        $cob = Cobrancas::emitir($c, $mes);
        $cob->update(['situacao' => $situacao]);

        return $cob;
    }

    public function test_lista_as_em_aberto_do_mes_por_nome_e_so_da_empresa(): void
    {
        $a = $this->criarEmpresa('a');
        $b = $this->criarEmpresa('b');
        $zeca = $this->cobranca($a, 'ZECA');
        $ana = $this->cobranca($a, 'ANA', '2026-11', 'parcial');
        foreach (['paga', 'levada', 'cancelada'] as $s) {
            $this->cobranca($a, 'FORA '.$s, '2026-11', $s);
        }
        $this->cobranca($a, 'OUTRO MES', '2026-12');
        $deB = $this->cobranca($b, 'OUTRA EMPRESA');

        $this->actingAs($a->operador)->get('/cobrancas/impressao?mes=2026-11')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Cobrancas/Impressao')->has('cobrancas', 2)
            ->where('cobrancas.0.id', $ana->id)->where('cobrancas.1.id', $zeca->id));
        $this->actingAs($a->operador)->get("/cobrancas/imprimir?ids[]={$zeca->id}&ids[]={$deB->id}")
            ->assertInertia(fn ($p) => $p->has('cobrancas', 1)->where('cobrancas.0.id', $zeca->id));
    }

    public function test_sem_entrar_no_sistema_nao_abre(): void
    {
        $this->get('/cobrancas/impressao')->assertRedirect();
    }
}
