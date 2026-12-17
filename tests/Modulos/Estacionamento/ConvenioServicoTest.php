<?php

namespace Tests\Modulos\Estacionamento;

use App\Models\Cobranca;
use App\Modulos\Estacionamento\Models\Convenio;
use App\Models\OrdemServico;
use App\Models\Servico;
use App\Models\ServicoPreco;
use App\Modulos\Estacionamento\Models\Tarifa;
use App\Modulos\Estacionamento\Models\TarifaFaixa;
use App\Modulos\Estacionamento\Servicos\Convenios;
use App\Modulos\Estacionamento\Servicos\Estadias;
use App\Servicos\Cobrancas;
use App\Servicos\FormasPagamento;
use App\Modulos\Estacionamento\Servicos\Vendas;
use App\Support\EmpresaAtual;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Convênio por serviço (integral, parcial, tempo), fechamento programado e "na conta de" outro cliente. */
class ConvenioServicoTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    private object $mensalista;

    private object $conv;

    private Servico $lav;

    private Servico $cera;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 12:00:00'); // terça
        $this->a = $this->criarEmpresa('a');
        $this->mensalista = $this->criarCliente($this->a, 'JOAO MENSALISTA', 'JOA1O11');
        $this->conv = $this->criarCliente($this->a, 'OFICINA DO ZE', 'OFC1N11');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        Auth::login($this->a->admin);
        FormasPagamento::garantirPadrao();
        $t = Tarifa::create(['nome' => 'Carros', 'tolerancia_min' => 10, 'fracao_min' => 0, 'restante' => 'faixas', 'vigencia_inicio' => '2000-01-01']);
        TarifaFaixa::create(['tarifa_id' => $t->id, 'ordem' => 0, 'duracao_min' => 60, 'modo' => 'fixo', 'bloco_min' => 60, 'valor' => 15]);
        TarifaFaixa::create(['tarifa_id' => $t->id, 'ordem' => 1, 'duracao_min' => null, 'modo' => 'bloco', 'bloco_min' => 60, 'valor' => 5]);
        $t->tipos()->attach($this->a->tipo->id);
        $this->lav = Servico::create(['codigo' => 'LS', 'nome' => 'Lavagem simples']);
        $this->cera = Servico::create(['codigo' => 'CE', 'nome' => 'Cera', 'papel' => 'adicional']);
        $this->lav->adicionais()->attach($this->cera->id);
        ServicoPreco::create(['servico_id' => $this->lav->id, 'tipo_veiculo_id' => $this->a->tipo->id, 'valor' => 40, 'vigencia_inicio' => '2000-01-01']);
        ServicoPreco::create(['servico_id' => $this->cera->id, 'tipo_veiculo_id' => $this->a->tipo->id, 'valor' => 15, 'vigencia_inicio' => '2000-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function convenio(array $regras, array $d = []): Convenio
    {
        $c = Convenio::create($d + ['cliente_id' => $this->conv->cliente->id]);
        Convenios::salvarRegras($c, $regras);

        return $c->fresh();
    }

    public function test_na_conta_de_outro_cliente(): void
    {
        // mensalista traz o carro do pai (sem cadastro) e a lavagem vai para a conta dele
        [$ordens, $msg] = Vendas::vender(['placa' => 'PAI1A23', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id,
            'destino' => 'conta', 'conta_cliente_id' => $this->mensalista->cliente->id]);
        $this->assertSame([$this->mensalista->cliente->id, 'PAI1A23'], [$ordens[0]->cliente_id, $ordens[0]->placa]);
        $this->assertStringContainsString('na conta de JOAO MENSALISTA', $msg);
        // sem dono e sem escolher: pede o cliente
        try {
            Vendas::vender(['placa' => 'PAI1A24', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'destino' => 'conta']);
            $this->fail('devia pedir o cliente');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('conta_cliente_id', $e->errors());
        }
        // dono do veículo é o padrão
        [$o2] = Vendas::vender(['placa' => 'JOA1O11', 'servico_id' => $this->lav->id, 'destino' => 'conta']);
        $this->assertSame($this->mensalista->cliente->id, $o2[0]->cliente_id);

        // estadia: saída na conta de outro cliente, pela tela
        $e = Estadias::entrar(['placa' => 'IRM1A00', 'tipo_veiculo_id' => $this->a->tipo->id, 'entrada' => '2026-11-10 09:00']);
        $this->actingAs($this->a->admin)->post("/estadias/{$e->id}/saida", ['saida' => '2026-11-10 11:00', 'destino' => 'conta', 'conta_cliente_id' => $this->mensalista->cliente->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->mensalista->cliente->id, OrdemServico::find($e->fresh()->ordem_id)->cliente_id);
    }

    /** lavagem na conta de um cliente, pela venda: devolve o vencimento */
    private function lavagemNaConta(): string
    {
        [$o] = Vendas::vender(['placa' => 'JOA1O11', 'servico_id' => $this->lav->id, 'destino' => 'conta']);

        return $o[0]->fresh()->vencimento->toDateString();
    }

    public function test_conta_do_cliente_vence_no_proximo_dia_sem_cobranca_emitida(): void
    {
        $cli = $this->mensalista->cliente;
        $cli->update(['dia_vencimento' => 10]);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->assertSame('2026-12-10', $this->lavagemNaConta());
        // exemplo do Cauê: cobrança de dezembro já emitida no dia 01/12 → lavagem do mesmo dia vence em janeiro
        $cob = Cobrancas::emitir($cli->fresh(), '2026-12');
        $this->assertSame('2027-01-10', $this->lavagemNaConta());
        $this->assertSame('2027-01-10', \App\Servicos\Ordens::lancarNaConta($cli->fresh(), 'debito', 5, 'Débito', '2026-12-01', 'teste')->vencimento->toDateString());
        $e = Estadias::entrar(['placa' => 'IRM1A00', 'tipo_veiculo_id' => $this->a->tipo->id, 'entrada' => '2026-12-01 08:00']);
        $this->actingAs($this->a->admin)->post("/estadias/{$e->id}/saida", ['saida' => '2026-12-01 10:00', 'destino' => 'conta', 'conta_cliente_id' => $cli->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('2027-01-10', OrdemServico::find($e->fresh()->ordem_id)->vencimento->toDateString());
        // carro de cliente "paga na entrega" já fica na conta dele (venda do PDV)
        [$o] = Vendas::vender(['placa' => 'JOA1O11', 'servico_id' => $this->lav->id, 'destino' => 'entrega']);
        $this->assertSame('2027-01-10', $o[0]->fresh()->vencimento->toDateString());
        // avulso: vence no dia; na entrega, "na conta" muda
        [$o] = Vendas::vender(['placa' => 'AVU1L59', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'destino' => 'entrega']);
        $this->assertSame('2026-12-01', $o[0]->fresh()->vencimento->toDateString());
        \App\Modulos\Estacionamento\Servicos\Pdv\Lavagens::entregar($o[0]->fresh(), ['destino' => 'conta', 'conta_cliente_id' => $cli->id]);
        $this->assertSame('2027-01-10', $o[0]->fresh()->vencimento->toDateString());
        // pelo "Lançar" do cliente (serviço)
        $l = \App\Servicos\Ordens::lancarServico($this->mensalista->veiculo->fresh(), $this->lav, []);
        $this->assertSame('2027-01-10', $l[0]->fresh()->vencimento->toDateString());
        // não fica vencida antes da hora: só a de dezembro, cobrada
        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->assertSame(40.0, \App\Servicos\Relatorios::abertasPorCliente()->firstWhere('id', $cli->id)['vencido']);
        // cobrança cancelada não conta; no dia do vencimento ainda vale o dia; dia 31 vira o último do mês
        Cobrancas::cancelar($cob->fresh(), 'teste');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->assertSame('2026-12-10', Cobrancas::proximoVencimento($cli->fresh()));
        $cli->update(['dia_vencimento' => 31]);
        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->assertSame('2027-02-28', Cobrancas::proximoVencimento($cli->fresh()));
        // data passada conta a partir de hoje
        $this->assertSame('2027-02-28', Cobrancas::proximoVencimento($cli->fresh(), '2026-11-01'));
    }

    public function test_ordem_cobrada_nao_vence_antes_da_cobranca(): void
    {
        // caso do Torres Despachante e do Henrique Gainefe (02/12/2026): estadia lançada com vencimento no dia (regra
        // antiga) e cobrança de dezembro emitida com vencimento 10/12 → a estadia aparecia vencida em 02/12
        $cli = $this->mensalista->cliente;
        $cli->update(['dia_vencimento' => 10]);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $lanca = fn (string $tipo, float $valor, ?string $venc, array $mais = []) => \App\Servicos\Ordens::lancar($mais + ['tipo' => $tipo, 'cliente_id' => $cli->id,
            'valor' => $valor, 'descricao' => ucfirst($tipo), 'data' => '2026-12-01', 'vencimento' => $venc]);
        $mens = $lanca('mensalidade', 220, '2026-12-10', ['competencia' => '2026-12', 'veiculo_id' => $this->mensalista->veiculo->id]);
        $estadia = $lanca('estadia', 130, '2026-12-01');
        $semVenc = $lanca('estadia', 20, null);                    // importada do sistema atual, sem vencimento
        $depois = $lanca('debito', 5, '2026-12-20');               // vence depois da cobrança: fica como está
        $cob = Cobrancas::emitir($cli->fresh(), '2026-12');
        $this->assertSame('2026-12-10', $cob->vencimento->toDateString());
        $venc = fn (OrdemServico $o) => $o->fresh()->vencimento?->toDateString();
        $this->assertSame(['2026-12-10', '2026-12-10', '2026-12-10', '2026-12-20'], [$venc($mens), $venc($estadia), $venc($semVenc), $venc($depois)]);
        // a cobrança guarda o vencimento original de cada ordem
        $this->assertSame('2026-12-01', $cob->itens()->where('ordem_id', $estadia->id)->first()->vencimento->toDateString());
        // em 02/12 ninguém está vencido; em 11/12 tudo o que venceu dia 10
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->assertSame(0.0, \App\Servicos\Relatorios::abertasPorCliente()->firstWhere('id', $cli->id)['vencido']);
        Carbon::setTestNow('2026-12-11 10:00:00');
        $this->assertSame(370.0, \App\Servicos\Relatorios::abertasPorCliente()->firstWhere('id', $cli->id)['vencido']);

        // levada para a cobrança seguinte (saldo anterior): continua vencida desde dezembro
        $nova = Cobrancas::emitir($cli->fresh(), '2027-01', '2027-01-10');
        $this->assertSame('2026-12-10', $venc($estadia));
        // cancelar a de janeiro não mexe no vencimento; cancelar a de dezembro devolve o vencimento de antes
        Cobrancas::cancelar($nova->fresh(), 'teste');
        $this->assertSame('2026-12-10', $venc($estadia));
        Cobrancas::cancelar($cob->fresh(), 'teste');
        $this->assertSame(['2026-12-10', '2026-12-01', null, '2026-12-20'], [$venc($mens), $venc($estadia), $venc($semVenc), $venc($depois)]);
    }

    public function test_parte_do_convenio_vence_no_fechamento_e_depois_com_a_cobranca(): void
    {
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'integral']], ['fechamento' => 'semana', 'fechamento_semana' => 5]); // sexta
        $o = Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega'])[0][0];
        $this->assertSame('2026-11-13', $o->fresh()->vencimento->toDateString());
        Carbon::setTestNow('2026-11-13 09:00:00');
        $cob = Convenios::fechar($c->fresh());
        $this->assertSame(['2026-11-20', '2026-11-20'], [$o->fresh()->vencimento->toDateString(), $cob->vencimento->toDateString()]);
        // a cada 10 dias, e junto com a mensalidade
        $c = $c->fresh();
        $c->update(['fechamento' => 'dias', 'fechamento_dias' => 10]);
        $this->assertSame('2026-11-23', Convenios::vencimentoDaParte($c->fresh()));
        $this->conv->cliente->update(['dia_vencimento' => 5]);
        $c->update(['fechamento' => 'mensalidade']);
        $this->assertSame('2026-12-05', Convenios::vencimentoDaParte($c->fresh()));
        // fechamento atrasado: nunca nasce vencida
        Carbon::setTestNow('2026-12-09 09:00:00');
        $this->assertSame('2026-12-09', Convenios::vencimentoDaParte($c->fresh()));
    }

    public function test_fechamento_semanal_e_a_cobranca_do_mes_nao_se_bloqueiam(): void
    {
        // exemplo combinado com o Cauê: mensalista que também é convênio e fecha toda sexta
        $cli = $this->conv->cliente;
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'integral']], ['fechamento' => 'semana', 'fechamento_semana' => 5]);
        $usar = fn () => Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega'])[0][0];
        $mens = fn (string $mes) => \App\Servicos\Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $cli->id, 'veiculo_id' => $this->conv->veiculo->id, 'competencia' => $mes,
            'valor' => 300, 'descricao' => 'Mensalidade', 'vencimento' => $mes.'-10']);
        Carbon::setTestNow('2026-12-04 09:00:00'); // sexta
        $uso = $usar();
        $semana = Convenios::fechar($c->fresh());
        $this->assertSame([true, '2026-12-11'], [$semana->fresh()->a_parte, $semana->vencimento->toDateString()]);
        Carbon::setTestNow('2026-12-07 09:00:00');
        $solta = $usar(); // ainda sem fechamento: espera a sexta
        $m = $mens('2026-12');
        $this->assertSame('2026-12-10', Cobrancas::proximoVencimento($cli->fresh())); // a da semana não conta como a do mês
        $linha = Cobrancas::previa('2026-12')->firstWhere('cliente_id', $cli->id);
        $this->assertSame([300.0, false], [(float) $linha['total'], $linha['ja_emitida']]);
        $mes = Cobrancas::emitir($cli->fresh(), '2026-12');
        $this->assertSame([[$m->id], false], [$mes->itens()->pluck('ordem_id')->all(), $mes->fresh()->a_parte]);
        $this->assertSame(['aberta', $semana->id, null], [$semana->fresh()->situacao, $uso->fresh()->cobranca_id, $solta->fresh()->cobranca_id]);
        // a ordem inversa: com a do mês emitida, o fechamento da sexta seguinte sai
        Carbon::setTestNow('2026-12-11 09:00:00');
        $this->assertSame([$solta->id], Convenios::fechar($c->fresh())->itens()->pluck('ordem_id')->all());
        // venceu sem pagar: entra na próxima do mês
        Carbon::setTestNow('2027-01-04 09:00:00');
        $m2 = $mens('2027-01');
        $jan = Cobrancas::emitir($cli->fresh(), '2027-01');
        $this->assertEqualsCanonicalizing([$m->id, $m2->id, $uso->id, $solta->id], $jan->itens()->pluck('ordem_id')->all());
        $this->assertSame('levada', $semana->fresh()->situacao);
    }

    public function test_convenio_com_boleto_a_vencer_fica_fora_da_cobranca_do_mes_e_o_mensal_conta(): void
    {
        $cli = $this->conv->cliente;
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'integral']], ['fechamento' => 'dias', 'fechamento_dias' => 5]);
        $usar = fn () => Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega'])[0][0];
        $usar();
        $cob = Convenios::fechar($c->fresh()); // vence 17/11
        \App\Models\Boleto::forceCreate(['empresa_id' => $this->a->empresa->id, 'cobranca_id' => $cob->id, 'cliente_id' => $cli->id, 'situacao' => 'a_receber', 'valor' => 40, 'vencimento' => '2026-11-25', 'seu_numero' => 'T1']);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->assertNull(Cobrancas::previa('2026-11')->firstWhere('cliente_id', $cli->id));
        Carbon::setTestNow('2026-11-26 09:00:00');
        $this->assertNotNull(Cobrancas::previa('2026-11')->firstWhere('cliente_id', $cli->id));
        // convênio inativo não segura as contas
        Carbon::setTestNow('2026-11-20 09:00:00');
        $o = $usar();
        $c->fresh()->update(['ativo' => false]);
        $this->assertSame([$o->id], Cobrancas::emitir($cli->fresh(), '2026-11')->itens()->pluck('ordem_id')->all());
        // junto com a mensalidade: é a cobrança do mês, continua contando
        $c->fresh()->update(['ativo' => true, 'fechamento' => 'mensalidade']);
        Carbon::setTestNow('2026-12-10 09:00:00');
        $usar();
        $mes = Convenios::fechar($c->fresh());
        $this->assertFalse($mes->fresh()->a_parte);
        $this->assertSame('2027-01-10', Cobrancas::proximoVencimento($cli->fresh()));
    }

    public function test_regra_por_servico_integral_parcial_e_nao_marcado(): void
    {
        // lavagem: convênio paga até R$ 30; cera não marcada: quem usou paga
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'parcial', 'limite_valor' => 30]]);
        [$ordens] = Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'adicionais' => [$this->cera->id],
            'convenio_id' => $c->id, 'destino' => 'entrega']);
        $porCliente = collect($ordens)->groupBy(fn ($o) => $o->cliente_id ?? 0)->map(fn ($g) => $g->sum(fn ($o) => (float) $o->valor));
        $this->assertSame(30.0, $porCliente[$this->conv->cliente->id]);   // convênio: R$ 30 da lavagem
        $this->assertSame(25.0, $porCliente[0]);                          // quem usou: R$ 10 da lavagem + R$ 15 da cera

        // estadia não marcada: o convênio não aparece para estadia
        try {
            Estadias::entrar(['placa' => 'AVU1L51', 'tipo_veiculo_id' => $this->a->tipo->id, 'convenio_id' => $c->id]);
            $this->fail('convênio sem estadia');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('convenio_id', $e->errors());
        }

        // integral na estadia
        Convenios::salvarRegras($c, [['servico_id' => null, 'modo' => 'integral'], ['servico_id' => $this->cera->id, 'modo' => 'integral']]);
        $e = Estadias::entrar(['placa' => 'AVU1L51', 'tipo_veiculo_id' => $this->a->tipo->id, 'convenio_id' => $c->id, 'entrada' => '2026-11-10 08:00']);
        $calc = Estadias::calcular($e, Carbon::parse('2026-11-10 11:00'));
        $this->assertSame([25.0, 0.0], [$calc['convenio'], $calc['cliente']]);
        $this->assertSame('Estadia: paga tudo · Cera: paga tudo', $c->fresh()->resumo());
    }

    public function test_fechamento_semanal_avisa_e_gera_cobranca_so_do_convenio(): void
    {
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'integral']], ['fechamento' => 'semana', 'fechamento_semana' => 5]); // sexta
        // o conveniado também tem uma conta própria, que não entra no fechamento semanal
        \App\Servicos\Ordens::lancar(['tipo' => 'avulso', 'cliente_id' => $this->conv->cliente->id, 'valor' => 99, 'descricao' => 'Outra conta', 'data' => '2026-11-10', 'vencimento' => '2026-11-30']);
        Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega']);
        $this->assertSame('Toda sexta', $c->resumoFechamento());
        $this->assertSame('2026-11-13', Convenios::proximoFechamento($c)->toDateString());
        $this->assertCount(0, Convenios::aFechar());

        Carbon::setTestNow('2026-11-13 09:00:00');
        $this->assertCount(1, Convenios::aFechar());
        $this->actingAs($this->a->admin)->get('/')->assertInertia(fn ($p) => $p->has('convenios_fechar', 1)->where('convenios_fechar.0.total', 40));
        $this->actingAs($this->a->operador)->post("/convenios/{$c->id}/fechar")->assertForbidden();
        $this->actingAs($this->a->admin)->post("/convenios/{$c->id}/fechar")->assertRedirect();
        $cob = Cobranca::latest('id')->first();
        $this->assertSame(['40.00', '2026-11-20'], [$cob->total, $cob->vencimento->toDateString()]);
        $this->assertSame('2026-11-13', $c->fresh()->ultimo_fechamento->toDateString());
        $this->assertCount(0, Convenios::aFechar());

        // semana seguinte, no mesmo mês: outra cobrança do convênio
        Vendas::vender(['placa' => 'AVU1L52', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega']);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->assertSame('2026-11-20', Convenios::proximoFechamento($c->fresh())->toDateString());
        Convenios::fechar($c->fresh());
        $this->assertSame(2, Cobranca::where('cliente_id', $this->conv->cliente->id)->count());
        // a conta própria ficou de fora dos fechamentos semanais
        $this->assertNull(OrdemServico::where('descricao', 'Outra conta')->value('cobranca_id'));
    }

    public function test_fechamento_a_cada_x_dias_e_com_a_mensalidade(): void
    {
        $c = $this->convenio([['servico_id' => $this->lav->id, 'modo' => 'integral']], ['fechamento' => 'dias', 'fechamento_dias' => 10]);
        Vendas::vender(['placa' => 'AVU1L50', 'tipo_veiculo_id' => $this->a->tipo->id, 'servico_id' => $this->lav->id, 'convenio_id' => $c->id, 'destino' => 'entrega']);
        $this->assertSame('2026-11-20', Convenios::proximoFechamento($c)->toDateString());

        $c->update(['fechamento' => 'mensalidade']);
        $this->conv->cliente->update(['dia_vencimento' => 15]);
        $this->assertSame('2026-11-15', Convenios::proximoFechamento($c->fresh('cliente'))->toDateString());
    }

    public function test_importacao_nao_mexe_no_convenio_editado_no_erp(): void
    {
        $c = Convenio::create(['cliente_id' => $this->conv->cliente->id, 'modo' => 'tudo', 'vale_estadia' => true, 'vale_servicos' => true]);
        $this->assertCount(3, $c->regras); // estadia + 2 serviços, vindos do modo antigo
        $c->update(['modo' => 'tempo', 'limite_min' => 60]);
        Convenios::refazerDoLegado($c);
        $this->assertSame('Estadia: paga até 1h', $c->fresh()->resumo());

        Convenios::salvarRegras($c, [['servico_id' => $this->lav->id, 'modo' => 'integral']]);
        $c->update(['modo' => 'tudo']);
        Convenios::refazerDoLegado($c->fresh());
        $this->assertSame('Lavagem simples: paga tudo', $c->fresh()->resumo());
    }
}
