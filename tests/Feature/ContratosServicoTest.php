<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Cobranca;
use App\Models\ContratoServico;
use App\Models\FormaPagamento;
use App\Models\OrdemServico;
use App\Models\PlanoConta;
use App\Servicos\Baixa;
use App\Servicos\Cobrancas;
use App\Servicos\ContratosServico;
use App\Servicos\FormasPagamento;
use App\Servicos\Nfse\Dps;
use App\Servicos\Ordens;
use App\Servicos\PlanoContas;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Contrato de serviço fixo (28/11/2026): cada data marcada gera uma ordem; cobrança à parte, com vencimento escolhido. */
class ContratosServicoTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    private Cliente $restaurante;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 10:00:00');
        $this->a = $this->criarEmpresa('a');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        FormasPagamento::garantirPadrao();
        $this->restaurante = Cliente::create(['nome' => 'RESTAURANTE MAR AZUL', 'dia_vencimento' => 10]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function contrato(float $valor = 300): ContratoServico
    {
        $this->actingAs($this->a->admin)->post('/contratos-servico', ['cliente_id' => $this->restaurante->id, 'descricao' => 'Valet – Mar Azul', 'valor' => $valor])
            ->assertRedirect()->assertSessionHasNoErrors();

        return ContratoServico::latest('id')->first();
    }

    public function test_marcar_datas_gera_uma_ordem_por_data_e_cobranca_com_vencimento_escolhido(): void
    {
        $c = $this->contrato();
        $adm = $this->actingAs($this->a->admin);
        $adm->post("/contratos-servico/{$c->id}/datas", ['datas' => ['2026-12-12', '2026-12-05'], 'complemento' => 'Casamento'])->assertSessionHasNoErrors();
        $ordens = OrdemServico::where('contrato_servico_id', $c->id)->orderBy('data')->get();
        $this->assertCount(2, $ordens);
        $this->assertSame(['contrato', '2026-12-05', '2026-12-05', 300.0, 'Valet – Mar Azul · Casamento', $this->restaurante->id, $this->a->unidade->id],
            [$ordens[0]->tipo, $ordens[0]->data->toDateString(), $ordens[0]->vencimento->toDateString(), (float) $ordens[0]->valor, $ordens[0]->descricao, $ordens[0]->cliente_id, $ordens[0]->unidade_id]);
        $this->assertSame(0, Cobranca::count()); // a cobrança é gerada depois, por quem lança

        // data repetida não gera de novo; valor só desta data
        $adm->post("/contratos-servico/{$c->id}/datas", ['datas' => ['2026-12-05']])->assertSessionHasErrors('datas');
        $adm->post("/contratos-servico/{$c->id}/datas", ['datas' => ['2026-12-19'], 'valor' => 450])->assertSessionHasNoErrors();
        $this->assertEquals(450, OrdemServico::where('contrato_servico_id', $c->id)->where('data', '2026-12-19')->value('valor'));
        // mais de 12 meses à frente, não
        $adm->post("/contratos-servico/{$c->id}/datas", ['datas' => ['2028-01-10']])->assertSessionHasErrors('datas');

        // cobrança só da ordem, com o vencimento escolhido
        $o = $ordens[0];
        $r = $adm->post("/contratos-servico/{$c->id}/ordens/{$o->id}/cobranca", ['vencimento' => '2026-12-04']);
        $cob = Cobranca::first();
        $r->assertRedirect("/cobrancas/{$cob->id}");
        $this->assertSame(['2026-12-04', 300.0, [$o->id]], [$cob->vencimento->toDateString(), (float) $cob->total, $cob->itens()->pluck('ordem_id')->all()]);
        $adm->post("/contratos-servico/{$c->id}/ordens/{$o->id}/cobranca", ['vencimento' => '2026-12-04'])->assertSessionHasErrors('ordem');
        $adm->post("/contratos-servico/{$c->id}/ordens/{$ordens[1]->id}/cobranca", ['vencimento' => '2026-11-01'])->assertSessionHasErrors('vencimento');

        // pagou a ordem: cobrança paga
        Baixa::receber($this->restaurante, ['ordens' => [$o->id], 'valor' => 300, 'forma_pagamento_id' => FormaPagamento::where('tipo', 'pix')->value('id')]);
        $this->assertSame(['paga', 'paga'], [$o->fresh()->situacao, $cob->fresh()->situacao]);
    }

    public function test_ordens_do_contrato_nao_entram_na_cobranca_do_mes(): void
    {
        $c = $this->contrato();
        ContratosServico::marcarDatas($c, ['2026-12-05']);
        $this->assertTrue(Cobrancas::previa('2026-12')->isEmpty());
        try {
            Cobrancas::emitir($this->restaurante, '2026-12');
            $this->fail('emitiu a cobrança do mês com a ordem do contrato');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('contrato de serviço', collect($e->errors())->flatten()->first());
        }
        // com outra conta em aberto, a do mês leva só a outra
        $debito = Ordens::lancarNaConta($this->restaurante, 'estadia', 40, 'Estadia avulsa');
        $cob = Cobrancas::emitir($this->restaurante, '2026-12');
        $this->assertSame([$debito->id], $cob->itens()->pluck('ordem_id')->all());
    }

    public function test_cobranca_do_contrato_e_a_do_mes_nao_se_bloqueiam(): void
    {
        $c = $this->contrato();
        [$o1, $o2] = ContratosServico::marcarDatas($c, ['2026-12-05', '2026-12-12']);
        $valet = ContratosServico::gerarCobranca($o1, '2026-12-05');
        // a do valet não conta como "a do mês": a conta nova ainda vence em dezembro e a do mês sai
        $est = Ordens::lancarNaConta($this->restaurante, 'estadia', 40, 'Estadia avulsa');
        $this->assertSame('2026-12-10', $est->vencimento->toDateString());
        $this->assertFalse(Cobrancas::previa('2026-12')->first()['ja_emitida']);
        $mes = Cobrancas::emitir($this->restaurante, '2026-12');
        $this->assertSame([[$est->id], 'aberta'], [$mes->itens()->pluck('ordem_id')->all(), $valet->fresh()->situacao]);
        // e a ordem inversa: com a do mês emitida, a outra data do valet continua saindo
        $this->assertSame([$o2->id], ContratosServico::gerarCobranca($o2, '2026-12-12')->itens()->pluck('ordem_id')->all());
        // duas do mês, continua não podendo
        Ordens::lancarNaConta($this->restaurante, 'estadia', 10, 'Estadia avulsa');
        $this->assertTrue(Cobrancas::previa('2026-12')->first()['ja_emitida']);
        $this->expectException(ValidationException::class);
        Cobrancas::emitir($this->restaurante, '2026-12');
    }

    public function test_contas_em_aberto_conta_o_contrato(): void
    {
        ContratosServico::marcarDatas($this->contrato(), ['2026-12-05']);
        $l = \App\Servicos\Relatorios::abertasPorCliente()->first();
        $this->assertSame([1, '1 contrato de serviço'], [$l['qtd'], $l['itens']]);
    }

    public function test_reajuste_vale_para_as_datas_seguintes_e_nao_muda_ordem_gerada(): void
    {
        $c = $this->contrato();
        ContratosServico::marcarDatas($c, ['2027-02-10']);
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/reajustar", ['valor' => 350, 'a_partir' => '2027-01-01'])
            ->assertSessionHas('aviso'); // 1 data gerada depois ficou com o valor antigo
        $this->assertEquals(300, OrdemServico::where('contrato_servico_id', $c->id)->value('valor'));
        $c->refresh();
        $this->assertSame([300.0, 350.0], [$c->valorEm('2026-12-31'), $c->valorEm('2027-01-01')]);
        ContratosServico::marcarDatas($c, ['2026-12-20', '2027-01-15']);
        $this->assertEquals([300, 350], OrdemServico::where('contrato_servico_id', $c->id)->whereIn('data', ['2026-12-20', '2027-01-15'])->orderBy('data')->pluck('valor')->map(fn ($v) => (float) $v)->all());
        $this->actingAs($this->a->admin)->post("/contratos-servico/{$c->id}/reajustar", ['valor' => 400, 'a_partir' => '2026-01-01'])->assertSessionHasErrors('a_partir');
    }

    public function test_cancelar_data_cancela_a_ordem_e_a_cobranca_e_paga_nao_cancela(): void
    {
        $c = $this->contrato();
        [$o1, $o2] = ContratosServico::marcarDatas($c, ['2026-12-05', '2026-12-12']);
        $cob = ContratosServico::gerarCobranca($o1, '2026-12-05');
        $adm = $this->actingAs($this->a->admin);
        $adm->post("/contratos-servico/{$c->id}/ordens/{$o1->id}/cancelar", [])->assertSessionHasErrors('motivo');
        $adm->post("/contratos-servico/{$c->id}/ordens/{$o1->id}/cancelar", ['motivo' => 'Evento desmarcado'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelada', 'Evento desmarcado', 'cancelada'], [$o1->fresh()->situacao, $o1->fresh()->motivo_cancelamento, $cob->fresh()->situacao]);
        // a data cancelada pode ser marcada de novo
        ContratosServico::marcarDatas($c, ['2026-12-05']);

        Baixa::receberNaHora([$o2], FormaPagamento::where('tipo', 'pix')->value('id'));
        $adm->post("/contratos-servico/{$c->id}/ordens/{$o2->id}/cancelar", ['motivo' => 'x'])->assertSessionHasErrors('motivo');
        $this->assertSame('paga', $o2->fresh()->situacao);
    }

    public function test_receita_propria_nota_e_contrato_inativo(): void
    {
        $c = $this->contrato(250);
        [$o] = ContratosServico::marcarDatas($c, ['2026-12-05']);
        PlanoContas::garantirPadrao();
        $this->assertTrue(PlanoConta::where('chave', 'receita_contrato')->where('tipo', 'receita')->exists());
        $this->assertStringContainsString('Valet – Mar Azul', Dps::descricao(collect([$o]), []));

        $this->actingAs($this->a->admin)->put("/contratos-servico/{$c->id}", ['descricao' => 'Valet – Mar Azul', 'ativo' => false])->assertSessionHasNoErrors();
        $this->expectException(ValidationException::class);
        ContratosServico::marcarDatas($c->fresh(), ['2026-12-20']);
    }

    public function test_permissao_e_isolamento_entre_empresas(): void
    {
        $c = $this->contrato();
        $this->actingAs($this->a->operador)->get('/contratos-servico')->assertForbidden();
        $this->actingAs($this->a->operador)->post("/contratos-servico/{$c->id}/datas", ['datas' => ['2026-12-05']])->assertForbidden();
        $this->actingAs($this->a->admin)->get('/contratos-servico')->assertOk();
        $this->actingAs($this->a->admin)->get("/contratos-servico/{$c->id}")->assertOk();
        $this->actingAs($this->a->admin)->get("/clientes/{$this->restaurante->id}")->assertOk();

        $b = $this->criarEmpresa('b');
        $this->actingAs($b->admin)->get("/contratos-servico/{$c->id}")->assertNotFound();
        $this->actingAs($b->admin)->post('/contratos-servico', ['cliente_id' => $this->restaurante->id, 'descricao' => 'X', 'valor' => 10])->assertSessionHasErrors('cliente_id');
    }
}
