<?php

namespace Tests\Modulos\Estacionamento;

use App\Models\Aparelho;
use App\Models\Caixa;
use App\Models\Cliente;
use App\Models\ContratoServico;
use App\Modulos\Estacionamento\Models\Estadia;
use App\Models\FormaPagamento;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Models\OrdemServico;
use App\Models\Pagamento;
use App\Models\PdvAcao;
use App\Modulos\Estacionamento\Models\Tarifa;
use App\Modulos\Estacionamento\Models\TarifaFaixa;
use App\Modulos\Estacionamento\Models\TarifaPacote;
use App\Modulos\Estacionamento\Servicos\ValetContrato;
use App\Servicos\FormasPagamento;
use App\Servicos\Pdv\Aparelhos;
use App\Servicos\Pdv\Pins;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Valet com identificador e modo valet (decisão de 28/11/2026): a modalidade que pede identificador exige a tag colocada
 * no carro (placa e tamanho opcionais); a tag não repete enquanto o carro estiver no pátio, naquela modalidade e unidade.
 * O aparelho em modo valet só faz aquela entrada, acha o carro pela tag e tem caixa próprio. A ordem de serviço não muda.
 */
class ValetTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    private Modalidade $valet;

    private Modalidade $teatro;

    private TarifaPacote $restaurante;

    private TarifaPacote $sessao;

    private string $balcao;

    private string $doValet;

    private Aparelho $aparelhoValet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 19:00:00');
        $this->a = $this->criarEmpresa('a');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        FormasPagamento::garantirPadrao();
        $t = Tarifa::create(['nome' => 'Carros', 'tolerancia_min' => 10, 'fracao_min' => 0, 'restante' => 'faixas', 'vigencia_inicio' => '2000-01-01']);
        TarifaFaixa::create(['tarifa_id' => $t->id, 'ordem' => 0, 'duracao_min' => 60, 'modo' => 'fixo', 'bloco_min' => 60, 'valor' => 15]);
        $t->tipos()->attach($this->a->tipo->id);

        $this->valet = Modalidade::create(['nome' => 'Valet Mar Azul', 'ordem' => 1, 'pede_identificador' => true]);
        $tv = Tarifa::create(['nome' => 'Valet', 'modalidade_id' => $this->valet->id, 'vigencia_inicio' => '2026-01-01']);
        $this->restaurante = TarifaPacote::create(['tarifa_id' => $tv->id, 'nome' => 'Jantar', 'valor' => 25]);
        $tv->tipos()->attach($this->a->tipo->id);

        $this->teatro = Modalidade::create(['nome' => 'Valet Teatro', 'ordem' => 2, 'pede_identificador' => true]);
        $tt = Tarifa::create(['nome' => 'Teatro', 'modalidade_id' => $this->teatro->id, 'vigencia_inicio' => '2026-01-01']);
        $this->sessao = TarifaPacote::create(['tarifa_id' => $tt->id, 'nome' => 'Sessão', 'valor' => 30]);
        $tt->tipos()->attach($this->a->tipo->id);

        Pins::definir($this->a->operador, '4831');
        $this->balcao = $this->parear(Aparelho::create(['nome' => 'Balcão']));
        $this->aparelhoValet = Aparelho::create(['nome' => 'Celular do valet', 'modalidade_id' => $this->valet->id]);
        $this->doValet = $this->parear($this->aparelhoValet);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function parear(Aparelho $a): string
    {
        $codigo = Aparelhos::novoCodigo($a);
        $token = $this->postJson('/api/pdv/parear', ['codigo' => $codigo])->assertOk()->json('token');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);

        return $token;
    }

    private function pdv(?string $token = null): static
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->doValet));
    }

    private function entrar(array $d, ?string $token = null, ?Modalidade $m = null, ?TarifaPacote $p = null)
    {
        $m ??= $this->valet;
        $p ??= $m->is($this->teatro) ? $this->sessao : $this->restaurante;

        return $this->pdv($token)->postJson('/api/pdv/estadias', $d + ['tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $m->id,
            'pacote_id' => $p->id, 'pin' => '4831']);
    }

    private function pix(): int
    {
        return FormaPagamento::where('tipo', 'pix')->value('id');
    }

    public function test_tag_obrigatoria_placa_opcional_e_nao_repete_no_patio(): void
    {
        $this->entrar([])->assertStatus(422)->assertJsonValidationErrors('identificador');
        $this->entrar(['identificador' => 'muito-longa-x'])->assertStatus(422)->assertJsonValidationErrors('identificador');

        // sem placa: só a tag; minúscula e espaço viram o mesmo número
        $r = $this->entrar(['identificador' => ' a 12'])->assertOk();
        $e = Estadia::sole();
        $this->assertSame(['A12', null, 'TAG A12'], [$e->identificador, $e->placa, $e->rotulo()]);
        $r->assertJsonPath('recibo.identificador', 'A12')->assertJsonPath('recibo.veiculo', null)->assertJsonPath('recibo.servico', 'Valet Mar Azul · Jantar');

        // a mesma tag com o carro ainda no pátio, no mesmo valet: não
        $this->entrar(['identificador' => 'A12', 'placa' => 'VAL1E22'])->assertStatus(422)->assertJsonValidationErrors('identificador');
        // em outro valet (outra modalidade), pode
        $this->entrar(['identificador' => 'A12'], $this->balcao, $this->teatro)->assertOk();

        // saiu: a tag fica livre (ex.: segunda sessão do teatro)
        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'forma_pagamento_id' => $this->pix(), 'pin' => '4831'])->assertOk();
        $this->entrar(['identificador' => 'A12', 'placa' => 'val1e22'])->assertOk();
        $nova = Estadia::where('placa', 'VAL1E22')->sole();
        $this->assertSame('TAG A12 · VAL1E22', $nova->rotulo());

        // a ordem de serviço continua a de sempre (estadia), com a tag no texto
        $o = OrdemServico::where('estadia_id', $e->id)->sole();
        $this->assertSame(['estadia', '25.00'], [$o->tipo, $o->valor]);
        $this->assertStringContainsString('Valet Mar Azul Jantar', $o->descricao);
    }

    public function test_modo_valet_so_faz_o_valet_e_acha_pela_tag(): void
    {
        $this->pdv()->getJson('/api/pdv/eu')->assertOk()->assertJsonPath('modo.id', $this->valet->id);
        $this->pdv($this->balcao)->getJson('/api/pdv/eu')->assertOk()->assertJsonPath('modo', null);

        // aparelho do valet não dá entrada de estadia comum nem de outra modalidade
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'abc1d23', 'tipo_veiculo_id' => $this->a->tipo->id, 'pin' => '4831'])
            ->assertStatus(422)->assertJsonValidationErrors('modalidade_id');
        $this->entrar(['identificador' => '7'], null, $this->teatro)->assertStatus(422)->assertJsonValidationErrors('modalidade_id');

        // o ticket 1 (estadia comum do balcão) e a tag 1 do valet: no valet, "1" é a tag
        $this->pdv($this->balcao)->postJson('/api/pdv/estadias', ['placa' => 'abc1d23', 'tipo_veiculo_id' => $this->a->tipo->id, 'pin' => '4831'])->assertOk();
        $this->entrar(['identificador' => '1'])->assertOk();
        $comum = Estadia::where('placa', 'ABC1D23')->sole();
        $valet = Estadia::where('identificador', '1')->sole();
        $this->assertSame(1, $comum->numero);
        $this->pdv()->getJson('/api/pdv/estadias/buscar?q=1')->assertOk()->assertJsonPath('estadia.id', $valet->id);
        $this->pdv()->getJson('/api/pdv/ticket?q=1')->assertOk()->assertJsonCount(1, 'achados')->assertJsonPath('achados.0.id', $valet->id);
        // no balcão, "1" pode ser os dois: pergunta
        $ids = collect($this->pdv($this->balcao)->getJson('/api/pdv/ticket?q=1')->assertOk()->json('achados'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$comum->id, $valet->id], $ids);
        // o Início do valet conta só os carros do valet
        $this->pdv()->getJson('/api/pdv/inicio')->assertOk()->assertJsonPath('patio', 1);
    }

    public function test_caixa_do_valet_separado_do_balcao(): void
    {
        $this->entrar(['identificador' => '200', 'pagar_agora' => true, 'forma_pagamento_id' => $this->pix()])->assertOk();
        $this->pdv($this->balcao)->postJson('/api/pdv/estadias', ['placa' => 'abc1d23', 'tipo_veiculo_id' => $this->a->tipo->id, 'pin' => '4831'])->assertOk();
        $e = Estadia::where('placa', 'ABC1D23')->sole();
        Carbon::setTestNow('2026-11-28 19:30:00');
        $this->pdv($this->balcao)->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'forma_pagamento_id' => $this->pix(), 'pin' => '4831'])->assertOk();

        $caixaValet = Caixa::where('modalidade_id', $this->valet->id)->sole();
        $caixaBalcao = Caixa::whereNull('modalidade_id')->sole();
        $this->assertSame([25.0], Pagamento::where('caixa_id', $caixaValet->id)->pluck('valor')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([15.0], Pagamento::where('caixa_id', $caixaBalcao->id)->pluck('valor')->map(fn ($v) => (float) $v)->all());
        $this->pdv()->getJson('/api/pdv/caixa')->assertOk();
        $this->assertSame(1, Caixa::where('modalidade_id', $this->valet->id)->count());
    }

    public function test_sem_internet_tag_repetida_sobe_e_vai_para_o_gerente(): void
    {
        $this->entrar(['identificador' => '50'])->assertOk();
        $chave = $this->pdv()->getJson('/api/pdv/pacote')->assertOk()->json('pin_chave');
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split($chave, 64, "\n").'-----END PUBLIC KEY-----';
        $uuid = (string) Str::uuid();
        openssl_public_encrypt(json_encode(['p' => '4831', 'u' => $uuid]), $prova, $pem, OPENSSL_PKCS1_OAEP_PADDING);
        $acao = ['uuid' => $uuid, 'tipo' => 'estadia_entrada', 'feita_em' => now()->toIso8601String(), 'usuario_id' => $this->a->operador->id,
            'prova' => base64_encode($prova), 'dados' => ['identificador' => '50', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->valet->id,
                'pacote_id' => $this->restaurante->id, 'codigo' => 'valetoff12345678', 'numero' => 9]];
        $this->pdv()->postJson('/api/pdv/sincronizar', ['acoes' => [$acao]])->assertOk();

        $this->assertSame(2, Estadia::where('identificador', '50')->where('situacao', 'patio')->count()); // o carro entrou: não se perde
        $a = PdvAcao::where('uuid', $uuid)->sole();
        $this->assertSame('pendente', $a->situacao);
        $this->assertStringContainsString('Identificador 50 repetido', $a->mensagem);
    }

    public function test_gestao_liga_o_modo_e_corrige_a_tag(): void
    {
        $normal = Modalidade::create(['nome' => 'Cruzeiro', 'ordem' => 3]);
        $ap = Aparelho::where('nome', 'Balcão')->sole();
        $this->actingAs($this->a->operador)->put("/configuracoes/aparelhos/{$ap->id}/modo", ['modalidade_id' => $this->valet->id])->assertForbidden();
        $this->actingAs($this->a->admin)->put("/configuracoes/aparelhos/{$ap->id}/modo", ['modalidade_id' => $normal->id])->assertSessionHasErrors('modalidade_id');
        $this->actingAs($this->a->admin)->put("/configuracoes/aparelhos/{$ap->id}/modo", ['modalidade_id' => $this->teatro->id])->assertSessionHasNoErrors();
        $this->assertSame($this->teatro->id, $ap->fresh()->modalidade_id);
        $this->actingAs($this->a->admin)->put("/configuracoes/aparelhos/{$ap->id}/modo", ['modalidade_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($ap->fresh()->modalidade_id);

        // a modalidade marca "pede identificador" na tela de tabelas
        $this->actingAs($this->a->admin)->put("/configuracoes/modalidades/{$normal->id}", ['nome' => 'Cruzeiro', 'ordem' => 3, 'ativa' => true, 'pede_identificador' => true])
            ->assertSessionHasNoErrors();
        $this->assertTrue($normal->fresh()->pede_identificador);

        // corrigir a tag no pátio (digitou errado): não pode cair numa tag em uso
        $this->entrar(['identificador' => '10'])->assertOk();
        $this->entrar(['identificador' => '11'])->assertOk();
        $e = Estadia::where('identificador', '10')->sole();
        $this->actingAs($this->a->admin)->post("/patio/estadias/{$e->id}/corrigir", ['identificador' => '11'])->assertSessionHasErrors('identificador');
        $this->actingAs($this->a->admin)->post("/patio/estadias/{$e->id}/corrigir", ['identificador' => '12'])->assertSessionHasNoErrors();
        $this->assertSame('12', $e->fresh()->identificador);

        // o papel do ticket do valet é editável
        $this->actingAs($this->a->admin)->put('/configuracoes/impressao', ['modelos' => ['ticket_valet' => [['k' => 'identificador', 'gra' => true], ['k' => 'servico']]]])
            ->assertSessionHasNoErrors();

        // outra empresa não liga modo com modalidade daqui
        $b = $this->criarEmpresa('b');
        app(EmpresaAtual::class)->definir($b->empresa->id);
        $apB = Aparelho::create(['nome' => 'B']);
        $this->actingAs($b->admin)->put("/configuracoes/aparelhos/{$apB->id}/modo", ['modalidade_id' => $this->valet->id])->assertSessionHasErrors('modalidade_id');
    }

    public function test_valet_do_contrato_tabela_no_contrato_e_conta_do_cliente(): void
    {
        $cli = Cliente::create(['nome' => 'RESTAURANTE SOL', 'dia_vencimento' => 10]);
        $this->actingAs($this->a->admin)->post('/contratos-servico', ['cliente_id' => $cli->id, 'descricao' => 'Valet Sol', 'valor' => 300])->assertSessionHasNoErrors();
        $c = ContratoServico::sole();
        $this->actingAs($this->a->operador)->post("/contratos-servico/{$c->id}/valet", [])->assertForbidden();
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/valet", [])->assertSessionHasNoErrors();
        $m = ValetContrato::doContrato($c->fresh());
        $this->assertSame(['Valet RESTAURANTE SOL', true, true], [$m->nome, $m->pede_identificador, $m->ativa]);
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/valet", [])->assertSessionHasErrors('valet'); // só um valet por contrato

        // a tabela do valet é a tela de sempre e volta para o contrato
        $this->actingAs($this->a->admin)->get("/configuracoes/tarifas/nova?modalidade={$m->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('voltar', "/contratos-servico/{$c->id}"));
        $this->actingAs($this->a->admin)->post('/configuracoes/tarifas', ['nome' => 'Valet Sol', 'modalidade_id' => $m->id, 'vigencia_inicio' => '2026-01-01', 'tolerancia_min' => 0, 'fracao_min' => 0, 'restante' => 'faixas',
            'tipos' => [$this->a->tipo->id], 'pacotes' => [['nome' => 'Noite', 'valor' => 20]]])->assertRedirect("/contratos-servico/{$c->id}");
        $this->actingAs($this->a->admin)->get("/contratos-servico/{$c->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->where('valet.nome', 'Valet RESTAURANTE SOL')->where('valet.tabelas.0.nome', 'Valet Sol'));
        // em Tabelas de estadia, aparece como valet de contrato e não se exclui por lá
        $this->actingAs($this->a->admin)->delete("/configuracoes/modalidades/{$m->id}")->assertSessionHas('erro');

        // PDV: na conta de, já vem o cliente do contrato; sem escolher, vai para ele
        $pacote = TarifaPacote::where('nome', 'Noite')->sole();
        $this->entrar(['identificador' => '7'], $this->balcao, $m, $pacote)->assertOk();
        $e = Estadia::where('identificador', '7')->sole();
        $this->pdv($this->balcao)->getJson("/api/pdv/estadias/{$e->id}/calculo")->assertOk()
            ->assertJsonPath('estadia.valet', true)->assertJsonPath('estadia.conta_padrao.nome', 'RESTAURANTE SOL');
        $this->pdv($this->balcao)->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'conta', 'pin' => '4831'])->assertOk();
        $o = OrdemServico::where('estadia_id', $e->id)->sole();
        $this->assertSame([$cli->id, 20.0, 'aberta'], [$o->cliente_id, (float) $o->valor, $o->situacao]);

        // contrato inativo: o valet sai do PDV
        $this->actingAs($this->a->admin)->put("/contratos-servico/{$c->id}", ['descricao' => 'Valet Sol', 'ativo' => false])->assertSessionHasNoErrors();
        $this->assertFalse($m->fresh()->ativa);
        $this->actingAs($this->a->admin)->put("/contratos-servico/{$c->id}/valet", ['nome' => 'Valet Sol', 'ativa' => true])->assertSessionHasErrors('ativa');
    }

    public function test_contrato_usa_valet_existente(): void
    {
        $cli = Cliente::create(['nome' => 'TEATRO CENTRAL', 'dia_vencimento' => 10]);
        $this->actingAs($this->a->admin)->post('/contratos-servico', ['cliente_id' => $cli->id, 'descricao' => 'Valet teatro', 'valor' => 500]);
        $c = ContratoServico::sole();
        $normal = Modalidade::create(['nome' => 'Cruzeiro', 'ordem' => 3]);
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/valet", ['modalidade_id' => $normal->id])->assertSessionHasErrors('modalidade_id');
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/valet", ['modalidade_id' => $this->teatro->id])->assertSessionHasNoErrors();
        $this->assertSame($c->id, $this->teatro->fresh()->contrato_servico_id);
        // outro contrato não pega o mesmo valet
        $this->actingAs($this->a->admin)->post('/contratos-servico', ['cliente_id' => $cli->id, 'descricao' => 'Outro', 'valor' => 50]);
        $c2 = ContratoServico::where('descricao', 'Outro')->sole();
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c2->id}/valet", ['modalidade_id' => $this->teatro->id])->assertSessionHasErrors('modalidade_id');
    }

    public function test_sem_cobranca_so_no_valet_e_entrada_sem_parte(): void
    {
        // valet: entrada paga tudo ou nada
        $this->entrar(['identificador' => '1', 'pagar_agora' => true, 'forma_pagamento_id' => $this->pix(), 'valor_entrada' => 10])
            ->assertStatus(422)->assertJsonValidationErrors('valor_entrada');

        $this->entrar(['identificador' => '1'])->assertOk();
        $e = Estadia::where('identificador', '1')->sole();
        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'sem_cobranca', 'pin' => '4831'])->assertOk();
        $e->refresh();
        $this->assertSame(['finalizada', 'sem_cobranca', 0.0], [$e->situacao, $e->destino, (float) $e->valor_cliente]);
        $this->assertSame(0, OrdemServico::where('estadia_id', $e->id)->count()); // registrado sem valor

        // pagou na entrada: não sai sem cobrança
        $this->entrar(['identificador' => '2', 'pagar_agora' => true, 'forma_pagamento_id' => $this->pix()])->assertOk();
        $e2 = Estadia::where('identificador', '2')->sole();
        $this->pdv()->postJson("/api/pdv/estadias/{$e2->id}/saida", ['destino' => 'sem_cobranca', 'pin' => '4831'])->assertStatus(422)->assertJsonValidationErrors('destino');

        // estadia comum: não existe sem cobrança
        $this->pdv($this->balcao)->postJson('/api/pdv/estadias', ['placa' => 'ABC1D23', 'tipo_veiculo_id' => $this->a->tipo->id, 'pin' => '4831'])->assertOk();
        $n = Estadia::where('placa', 'ABC1D23')->sole();
        $this->pdv($this->balcao)->postJson("/api/pdv/estadias/{$n->id}/saida", ['destino' => 'sem_cobranca', 'pin' => '4831'])->assertStatus(422)->assertJsonValidationErrors('destino');
    }
}
