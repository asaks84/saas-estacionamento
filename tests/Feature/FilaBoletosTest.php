<?php

namespace Tests\Feature;

use App\Models\Boleto;
use App\Models\Cobranca;
use App\Models\Integracao;
use App\Servicos\Cobrancas;
use App\Servicos\FormasPagamento;
use App\Servicos\Inter\Boletos;
use App\Servicos\Ordens;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fila de boletos da emissão em lote (inter:emitir), com o Inter simulado. */
class FilaBoletosTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    /** chamadas de emissão recebidas pelo Inter simulado */
    private int $emissoes = 0;

    /** ok | recusa | muda (não responde) | sem_token */
    private string $modo = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 10:00');
        Cache::flush();
        $this->a = $this->criarEmpresa('a');
        $this->entrar($this->a);
        Http::fake(function (Request $r) {
            if (str_ends_with($r->url(), '/oauth/v2/token')) {
                return $this->modo === 'sem_token' ? throw new ConnectionException('sem conexão') : Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/cobrancas')) {
                $this->emissoes++;
                if ($this->modo === 'muda') {
                    throw new ConnectionException('cURL error 28');
                }

                return $this->modo === 'recusa' ? Http::response(['title' => 'recusado'], 400) : Http::response(['codigoSolicitacao' => 'cod-'.$this->emissoes]);
            }

            return Http::response(['cobranca' => ['situacao' => 'A_RECEBER'], 'boleto' => [], 'pix' => []]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entrar(object $e): void
    {
        app(EmpresaAtual::class)->definir($e->empresa->id);
        Auth::login($e->admin);
        FormasPagamento::garantirPadrao();
        Integracao::create(['tipo' => 'inter', 'ativo' => true, 'credenciais' => ['client_id' => 'id', 'client_secret' => 's', 'certificado' => 'X', 'chave' => 'Y']]);
    }

    private function cobranca(object $e, int $n): Cobranca
    {
        $c = $this->criarCliente($e, 'CLIENTE '.$n, 'ABC1D'.str_pad((string) $n, 2, '0', STR_PAD_LEFT))->cliente;
        $c->update(['documento' => (string) (12345678900 + $n), 'cep' => '11010000', 'logradouro' => 'Rua A', 'cidade' => 'Santos', 'uf' => 'SP', 'boleto_com_cobranca' => true]);
        Ordens::lancar(['tipo' => 'avulso', 'cliente_id' => $c->id, 'valor' => 50, 'descricao' => 'Lavagem', 'data' => '2026-11-10', 'vencimento' => '2026-11-20']);

        return Cobrancas::emitir($c, '2026-11', '2026-11-20');
    }

    /** @return Cobranca[] */
    private function naFila(int $quantas): array
    {
        $l = [];
        foreach (range(1, $quantas) as $n) {
            $l[] = $c = $this->cobranca($this->a, $n);
            Boletos::pedir($c);
        }

        return $l;
    }

    public function test_lote_responde_sem_chamar_o_inter_e_o_cron_gera(): void
    {
        $c = $this->criarCliente($this->a, 'MARIA')->cliente;
        $c->update(['documento' => '12345678909', 'cep' => '11010000', 'logradouro' => 'Rua A', 'cidade' => 'Santos', 'uf' => 'SP', 'boleto_com_cobranca' => true]);
        Ordens::lancar(['tipo' => 'avulso', 'cliente_id' => $c->id, 'valor' => 50, 'descricao' => 'Lavagem', 'data' => '2026-11-10', 'vencimento' => '2026-11-20']);
        $this->actingAs($this->a->operador)->post('/cobrancas/gerar', ['mes' => '2026-11', 'clientes' => [$c->id], 'boleto' => true])->assertSessionHasNoErrors();
        Http::assertNothingSent();
        $cob = Cobranca::first();
        $this->actingAs($this->a->operador)->get('/cobrancas?mes=2026-11')->assertInertia(fn ($p) => $p->where('cobrancas.data.0.boleto_na_fila', true));
        $this->actingAs($this->a->operador)->get('/cobrancas/'.$cob->id)->assertInertia(fn ($p) => $p->where('cobranca.boleto_na_fila', true));

        $this->artisan('inter:emitir')->assertSuccessful();
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        $this->assertSame('a_receber', Boleto::first()->situacao);
        $this->assertSame($this->a->operador->id, Boleto::first()->criado_por); // quem pediu
        $this->assertNull($cob->refresh()->boleto_pedido_em);
        // passou de novo: não gera outro
        $this->artisan('inter:emitir')->assertSuccessful();
        $this->assertSame(1, $this->emissoes);
    }

    public function test_cadastro_incompleto_nao_entra_na_fila_e_avisa(): void
    {
        $c = $this->criarCliente($this->a, 'SEM CPF')->cliente;
        $c->update(['boleto_com_cobranca' => true]);
        Ordens::lancar(['tipo' => 'avulso', 'cliente_id' => $c->id, 'valor' => 50, 'descricao' => 'Lavagem', 'data' => '2026-11-10', 'vencimento' => '2026-11-20']);
        $this->actingAs($this->a->admin)->post('/cobrancas/gerar', ['mes' => '2026-11', 'clientes' => [$c->id], 'boleto' => true])
            ->assertSessionHas('aviso', fn ($m) => str_contains($m, 'CPF ou CNPJ'));
        $this->assertNull(Cobranca::first()->boleto_pedido_em);
    }

    public function test_respeita_o_limite_de_tempo(): void
    {
        $this->naFila(3);
        Boletos::processarFila(null, microtime(true) - 1);
        $this->assertSame(0, $this->emissoes);
        $this->assertSame(3, Cobranca::whereNotNull('boleto_pedido_em')->count());
        Boletos::processarFila();
        $this->assertSame(3, $this->emissoes);
    }

    public function test_recusado_sai_da_fila_com_o_motivo_e_nao_repete(): void
    {
        [$c] = $this->naFila(1);
        $this->modo = 'recusa';
        Boletos::processarFila();
        Boletos::processarFila();
        $this->assertSame(1, $this->emissoes);
        $this->assertNull($c->refresh()->boleto_pedido_em);
        $this->assertStringContainsString('recusado', $c->boleto_pedido_erro);
        // gera pela tela: o aviso some
        $this->modo = 'ok';
        Boletos::emitir($c);
        $this->assertNull($c->refresh()->boleto_pedido_erro);
    }

    public function test_inter_sem_resposta_para_a_fila_e_nao_gera_outro_sozinho(): void
    {
        [$c1, $c2] = $this->naFila(2);
        $this->modo = 'muda';
        Boletos::processarFila();
        $this->assertSame(1, $this->emissoes);
        $this->assertSame(Boletos::SEM_RESPOSTA, Boleto::where('cobranca_id', $c1->id)->first()->erro);
        $this->assertNotNull($c2->refresh()->boleto_pedido_em);
        $this->actingAs($this->a->admin)->get('/cobrancas/'.$c1->id)->assertInertia(fn ($p) => $p->where('boletos.0.sem_resposta', true));

        // 5 minutos parada; depois só a segunda é gerada, e a primeira segue bloqueada
        $this->modo = 'ok';
        Boletos::processarFila();
        $this->assertSame(1, $this->emissoes);
        Carbon::setTestNow('2026-11-13 10:06');
        Boletos::processarFila();
        $this->assertSame(2, $this->emissoes);
        $this->assertSame('a_receber', Boleto::where('cobranca_id', $c2->id)->first()->situacao);
        $this->expectException(ValidationException::class);
        Boletos::emitir($c1->refresh());
    }

    public function test_sem_conexao_antes_de_comecar_mantem_a_fila(): void
    {
        $this->naFila(2);
        $this->modo = 'sem_token';
        Boletos::processarFila();
        $this->assertSame(0, Boleto::count());
        $this->assertSame(2, Cobranca::whereNotNull('boleto_pedido_em')->count());
    }

    public function test_cobranca_cancelada_na_espera_e_gerada_pela_tela_nao_saem_de_novo(): void
    {
        [$c1, $c2] = $this->naFila(2);
        Cobrancas::cancelar($c1, 'errada');
        Boletos::emitir($c2);
        Boletos::processarFila();
        $this->assertSame(1, $this->emissoes);
        $this->assertSame(0, Cobranca::whereNotNull('boleto_pedido_em')->count());
    }

    public function test_fila_de_uma_empresa_nao_mexe_na_da_outra(): void
    {
        $this->naFila(1);
        $b = $this->criarEmpresa('b');
        $this->entrar($b);
        Boletos::processarFila();
        $this->assertSame(0, $this->emissoes);
        $this->artisan('inter:emitir')->assertSuccessful();
        $this->assertSame(1, $this->emissoes);
        $this->assertSame($this->a->empresa->id, Boleto::withoutGlobalScopes()->first()->empresa_id);
    }
}
