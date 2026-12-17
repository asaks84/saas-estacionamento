<?php

namespace Tests\Modulos\Estacionamento;

use App\Models\Aparelho;
use App\Modulos\Estacionamento\Models\Convenio;
use App\Modulos\Estacionamento\Models\Estadia;
use App\Models\FormaPagamento;
use App\Modulos\Estacionamento\Models\Modalidade;
use App\Models\OrdemServico;
use App\Modulos\Estacionamento\Models\Tarifa;
use App\Modulos\Estacionamento\Models\TarifaFaixa;
use App\Modulos\Estacionamento\Models\TarifaPacote;
use App\Modulos\Estacionamento\Servicos\Convenios;
use App\Servicos\FormasPagamento;
use App\Servicos\Pdv\Aparelhos;
use App\Servicos\Pdv\Pins;
use App\Modulos\Estacionamento\Servicos\Tarifador;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Modalidades de estadia (decisão de 27/11/2026): Cruzeiro, Viagem e Valet com preço fechado, excedente pela tabela da
 * Estadia normal, noites contadas pela data, pagamento de parte na entrada e convênio. Ver docs/05-regras-de-negocio.md.
 *
 * Tabela normal dos casos (a do Local para carros): tolerância 10 min, 1ª hora R$ 15, depois R$ 5 por hora, diária 12h R$ 40.
 */
class ModalidadesTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    private string $token;

    private Modalidade $cruzeiro;

    private Modalidade $valet;

    private TarifaPacote $tresNoites;

    private TarifaPacote $seteNoites;

    private TarifaPacote $valet3h;

    private TarifaPacote $valetLivre;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-26 10:00:00');
        $this->a = $this->criarEmpresa('a');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        FormasPagamento::garantirPadrao();
        $t = Tarifa::create(['nome' => 'Carros', 'tolerancia_min' => 10, 'fracao_min' => 0, 'restante' => 'faixas', 'vigencia_inicio' => '2000-01-01']);
        TarifaFaixa::create(['tarifa_id' => $t->id, 'ordem' => 0, 'duracao_min' => 60, 'modo' => 'fixo', 'bloco_min' => 60, 'valor' => 15]);
        TarifaFaixa::create(['tarifa_id' => $t->id, 'ordem' => 1, 'duracao_min' => null, 'modo' => 'bloco', 'bloco_min' => 60, 'valor' => 5]);
        TarifaPacote::create(['tarifa_id' => $t->id, 'nome' => 'Diária 12h', 'duracao_min' => 720, 'valor' => 40]);
        $t->tipos()->attach($this->a->tipo->id);

        $this->cruzeiro = Modalidade::create(['nome' => 'Cruzeiro', 'ordem' => 1, 'aceita_parcial' => true]);
        $tc = Tarifa::create(['nome' => 'Cruzeiro carros', 'modalidade_id' => $this->cruzeiro->id, 'vigencia_inicio' => '2026-01-01']);
        $this->tresNoites = TarifaPacote::create(['tarifa_id' => $tc->id, 'nome' => '3 noites', 'noites' => 3, 'valor' => 150]);
        $this->seteNoites = TarifaPacote::create(['tarifa_id' => $tc->id, 'nome' => '7 noites', 'noites' => 7, 'valor' => 280]);
        $tc->tipos()->attach($this->a->tipo->id);

        $this->valet = Modalidade::create(['nome' => 'Valet', 'ordem' => 2]);
        $tv = Tarifa::create(['nome' => 'Valet', 'modalidade_id' => $this->valet->id, 'vigencia_inicio' => '2026-01-01']);
        $this->valet3h = TarifaPacote::create(['tarifa_id' => $tv->id, 'nome' => 'Restaurante B', 'duracao_min' => 180, 'valor' => 30]);
        $this->valetLivre = TarifaPacote::create(['tarifa_id' => $tv->id, 'nome' => 'Restaurante A', 'valor' => 25]);
        $tv->tipos()->attach($this->a->tipo->id);

        Pins::definir($this->a->operador, '4831');
        Pins::definir($this->a->gerente, '5072');
        $ap = Aparelhos::novoCodigo(Aparelho::create(['nome' => 'Balcão']));
        $this->token = $this->postJson('/api/pdv/parear', ['codigo' => $ap])->assertOk()->json('token');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pdv(): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token);
    }

    private function forma(string $tipo): int
    {
        return FormaPagamento::where('tipo', $tipo)->value('id');
    }

    private function entrar(string $placa, Modalidade $m, TarifaPacote $p, array $mais = []): Estadia
    {
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => $placa, 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $m->id,
            'pacote_id' => $p->id, 'pin' => '4831'] + $mais)->assertOk();

        return Estadia::where('placa', $placa)->firstOrFail();
    }

    private function calculo(Estadia $e, string $saida): array
    {
        Carbon::setTestNow($saida);

        return $this->pdv()->getJson("/api/pdv/estadias/{$e->id}/calculo")->assertOk()->json('calculo');
    }

    public function test_noites_contam_pela_data_e_o_excedente_vem_da_tabela_normal(): void
    {
        $fim = Tarifador::fimDoPacote(Carbon::parse('2026-11-26 10:00'), null, 3);
        $this->assertSame('2026-11-30 00:00', $fim->format('Y-m-d H:i'));

        $e = $this->entrar('CRU1Z01', $this->cruzeiro, $this->tresNoites);
        $this->assertSame(['3 noites', 3], [$e->pacote_nome, $e->pacote_noites]);
        // entrou 26, sai 29 (qualquer hora) = 3 noites
        $this->assertSame(150.0, (float) $this->calculo($e, '2026-11-29 23:59:00')['valor']);
        // saiu antes: preço fechado
        $this->assertSame(150.0, (float) $this->calculo($e, '2026-11-27 08:00:00')['valor']);
        // dia 30 às 00:08: 8 min de excedente, dentro da tolerância da tabela normal
        $this->assertSame(150.0, (float) $this->calculo($e, '2026-11-30 00:08:00')['valor']);
        // dia 30 às 07:00: 7h de excedente; a tabela normal dá a diária de 12h (R$ 40, mais barata que 15 + 6 × 5)
        $c = $this->calculo($e, '2026-11-30 07:00:00');
        $this->assertSame(190.0, (float) $c['valor']);
        $this->assertSame('Cruzeiro 3 noites: R$ 150,00', $c['detalhes'][0]);
        $this->assertSame('Excedente de 7h (desde 30/11 00:00): R$ 40,00', $c['detalhes'][1]);

        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'forma_pagamento_id' => $this->forma('pix'), 'pin' => '4831'])
            ->assertOk()->assertJsonPath('recibo.servico', 'Cruzeiro · 3 noites');
        $o = OrdemServico::where('estadia_id', $e->id)->sole();
        $this->assertSame(['190.00', 'Cruzeiro 3 noites 26/11 10:00 a 30/11 07:00'], [$o->valor, $o->descricao]);
    }

    public function test_valet_com_limite_de_horas_e_valet_sem_limite(): void
    {
        Carbon::setTestNow('2026-11-26 18:00:00');
        $b = $this->entrar('VAL1E01', $this->valet, $this->valet3h);
        $this->assertSame(30.0, (float) $this->calculo($b, '2026-11-26 20:59:00')['valor']);
        // 4h: 1h de excedente pela tabela normal (1ª hora R$ 15)
        $this->assertSame(45.0, (float) $this->calculo($b, '2026-11-26 22:00:00')['valor']);

        Carbon::setTestNow('2026-11-26 18:00:00');
        $a = $this->entrar('VAL1E02', $this->valet, $this->valetLivre);
        // sem limite: o preço não muda, nem dias depois
        $this->assertSame(25.0, (float) $this->calculo($a, '2026-11-29 18:00:00')['valor']);
    }

    public function test_parte_na_entrada_so_na_modalidade_que_aceita(): void
    {
        $d = ['placa' => 'VIA1G09', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->cruzeiro->id, 'pacote_id' => $this->seteNoites->id,
            'pagar_agora' => true, 'forma_pagamento_id' => $this->forma('pix')];
        $entrar = fn (array $x) => \App\Modulos\Estacionamento\Servicos\Estadias::entrar($x + $d);
        $recusa = function (array $x) use ($entrar) {
            try {
                $entrar($x);
                $this->fail('aceitou parte na entrada');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('valor_entrada', $e->errors());
            }
        };
        // outra modalidade (sem tag): parte não, inteiro sim
        $valet = ['modalidade_id' => $this->valet->id, 'pacote_id' => $this->valet3h->id, 'placa' => 'VIA1G08'];
        $recusa($valet + ['valor_entrada' => 10]);
        $this->assertSame('30.00', (string) $entrar($valet + ['valor_entrada' => 30])->fresh()->pago_entrada);
        // Cruzeiro: aceita; desligada na configuração, recusa; com tag, nunca
        $this->assertSame('100.00', (string) $entrar(['valor_entrada' => 100])->fresh()->pago_entrada);
        $salvar = fn (array $x) => $this->actingAs($this->a->admin)->put("/configuracoes/modalidades/{$this->cruzeiro->id}", $x + ['nome' => 'Cruzeiro', 'ordem' => 1, 'ativa' => true])->assertSessionHasNoErrors();
        $salvar(['aceita_parcial' => false]);
        $recusa(['placa' => 'VIA1G07', 'valor_entrada' => 100]);
        $this->assertFalse(Modalidade::find($this->cruzeiro->id)->aceitaParte());
        $salvar(['aceita_parcial' => true, 'pede_identificador' => true]);
        $this->assertFalse(Modalidade::find($this->cruzeiro->id)->aceitaParte());
        // nova nasce sem aceitar
        $this->assertFalse(Modalidade::create(['nome' => 'Viagem'])->aceitaParte());
    }

    public function test_parte_paga_na_entrada_e_o_restante_na_saida(): void
    {
        $base = ['pagar_agora' => true, 'forma_pagamento_id' => $this->forma('pix')];
        // valor fora do intervalo
        foreach ([0, 280.01] as $v) {
            $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'VIA1G01', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->cruzeiro->id,
                'pacote_id' => $this->seteNoites->id, 'valor_entrada' => $v, 'pin' => '4831'] + $base)->assertStatus(422)->assertJsonValidationErrors('valor_entrada');
        }
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'VIA1G01', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->cruzeiro->id,
            'pacote_id' => $this->seteNoites->id, 'valor_entrada' => 100, 'pin' => '4831'] + $base)
            ->assertOk()->assertJsonPath('recibo.pago.valor', 100)->assertJsonPath('recibo.pago_entrada', 100);
        $e = Estadia::where('placa', 'VIA1G01')->sole();
        $entrada = OrdemServico::findOrFail($e->ordem_entrada_id);
        $this->assertSame(['100.00', 'paga', 'Cruzeiro 7 noites VIA1G01 (parte paga na entrada)'], [$entrada->valor, $entrada->situacao, $entrada->descricao]);

        // na saída cobra o restante do pacote
        $c = $this->calculo($e, '2026-12-03 09:00:00');
        $this->assertSame([280.0, 180.0], [(float) $c['valor'], (float) $c['a_pagar']]);
        // pagou na entrada: não leva convênio
        $conv = Convenio::create(['cliente_id' => $this->criarCliente($this->a, 'AGENCIA', 'AGE1N11')->cliente->id]);
        Convenios::salvarRegras($conv, [['servico_id' => null, 'modo' => 'integral']]);
        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'convenio_id' => $conv->id, 'forma_pagamento_id' => $this->forma('pix'), 'pin' => '4831'])
            ->assertStatus(422)->assertJsonValidationErrors('convenio_id');
        // não cancela com pagamento na entrada
        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/cancelar", ['motivo' => 'teste', 'pin' => '5072'])->assertStatus(422);

        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'forma_pagamento_id' => $this->forma('dinheiro'), 'valor_recebido' => 200, 'pin' => '4831'])
            ->assertOk()->assertJsonPath('recibo.pago.valor', 180);
        $saida = OrdemServico::findOrFail($e->fresh()->ordem_id);
        $this->assertSame(['180.00', 'Cruzeiro 7 noites 26/11 10:00 a 03/12 09:00 (restante)'], [$saida->valor, $saida->descricao]);
        $this->assertSame(280.0, (float) OrdemServico::where('estadia_id', $e->id)->sum('valor'));
    }

    public function test_diaria_marcada_continua_paga_inteira(): void
    {
        $diaria = TarifaPacote::where('nome', 'Diária 12h')->sole();
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'DIA1A01', 'tipo_veiculo_id' => $this->a->tipo->id, 'pacote_id' => $diaria->id,
            'pagar_agora' => true, 'forma_pagamento_id' => $this->forma('pix'), 'valor_entrada' => 10, 'pin' => '4831'])->assertOk()->assertJsonPath('recibo.pago.valor', 40);
        $e = Estadia::where('placa', 'DIA1A01')->sole();
        $this->assertNull($e->modalidade_id);
        $this->assertSame('40.00', $e->pago_entrada);
        // opção de modalidade não serve como diária marcada (e vice-versa)
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'DIA1A02', 'tipo_veiculo_id' => $this->a->tipo->id, 'pacote_id' => $this->tresNoites->id, 'pin' => '4831'])
            ->assertStatus(422)->assertJsonValidationErrors('pacote_id');
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'DIA1A02', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->cruzeiro->id, 'pacote_id' => $diaria->id, 'pin' => '4831'])
            ->assertStatus(422)->assertJsonValidationErrors('pacote_id');
        // modalidade sem opção escolhida
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'DIA1A02', 'tipo_veiculo_id' => $this->a->tipo->id, 'modalidade_id' => $this->cruzeiro->id, 'pin' => '4831'])
            ->assertStatus(422)->assertJsonValidationErrors('pacote_id');
        // tamanho sem tabela de valet
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'DIA1A02', 'tipo_veiculo_id' => $this->a->moto->id, 'modalidade_id' => $this->valet->id, 'pacote_id' => $this->valet3h->id, 'pin' => '4831'])
            ->assertStatus(422);
    }

    public function test_convenio_paga_o_valet(): void
    {
        Carbon::setTestNow('2026-11-26 19:00:00');
        $rest = $this->criarCliente($this->a, 'RESTAURANTE B', 'RES1T11');
        $conv = Convenio::create(['cliente_id' => $rest->cliente->id]);
        Convenios::salvarRegras($conv, [['servico_id' => null, 'modo' => 'tempo', 'limite_min' => 180]]);
        $e = $this->entrar('VAL1E03', $this->valet, $this->valet3h);
        // 4h: valet 30 + 1h de excedente 15; o restaurante paga até 3h (o valet), o excedente fica com o dono do carro
        Carbon::setTestNow('2026-11-26 23:00:00');
        $c = $this->pdv()->getJson("/api/pdv/estadias/{$e->id}/calculo?convenio_id={$conv->id}")->assertOk()->json('calculo');
        $this->assertSame([45.0, 30.0, 15.0], [(float) $c['valor'], (float) $c['convenio'], (float) $c['a_pagar']]);
        $this->pdv()->postJson("/api/pdv/estadias/{$e->id}/saida", ['destino' => 'pago', 'convenio_id' => $conv->id, 'forma_pagamento_id' => $this->forma('pix'), 'pin' => '4831'])->assertOk();
        $oc = OrdemServico::findOrFail($e->fresh()->ordem_convenio_id);
        $this->assertSame([$rest->cliente->id, '30.00'], [$oc->cliente_id, $oc->valor]);
        $this->assertStringStartsWith('Valet Restaurante B VAL1E03', $oc->descricao);
    }

    public function test_editar_a_tabela_nao_muda_o_preco_de_quem_esta_no_patio(): void
    {
        $e = $this->entrar('CRU1Z02', $this->cruzeiro, $this->tresNoites);
        $tc = Tarifa::where('modalidade_id', $this->cruzeiro->id)->sole();
        $this->actingAs($this->a->admin)->put("/configuracoes/tarifas/{$tc->id}", [
            'nome' => 'Cruzeiro carros', 'modalidade_id' => $this->cruzeiro->id, 'tolerancia_min' => 0, 'fracao_min' => 0, 'restante' => 'faixas',
            'vigencia_inicio' => '2026-01-01', 'tipos' => [$this->a->tipo->id],
            'pacotes' => [
                ['id' => $this->tresNoites->id, 'nome' => '3 noites', 'noites' => 3, 'valor' => 200],
                ['id' => $this->seteNoites->id, 'nome' => '7 noites', 'noites' => 7, 'valor' => 280],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect('/configuracoes/tarifas');
        // o pacote manteve o id (a estadia continua ligada a ele) e o novo preço vale só para as próximas entradas
        $this->assertSame('200.00', $this->tresNoites->fresh()->valor);
        $this->assertSame($this->tresNoites->id, $e->fresh()->pacote_id);
        $this->assertSame(150.0, (float) $this->calculo($e, '2026-11-28 10:00:00')['valor']);
    }

    public function test_cadastro_de_modalidade_e_tabela_na_gestao(): void
    {
        $adm = $this->actingAs($this->a->admin);
        $adm->post('/configuracoes/modalidades', ['nome' => 'Estadia'])->assertSessionHasErrors('nome');
        $adm->post('/configuracoes/modalidades', ['nome' => 'Cruzeiro'])->assertSessionHasErrors('nome');
        $adm->post('/configuracoes/modalidades', ['nome' => 'Viagem'])->assertSessionHasNoErrors();
        $viagem = Modalidade::where('nome', 'Viagem')->sole();
        $this->assertSame(3, $viagem->ordem);

        $base = ['nome' => 'Viagem carros', 'modalidade_id' => $viagem->id, 'tolerancia_min' => 0, 'fracao_min' => 0, 'restante' => 'faixas',
            'vigencia_inicio' => '2026-11-01', 'tipos' => [$this->a->tipo->id]];
        $adm->post('/configuracoes/tarifas', $base + ['pacotes' => []])->assertSessionHasErrors('pacotes');
        $adm->post('/configuracoes/tarifas', $base + ['pacotes' => [['nome' => 'X', 'noites' => 2, 'duracao_min' => 60, 'valor' => 10]]])->assertSessionHasErrors('pacotes.0.noites');
        $adm->post('/configuracoes/tarifas', $base + ['pacotes' => [['nome' => '5 noites', 'noites' => 5, 'valor' => 0]]])->assertSessionHasErrors('pacotes.0.valor');
        // o mesmo tipo pode ter tabela normal e de cada modalidade ao mesmo tempo
        // a tela manda as faixas padrão vazias (escondidas na modalidade): não podem barrar o salvar
        $adm->post('/configuracoes/tarifas', $base + ['faixas' => [['modo' => 'fixo', 'duracao_min' => 60, 'bloco_min' => 60, 'valor' => ''], ['modo' => 'bloco', 'duracao_min' => '', 'bloco_min' => 60, 'valor' => '']],
            'pacotes' => [['nome' => '5 noites', 'noites' => 5, 'valor' => 190], ['nome' => 'Fim de semana', 'duracao_min' => 3600, 'valor' => 120]]])
            ->assertSessionHasNoErrors();
        $tv = Tarifa::where('modalidade_id', $viagem->id)->sole();
        $this->assertSame([0, []], [$tv->tolerancia_min, $tv->faixas->all()]); // modalidade não tem faixas
        // duas tabelas da mesma modalidade para o mesmo tipo no mesmo período, não
        $adm->post('/configuracoes/tarifas', $base + ['nome' => 'Outra', 'pacotes' => [['nome' => '2 noites', 'noites' => 2, 'valor' => 90]]])->assertSessionHasErrors('tipos');
        // noites só nas modalidades
        $adm->post('/configuracoes/tarifas', ['nome' => 'Motos', 'tolerancia_min' => 0, 'fracao_min' => 0, 'restante' => 'faixas', 'vigencia_inicio' => '2026-11-01',
            'tipos' => [$this->a->moto->id], 'pacotes' => [['nome' => 'D', 'duracao_min' => 720, 'noites' => 4, 'valor' => 10]]])->assertSessionHasNoErrors();
        $this->assertNull(TarifaPacote::where('nome', 'D')->sole()->noites);

        // aparece no PDV, com as opções do tamanho
        $tipo = collect($this->pdv()->getJson('/api/pdv/estadias/opcoes')->assertOk()->json('tipos'))->firstWhere('id', $this->a->tipo->id);
        $this->assertSame(['Cruzeiro', 'Valet', 'Viagem'], array_column($tipo['modalidades'], 'nome'));
        $v = collect($tipo['modalidades'])->firstWhere('nome', 'Viagem');
        $this->assertSame([['5 noites', '5 noites'], ['Fim de semana', '60h']], array_map(fn ($o) => [$o['nome'], $o['limite']], $v['opcoes']));
        // inativa sai do PDV; com tabela, não exclui
        $adm->put("/configuracoes/modalidades/{$viagem->id}", ['nome' => 'Viagem', 'ordem' => 3, 'ativa' => false])->assertSessionHasNoErrors();
        $tipo = collect($this->pdv()->getJson('/api/pdv/estadias/opcoes')->json('tipos'))->firstWhere('id', $this->a->tipo->id);
        $this->assertSame(['Cruzeiro', 'Valet'], array_column($tipo['modalidades'], 'nome'));
        $adm->delete("/configuracoes/modalidades/{$viagem->id}")->assertSessionHas('erro');
        $this->assertNotNull($viagem->fresh());
    }

    public function test_historico_do_patio_separa_por_modalidade(): void
    {
        $this->entrar('CRU1Z03', $this->cruzeiro, $this->tresNoites);
        $this->entrar('VAL1E04', $this->valet, $this->valetLivre);
        $this->pdv()->postJson('/api/pdv/estadias', ['placa' => 'NOR1M01', 'tipo_veiculo_id' => $this->a->tipo->id, 'pin' => '4831'])->assertOk();
        $adm = $this->actingAs($this->a->admin);
        $adm->get('/patio/historico?tipo=m'.$this->cruzeiro->id)->assertInertia(fn ($pg) => $pg->has('linhas.data', 1)->where('linhas.data.0.servico', 'Cruzeiro · 3 noites'));
        $adm->get('/patio/historico?tipo=normal')->assertInertia(fn ($pg) => $pg->has('linhas.data', 1)->where('linhas.data.0.servico', 'Estadia'));
        $adm->get('/patio/historico?tipo=estadia')->assertInertia(fn ($pg) => $pg->has('linhas.data', 3)->has('modalidades', 2));
    }

    public function test_outra_empresa_nao_ve_nem_usa_a_modalidade(): void
    {
        $b = $this->criarEmpresa('b');
        $this->actingAs($b->admin)->put("/configuracoes/modalidades/{$this->cruzeiro->id}", ['nome' => 'X'])->assertNotFound();
        $this->actingAs($b->admin)->delete("/configuracoes/modalidades/{$this->cruzeiro->id}")->assertNotFound();
        app(EmpresaAtual::class)->como($b->empresa->id, function () {
            $this->assertSame(0, Modalidade::count());
        });
        $this->assertSame('Cruzeiro', $this->cruzeiro->fresh()->nome);
    }
}
