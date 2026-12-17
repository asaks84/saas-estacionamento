<?php

use App\Http\Controllers\AnotacaoController;
use App\Http\Controllers\AparelhoController;
use App\Http\Controllers\AtividadeController;
use App\Http\Controllers\AtualizacaoController;
use App\Http\Controllers\AtualizarPublicoController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\AvisoController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BoletoController;
use App\Http\Controllers\CadastroPublicoController;
use App\Http\Controllers\CaixaController;
use App\Http\Controllers\CartaoController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CobrancaController;
use App\Http\Controllers\CobrancaPublicaController;
use App\Http\Controllers\ContaController;
use App\Http\Controllers\ContratoController;
use App\Http\Controllers\ContratoServicoController;
use App\Http\Controllers\DespesaController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\ExtratoController;
use App\Http\Controllers\FormaPagamentoController;
use App\Http\Controllers\FornecedorController;
use App\Http\Controllers\FuncionarioController;
use App\Http\Controllers\ImpressaoController;
use App\Http\Controllers\IncidenteController;
use App\Http\Controllers\InicioController;
use App\Http\Controllers\InterController;
use App\Http\Controllers\MensagemController;
use App\Http\Controllers\MensalidadeController;
use App\Http\Controllers\MensalistasController;
use App\Http\Controllers\NfseController;
use App\Http\Controllers\NivelController;
use App\Http\Controllers\OrdemController;
use App\Http\Controllers\PagadorController;
use App\Http\Controllers\PendenteController;
use App\Http\Controllers\PlanoContaController;
use App\Http\Controllers\PrivacidadeController;
use App\Http\Controllers\RecorrenteController;
use App\Http\Controllers\RelatorioController;
use App\Http\Controllers\ResultadoController;
use App\Http\Controllers\ServicoController;
use App\Http\Controllers\TipoVeiculoController;
use App\Http\Controllers\UnidadeController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VeiculoController;
use App\Http\Controllers\WhatsAppController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// Toda rota declara a permissão que exige ("permissao:<chave>", ou "permissao:livre" para
// qualquer usuário logado) ou que é pública ("publica"). Rota sem isso é bloqueada.
// Rotas de cada módulo de ramo ficam em app/Modulos/<Nome>/rotas.php (ex.: pátio, convênios e tarifas
// no Estacionamento), com a mesma regra.

Route::middleware(['publica', 'guest'])->group(function () {
    Route::get('/login', [LoginController::class, 'formulario'])->name('login');
    Route::post('/login', [LoginController::class, 'entrar'])->middleware('throttle:login');
});

// cadastro público de mensalista (QR Code no balcão)
Route::middleware('publica')->group(function () {
    Route::get('/cadastro', [CadastroPublicoController::class, 'inicio']);
    Route::get('/cadastro/{codigo}', [CadastroPublicoController::class, 'formulario']);
    Route::post('/cadastro/{codigo}', [CadastroPublicoController::class, 'enviar'])->middleware('throttle:10,60');
    Route::get('/cadastro/{codigo}/enviado', [CadastroPublicoController::class, 'enviado']);
    // atualização cadastral do cliente (link individual, confirmação pela placa)
    Route::get('/atualizar/{token}', [AtualizarPublicoController::class, 'mostrar'])->middleware('throttle:60,1');
    Route::post('/atualizar/{token}/placa', [AtualizarPublicoController::class, 'placa'])->middleware('throttle:20,10');
    Route::post('/atualizar/{token}', [AtualizarPublicoController::class, 'enviar'])->middleware('throttle:10,60');
    // página pública da cobrança (link dos avisos do WhatsApp) e política de privacidade
    Route::get('/c/{token}', CobrancaPublicaController::class)->middleware('throttle:60,1');
    // PDV: app separado (React próprio), fala com o servidor só pela API (routes/api.php)
    Route::get('/pdv/{tela?}', fn () => view('pdv'))->where('tela', '.*')->middleware('publica');
    Route::get('/privacidade', PrivacidadeController::class);
    // webhook da Meta (WhatsApp): sem sessão de usuário; a Meta não manda o token de formulário
    Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verificar']);
    Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receber'])->middleware('throttle:600,1');
});

