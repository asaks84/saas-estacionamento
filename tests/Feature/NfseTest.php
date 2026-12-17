<?php

namespace Tests\Feature;

use App\Models\Boleto;
use App\Models\Cliente;
use App\Models\Cobranca;
use App\Models\FormaPagamento;
use App\Models\Nfse;
use App\Models\OrdemServico;
use App\Models\TipoVeiculo;
use App\Models\Veiculo;
use App\Servicos\Baixa;
use App\Servicos\Cobrancas;
use App\Servicos\FormasPagamento;
use App\Servicos\Nfse\AssinaturaXml;
use App\Servicos\Nfse\ConfigNfse;
use App\Servicos\Nfse\Dps;
use App\Servicos\Nfse\Notas;
use App\Servicos\Ordens;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * NFS-e pelo Sistema Nacional, com a API simulada e um certificado de teste (gerado aqui, autoassinado): monta a
 * DPS, assina, envia, guarda a nota; rejeição, envio sem resposta + conferir, cancelamento e o certificado.
 */
class NfseTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '11222333000181';

    private object $a;

    private string $cert;

    private string $chave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00', 'America/Sao_Paulo'));   // competência = mês da emissão: 11/2026
        $this->a = $this->criarEmpresa('a');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        $this->a->empresa->update(['documento' => self::CNPJ, 'razao_social' => 'LOCAL ESTACIONAMENTO LTDA']);
        FormasPagamento::garantirPadrao();
        [$this->cert, $this->chave] = self::certificado('LOCAL ESTACIONAMENTO LTDA:'.self::CNPJ);
    }

    /** certificado de teste (autoassinado) com o CNPJ no nome, como o e-CNPJ */
    private static function certificado(string $cn): array
    {
        $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['countryName' => 'BR', 'organizationName' => 'ICP-Brasil', 'commonName' => $cn], $k, ['digest_alg' => 'sha256']);
        $x = openssl_csr_sign($csr, null, $k, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($x, $cert);
        openssl_pkey_export($k, $chave);

        return [$cert, $chave];
    }

    private function configurar(): void
    {
        ConfigNfse::gravar(['im' => '123456', 'serie' => '7']);
        ConfigNfse::gravarAliquotas('2026-11', '2.01', '17.62');
        Notas::guardarCertificado($this->cert, $this->chave);
    }

    /** mensalidade de um cliente (paga), sem nota */
    private function servico(?string $documento = '52998224725'): OrdemServico
    {
        $c = Cliente::create(['nome' => 'Maria da Silva', 'documento' => $documento, 'cidade' => 'Santos', 'cep' => '11010000', 'logradouro' => 'Rua XV de Novembro', 'numero' => '10', 'bairro' => 'Centro']);
        $o = Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade Diurno', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'competencia' => '2026-11', 'valor' => 180]);
        $o->update(['placa' => 'ABC1D23']);
        Baixa::receberNaHora([$o], FormaPagamento::where('tipo', 'pix')->value('id'));

        return $o->fresh();
    }

    private function emitir(OrdemServico|array $ordens, array $op = []): TestResponse
    {
        $ids = is_array($ordens) ? array_map(fn ($o) => $o->id, $ordens) : [$ordens->id];

        return $this->actingAs($this->a->admin)->postJson('/notas-fiscais/emitir', ['ordens' => $ids] + $op);
    }

    /** cobrança extra (novembro) com as contas em aberto do cliente e a tela de conferir dela */
    private function conferirCobranca(int $clienteId): TestResponse
    {
        $cob = Cobrancas::emitir(Cliente::find($clienteId), '2026-11', '2026-11-20', true);

        return $this->actingAs($this->a->admin)->get('/notas-fiscais/conferir?cobrancas='.$cob->id);
    }

    /** quem retém imposto tem a nota antes da cobrança: conferir pela aba Ordens de serviço (novembro) */
    private function conferirOrdens(int $clienteId): TestResponse
    {
        return $this->actingAs($this->a->admin)->get('/notas-fiscais/conferir?clientes='.$clienteId.'&de=2026-11-01&ate=2026-11-30');
    }

    private function nfseFalsa(string $chave = '35485002211222333000181000000000000126110000000001'): array
    {
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$chave.'"><nNFSe>42</nNFSe></infNFSe></NFSe>';

        return ['chaveAcesso' => $chave, 'nfseXmlGZipB64' => base64_encode(gzencode($xml)), 'dataHoraProcessamento' => '2026-11-19T21:00:00-03:00'];
    }

    public function test_falta_configurar_antes_de_emitir(): void
    {
        $p = $this->servico();
        $this->emitir($p)->assertStatus(422);
        $this->assertSame(0, Nfse::count());
    }

    public function test_emite_com_dps_assinada_e_guarda_a_nota(): void
    {
        $this->configurar();
        $p = $this->servico();
        $enviado = null;
        Http::fake(function (Request $r) use (&$enviado) {
            $this->assertSame('https://sefin.producaorestrita.nfse.gov.br/SefinNacional/nfse', $r->url());
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa(), 201);
        });

        $this->emitir($p)->assertJson(['situacao' => 'emitida']);

        $n = Nfse::first();
        $this->assertSame('emitida', $n->situacao);
        $this->assertSame('42', $n->numero_nfse);
        $this->assertSame('restrita', $n->ambiente);
        $this->assertSame('DPS'.'3548500'.'2'.self::CNPJ.'00007'.str_pad('1', 15, '0', STR_PAD_LEFT), $n->id_dps);
        $this->assertTrue(AssinaturaXml::confere($enviado, $this->cert));
        // o Sistema Nacional recusa sem a declaração UTF-8 (E1229)
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $enviado);
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $n->xml_dps);

        $x = new \SimpleXMLElement($enviado);
        $x->registerXPathNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $v = fn (string $c) => (string) ($x->xpath('//n:'.$c)[0] ?? '');
        $this->assertSame('2', $v('tpAmb'));
        $this->assertSame('11222333000181', $v('prest/n:CNPJ'));
        $this->assertSame('3', $v('opSimpNac'));
        $this->assertSame('1', $v('regApTribSN'));
        $this->assertSame('52998224725', $v('toma/n:CPF'));
        $this->assertSame('3548500', $v('cMun'));
        $this->assertSame('110101', $v('cTribNac'));
        $this->assertSame('180.00', $v('vServ'));
        $this->assertSame('17.62', $v('pTotTribSN'));
        $this->assertSame('004', $v('cTribMun'));
        $this->assertSame('106043000', $v('cNBS'));
        $this->assertSame('1', $v('tpRetISSQN'));
        $this->assertStringNotContainsString('<pAliq>', $enviado);   // Simples sem retenção não informa alíquota
        $this->assertStringContainsString('</tribMun><tribFed><piscofins><CST>00</CST><tpRetPisCofins>0</tpRetPisCofins></piscofins></tribFed><totTrib>', $enviado);
        $this->assertSame('2026-11', $n->competencia);
        $this->assertSame('2026-11-19', $v('dCompet'));   // competência = dia da emissão
        $this->assertSame('ABC1D23 - Mensalidade Diurno 11/2026 - R$ 180,00', $v('xDescServ'));

        // o mesmo recebimento não ganha segunda nota
        $this->emitir($p)->assertStatus(422);
        $this->assertSame(1, Nfse::count());
    }

    /** E0008: a hora da emissão sai com folga; na virada do mês, competência e alíquotas acompanham */
    public function test_hora_da_emissao_com_folga_inclusive_na_virada_do_mes(): void
    {
        $this->configurar();
        ConfigNfse::gravarAliquotas('2026-12', '3.50', '20.00');
        $enviado = '';
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa('3548500221122233300018100000000000012611000000000'.(Nfse::count() + 1)), 201);
        });
        foreach ([
            ['2026-11-19 12:00:00', '2026-11-19T11:58:00-03:00', '2026-11', '17.62'],
            ['2026-12-01 00:01:00', '2026-11-30T23:59:00-03:00', '2026-11', '17.62'],
            ['2026-12-01 00:02:00', '2026-12-01T00:00:00-03:00', '2026-12', '20.00'],
        ] as [$agora, $dhEmi, $mes, $tributos]) {
            $this->travelTo(Carbon::parse($agora, 'America/Sao_Paulo'));
            $this->emitir($this->servico(null))->assertJson(['situacao' => 'emitida']);
            $this->assertStringContainsString('<dhEmi>'.$dhEmi.'</dhEmi>', $enviado);
            $this->assertStringContainsString('<dCompet>'.substr($dhEmi, 0, 10).'</dCompet>', $enviado);
            $this->assertStringContainsString('<pTotTribSN>'.$tributos.'</pTotTribSN>', $enviado);
            $this->assertSame($mes, Nfse::orderByDesc('id')->first()->competencia);
        }
    }

    public function test_sem_aliquotas_do_mes_nao_emite(): void
    {
        $this->configurar();
        $p = $this->servico();
        $this->travel(13)->days();   // emissão em 02/12: competência 12/2026
        Http::fake();
        $this->emitir($p)->assertStatus(422)->assertJson(['mensagem' => 'Falta informar as alíquotas de 12/2026 (do e-mail da contabilidade), no alto da página Notas fiscais.']);
        Http::assertNothingSent();

        $this->actingAs($this->a->admin)->put('/notas-fiscais/aliquotas', ['competencia' => '2026-12', 'iss' => '6', 'tributos' => 'x'])->assertSessionHasErrors(['iss', 'tributos']);
        $this->actingAs($this->a->admin)->put('/notas-fiscais/aliquotas', ['competencia' => '2026-12', 'iss' => '2,5', 'tributos' => '17,5'])->assertSessionHas('sucesso');
        $this->assertSame(['iss' => '2.50', 'tributos' => '17.50'], ConfigNfse::aliquotas('2026-12'));
        $this->assertSame(['iss' => '2.01', 'tributos' => '17.62'], ConfigNfse::aliquotas('2026-11'));
    }

    public function test_iss_retido_pelo_tomador(): void
    {
        $this->configurar();
        $p = $this->servico('11444777000161');
        $enviado = null;
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa(), 201);
        });
        $this->emitir($p, ['retido' => true])->assertJson(['situacao' => 'emitida']);
        $this->assertStringContainsString('<tpRetISSQN>2</tpRetISSQN><pAliq>2.01</pAliq>', $enviado);
        $this->assertStringContainsString('<cMun>3548500</cMun>', $enviado);   // endereço do tomador no município
        $n = Nfse::first();
        $this->assertTrue($n->iss_retido);
        $this->assertSame('3.62', $n->valor_iss);   // 180 x 2,01%

        // o padrão vem do cadastro do cliente
        $p->cliente->update(['nf_tomador' => true, 'nf_iss_retido' => true]);
        $p2 = Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $p->cliente_id, 'descricao' => 'Mensalidade', 'data' => '2026-11-06', 'vencimento' => '2026-11-06', 'valor' => 180]);
        $this->conferirOrdens($p->cliente_id)->assertInertia(fn ($pg) => $pg->component('NotasFiscais/Conferir')->where('clientes.0.servicos.0.id', $p2->id)->where('clientes.0.retido', true)->where('clientes.0.pode_reter', true));

        // sem endereço completo no município: não deixa reter
        $p2->cliente->update(['cidade' => 'Campinas']);
        $this->emitir($p2, ['retido' => true])->assertStatus(422);
    }

    public function test_descricao_especificada_ou_nao_e_nota_sem_dados_do_cliente(): void
    {
        $this->configurar();
        $c = Cliente::create(['nome' => 'Empresa X', 'documento' => '11444777000161']);
        $ordens = [
            Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade Diurno', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'competencia' => '2026-11', 'valor' => 180]),
            Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia avulsa', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'valor' => 25]),
            Ordens::lancar(['tipo' => 'servico', 'cliente_id' => $c->id, 'descricao' => 'Lavagem simples', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'valor' => 40]),
        ];
        foreach ($ordens as $o) {
            $o->update(['placa' => 'ABC1D23']);
        }
        $v = Veiculo::create(['cliente_id' => $c->id, 'tipo_veiculo_id' => TipoVeiculo::value('id'), 'placa' => 'ABC1D23', 'marca' => 'VW', 'modelo' => 'POLO']);
        foreach ($ordens as $o) {
            $o->update(['veiculo_id' => $v->id]);
        }
        $lista = collect($ordens)->map->fresh();
        // carro fora do cadastro (o da esposa) lançado na conta do cliente: modelo digitado e placa da ordem
        $esposa = Ordens::lancar(['tipo' => 'servico', 'cliente_id' => $c->id, 'descricao' => 'Lavagem', 'data' => '2026-11-12', 'vencimento' => '2026-11-12', 'valor' => 40]);
        $esposa->update(['placa' => 'XYZ9A88', 'veiculo_descricao' => 'HB20']);
        $this->assertSame('12/11 - HB20 - XYZ9A88 - R$ 40,00', Dps::descricao(collect([$esposa->fresh()]), ConfigNfse::ler()));
        $esposa->update(['veiculo_descricao' => null, 'tipo_veiculo_id' => TipoVeiculo::value('id')]);
        $this->assertSame('12/11 - '.TipoVeiculo::value('nome').' - XYZ9A88 - R$ 40,00', Dps::descricao(collect([$esposa->fresh()]), ConfigNfse::ler()));
        $esposa->delete();

        $this->assertSame("POLO - ABC1D23 - Mensalidade Diurno 11/2026 - R$ 180,00\n05/11 - POLO - ABC1D23 - R$ 25,00\n05/11 - POLO - ABC1D23 - R$ 40,00", Dps::descricao($lista, ConfigNfse::ler()));
        ConfigNfse::gravar(['especificar_servicos' => true, 'descricao' => 'Serviço de estacionamento']);
        $this->assertSame("Serviço de estacionamento\nPOLO - ABC1D23 - Mensalidade Diurno 11/2026 - R$ 180,00\n05/11 - POLO - ABC1D23 - Estadia - R$ 25,00\n05/11 - POLO - ABC1D23 - Lavagem simples - R$ 40,00", Dps::descricao($lista, ConfigNfse::ler()));

        // sem os dados do cliente na nota (mesmo tendo CNPJ)
        $enviado = null;
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa(), 201);
        });
        $this->emitir($ordens, ['identificar' => false])->assertJson(['situacao' => 'emitida']);
        $this->assertStringNotContainsString('<toma>', $enviado);
        $this->assertSame('245.00', Nfse::first()->valor);   // uma nota com os três serviços
        $n = Nfse::first();
        $this->assertFalse($n->tomador_identificado);
        $this->assertSame($c->id, $n->cliente_id);
        // padrão do cadastro: tudo desligado (sem dados do tomador)
        $p2 = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia', 'data' => '2026-11-06', 'vencimento' => '2026-11-06', 'valor' => 20]);
        $this->conferirCobranca($c->id)->assertInertia(fn ($pg) => $pg->where('clientes.0.servicos.0.id', $p2->id)->where('clientes.0.identificar', false)->where('clientes.0.retido', false));
        // ISS retido sem os dados do cliente na nota: não pode
        $this->emitir($p2, ['identificar' => false, 'retido' => true])->assertStatus(422);
    }

    public function test_tributacao_federal_de_outro_regime_com_retencao_na_configuracao(): void
    {
        $this->configurar();
        $adm = $this->actingAs($this->a->admin);
        $base = ['municipio_ibge' => '3548500', 'op_simples' => '1', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0', 'c_trib_nac' => '110101', 'c_trib_mun' => '004',
            'c_nbs' => '106043000', 'serie' => '7', 'descricao' => 'Estacionamento', 'pis_cofins_cst' => '01', 'tp_ret_pis_cofins' => '3'];
        $adm->put('/configuracoes/nfse', $base)->assertSessionHasErrors(['p_aliq_pis', 'p_aliq_cofins', 'p_ret_csll']);
        $adm->put('/configuracoes/nfse', $base + ['p_aliq_pis' => '0,65', 'p_aliq_cofins' => '3', 'p_ret_csll' => '1', 'p_ret_irrf' => '1,5'])->assertSessionHas('sucesso');   // aceita vírgula
        $this->assertSame(6.15, ConfigNfse::retencaoFederal(ConfigNfse::ler()));

        $p = $this->servico('11444777000161');   // R$ 180
        $enviado = null;
        $k = 0;
        Http::fake(function (Request $r) use (&$enviado, &$k) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa('3548500221122233300018100000000000012611000000000'.++$k), 201);
        });
        // o cliente retém: precisa dos dados dele na nota
        $this->emitir($p, ['identificar' => false, 'retem_federal' => true])->assertStatus(422);
        $this->emitir($p, ['retem_federal' => true])->assertJson(['situacao' => 'emitida']);
        $this->assertStringContainsString('<tribFed><piscofins><CST>01</CST><vBCPisCofins>180.00</vBCPisCofins><pAliqPis>0.65</pAliqPis><pAliqCofins>3.00</pAliqCofins>'
            .'<vPis>1.17</vPis><vCofins>5.40</vCofins><tpRetPisCofins>3</tpRetPisCofins></piscofins><vRetIRRF>2.70</vRetIRRF><vRetCSLL>8.37</vRetCSLL></tribFed>', $enviado);
        $n = Nfse::where('situacao', 'emitida')->first();
        $this->assertSame(['3', true, false, '11.07'], [$n->ret_federal, $n->ret_irrf, $n->ret_cp, $n->valor_ret_federal]);

        // padrão do cadastro do cliente; cliente que não retém: só CST, sem retenção
        $p->cliente->update(['nf_tomador' => true, 'nf_retem_federal' => true]);
        $p2 = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $p->cliente_id, 'descricao' => 'Estadia', 'data' => '2026-11-06', 'vencimento' => '2026-11-06', 'valor' => 20]);
        $this->conferirOrdens($p->cliente_id)->assertInertia(fn ($pg) => $pg->where('clientes.0.servicos.0.id', $p2->id)->where('clientes.0.federal', true));
        $this->emitir($p2)->assertJson(['situacao' => 'emitida']);
        $this->assertStringContainsString('<tpRetPisCofins>0</tpRetPisCofins></piscofins></tribFed>', $enviado);
    }

    public function test_ibs_cbs_sim_guarda_os_codigos_mas_nao_emite_ainda(): void
    {
        $this->configurar();
        $base = ['municipio_ibge' => '3548500', 'op_simples' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0', 'c_trib_nac' => '110101', 'c_trib_mun' => '004',
            'c_nbs' => '106043000', 'serie' => '7', 'descricao' => 'Estacionamento', 'pis_cofins_cst' => '00', 'tp_ret_pis_cofins' => '0', 'ibs_cbs' => true];
        $this->actingAs($this->a->admin)->put('/configuracoes/nfse', $base)->assertSessionHasErrors(['ibs_cbs_cst', 'ibs_cbs_class']);
        $this->actingAs($this->a->admin)->put('/configuracoes/nfse', $base + ['ibs_cbs_cst' => '000', 'ibs_cbs_class' => '000001'])->assertSessionHas('sucesso');
        $p = $this->servico();
        Http::fake();
        $this->emitir($p)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_lista_de_cobrancas_do_mes_conferir_e_avulsos(): void
    {
        $this->configurar();
        $adm = $this->actingAs($this->a->admin);
        $pago = $this->servico();                                    // Maria: mensalidade 05/11 paga, sem cobrança
        $c = Cliente::create(['nome' => 'Ana Empresa', 'documento' => '11444777000161']);
        $aberta = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia', 'data' => '2026-10-25', 'vencimento' => '2026-10-25', 'valor' => 30]);
        $velha = Ordens::lancar(['tipo' => 'servico', 'cliente_id' => $c->id, 'descricao' => 'Lavagem', 'data' => '2026-09-10', 'vencimento' => '2026-09-10', 'valor' => 50]);
        $outubro = Cobrancas::emitir($c, '2026-10', '2026-10-30');
        // novembro leva o saldo de outubro (que fica "levada") e soma a estadia nova; o crédito é ajuste, não entra
        $nova = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'valor' => 40]);
        Ordens::lancar(['tipo' => 'credito', 'cliente_id' => $c->id, 'descricao' => 'Crédito', 'data' => '2026-11-01', 'valor' => 10]);
        $novembro = Cobrancas::emitir($c, '2026-11', '2026-11-20');
        $this->assertSame('levada', $outubro->fresh()->situacao);
        // cancelada e de outro mês não entram
        $b = Cliente::create(['nome' => 'Bruno']);
        Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $b->id, 'descricao' => 'Estadia', 'data' => '2026-11-02', 'vencimento' => '2026-11-02', 'valor' => 25]);
        Cobrancas::cancelar(Cobrancas::emitir($b, '2026-11', '2026-11-10'), 'errada');
        Cobrancas::emitir($b, '2026-12', '2026-12-10');
        $sem = Ordens::lancar(['tipo' => 'estadia', 'descricao' => 'Estadia avulsa', 'data' => '2026-11-10', 'vencimento' => '2026-11-10', 'valor' => 15]);
        $sem->update(['placa' => 'XYZ9A88']);

        // padrão: cobranças vencendo no mês atual, com o valor dos serviços sem nota
        $adm->get('/notas-fiscais')->assertInertia(fn ($pg) => $pg->where('aba', 'cobrancas')->where('filtros.mes', '2026-11')->has('cobrancas', 1)
            ->where('cobrancas.0.id', $novembro->id)->where('cobrancas.0.qtd', 3)->where('cobrancas.0.valor', 120)->where('cobrancas.0.total', 110));
        $adm->get('/notas-fiscais?mes=2026-10')->assertInertia(fn ($pg) => $pg->has('cobrancas', 0));          // outubro foi levada
        $adm->get('/notas-fiscais?mes=2026-12')->assertInertia(fn ($pg) => $pg->has('cobrancas', 1)->where('cobrancas.0.nome', 'BRUNO'));

        // conferir: os serviços sem nota da cobrança, saldo anterior incluído; cobrança de outra empresa ou nenhuma volta
        $adm->get('/notas-fiscais/conferir?cobrancas='.$novembro->id.'&mes=2026-11')->assertInertia(fn ($pg) => $pg->where('filtros.mes', '2026-11')
            ->where('cobrancas', [$novembro->numero])->has('clientes', 1)->has('clientes.0.servicos', 3)->where('clientes.0.servicos.0.id', $velha->id));
        $adm->get('/notas-fiscais/conferir?cobrancas=999999')->assertRedirect('/notas-fiscais');
        $adm->get('/cobrancas/'.$novembro->id)->assertInertia(fn ($pg) => $pg->where('sem_nota', 3));

        // emitir serviço em aberto (antes do pagamento) e rejeição devolve os serviços
        Http::fakeSequence()->push(['erros' => [['codigo' => 'E1', 'descricao' => 'Recusada.']]], 400)->push($this->nfseFalsa(), 201)
            ->push($this->nfseFalsa('35485002211222333000181000000000000126110000000010'), 201)
            ->push($this->nfseFalsa('35485002211222333000181000000000000126110000000009'), 201);
        $this->emitir($aberta)->assertJson(['situacao' => 'rejeitada']);
        $this->assertNull($aberta->fresh()->nfse_id);
        $this->emitir($aberta)->assertJson(['situacao' => 'emitida']);
        $this->assertNotNull($aberta->fresh()->nfse_id);
        $this->emitir($aberta)->assertStatus(422);                    // já tem nota
        $this->emitir([$pago, $velha])->assertStatus(422)->assertJson(['mensagem' => 'Uma nota é de um cliente só.']);
        $adm->get('/notas-fiscais')->assertInertia(fn ($pg) => $pg->where('cobrancas.0.qtd', 2)->where('cobrancas.0.valor', 90));   // o que já tem nota sai
        $this->emitir([$velha, $nova])->assertJson(['situacao' => 'emitida']);
        $adm->get('/notas-fiscais')->assertInertia(fn ($pg) => $pg->has('cobrancas', 0)->where('comNota', 1));
        $adm->get('/notas-fiscais/conferir?cobrancas='.$novembro->id)->assertRedirect('/notas-fiscais?mes=2026-11');
        $adm->get('/cobrancas/'.$novembro->id)->assertInertia(fn ($pg) => $pg->where('sem_nota', 0));

        // avulsos: pela OS, pela placa; sem cadastro com tomador digitado
        $adm->get('/notas-fiscais?aba=avulsos&q='.$pago->numero)->assertInertia(fn ($pg) => $pg->has('avulsos', 1)->where('avulsos.0.id', $pago->id));
        $adm->get('/notas-fiscais?aba=avulsos&q=xyz9a88')->assertInertia(fn ($pg) => $pg->has('avulsos', 1)->where('avulsos.0.cliente', null));
        $this->emitir($sem, ['avulso_documento' => '529.982.247-25', 'avulso_nome' => ''])->assertStatus(422);
        $this->emitir($sem, ['avulso_documento' => '529.982.247-25', 'avulso_nome' => 'João Balcão'])->assertJson(['situacao' => 'emitida']);
        $enviado = gzdecode(base64_decode(Http::recorded()->last()[0]['dpsXmlGZipB64']));
        $this->assertStringContainsString('<toma><CPF>52998224725</CPF><xNome>João Balcão</xNome></toma>', $enviado);
    }

    public function test_aba_ordens_de_servico_por_periodo_e_total_da_competencia(): void
    {
        $this->configurar();
        $adm = $this->actingAs($this->a->admin);
        $maria = $this->servico();                                   // 05/11, R$ 180, paga, sem cobrança
        $c = Cliente::create(['nome' => 'Ana Empresa', 'documento' => '11444777000161']);
        $o1 = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia', 'data' => '2026-11-03', 'vencimento' => '2026-11-03', 'valor' => 30]);
        $o2 = Ordens::lancar(['tipo' => 'servico', 'cliente_id' => $c->id, 'descricao' => 'Lavagem', 'data' => '2026-11-12', 'vencimento' => '2026-11-12', 'valor' => 50]);
        $outubro = Ordens::lancar(['tipo' => 'estadia', 'cliente_id' => $c->id, 'descricao' => 'Estadia', 'data' => '2026-10-28', 'vencimento' => '2026-10-28', 'valor' => 20]);
        Ordens::lancar(['tipo' => 'credito', 'cliente_id' => $c->id, 'descricao' => 'Crédito', 'data' => '2026-11-04', 'valor' => 10]);   // ajuste: fora
        Ordens::lancar(['tipo' => 'estadia', 'descricao' => 'Estadia avulsa', 'data' => '2026-11-10', 'vencimento' => '2026-11-10', 'valor' => 15]);   // sem cadastro: fora

        // padrão: o mês atual, um cliente por linha
        $adm->get('/notas-fiscais?aba=ordens')->assertInertia(fn ($pg) => $pg->where('filtros.de', '2026-11-01')->where('filtros.ate', '2026-11-30')->has('clientes', 2)
            ->where('clientes.0.nome', 'ANA EMPRESA')->where('clientes.0.qtd', 2)->where('clientes.0.valor', 80)->where('clientes.0.primeira', '2026-11-03')->where('clientes.0.ultima', '2026-11-12')
            ->where('clientes.1.id', $maria->cliente_id)->where('clientes.1.valor', 180));
        // período escolhido (e invertido, troca)
        $adm->get('/notas-fiscais?aba=ordens&de=2026-11-10&ate=2026-10-01')->assertInertia(fn ($pg) => $pg->where('filtros.de', '2026-10-01')->where('filtros.ate', '2026-11-10')
            ->has('clientes', 2)->where('clientes.0.qtd', 2)->where('clientes.0.valor', 50));

        // conferir pelos clientes marcados: só os serviços do período
        $adm->get('/notas-fiscais/conferir?clientes='.$c->id.'&de=2026-10-01&ate=2026-11-05')->assertInertia(fn ($pg) => $pg->component('NotasFiscais/Conferir')
            ->where('origem', 'ordens')->where('filtros.de', '2026-10-01')->has('clientes', 1)->has('clientes.0.servicos', 2)
            ->where('clientes.0.servicos.0.id', $outubro->id)->where('clientes.0.servicos.1.id', $o1->id));
        $adm->get('/notas-fiscais/conferir?clientes=&de=2026-11-01&ate=2026-11-30')->assertRedirect('/notas-fiscais?aba=ordens&de=2026-11-01&ate=2026-11-30');
        $adm->get('/notas-fiscais/conferir?clientes='.$c->id.'&de=2026-12-01&ate=2026-12-31')->assertRedirect('/notas-fiscais?aba=ordens&de=2026-12-01&ate=2026-12-31');

        // total da competência: só emitidas de produção; as de teste à parte, canceladas fora
        Http::fake(['*' => Http::sequence()->push($this->nfseFalsa(), 201)->push($this->nfseFalsa('35485002211222333000181000000000000126110000000010'), 201)]);
        $this->emitir([$o1, $o2])->assertJson(['situacao' => 'emitida']);   // em testes (restrita)
        $adm->get('/notas-fiscais')->assertInertia(fn ($pg) => $pg->where('resumo.competencia', '2026-11')->where('resumo.qtd', 0)->where('resumo.testes_qtd', 1)->where('resumo.testes_valor', 80));
        ConfigNfse::integracao()->update(['ambiente' => 'producao']);
        $this->emitir($maria)->assertJson(['situacao' => 'emitida']);
        $adm->get('/notas-fiscais')->assertInertia(fn ($pg) => $pg->where('resumo.qtd', 1)->where('resumo.valor', 180));
        $adm->get('/notas-fiscais?competencia=2026-10')->assertInertia(fn ($pg) => $pg->where('resumo.competencia', '2026-10')->where('resumo.qtd', 0)->where('resumo.testes_qtd', 0));
        $adm->get('/notas-fiscais?aba=ordens')->assertInertia(fn ($pg) => $pg->has('clientes', 0));   // o que entrou em nota sai da lista
    }

    /** DANFSe montado do XML guardado (a API de DANFSe do ADN foi suspensa pela NT 008 em 03/08/2026) */
    public function test_danfse_sai_do_xml_da_nota(): void
    {
        $this->configurar();
        $o = $this->servico();
        $chave = '35485002211222333000181000000000000126110000000001';
        Http::fake(function (Request $r) use ($chave) {
            // NFS-e como o Sistema Nacional devolve: campos do infNFSe (nomes da NT 008) e a DPS enviada dentro
            $dps = preg_replace('/^<\?xml[^>]*>\s*/', '', gzdecode(base64_decode($r['dpsXmlGZipB64'])));
            $xml = '<NFSe xmlns="'.Dps::NS.'" versao="1.01"><infNFSe Id="NFS'.$chave.'"><xLocEmi>Santos</xLocEmi><xLocPrestacao>Santos</xLocPrestacao>'
                .'<nNFSe>42</nNFSe><cLocIncid>3548500</cLocIncid><xLocIncid>Santos</xLocIncid><xTribNac>Estacionamento de veículos</xTribNac><ambGer>2</ambGer>'
                .'<cStat>100</cStat><dhProc>2026-11-19T21:00:05-03:00</dhProc><emit><CNPJ>'.self::CNPJ.'</CNPJ><xNome>LOCAL ESTACIONAMENTO LTDA</xNome>'
                .'<enderNac><xLgr>RUA A</xLgr><nro>1</nro><xBairro>CENTRO</xBairro><cMun>3548500</cMun><UF>SP</UF><CEP>11010000</CEP></enderNac></emit>'
                .'<valores><vBC>180.00</vBC><pAliqAplic>2.01</pAliqAplic><vISSQN>3.62</vISSQN><vTotalRet>0.00</vTotalRet><vLiq>180.00</vLiq></valores>'
                .$dps.'</infNFSe></NFSe>';

            return Http::response(['chaveAcesso' => $chave, 'nfseXmlGZipB64' => base64_encode(gzencode($xml)), 'dataHoraProcessamento' => '2026-11-19T21:00:05-03:00'], 201);
        });
        $this->emitir($o)->assertJson(['situacao' => 'emitida']);
        $n = Nfse::firstOrFail();

        // nada de ADN: a página sai do XML guardado
        Http::fake(fn () => throw new ConnectionException('não deveria chamar a Receita'));
        $this->actingAs($this->a->admin)->get("/notas-fiscais/{$n->id}/pdf")->assertOk()->assertInertia(fn ($p) => $p->component('NotasFiscais/Danfse')
            ->where('danfse.nfse.chave', $chave)->where('danfse.nfse.numero', '42')->where('danfse.nfse.emissao_nfse', '2026-11-19T21:00:05-03:00')
            ->where('danfse.nfse.emitente', 'Prestador')->where('danfse.nfse.situacao', 'NFS-e Gerada')->where('danfse.nfse.finalidade', 'NFS-e regular')
            ->where('danfse.sem_validade', true)->where('danfse.cancelada', false)
            ->where('danfse.cabecalho.municipio', 'Santos / SP')->where('danfse.cabecalho.tipo_ambiente', 'Produção restrita')
            ->where('danfse.prestador.nome', 'LOCAL ESTACIONAMENTO LTDA')->where('danfse.prestador.documento', '11.222.333/0001-81')
            ->where('danfse.prestador.ibge_cep', '3548500 / 11.010-000')
            ->where('danfse.tomador.nome', 'MARIA DA SILVA')->where('danfse.tomador.municipio', 'Santos / SP')->where('danfse.tomador.endereco', fn ($e) => mb_strtoupper($e) === 'RUA XV DE NOVEMBRO, 10, CENTRO')
            ->where('danfse.destinatario', null)->where('danfse.intermediario', null)
            ->where('danfse.servico.local', 'Santos / SP / BR')->where('danfse.servico.descricao_codigo', 'Estacionamento de veículos')
            ->where('danfse.municipal.aliquota', 2.01)->where('danfse.municipal.issqn', 3.62)->where('danfse.municipal.incidencia', 'Santos / SP / BR')
            ->where('danfse.total.servico', 180)->where('danfse.total.liquido_ibscbs', 180)->where('danfse.ibscbs.exclusoes', null)
            ->where('danfse.tributos.simples', fn ($v) => $v > 0));

        // nota cancelada sai com a marca d'água
        $n->update(['situacao' => 'cancelada']);
        $this->get("/notas-fiscais/{$n->id}/pdf")->assertInertia(fn ($p) => $p->where('danfse.cancelada', true));
    }

    public function test_aba_notas_filtra_por_periodo(): void
    {
        $nova = function (int $n, string $situacao, string $criado, ?string $emitida) {
            $x = Nfse::create(['ambiente' => 'producao', 'serie' => '7', 'numero_dps' => $n, 'id_dps' => 'DPS'.$n, 'valor' => 10, 'descricao' => 'X',
                'xml_dps' => '<x/>', 'situacao' => $situacao, 'emitida_em' => $emitida, 'competencia' => '2026-11']);
            Nfse::whereKey($x->id)->update(['criado_em' => $criado]);

            return $x->id;
        };
        $a = $nova(1, 'emitida', '2026-11-09 23:59:50', '2026-11-10 00:00:00');   // vale a da emissão
        $b = $nova(2, 'rejeitada', '2026-11-12 23:59:59', null);                  // sem emissão: a da tentativa
        $c = $nova(3, 'emitida', '2026-11-13 00:00:00', '2026-11-13 00:00:00');
        $ids = fn (string $q) => collect($this->actingAs($this->a->admin)->get('/notas-fiscais?aba=notas'.$q)->assertOk()->viewData('page')['props']['notas']['data'])->pluck('id')->all();

        $this->assertSame([$c, $b, $a], $ids(''));                                       // em branco: todas
        $this->assertSame([$b, $a], $ids('&de=2026-11-10&ate=2026-11-12'));              // inclusive nas pontas
        $this->assertSame([$b, $a], $ids('&de=2026-11-12&ate=2026-11-10'));              // invertido, troca
        $this->assertSame([$c, $b], $ids('&de=2026-11-11'));
        $this->assertSame([$a], $ids('&ate=2026-11-11'));
        $this->assertSame([$c, $b, $a], $ids('&de=2026-02-31&ate=abc'));                 // inválida: ignora
        $this->assertSame([], $ids('&de=2026-12-01'));
    }

    public function test_cadastro_do_cliente_guarda_as_opcoes_de_nota(): void
    {
        $c = Cliente::create(['nome' => 'Cliente Novo', 'documento' => '11444777000161', 'dia_vencimento' => 10]);
        $this->assertFalse($c->fresh()->nf_tomador);   // tudo desligado por padrão
        $dados = ['nome' => 'Cliente Novo', 'documento' => '11.444.777/0001-61', 'dia_vencimento' => 10];
        $this->actingAs($this->a->admin)->put("/clientes/{$c->id}", $dados + ['nf_tomador' => true, 'nf_iss_retido' => true, 'nf_retem_federal' => true])->assertSessionHas('sucesso');
        $this->assertSame([true, true, true], [$c->fresh()->nf_tomador, $c->fresh()->nf_iss_retido, $c->fresh()->nf_retem_federal]);
        // sem dados do tomador não há retenção
        $this->actingAs($this->a->admin)->put("/clientes/{$c->id}", $dados + ['nf_tomador' => false, 'nf_iss_retido' => true])->assertSessionHas('sucesso');
        $this->assertSame([false, false, false], [$c->fresh()->nf_tomador, $c->fresh()->nf_iss_retido, $c->fresh()->nf_retem_federal]);
        // tela que não mostra as opções não mexe nelas
        $c->update(['nf_tomador' => true]);
        $this->actingAs($this->a->admin)->put("/clientes/{$c->id}", $dados)->assertSessionHas('sucesso');
        $this->assertTrue($c->fresh()->nf_tomador);
        $this->actingAs($this->a->admin)->get("/clientes/{$c->id}/editar")->assertInertia(fn ($pg) => $pg->where('cliente.nf_tomador', true));
    }

    public function test_nome_fantasia_e_dados_de_nota_diferentes_do_cadastro(): void
    {
        $c = Cliente::create(['nome' => 'j silva comercio ltda', 'documento' => '11444777000161', 'dia_vencimento' => 10, 'bairro' => 'gonzaga']);
        $this->assertSame(['J SILVA COMERCIO LTDA', 'GONZAGA'], [$c->nome, $c->bairro]);   // nome e endereço sempre em maiúsculas, venha de onde vier
        $dados = ['nome' => 'J Silva Comercio Ltda', 'documento' => '11.444.777/0001-61', 'dia_vencimento' => 10, 'nome_fantasia' => 'Padaria Pão Quente'];
        $adm = $this->actingAs($this->a->admin);
        // "mesmo do cadastro" desmarcado pede CPF/CNPJ válido e nome
        $adm->put("/clientes/{$c->id}", $dados + ['nf_tomador' => true, 'nf_outro' => true, 'nf_documento' => '111.111.111-11', 'nf_nome' => ''])
            ->assertSessionHasErrors(['nf_documento', 'nf_nome']);
        $adm->put("/clientes/{$c->id}", $dados + ['nf_tomador' => true, 'nf_iss_retido' => true, 'nf_outro' => true, 'nf_documento' => '529.982.247-25', 'nf_nome' => 'João Filho'])
            ->assertSessionHas('sucesso');
        $c->refresh();
        $this->assertSame(['PADARIA PÃO QUENTE', '52998224725', 'JOÃO FILHO', false], [$c->nome_fantasia, $c->nf_documento, $c->nf_nome, $c->nf_iss_retido]);   // outro tomador: sem ISS retido
        $adm->get("/clientes/{$c->id}/editar")->assertInertia(fn ($pg) => $pg->where('cliente.nf_documento', '529.982.247-25')->where('cliente.nome_fantasia', 'PADARIA PÃO QUENTE'));

        // o nome fantasia entra nas buscas
        $adm->get('/clientes?q=quente')->assertInertia(fn ($pg) => $pg->has('clientes.data', 1)->where('clientes.data.0.nome_fantasia', 'PADARIA PÃO QUENTE'));
        $this->assertSame($c->id, $adm->getJson('/busca/clientes?q=padaria')->json('0.id'));

        // a nota sai no outro nome, sem o endereço do cliente; a nota continua sendo do cliente
        $this->configurar();
        $o = Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'competencia' => '2026-11', 'valor' => 180]);
        $this->conferirCobranca($c->id)->assertInertia(fn ($pg) => $pg->where('clientes.0.nf_documento', '529.982.247-25')->where('clientes.0.nf_nome', 'JOÃO FILHO')
            ->where('clientes.0.identificar', true)->where('clientes.0.retido', false));
        $enviado = null;
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa(), 201);
        });
        $this->emitir($o, ['identificar' => true, 'avulso_documento' => '529.982.247-25', 'avulso_nome' => 'JOÃO FILHO'])->assertJson(['situacao' => 'emitida']);
        $this->assertStringContainsString('<toma><CPF>52998224725</CPF><xNome>JOÃO FILHO</xNome></toma>', $enviado);
        $n = Nfse::first();
        $this->assertSame([$c->id, '52998224725', 'JOÃO FILHO'], [$n->cliente_id, $n->tomador_documento, $n->tomador_nome]);
        $adm->get('/notas-fiscais?aba=notas')->assertInertia(fn ($pg) => $pg->where('notas.data.0.tomador', 'JOÃO FILHO')->where('notas.data.0.cliente', 'J SILVA COMERCIO LTDA'));

        // marcar "mesmo do cadastro" apaga os outros dados; CPF não tem nome fantasia
        $adm->put("/clientes/{$c->id}", $dados + ['nf_tomador' => true, 'nf_outro' => false, 'nf_documento' => '529.982.247-25', 'nf_nome' => 'X'])->assertSessionHas('sucesso');
        $this->assertSame([null, null], [$c->fresh()->nf_documento, $c->fresh()->nf_nome]);
        $adm->put("/clientes/{$c->id}", ['documento' => '529.982.247-25'] + $dados)->assertSessionHas('sucesso');
        $this->assertNull($c->fresh()->nome_fantasia);
    }

    /**
     * Compara a DPS montada aqui com a de uma nota real emitida pelo Emissor Nacional (mesmo caso: tomador CNPJ em
     * Santos, ISS retido a 2,01%, Simples): mesmos elementos, na mesma ordem (tirando os opcionais que o Emissor manda
     * a mais: fone, email e IM). O XML real fica só na memória do teste: os dados são reproduzidos aqui, sem a nota.
     */
    public function test_dps_tem_a_mesma_estrutura_da_nota_real_do_emissor(): void
    {
        $this->configurar();
        $c = Cliente::create(['nome' => 'TOMADOR TESTE', 'documento' => '11444777000161', 'cidade' => 'Santos', 'cep' => '11013203', 'logradouro' => 'SAO FRANCISCO', 'numero' => '276', 'bairro' => 'CENTRO']);
        $o = Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'competencia' => '2026-11', 'valor' => 640]);
        $montar = fn (string $amb, string $dia) => Dps::montar($c, collect([$o]), $this->a->empresa->fresh(), ConfigNfse::ler(), $amb, 2, ['iss' => '2.01', 'tributos' => '17.62'], ['retido' => true], \Illuminate\Support\Carbon::parse($dia.' 12:00', 'America/Sao_Paulo'));
        $dps = $montar('producao', '2026-11-30');   // produção antes da virada da NT 009: leiaute antigo
        $caminhos = function (string $xml): array {
            $d = new \DOMDocument;
            $d->loadXML($xml);
            $r = [];
            $andar = function (\DOMElement $e, string $p) use (&$andar, &$r) {
                $r[] = $p.$e->localName;
                foreach ($e->childNodes as $f) {
                    if ($f instanceof \DOMElement) {
                        $andar($f, $p.$e->localName.'/');
                    }
                }
            };
            $andar($d->documentElement, '');

            return $r;
        };
        // estrutura da DPS da nota real (infDPS), sem fone/email/IM, que são opcionais
        $real = ['DPS', 'DPS/infDPS', 'DPS/infDPS/tpAmb', 'DPS/infDPS/dhEmi', 'DPS/infDPS/verAplic', 'DPS/infDPS/serie', 'DPS/infDPS/nDPS', 'DPS/infDPS/dCompet',
            'DPS/infDPS/tpEmit', 'DPS/infDPS/cLocEmi', 'DPS/infDPS/prest', 'DPS/infDPS/prest/CNPJ', 'DPS/infDPS/prest/regTrib', 'DPS/infDPS/prest/regTrib/opSimpNac',
            'DPS/infDPS/prest/regTrib/regApTribSN', 'DPS/infDPS/prest/regTrib/regEspTrib', 'DPS/infDPS/toma', 'DPS/infDPS/toma/CNPJ', 'DPS/infDPS/toma/xNome',
            'DPS/infDPS/toma/end', 'DPS/infDPS/toma/end/endNac', 'DPS/infDPS/toma/end/endNac/cMun', 'DPS/infDPS/toma/end/endNac/CEP', 'DPS/infDPS/toma/end/xLgr',
            'DPS/infDPS/toma/end/nro', 'DPS/infDPS/toma/end/xBairro', 'DPS/infDPS/serv', 'DPS/infDPS/serv/locPrest', 'DPS/infDPS/serv/locPrest/cLocPrestacao',
            'DPS/infDPS/serv/cServ', 'DPS/infDPS/serv/cServ/cTribNac', 'DPS/infDPS/serv/cServ/cTribMun', 'DPS/infDPS/serv/cServ/xDescServ', 'DPS/infDPS/serv/cServ/cNBS',
            'DPS/infDPS/valores', 'DPS/infDPS/valores/vServPrest', 'DPS/infDPS/valores/vServPrest/vServ', 'DPS/infDPS/valores/trib', 'DPS/infDPS/valores/trib/tribMun',
            'DPS/infDPS/valores/trib/tribMun/tribISSQN', 'DPS/infDPS/valores/trib/tribMun/tpRetISSQN', 'DPS/infDPS/valores/trib/tribMun/pAliq',
            'DPS/infDPS/valores/trib/tribFed', 'DPS/infDPS/valores/trib/tribFed/piscofins', 'DPS/infDPS/valores/trib/tribFed/piscofins/CST',
            'DPS/infDPS/valores/trib/tribFed/piscofins/tpRetPisCofins', 'DPS/infDPS/valores/trib/totTrib', 'DPS/infDPS/valores/trib/totTrib/pTotTribSN'];
        $this->assertSame($real, $caminhos($dps['xml']));
        $this->assertStringContainsString('<tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>2</tpRetISSQN><pAliq>2.01</pAliq></tribMun>', $dps['xml']);

        // a produção (endereços 1.01) continua no leiaute antigo, antes e depois de 07/12 (E1235 com finNFSe em 16/12/2026)
        foreach (['2026-12-01', '2026-12-07', '2026-12-16'] as $dia) {
            $this->assertSame($real, $caminhos($montar('producao', $dia)['xml']), $dia);
        }

        // NT 009 (só na produção restrita): finNFSe depois do tpEmit e xDescServ no fim do cServ
        $nt009 = $real;
        array_splice($nt009, array_search('DPS/infDPS/cLocEmi', $nt009), 0, ['DPS/infDPS/finNFSe']);
        $nt009 = array_values(array_diff($nt009, ['DPS/infDPS/serv/cServ/xDescServ']));
        array_splice($nt009, array_search('DPS/infDPS/serv/cServ/cNBS', $nt009) + 1, 0, ['DPS/infDPS/serv/cServ/xDescServ']);
        foreach ([['restrita', '2026-11-24'], ['restrita', '2026-12-16']] as [$amb, $dia]) {
            $x = $montar($amb, $dia)['xml'];
            $this->assertSame($nt009, $caminhos($x), "$amb $dia");
            $this->assertStringContainsString('<tpEmit>1</tpEmit><finNFSe>0</finNFSe><cLocEmi>', $x);
        }
    }

    public function test_cidade_de_fora_da_lista_pelo_cep(): void
    {
        $this->configurar();
        $c = Cliente::create(['nome' => 'EMPRESA DE CAMPINAS', 'documento' => '11444777000161', 'cidade' => 'Campinas', 'cep' => '13010000', 'logradouro' => 'RUA X', 'numero' => '1', 'bairro' => 'CENTRO']);
        $o = Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade', 'data' => '2026-11-05', 'vencimento' => '2026-11-05', 'competencia' => '2026-11', 'valor' => 100]);
        $consultas = 0;
        Http::fake(function (Request $r) use (&$consultas) {
            if (str_contains($r->url(), 'viacep.com.br')) {
                $consultas++;

                return Http::response(['ibge' => str_contains($r->url(), '13010000') ? '3509502' : '3550308']);
            }

            return Http::response($this->nfseFalsa(), 201);
        });
        $this->emitir($o)->assertJson(['situacao' => 'emitida']);
        $dps = Http::recorded()->first(fn ($x) => str_contains($x[0]->url(), 'SefinNacional'))[0];
        $this->assertStringContainsString('<endNac><cMun>3509502</cMun><CEP>13010000</CEP></endNac>', gzdecode(base64_decode($dps['dpsXmlGZipB64'])));
        $this->assertSame(['3509502', '13010000'], [$c->fresh()->cidade_ibge, $c->fresh()->cidade_ibge_cep]);
        // já guardado: não consulta de novo; CEP mudou: consulta
        $this->assertSame('3509502', Dps::municipioDoCliente($c->fresh()));
        $this->assertSame(1, $consultas);
        $c->update(['cep' => '01001000']);
        $this->assertSame('3550308', Dps::municipioDoCliente($c->fresh()));
        $this->assertSame(2, $consultas);
    }

    public function test_configuracao_aceita_codigo_como_o_emissor_mostra(): void
    {
        $this->actingAs($this->a->admin)->put('/configuracoes/nfse', [
            'municipio_ibge' => '3548500', 'op_simples' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0',
            'c_trib_nac' => '11.01.01', 'c_trib_mun' => '11.01.01.004', 'c_nbs' => '1.0604.30.00', 'serie' => '7', 'descricao' => 'Estacionamento',
            'pis_cofins_cst' => '00', 'tp_ret_pis_cofins' => '0',
        ])->assertSessionHas('sucesso');
        $c = ConfigNfse::ler();
        $this->assertSame(['110101', '004', '106043000'], [$c['c_trib_nac'], $c['c_trib_mun'], $c['c_nbs']]);

        // código complementar em branco (o ambiente de testes recusou o 004: E0314): fica em branco e a DPS vai sem cTribMun
        $this->actingAs($this->a->admin)->put('/configuracoes/nfse', [
            'municipio_ibge' => '3548500', 'op_simples' => '3', 'reg_ap_trib_sn' => '1', 'reg_esp_trib' => '0',
            'c_trib_nac' => '11.01.01', 'c_trib_mun' => '', 'c_nbs' => '106043000', 'serie' => '7',
            'pis_cofins_cst' => '00', 'tp_ret_pis_cofins' => '0',
        ])->assertSessionHas('sucesso');
        $c = ConfigNfse::ler();
        $this->assertSame('', (string) $c['c_trib_mun']);
        $this->assertNotContains('código complementar municipal', ConfigNfse::faltando());
        $o = Ordens::lancar(['tipo' => 'servico', 'descricao' => 'Estacionamento', 'data' => '2026-11-05', 'valor' => 50]);
        $x = Dps::montar(null, collect([$o]), $this->a->empresa->fresh(), $c, 'restrita', 1, ['iss' => '2.01', 'tributos' => '6.00'])['xml'];
        $this->assertStringContainsString('<cServ><cTribNac>110101</cTribNac><cNBS>106043000</cNBS><xDescServ>', $x);
    }

    public function test_regime_hibrido_e_consumidor_sem_cpf(): void
    {
        $this->configurar();
        ConfigNfse::gravar(['reg_ap_trib_sn' => '2']);
        $p = $this->servico(null);
        $enviado = null;
        Http::fake(function (Request $r) use (&$enviado) {
            $enviado = gzdecode(base64_decode($r['dpsXmlGZipB64']));

            return Http::response($this->nfseFalsa(), 201);
        });
        Notas::emitir([$p]);
        $this->assertStringContainsString('<regApTribSN>2</regApTribSN>', $enviado);
        $this->assertStringNotContainsString('<toma>', $enviado);
    }

    public function test_rejeitada_guarda_o_motivo_e_deixa_emitir_de_novo(): void
    {
        $this->configurar();
        $p = $this->servico();
        Http::fakeSequence()->push(['erros' => [['codigo' => 'E0312', 'descricao' => 'Código de tributação nacional inexistente.']]], 400)->push($this->nfseFalsa(), 201);

        $this->emitir($p)->assertJson(['situacao' => 'rejeitada']);
        $n = Nfse::first();
        $this->assertSame('rejeitada', $n->situacao);
        $this->assertSame('E0312: Código de tributação nacional inexistente.', $n->mensagem);

        // corrigiu e emitiu de novo: outro número de DPS
        $this->emitir($p)->assertJson(['situacao' => 'emitida']);
        $this->assertSame([1, 2], Nfse::orderBy('id')->pluck('numero_dps')->all());
    }

    public function test_sem_resposta_fica_enviando_e_conferir_acha_a_nota(): void
    {
        $this->configurar();
        $p = $this->servico();
        $caiu = true;
        Http::fake(function (Request $r) use (&$caiu) {
            if ($caiu) {
                throw new ConnectionException('timeout');
            }

            return str_contains($r->url(), '/dps/')
                ? Http::response(['chaveAcesso' => '35485002211222333000181000000000000126110000000001'], 200)
                : Http::response(['nfseXmlGZipB64' => $this->nfseFalsa()['nfseXmlGZipB64']], 200);
        });
        $this->emitir($p)->assertJson(['situacao' => 'enviando']);
        $n = Nfse::first();
        $this->assertSame('enviando', $n->situacao);

        $caiu = false;
        $this->actingAs($this->a->admin)->post("/notas-fiscais/{$n->id}/conferir")->assertSessionHas('sucesso');
        $this->assertSame('emitida', $n->fresh()->situacao);
        $this->assertSame('42', $n->fresh()->numero_nfse);
    }

    public function test_cancela_com_evento_assinado(): void
    {
        $this->configurar();
        $p = $this->servico();
        Http::fake(['*/SefinNacional/nfse' => Http::response($this->nfseFalsa(), 201)]);
        $n = Notas::emitir([$p]);

        $evento = null;
        Http::fake(function (Request $r) use (&$evento) {
            $this->assertStringEndsWith('/nfse/'.'35485002211222333000181000000000000126110000000001/eventos', $r->url());
            $evento = gzdecode(base64_decode($r['pedidoRegistroEventoXmlGZipB64']));

            return Http::response(['eventoXmlGZipB64' => 'x'], 201);
        });
        $this->actingAs($this->a->admin)->post("/notas-fiscais/{$n->id}/cancelar", ['motivo' => 'curto', 'codigo' => 1])->assertSessionHasErrors('motivo');
        $this->actingAs($this->a->admin)->post("/notas-fiscais/{$n->id}/cancelar", ['motivo' => 'Cliente pagou em duplicidade', 'codigo' => 1])->assertSessionHas('sucesso');
        $this->assertSame('cancelada', $n->fresh()->situacao);
        $this->assertTrue(AssinaturaXml::confere($evento, $this->cert, 'infPedReg'));
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $evento);
        // DPS antiga guardada sem a declaração ganha a declaração no reenvio
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>'."\n<DPS", AssinaturaXml::comDeclaracao('<DPS/>'));
        $this->assertStringContainsString('<CNPJAutor>11222333000181</CNPJAutor>', $evento);
        $this->assertStringContainsString('Id="PRE35485002211222333000181000000000000126110000000001101101"', $evento);
        // cancelada: o serviço volta a ficar sem nota
        $this->assertNull($p->fresh()->nfse_id);
    }

    public function test_certificado_precisa_ser_do_cnpj_e_a_chave_dele(): void
    {
        [$outro, $outraChave] = self::certificado('OUTRA EMPRESA:99888777000166');
        $adm = $this->actingAs($this->a->admin);
        $adm->post('/configuracoes/nfse/certificado', ['certificado' => $outro, 'chave' => $outraChave])->assertSessionHasErrors('certificado');
        $adm->post('/configuracoes/nfse/certificado', ['certificado' => $this->cert, 'chave' => $outraChave])->assertSessionHasErrors('certificado');
        $adm->post('/configuracoes/nfse/certificado', ['certificado' => $this->cert, 'chave' => $this->chave])->assertSessionHas('sucesso');
        $i = ConfigNfse::integracao();
        $this->assertSame('restrita', $i->ambiente);
        // guardado criptografado: o texto do certificado não aparece no banco
        $this->assertStringNotContainsString('BEGIN', (string) \DB::table('integracoes')->where('tipo', 'nfse')->value('credenciais'));
        // operador sem a permissão não vê nada
        $this->actingAs($this->a->operador)->get('/notas-fiscais')->assertForbidden();
        $this->actingAs($this->a->admin)->get('/configuracoes/nfse')->assertInertia(fn ($pg) => $pg->component('Configuracoes/Nfse')->where('certificado.validade', Carbon::createFromTimestamp(openssl_x509_parse($this->cert)['validTo_time_t'], config('app.timezone'))->format('d/m/Y')));
    }

    /** cliente com CNPJ em Santos que retém ISS, com uma mensalidade de R$ 180 em aberto (vence 25/11) */
    private function clienteQueRetem(): OrdemServico
    {
        $c = Cliente::create(['nome' => 'Padaria Pão Quente', 'documento' => '11444777000161', 'cidade' => 'Santos', 'cep' => '11010000', 'logradouro' => 'Rua XV de Novembro',
            'numero' => '10', 'bairro' => 'Centro', 'dia_vencimento' => 25, 'nf_tomador' => true, 'nf_iss_retido' => true]);

        return Ordens::lancar(['tipo' => 'mensalidade', 'cliente_id' => $c->id, 'descricao' => 'Mensalidade Diurno', 'data' => '2026-11-05', 'vencimento' => '2026-11-25', 'competencia' => '2026-11', 'valor' => 180]);
    }

    /** Sistema Nacional simulado: cada nota com uma chave nova (nº 42, 43...); cancelamento aceito */
    private function simularSefin(): void
    {
        $k = 0;
        Http::fake(function (Request $r) use (&$k) {
            return str_ends_with($r->url(), '/eventos') ? Http::response(['eventoXmlGZipB64' => 'x'], 201)
                : Http::response($this->nfseFalsa('3548500221122233300018100000000000012611000000000'.++$k), 201);
        });
    }

    private function cancelarNota(Nfse $n): void
    {
        $this->actingAs($this->a->admin)->post("/notas-fiscais/{$n->id}/cancelar", ['motivo' => 'Nota emitida com valor errado', 'codigo' => 1])->assertSessionHas('sucesso');
    }

    /** quem retém imposto: a cobrança só sai depois da nota, já com o imposto retido descontado */
    public function test_imposto_retido_vira_credito_e_a_cobranca_sai_depois_da_nota(): void
    {
        $this->configurar();
        $o = $this->clienteQueRetem();
        $c = $o->cliente;

        // sem a nota: a cobrança é recusada e a emissão em lote mostra o cliente desmarcado
        try {
            Cobrancas::emitir($c, '2026-11');
            $this->fail('Emitiu a cobrança sem a nota.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('tem Imposto Retido no Tomador na nota fiscal: emita a nota antes da cobrança', collect($e->errors())->flatten()->first());
        }
        $linha = Cobrancas::previa('2026-11')->firstWhere('cliente_id', $c->id);
        $this->assertSame([1, false], [$linha['falta_nota'], $linha['marcar']]);

        // nota com ISS retido (180 x 2,01% = 3,62): crédito na conta do cliente
        $this->simularSefin();
        $this->emitir($o, ['retido' => true])->assertJson(['situacao' => 'emitida', 'retencao' => 3.62, 'refazer' => []]);
        $n = Nfse::first();
        $credito = OrdemServico::where('retencao_nfse_id', $n->id)->first();
        $this->assertSame(['credito', '3.62', 'aberta', 'Imposto Retido no Tomador · NFS-e 42 (teste)'], [$credito->tipo, $credito->valor, $credito->situacao, $credito->descricao]);
        $this->assertSame(0, Cobrancas::previa('2026-11')->firstWhere('cliente_id', $c->id)['falta_nota']);

        // agora a cobrança sai, com o desconto
        $cob = Cobrancas::emitir($c, '2026-11');
        $this->assertSame('176.38', $cob->total);
        $this->assertSame($cob->id, $credito->fresh()->cobranca_id);

        // nota cancelada: o crédito é cancelado e a cobrança pede para ser refeita
        $b = Boleto::create(['cobranca_id' => $cob->id, 'cliente_id' => $c->id, 'seu_numero' => 'X-1', 'valor' => 176.38, 'vencimento' => '2026-11-25', 'situacao' => 'a_receber']);
        $this->cancelarNota($n);
        $this->assertSame('cancelada', $credito->fresh()->situacao);
        $this->assertSame(0, OrdemServico::where('tipo', 'debito')->count());
        $this->actingAs($this->a->admin)->get("/cobrancas/{$cob->id}")->assertInertia(fn ($pg) => $pg->where('retencao.entrar', [])->where('retencao.sair.0.valor', 3.62)->where('retencao.pode_refazer', true));
        // sem a nota nova não refaz, e o boleto fica como está
        $this->actingAs($this->a->admin)->post("/cobrancas/{$cob->id}/refazer")->assertSessionHasErrors('cobranca');
        $this->assertSame(['a_receber', 'aberta'], [$b->fresh()->situacao, $cob->fresh()->situacao]);

        // nota nova (correta): o crédito novo entra, o cancelado sai
        $this->emitir($o, ['retido' => true])->assertJson(['situacao' => 'emitida', 'refazer' => [['id' => $cob->id, 'pode' => true]]]);
        $this->actingAs($this->a->admin)->post("/cobrancas/{$cob->id}/refazer")->assertSessionHas('sucesso');
        $nova = Cobranca::where('situacao', 'aberta')->sole();
        $this->assertSame(['176.38', '2026-11-25'], [$nova->total, $nova->vencimento->toDateString()]);
        $this->assertSame(['cancelada', 'cancelado'], [$cob->fresh()->situacao, $b->fresh()->situacao]);
        $this->assertSame(1, $nova->itens()->where('tipo', 'credito')->count());
        // não refaz duas vezes
        $this->actingAs($this->a->admin)->post("/cobrancas/{$nova->id}/refazer")->assertSessionHasErrors('cobranca');
    }

    /** nota emitida depois da cobrança (com boleto): a cobrança é refeita, o boleto cancelado e o novo fica para gerar */
    public function test_nota_depois_da_cobranca_refaz_a_cobranca_e_cancela_o_boleto(): void
    {
        $this->configurar();
        $o = $this->clienteQueRetem();
        $c = $o->cliente;
        $c->update(['nf_iss_retido' => false]);   // cobrança emitida antes de marcar a retenção no cadastro
        $cob = Cobrancas::emitir($c, '2026-11');
        $cob->update(['desconto' => 10, 'desconto_motivo' => 'Negociado']);
        $b = Boleto::create(['cobranca_id' => $cob->id, 'cliente_id' => $c->id, 'seu_numero' => 'X-1', 'valor' => 170, 'vencimento' => '2026-11-25', 'situacao' => 'a_receber']);

        $this->simularSefin();
        $this->emitir($o, ['retido' => true])->assertJson(['situacao' => 'emitida', 'retencao' => 3.62, 'refazer' => [['id' => $cob->id, 'numero' => $cob->numero, 'pode' => true]]]);
        $this->actingAs($this->a->admin)->get("/cobrancas/{$cob->id}")->assertInertia(fn ($pg) => $pg->where('retencao.entrar.0.valor', 3.62)->where('retencao.pode_refazer', true));
        $this->actingAs($this->a->operador)->post("/cobrancas/{$cob->id}/refazer")->assertForbidden();

        $this->actingAs($this->a->admin)->post("/cobrancas/{$cob->id}/refazer")->assertSessionHas('sucesso');
        $this->assertSame('cancelado', $b->fresh()->situacao);
        $this->assertSame('cancelada', $cob->fresh()->situacao);
        $nova = Cobranca::where('situacao', 'aberta')->sole();
        $this->assertSame(['176.38', '2026-11-25', '10.00'], [$nova->total, $nova->vencimento->toDateString(), $nova->desconto]);
        $this->assertSame(0, Boleto::where('cobranca_id', $nova->id)->count());   // o boleto novo quem gera é a pessoa
        $this->assertSame($nova->id, OrdemServico::where('tipo', 'credito')->value('cobranca_id'));
        $this->assertSame($nova->id, $o->fresh()->cobranca_id);
    }

    /** com pagamento na cobrança não dá para refazer: o crédito entra na próxima; nota cancelada depois do desconto usado vira débito */
    public function test_desconto_ja_usado_e_nota_cancelada_vira_debito(): void
    {
        $this->configurar();
        $p = $this->servico('11444777000161');   // mensalidade já paga
        $this->simularSefin();
        $this->emitir($p, ['retido' => true])->assertJson(['situacao' => 'emitida', 'retencao' => 3.62]);
        $credito = OrdemServico::where('tipo', 'credito')->sole();
        $credito->update(['situacao' => 'paga', 'pago_em' => now()]);   // usado num pagamento

        $this->cancelarNota(Nfse::first());
        $this->assertSame('paga', $credito->fresh()->situacao);   // dinheiro não se desfaz
        $debito = OrdemServico::where('tipo', 'debito')->sole();
        $this->assertSame(['3.62', 'aberta', Nfse::first()->id], [$debito->valor, $debito->situacao, $debito->retencao_nfse_id]);

        // nota sem retenção: nada na conta
        $p2 = $this->servico();
        $this->emitir($p2)->assertJson(['situacao' => 'emitida'])->assertJsonMissing(['retencao' => 3.62]);
        $this->assertSame(1, OrdemServico::where('tipo', 'credito')->count());
    }

    /** Resultado: o Imposto Retido no Tomador abate a receita numa linha própria (não é desconto dado nem "outras receitas") */
    public function test_resultado_mostra_o_imposto_retido_no_tomador(): void
    {
        $this->configurar();
        $o = $this->clienteQueRetem();
        $this->simularSefin();
        $this->emitir($o, ['retido' => true])->assertJson(['situacao' => 'emitida', 'retencao' => 3.62]);
        $linha = fn (array $r, string $id) => collect($r['receitas'])->firstWhere('id', $id)['valor'] ?? null;

        $ref = \App\Servicos\Resultado::mes('2026-11');
        $this->assertSame([-3.62, null, 176.38], [$linha($ref, 'retido_tomador'), $linha($ref, 'descontos'), $ref['total_receitas']]);

        // caixa: o cliente paga R$ 176,38 e o crédito é usado no pagamento
        \App\Servicos\Baixa::receber($o->cliente, ['ordens' => [$o->id], 'valor' => 176.38, 'forma_pagamento_id' => FormaPagamento::where('tipo', 'pix')->value('id')]);
        $caixa = \App\Servicos\Resultado::mes('2026-11', 'caixa');
        $this->assertSame([-3.62, null, 176.38], [$linha($caixa, 'retido_tomador'), $linha($caixa, 'descontos'), $caixa['total_receitas']]);
        $this->assertSame(0.0, (float) collect($caixa['receitas'])->filter(fn ($l) => str_contains($l['nome'], 'Outras'))->sum('valor'));
    }
}
