<?php

namespace Tests\Feature;

use App\Models\Aviso;
use App\Models\Cobranca;
use App\Models\Integracao;
use App\Servicos\Cobrancas;
use App\Servicos\FormasPagamento;
use App\Servicos\Ordens;
use App\Servicos\WhatsApp\Regua;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    private object $x;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 10:00');
        $this->a = $this->criarEmpresa('a');
        $this->x = $this->criarCliente($this->a, 'MARIA DA SILVA');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        Auth::login($this->a->admin);
        FormasPagamento::garantirPadrao();
        $this->x->cliente->update(['celular' => '13991234567']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cobranca(string $vencimento = '2026-11-20', float $valor = 250): Cobranca
    {
        Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $this->x->cliente->id, 'valor' => $valor, 'descricao' => 'Mensalidade',
            'data' => '2026-11-01', 'vencimento' => $vencimento, 'competencia' => '2026-11']);

        return Cobrancas::emitir($this->x->cliente, '2026-11', $vencimento);
    }

    /** a Meta assina o corpo com a chave secreta do aplicativo */
    private function webhook(array $corpo, ?string $segredo = 'segredo-do-app-123456')
    {
        $json = json_encode($corpo);
        $h = $segredo ? ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $json, $segredo)] : [];

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars($h + ['CONTENT_TYPE' => 'application/json', 'Accept' => 'application/json']), $json);
    }

    private function ligar(): void
    {
        Integracao::create(['tipo' => 'whatsapp', 'ativo' => true, 'credenciais' => ['token' => str_repeat('t', 60), 'phone_number_id' => '111222333', 'waba_id' => '444555666', 'verify_token' => 'segredo-do-webhook', 'app_secret' => 'segredo-do-app-123456']]);
    }

    public function test_regua_cria_um_aviso_por_passo_e_para_quando_paga(): void
    {
        $c = $this->cobranca(); // vence 20/11; hoje 17/11 = 3 dias antes
        $this->assertSame(1, Regua::gerar());
        $this->assertSame(0, Regua::gerar()); // não repete
        $a = Aviso::first();
        $this->assertSame([-3, '2026-11-17', '13991234567', 'pendente'], [$a->dias, $a->previsto_para->format('Y-m-d'), $a->celular, $a->situacao]);
        $this->assertStringContainsString('Olá, Maria! Aqui é do '.$this->a->empresa->nome.'. Sua cobrança de R$ 250,00 vence em 20/11/2026', $a->texto);
        $this->assertStringContainsString(url('/c/'.$c->refresh()->token), $a->texto);

        // no dia do vencimento sai o passo seguinte; 6 dias depois, só o passo "3 depois" já passou da tolerância
        Carbon::setTestNow('2026-11-20 10:00');
        $this->assertSame(1, Regua::gerar());
        $this->assertSame(0, Aviso::orderByDesc('id')->first()->dias);
        Carbon::setTestNow('2026-11-26 10:00');
        $this->assertSame(0, Regua::gerar());
        Carbon::setTestNow('2026-11-30 10:00'); // 10 dias depois
        $this->assertSame(1, Regua::gerar());
        $this->assertStringContainsString('venceu em 20/11/2026 e ainda está em aberto', Aviso::orderByDesc('id')->first()->texto);

        // cobrança cancelada: o aviso pendente é cancelado
        $c->update(['situacao' => 'cancelada']);
        $this->assertSame(3, Regua::cancelarResolvidos());
        $this->assertSame(0, Aviso::where('situacao', 'pendente')->count());
    }

    public function test_ligar_a_regua_tarde_nao_despeja_avisos_e_respeita_quem_nao_recebe(): void
    {
        $this->cobranca('2026-11-10'); // venceu há 7 dias: o passo "3 depois" já passou da tolerância
        $this->assertSame(0, Regua::gerar());
        $this->x->cliente->update(['nao_recebe_avisos' => true]);
        Carbon::setTestNow('2026-11-20 10:00'); // 10 dias depois, mas o cliente não recebe avisos
        $this->assertSame(0, Regua::gerar());
    }

    public function test_tela_de_avisos_e_envio_manual(): void
    {
        $this->cobranca();
        $this->actingAs($this->a->admin)->get('/avisos')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Avisos/Index')->has('pendentes', 1)->where('api', false)->where('pendentes.0.impedimento', null));
        $a = Aviso::first();
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/manual")->assertRedirect();
        $this->assertSame(['enviado', 'manual'], [$a->refresh()->situacao, $a->canal]);
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->has('pendentes', 0)->has('enviados', 1));

        // celular inválido aparece com o motivo
        $this->x->cliente->update(['celular' => '1332221111']);
        Carbon::setTestNow('2026-11-20 10:00');
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->where('pendentes.0.impedimento', 'Celular: é telefone fixo.'));
    }

    public function test_envio_pela_api_usa_o_modelo_e_registra_a_falha(): void
    {
        $this->ligar();
        $c = $this->cobranca();
        Regua::gerar();
        $a = Aviso::first();
        $pedidos = [];
        $falhar = false;
        Http::fake(function (Request $r) use (&$pedidos, &$falhar) {
            $pedidos[] = $r;

            return $falhar ? Http::response(['error' => ['message' => 'Recipient phone number not in allowed list', 'code' => 131030]], 400)
                : Http::response(['messages' => [['id' => 'wamid.ABC']]]);
        });

        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/enviar")->assertSessionHas('sucesso');
        $r = $pedidos[0];
        $this->assertSame('https://graph.facebook.com/v25.0/111222333/messages', $r->url());
        $this->assertSame('Bearer '.str_repeat('t', 60), $r->header('Authorization')[0]);
        $this->assertSame('5513991234567', $r['to']);
        $this->assertSame(['cobranca_lembrete', 'pt_BR'], [$r['template']['name'], $r['template']['language']['code']]);
        $this->assertSame(['Maria', $this->a->empresa->nome, 'R$ 250,00', '20/11/2026'], array_column($r['template']['components'][0]['parameters'], 'text'));
        $this->assertSame($c->refresh()->token, $r['template']['components'][1]['parameters'][0]['text']);
        $this->assertSame(['enviado', 'api', 'wamid.ABC'], [$a->refresh()->situacao, $a->canal, $a->mensagem_id]);

        // webhook da Meta: entregue e lido
        $corpo = fn ($status) => ['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => '111222333'], 'statuses' => [['id' => 'wamid.ABC', 'status' => $status]]]]]]]];
        // sem assinatura, com assinatura errada ou sem a chave guardada: recusa (auditoria de 21/11/2026)
        $this->webhook($corpo('delivered'), null)->assertForbidden();
        $this->webhook($corpo('delivered'), 'outra-chave-qualquer-123')->assertForbidden();
        $i = Integracao::whatsapp();
        $semChave = $i->credenciais;
        unset($semChave['app_secret']);
        $i->update(['credenciais' => $semChave]);
        $this->webhook($corpo('delivered'), null)->assertForbidden();
        $i->update(['credenciais' => $semChave + ['app_secret' => 'segredo-do-app-123456']]);
        $this->assertSame('enviado', $a->refresh()->situacao);
        $this->webhook($corpo('delivered'))->assertOk();
        $this->assertSame('entregue', $a->refresh()->situacao);
        $this->webhook($corpo('read'))->assertOk();
        $this->webhook($corpo('delivered'))->assertOk(); // fora de ordem: não volta
        $this->assertSame('lido', $a->refresh()->situacao);

        // falha da Meta fica no aviso, com a dica
        Carbon::setTestNow('2026-11-20 10:00');
        Regua::gerar();
        $b = Aviso::orderByDesc('id')->first();
        $falhar = true;
        $this->actingAs($this->a->admin)->post("/avisos/{$b->id}/enviar")->assertSessionHas('erro');
        $this->assertSame('falha', $b->refresh()->situacao);
        $this->assertStringContainsString('lista de números permitidos', $b->erro);
    }

    /** "vence hoje" que ficou para trás (a API falhou no dia) não sai depois do vencimento com o texto errado */
    public function test_vence_hoje_atrasado_nao_sai_depois_do_vencimento(): void
    {
        $this->ligar();
        $this->cobranca(); // vence 20/11
        Carbon::setTestNow('2026-11-20 10:00');
        Regua::gerar();
        $a = Aviso::first();
        $this->assertSame(0, $a->dias);
        Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.X']]]));

        Carbon::setTestNow('2026-11-23 10:00'); // 3 dias depois: a mensagem diria "vence hoje"
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->where('pendentes.0.impedimento', fn ($t) => str_contains($t, 'Já passou do vencimento')));
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/enviar")->assertSessionHas('erro');
        $this->assertSame('falha', $a->refresh()->situacao);
        Http::assertNothingSent();

        // o passo de atraso continua saindo normalmente
        $novo = Aviso::where('dias', 3)->first();
        $this->assertNotNull($novo);
        $this->actingAs($this->a->admin)->post("/avisos/{$novo->id}/enviar")->assertSessionHas('sucesso');
    }

    /** "vence hoje" enviado e não pago: aviso de atraso na hora, sem esperar a régua e sem repetir o passo depois */
    public function test_aviso_de_atraso_avulso_depois_do_vence_hoje(): void
    {
        $this->cobranca(); // vence 20/11
        Carbon::setTestNow('2026-11-20 10:00');
        Regua::gerar();
        $a = Aviso::first();
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/manual");
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->where('enviados.0.cabe_atraso', false));

        Carbon::setTestNow('2026-11-21 10:00'); // 1 dia depois: o passo "3 depois" ainda não chegou
        $this->assertSame(0, Regua::gerar());
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->where('enviados.0.cabe_atraso', true));
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/atraso")->assertSessionHas('sucesso', 'Aviso de atraso pronto em "Para enviar".');
        $novo = Aviso::where('dias', 3)->first();
        $this->assertSame(['pendente', '2026-11-21'], [$novo->situacao, $novo->previsto_para->format('Y-m-d')]);
        $this->assertStringContainsString('venceu em 20/11/2026 e ainda está em aberto', $novo->texto);
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/atraso")->assertSessionHas('sucesso', 'Esta cobrança já tem aviso de atraso: use "Reenviar" nele.');
        $this->assertSame(2, Aviso::count());

        // a régua não manda o passo "3 depois" de novo; o de 10 dias sai normal
        Carbon::setTestNow('2026-11-23 10:00');
        $this->assertSame(0, Regua::gerar());
        Carbon::setTestNow('2026-11-30 10:00');
        $this->assertSame(1, Regua::gerar());
    }

    /** auditoria de 08/12/2026, achado 4:o mesmo aviso não sai duas vezes (agendador + botão, ou clique duplo) */
    public function test_aviso_nao_sai_duas_vezes(): void
    {
        $this->ligar();
        $this->cobranca();
        Regua::gerar();
        $pedidos = 0;
        Http::fake(function () use (&$pedidos) {
            $pedidos++;

            return Http::response(['messages' => [['id' => 'wamid.X'.$pedidos]]]);
        });

        // duas cópias do mesmo aviso lidas antes do envio, como fazem o agendador e o botão ao mesmo tempo
        $daRotina = Aviso::first();
        $doBotao = Aviso::first();
        $this->assertTrue(Regua::enviar($daRotina));
        $this->assertFalse(Regua::enviar($doBotao));
        $this->assertSame(1, $pedidos);

        // enquanto um envio está em andamento (trava pega), o outro não manda
        Carbon::setTestNow('2026-11-20 10:00');
        Regua::gerar();
        $b = Aviso::orderByDesc('id')->first();
        $trava = \Illuminate\Support\Facades\Cache::lock('whatsapp-aviso-'.$b->id, 120);
        $this->assertTrue($trava->get());
        $this->assertFalse(Regua::enviar($b));
        $this->assertSame(1, $pedidos);
        $trava->release();
        $this->assertTrue(Regua::enviar($b));
        $this->assertSame(2, $pedidos);
    }

    public function test_aviso_enviado_manual_pode_ser_reenviado_pela_api(): void
    {
        $this->ligar();
        $this->cobranca();
        Regua::gerar();
        $a = Aviso::first();
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/manual");
        $this->assertSame('manual', $a->refresh()->canal);
        $this->actingAs($this->a->admin)->get('/avisos')->assertInertia(fn ($p) => $p->has('enviados', 1)->where('enviados.0.impedimento', null));

        // reenvio pela API: sai de novo e fica registrado como API
        $falhar = false;
        Http::fake(function () use (&$falhar) {
            return $falhar ? Http::response(['error' => ['message' => 'x', 'code' => 132001]], 400) : Http::response(['messages' => [['id' => 'wamid.R1']]]);
        });
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/enviar")->assertSessionHas('sucesso', 'Aviso reenviado para MARIA DA SILVA.');
        $this->assertSame(['enviado', 'api', 'wamid.R1'], [$a->refresh()->situacao, $a->canal, $a->mensagem_id]);

        // reenvio manual de novo
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/manual");
        $this->assertSame('manual', $a->refresh()->canal);

        // reenvio que falha: o aviso continua como enviado, só mostra o erro
        $falhar = true;
        $this->actingAs($this->a->admin)->post("/avisos/{$a->id}/enviar")->assertSessionHas('erro');
        $this->assertSame('enviado', $a->refresh()->situacao);
        $this->assertNull($a->erro);
    }

    public function test_rotina_automatica_so_envia_depois_do_horario(): void
    {
        $this->ligar();
        $this->a->empresa->update(['configuracoes' => ['whatsapp_automatico' => true, 'whatsapp_hora' => '11:00']]);
        $this->cobranca();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
        $this->assertSame([1, 0, 0], Regua::rotina()); // 10h: cria, não envia
        Carbon::setTestNow('2026-11-17 11:05');
        $this->assertSame([0, 1, 0], Regua::rotina());
        $this->assertSame([0, 0, 0], Regua::rotina());
        Http::assertSentCount(1);
    }

    public function test_configuracao_credenciais_teste_e_webhook(): void
    {
        $this->actingAs($this->a->operador)->get('/configuracoes/whatsapp')->assertForbidden();
        $this->actingAs($this->a->admin)->post('/configuracoes/whatsapp/credenciais', ['phone_number_id' => '111222333', 'waba_id' => '444555666', 'token' => str_repeat('k', 80)])->assertSessionHasErrors('app_secret');
        $this->actingAs($this->a->admin)->post('/configuracoes/whatsapp/credenciais', ['phone_number_id' => '111222333', 'waba_id' => '444555666', 'token' => str_repeat('k', 80), 'app_secret' => str_repeat('s', 32)])->assertSessionHasNoErrors();
        // guardada: salvar de novo sem ela mantém
        $this->actingAs($this->a->admin)->post('/configuracoes/whatsapp/credenciais', ['phone_number_id' => '111222333', 'waba_id' => '444555666'])->assertSessionHasNoErrors();
        $i = Integracao::whatsapp();
        $this->assertFalse($i->ativo);
        $this->assertStringNotContainsString(str_repeat('k', 80), (string) DB::table('integracoes')->value('credenciais')); // criptografado
        $this->actingAs($this->a->admin)->get('/configuracoes/whatsapp')->assertInertia(fn ($p) => $p->where('integracao.tem_token', true)->missing('integracao.token')
            ->where('integracao.webhook_token', $i->credencial('verify_token'))->has('modelos', 3));

        Http::fake(['*/111222333*' => Http::response(['display_phone_number' => '+55 13 99999-0000', 'verified_name' => 'Local Estacionamento']),
            '*/message_templates*' => Http::response(['data' => [['name' => 'cobranca_lembrete', 'status' => 'APPROVED', 'language' => 'pt_BR']]])]);
        $this->actingAs($this->a->admin)->post('/configuracoes/whatsapp/testar')->assertSessionHas('sucesso');
        $this->assertTrue(Integracao::whatsapp()->ativo);
        $this->actingAs($this->a->admin)->get('/configuracoes/whatsapp')->assertInertia(fn ($p) => $p->where('modelos.0.situacao', 'APPROVED')->where('modelos.1.situacao', 'rascunho')); // não existe na Meta: volta a rascunho

        // a Meta confirma o endereço do webhook com o código
        $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token='.$i->credencial('verify_token').'&hub_challenge=12345')->assertOk()->assertSee('12345');
        $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=errado&hub_challenge=12345')->assertForbidden();

        // régua
        $this->actingAs($this->a->admin)->put('/configuracoes/whatsapp/regua', ['passos' => [['dias' => -2, 'ativo' => true], ['dias' => 5, 'ativo' => false]], 'hora' => '09:30', 'automatico' => true])->assertSessionHasNoErrors();
        $this->assertSame([['dias' => -2, 'ativo' => true, 'grupo' => null], ['dias' => 5, 'ativo' => false, 'grupo' => null]], Regua::passos($this->a->empresa->refresh()));
        $this->actingAs($this->a->admin)->put('/configuracoes/whatsapp/regua', ['passos' => [['dias' => 1, 'ativo' => true]], 'hora' => '23:00'])->assertSessionHasErrors('hora');
    }

    public function test_pagina_publica_da_cobranca(): void
    {
        $c = $this->cobranca();
        $link = Regua::link($c);
        Auth::logout();
        $this->get($link)->assertOk()->assertInertia(fn ($p) => $p->component('Cobrancas/Publica')->where('cobranca.a_pagar', 250)
            ->where('cobranca.primeiro_nome', 'Maria')->where('boleto', null)->has('cobranca.itens', 1));
        $this->get('/c/nao-existe')->assertNotFound();
        $this->get('/privacidade')->assertOk();
    }
}