Route::middleware('auth')->group(function () {
    // dia a dia: qualquer usuário logado
    Route::middleware('permissao:livre')->group(function () {
        Route::get('/', InicioController::class);
        Route::post('/anotacoes', [AnotacaoController::class, 'store']);
        Route::put('/anotacoes/{anotacao}', [AnotacaoController::class, 'update']);
        Route::post('/anotacoes/{anotacao}/alternar', [AnotacaoController::class, 'alternar']);
        Route::delete('/anotacoes/{anotacao}', [AnotacaoController::class, 'destroy']);
        Route::post('/sair', [LoginController::class, 'sair']);
        Route::get('/sessao/ping', [LoginController::class, 'ping']);
        Route::get('/busca/clientes', [ClienteController::class, 'buscar']);

        Route::get('/clientes', [ClienteController::class, 'index']);
        Route::get('/clientes/mensalistas', [MensalistasController::class, 'index'])->middleware('permissao:rel_mensalistas');
        Route::get('/clientes/novo', [ClienteController::class, 'create']);
        Route::post('/clientes', [ClienteController::class, 'store']);
        Route::get('/clientes/{cliente}', [ClienteController::class, 'show']);
        Route::get('/clientes/{cliente}/editar', [ClienteController::class, 'edit']);
        Route::put('/clientes/{cliente}', [ClienteController::class, 'update']);

        Route::get('/clientes/{cliente}/veiculos/novo', [VeiculoController::class, 'create']);
        Route::post('/clientes/{cliente}/veiculos', [VeiculoController::class, 'store']);
        Route::get('/veiculos/{veiculo}/editar', [VeiculoController::class, 'edit']);
        Route::put('/veiculos/{veiculo}', [VeiculoController::class, 'update']);

        Route::post('/veiculos/{veiculo}/mensalidade', [ContratoController::class, 'store']);
        Route::post('/mensalidades/{contrato}/encerrar', [ContratoController::class, 'encerrar']);
        Route::post('/mensalidades/{contrato}/desfazer-encerramento', [ContratoController::class, 'desfazerEncerramento']);
        Route::post('/mensalidades/{contrato}/pausar', [ContratoController::class, 'pausar']);
        Route::delete('/pausas/{pausa}', [ContratoController::class, 'removerPausa']);
        Route::post('/pausas/{pausa}/voltar', [ContratoController::class, 'voltar']);

        Route::delete('/pagadores/{pagador}', [PagadorController::class, 'destroy']);

        // dinheiro do dia a dia: receber, lançar, gerar mensalidades, emitir e imprimir cobranças
        Route::get('/clientes/{cliente}/extrato', [ClienteController::class, 'extrato']);
        Route::get('/clientes/{cliente}/receber', [ContaController::class, 'receber']);
        Route::post('/clientes/{cliente}/receber', [ContaController::class, 'confirmarRecebimento']);
        Route::get('/clientes/{cliente}/lancar', [OrdemController::class, 'create']);
        Route::post('/clientes/{cliente}/lancar', [OrdemController::class, 'store']); // débito/crédito conferem "alterar contas"
        Route::post('/clientes/{cliente}/cobrancas', [CobrancaController::class, 'emitir']);
        Route::get('/ordens', [OrdemController::class, 'index']);

        Route::get('/mensalidades/gerar', [MensalidadeController::class, 'gerar']);
        Route::post('/mensalidades/gerar', [MensalidadeController::class, 'confirmarGeracao']);
        Route::get('/mensalidades/{contrato}/primeira-cobranca', [MensalidadeController::class, 'primeira']);
        Route::post('/mensalidades/{contrato}/primeira-cobranca', [MensalidadeController::class, 'confirmarPrimeira']);

        Route::get('/cobrancas', [CobrancaController::class, 'index']);
        Route::get('/avisos', [AvisoController::class, 'index']);
        Route::post('/avisos/enviar-todos', [AvisoController::class, 'enviarTodos']);
        Route::post('/avisos/{aviso}/manual', [AvisoController::class, 'manual']);
        Route::post('/avisos/{aviso}/enviar', [AvisoController::class, 'enviar']);
        Route::post('/avisos/{aviso}/dispensar', [AvisoController::class, 'dispensar']);
        Route::post('/avisos/{aviso}/atraso', [AvisoController::class, 'atraso']);
        Route::get('/cobrancas/gerar', [CobrancaController::class, 'gerar']);
        Route::post('/cobrancas/gerar', [CobrancaController::class, 'emitirLote']);
        Route::get('/cobrancas/impressao', [CobrancaController::class, 'impressao']);
        Route::get('/cobrancas/imprimir', [CobrancaController::class, 'imprimir']);
        Route::get('/cobrancas/{cobranca}', [CobrancaController::class, 'show']);
        Route::post('/cobrancas/{cobranca}/boleto', [BoletoController::class, 'emitir']);
        Route::post('/boletos/{boleto}/atualizar', [BoletoController::class, 'atualizar']);
        Route::get('/boletos/{boleto}/pdf', [BoletoController::class, 'pdf']);

    });

    Route::middleware('permissao:contas_editar')->group(function () {
        Route::put('/ordens/{ordem}', [OrdemController::class, 'update']);
        Route::post('/ordens/{ordem}/cancelar', [OrdemController::class, 'cancelar']);
        Route::post('/pagamentos/{pagamento}/estornar', [ContaController::class, 'estornar']);
        Route::post('/clientes/{cliente}/estornos', [ContaController::class, 'estornoCliente']);
        Route::post('/estornos/{estorno}/desfazer', [ContaController::class, 'desfazerEstorno']);
        Route::post('/cobrancas/{cobranca}/cancelar', [CobrancaController::class, 'cancelar']);
        Route::post('/cobrancas/{cobranca}/refazer', [CobrancaController::class, 'refazer']); // imposto retido na nota
        Route::post('/boletos/{boleto}/cancelar', [BoletoController::class, 'cancelar']);
    });

    Route::middleware('permissao:contas_aberto')->group(function () {
        Route::get('/contas/abertas', [ContaController::class, 'abertas']);
    });

    Route::middleware('permissao:resultado')->group(function () {
        Route::get('/resultado', [ResultadoController::class, 'mes']);
        Route::get('/resultado/fluxo', [ResultadoController::class, 'fluxo']);
        Route::get('/resultado/caixas', [CaixaController::class, 'index']);
        Route::post('/resultado/retiradas', [CaixaController::class, 'retirada']);
        Route::post('/resultado/retiradas/{movimento}/cancelar', [CaixaController::class, 'cancelarRetirada']);
    });
    Route::middleware('permissao:faturamento')->group(function () {
        Route::get('/relatorios/recebimentos', [RelatorioController::class, 'recebimentos']);
    });

    Route::middleware('permissao:extrato')->group(function () {
        Route::get('/extrato', [ExtratoController::class, 'index']);
        Route::post('/extrato', [ExtratoController::class, 'enviar']);
        Route::post('/extrato/inter', [ExtratoController::class, 'inter']);
        Route::get('/extrato/conferir/{token}', [ExtratoController::class, 'conferir']);
        Route::post('/extrato/confirmar', [ExtratoController::class, 'confirmar']);
        Route::post('/extrato/saidas/ignorar', [ExtratoController::class, 'ignorarSaida']);
        Route::get('/extrato/resultado/{token}', [ExtratoController::class, 'resultado']);
        Route::get('/extrato/cliente/{cliente}', [ExtratoController::class, 'cliente']);
    });

    Route::middleware('permissao:mensalidade_valor')->group(function () {
        Route::post('/mensalidades/{contrato}/reajustar', [ContratoController::class, 'reajustar']);
        Route::put('/clientes/{cliente}/desconto-pontualidade', [ClienteController::class, 'descontoPontualidade']);
    });

    Route::middleware('permissao:excluir_cadastro')->group(function () {
        Route::post('/clientes/{cliente}/remover', [ClienteController::class, 'desativar']);
        Route::post('/clientes/{cliente}/reativar', [ClienteController::class, 'reativar']);
        // LGPD: atender o pedido do cliente (ver ou levar os dados; ser apagado)
        Route::get('/clientes/{cliente}/dados-pessoais', [ClienteController::class, 'dadosPessoais']);
        Route::post('/clientes/{cliente}/anonimizar', [ClienteController::class, 'anonimizar']);
        Route::post('/veiculos/{veiculo}/remover', [VeiculoController::class, 'desativar']);
        Route::post('/veiculos/{veiculo}/reativar', [VeiculoController::class, 'reativar']);
    });

    Route::middleware('permissao:aprovar')->group(function () {
        Route::get('/pendentes', [PendenteController::class, 'index']);
        Route::get('/pendentes/{pendente}', [PendenteController::class, 'show']);
        Route::post('/pendentes/{pendente}/aprovar', [PendenteController::class, 'aprovar']);
        Route::post('/pendentes/{pendente}/recusar', [PendenteController::class, 'recusar']);
        Route::get('/atualizacao-cadastral', [AtualizacaoController::class, 'index']);
        Route::post('/atualizacao-cadastral/gerar', [AtualizacaoController::class, 'gerar']);
        Route::post('/atualizacao-cadastral/enviado', [AtualizacaoController::class, 'enviado']);
        Route::get('/atualizacao-cadastral/cartoes', [AtualizacaoController::class, 'cartoes']);
        Route::get('/atualizacao-cadastral/{atualizacao}', [AtualizacaoController::class, 'show']);
        Route::post('/atualizacao-cadastral/{atualizacao}/aprovar', [AtualizacaoController::class, 'aprovar']);
        Route::post('/atualizacao-cadastral/{atualizacao}/recusar', [AtualizacaoController::class, 'recusar']);
    });

    Route::middleware('permissao:contas_pagar')->group(function () {
        Route::get('/pagar', [DespesaController::class, 'index']);
        Route::get('/pagar/nova', [DespesaController::class, 'create']);
        Route::post('/pagar', [DespesaController::class, 'store']);
        Route::post('/pagar/ler', [DespesaController::class, 'ler']);
        Route::get('/pagar/cartoes', [CartaoController::class, 'index']);
        Route::post('/pagar/cartoes', [CartaoController::class, 'store']);
        Route::put('/pagar/cartoes/{cartao}', [CartaoController::class, 'update']);
        Route::post('/pagar/cartoes/importar', [CartaoController::class, 'importar']);
        Route::get('/pagar/faturas/{fatura}', [CartaoController::class, 'fatura']);
        Route::put('/pagar/faturas/{fatura}', [CartaoController::class, 'classificar']);
        Route::post('/pagar/faturas/{fatura}/desfazer', [CartaoController::class, 'desfazer']);
        Route::get('/pagar/faturas/{fatura}/arquivo', [CartaoController::class, 'arquivo']);
        Route::get('/pagar/fixas', [RecorrenteController::class, 'index']);
        Route::post('/pagar/fixas', [RecorrenteController::class, 'store']);
        Route::put('/pagar/fixas/{recorrente}', [RecorrenteController::class, 'update']);
        Route::get('/pagar/{despesa}/editar', [DespesaController::class, 'edit']);
        Route::put('/pagar/{despesa}', [DespesaController::class, 'update']);
        Route::post('/pagar/{despesa}/pagar', [DespesaController::class, 'pagar']);
        Route::post('/pagar/{despesa}/desfazer', [DespesaController::class, 'desfazer']);
        Route::post('/pagar/{despesa}/cancelar', [DespesaController::class, 'cancelar']);
        Route::get('/pagar/{despesa}/comprovante', [DespesaController::class, 'comprovante']);
        Route::get('/pagar/{despesa}/comprovante-pagamento', [DespesaController::class, 'comprovantePagamento']);
        Route::get('/fornecedores', [FornecedorController::class, 'index']);
        Route::post('/fornecedores', [FornecedorController::class, 'store']);
        Route::put('/fornecedores/{fornecedor}', [FornecedorController::class, 'update']);
        Route::get('/funcionarios', [FuncionarioController::class, 'index']);
        Route::post('/funcionarios', [FuncionarioController::class, 'store']);
        Route::get('/funcionarios/recibos', [FuncionarioController::class, 'recibos']);
        Route::post('/funcionarios/recibos/ler', [FuncionarioController::class, 'lerRecibos']);
        Route::post('/funcionarios/recibos', [FuncionarioController::class, 'importarRecibos']);
        Route::get('/funcionarios/diarias', [FuncionarioController::class, 'diarias']);
        Route::post('/funcionarios/diarias', [FuncionarioController::class, 'lancarDiarias']);
        Route::post('/funcionarios/diarias/pagar', [FuncionarioController::class, 'pagarDiarias']);
        Route::delete('/funcionarios/diarias/{diaria}', [FuncionarioController::class, 'removerDiaria']);
        Route::put('/funcionarios/{funcionario}', [FuncionarioController::class, 'update']);
    });

    // contratos de serviço fixo: cada data marcada gera uma ordem; a cobrança de cada ordem sai à parte
    Route::middleware('permissao:contratos_servico')->group(function () {
        Route::get('/contratos-servico', [ContratoServicoController::class, 'index']);
        Route::get('/contratos-servico/novo', [ContratoServicoController::class, 'create']);
        Route::post('/contratos-servico', [ContratoServicoController::class, 'store']);
        Route::get('/contratos-servico/{contrato}', [ContratoServicoController::class, 'show']);
        Route::put('/contratos-servico/{contrato}', [ContratoServicoController::class, 'update']);
        Route::post('/contratos-servico/{contrato}/reajustar', [ContratoServicoController::class, 'reajustar']);
        Route::post('/contratos-servico/{contrato}/datas', [ContratoServicoController::class, 'marcar']);
        Route::post('/contratos-servico/{contrato}/ordens/{ordem}/cobranca', [ContratoServicoController::class, 'cobranca']);
        Route::post('/contratos-servico/{contrato}/ordens/{ordem}/cancelar', [ContratoServicoController::class, 'cancelar']);
    });

    Route::middleware('permissao:configuracoes')->group(function () {
        Route::get('/empresa', [EmpresaController::class, 'edit']);
        Route::put('/empresa', [EmpresaController::class, 'update']);
        Route::put('/empresa/config', [EmpresaController::class, 'config']);
        Route::post('/empresa/link-cadastro', [EmpresaController::class, 'gerarLink']);
        Route::put('/empresa/cobranca', [EmpresaController::class, 'cobranca']);
        Route::put('/empresa/privacidade', [EmpresaController::class, 'privacidade']);

        Route::get('/configuracoes/pagamentos', [FormaPagamentoController::class, 'index']);
        Route::get('/configuracoes/inter', [InterController::class, 'index']);
        Route::post('/configuracoes/inter/credenciais', [InterController::class, 'credenciais']);
        Route::post('/configuracoes/inter/testar', [InterController::class, 'testar']);
        Route::post('/configuracoes/inter/desligar', [InterController::class, 'desligar']);
        Route::post('/configuracoes/inter/pix', [InterController::class, 'pix']);
        Route::post('/configuracoes/inter/testar-pix', [InterController::class, 'testarPix']);
        Route::put('/configuracoes/inter/regras', [InterController::class, 'regras']);
        Route::put('/configuracoes/cobrancas/regras', [InterController::class, 'regras']); // Configurações › Cobranças
        Route::get('/configuracoes/backup', [BackupController::class, 'index']);
        Route::post('/configuracoes/backup/google', [BackupController::class, 'salvar']);
        Route::post('/configuracoes/backup/google/conectar', [BackupController::class, 'conectar']);
        Route::get('/configuracoes/backup/google/retorno', [BackupController::class, 'retorno']);
        Route::post('/configuracoes/backup/google/desconectar', [BackupController::class, 'desconectar']);
        Route::post('/configuracoes/backup/agora', [BackupController::class, 'agora'])->middleware('throttle:6,10');
        Route::get('/configuracoes/whatsapp', [WhatsAppController::class, 'index']);
        Route::post('/configuracoes/whatsapp/credenciais', [WhatsAppController::class, 'credenciais']);
        Route::post('/configuracoes/whatsapp/testar', [WhatsAppController::class, 'testar']);
        Route::post('/configuracoes/whatsapp/desligar', [WhatsAppController::class, 'desligar']);
        Route::get('/configuracoes/impressao', [ImpressaoController::class, 'index']);
        Route::put('/configuracoes/impressao', [ImpressaoController::class, 'salvar']);
        Route::post('/configuracoes/impressao/logo', [ImpressaoController::class, 'logo']);
        Route::delete('/configuracoes/impressao/logo', [ImpressaoController::class, 'tirarLogo']);
        Route::get('/configuracoes/aparelhos', [AparelhoController::class, 'index']);
        Route::post('/configuracoes/aparelhos', [AparelhoController::class, 'store']);
        Route::put('/configuracoes/aparelhos/config', [AparelhoController::class, 'config']);
        Route::put('/configuracoes/aparelhos/{aparelho}', [AparelhoController::class, 'update']);
        Route::post('/configuracoes/aparelhos/{aparelho}/codigo', [AparelhoController::class, 'codigo']);
        Route::post('/configuracoes/aparelhos/{aparelho}/desativar', [AparelhoController::class, 'desativar']);
        Route::put('/configuracoes/aparelhos/{aparelho}/modo', [AparelhoController::class, 'modo']);
        Route::get('/configuracoes/whatsapp/mensagens', [MensagemController::class, 'index']);
        Route::post('/configuracoes/whatsapp/mensagens', [MensagemController::class, 'store']);
        Route::put('/configuracoes/whatsapp/mensagens/{mensagem}', [MensagemController::class, 'update']);
        Route::delete('/configuracoes/whatsapp/mensagens/{mensagem}', [MensagemController::class, 'destroy']);
        Route::post('/configuracoes/whatsapp/mensagens/grupo/{grupo}/versao', [MensagemController::class, 'novaVersao'])->whereNumber('grupo');
        Route::put('/configuracoes/whatsapp/regua', [WhatsAppController::class, 'regua']);
        Route::put('/clientes/{cliente}/regras-boleto', [InterController::class, 'cliente']);
        Route::get('/configuracoes/plano-contas', [PlanoContaController::class, 'index']);
        Route::post('/configuracoes/plano-contas', [PlanoContaController::class, 'store']);
        Route::put('/configuracoes/plano-contas/{conta}', [PlanoContaController::class, 'update']);
        Route::post('/configuracoes/plano-contas/{conta}/mover', [PlanoContaController::class, 'mover']);
        Route::delete('/configuracoes/plano-contas/{conta}', [PlanoContaController::class, 'destroy']);
        Route::post('/configuracoes/formas', [FormaPagamentoController::class, 'storeForma']);
        Route::put('/configuracoes/formas/{forma}', [FormaPagamentoController::class, 'updateForma']);
        Route::post('/configuracoes/contas', [FormaPagamentoController::class, 'storeConta']);
        Route::put('/configuracoes/contas/{conta}', [FormaPagamentoController::class, 'updateConta']);

        Route::get('/unidades/nova', [UnidadeController::class, 'create']);
        Route::post('/unidades', [UnidadeController::class, 'store']);
        Route::get('/unidades/{unidade}', [UnidadeController::class, 'edit']);
        Route::put('/unidades/{unidade}', [UnidadeController::class, 'update']);

        Route::get('/niveis', [NivelController::class, 'index']);
        Route::get('/niveis/novo', [NivelController::class, 'create']);
        Route::post('/niveis', [NivelController::class, 'store']);
        Route::get('/niveis/{nivel}', [NivelController::class, 'edit']);
        Route::put('/niveis/{nivel}', [NivelController::class, 'update']);
        Route::delete('/niveis/{nivel}', [NivelController::class, 'destroy']);

        Route::get('/configuracoes/tipos', [TipoVeiculoController::class, 'index']);
        Route::post('/configuracoes/tipos', [TipoVeiculoController::class, 'store']);
        Route::put('/configuracoes/tipos-ordem', [TipoVeiculoController::class, 'ordenar']);
        Route::put('/configuracoes/tipos/{tipo}', [TipoVeiculoController::class, 'update']);
        Route::delete('/configuracoes/tipos/{tipo}', [TipoVeiculoController::class, 'destroy']);

        Route::get('/configuracoes/servicos', [ServicoController::class, 'index']);
        Route::get('/configuracoes/servicos/novo', [ServicoController::class, 'create']);
        Route::post('/configuracoes/servicos', [ServicoController::class, 'store']);
        Route::get('/configuracoes/servicos/{servico}', [ServicoController::class, 'edit']);
        Route::put('/configuracoes/servicos/{servico}', [ServicoController::class, 'update']);
    });

    // NFS-e pelo Sistema Nacional (Emissor Nacional): configuração e emissão por recebimento
    Route::middleware('permissao:nfse')->group(function () {
        Route::get('/configuracoes/nfse', [NfseController::class, 'config']);
        Route::put('/configuracoes/nfse', [NfseController::class, 'salvarConfig']);
        Route::post('/configuracoes/nfse/certificado', [NfseController::class, 'certificado']);
        Route::delete('/configuracoes/nfse/certificado', [NfseController::class, 'tirarCertificado']);
        Route::put('/configuracoes/nfse/ambiente', [NfseController::class, 'ambiente']);
        Route::post('/configuracoes/nfse/testar', [NfseController::class, 'testar']);
        Route::get('/notas-fiscais', [NfseController::class, 'index']);
        Route::put('/notas-fiscais/aliquotas', [NfseController::class, 'aliquotas']);
        Route::get('/notas-fiscais/conferir', [NfseController::class, 'conferirClientes']);
        Route::post('/notas-fiscais/emitir', [NfseController::class, 'emitir']);
        Route::post('/notas-fiscais/{nota}/conferir', [NfseController::class, 'conferir']);
        Route::post('/notas-fiscais/{nota}/cancelar', [NfseController::class, 'cancelar']);
        Route::get('/notas-fiscais/{nota}/xml', [NfseController::class, 'xml']);
        Route::get('/notas-fiscais/{nota}/pdf', [NfseController::class, 'pdf']);
    });

    Route::middleware('permissao:usuarios')->group(function () {
        Route::get('/usuarios', [UsuarioController::class, 'index']);
        Route::get('/usuarios/novo', [UsuarioController::class, 'create']);
        Route::post('/usuarios', [UsuarioController::class, 'store']);
        Route::get('/usuarios/{usuario}', [UsuarioController::class, 'edit']);
        Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update']);
        Route::post('/usuarios/{usuario}/apagar-pin', [UsuarioController::class, 'apagarPin']);
        Route::post('/usuarios/{usuario}/codigo-pin', [UsuarioController::class, 'codigoPin']);

        Route::get('/atividades', AtividadeController::class);

        // LGPD: roteiro e registro de incidentes com dados pessoais
        Route::get('/incidentes', [IncidenteController::class, 'index']);
        Route::post('/incidentes', [IncidenteController::class, 'store']);
        Route::put('/incidentes/{incidente}', [IncidenteController::class, 'update']);
        Route::post('/incidentes/{incidente}/encerrar', [IncidenteController::class, 'encerrar']);
    });
});
