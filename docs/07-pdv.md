# PDV

> Parte da documentação do sistema. Índice: [docs/README.md](README.md)

O plano de construção (escopo da primeira versão, ordem e decisões em aberto) está em [15-plano-pdv.md](15-plano-pdv.md). O Local começa com **um aparelho** no balcão; o desenho já aceita mais.

O PDV é online primeiro: o celular com 4G manda os eventos e o servidor calcula tudo; sem internet, ele só guarda eventos e envia quando a conexão volta. Não existe servidor local no pátio.

**O que a API oferece ao PDV**

- Entrada: placa, tipo, hora → cria a estadia e devolve o ticket (número, QR Code). O tipo vem do cadastro, mas o operador pode trocar; tipo sem tabela de estadia não entra.
- Valet do contrato (28/11/2026): na saída do valet, "Motorista paga agora", "Na conta de" (já com o cliente do contrato) ou "Sem cobrança"; na entrada do valet não aparece "Paga uma parte agora". Funciona sem internet.
- Valet com tag e modo valet (28/11/2026): na modalidade que pede identificador, a 1ª tela pede a tag (obrigatória) e a placa (opcional), sem tamanho; avisa na hora se a tag está em outro carro do pátio. O ticket sai no papel "Ticket do valet". Aparelho em modo valet (Configurações › Aparelhos): Início com Entrada/Saída do valet, pátio e caixa próprios, sem lavagem; Saída digitando a tag. Funciona sem internet.
- Entrada de modalidade (27/11/2026): a tela Entrada mostra Estadia, Lavagem e cada modalidade ativa com tabela (Cruzeiro…), menos os valets (com tag): no PDV completo ficam ocultos na Entrada desde 30/11/2026 e só o aparelho em modo valet dá entrada neles. A saída e o pátio do PDV completo continuam mostrando os carros do valet. Na modalidade: placa → tamanho (só os que têm tabela dela) → opção (ex.: 7 noites) → paga tudo agora, só uma parte agora (só na modalidade que aceita: Cruzeiro) ou na saída. Funciona também sem internet (a cópia leva as opções; o tarifador do celular faz a mesma conta).
- Celular do cliente (opcional) na entrada da estadia e na venda de lavagem, para o ticket e o aviso de lavagem pronta, dizendo para que serve o número (LGPD).
- Saída: estadia → devolve o valor já com tarifa e convênio aplicados.
- Pagamento: valor, forma, caixa → baixa pelo serviço único.
- **Pix pelo Inter com confirmação automática:** o PDV mostra o QR Code / copia e cola de um Pix gerado pelo Inter e fica consultando sozinho (a cada poucos segundos, enquanto a tela estiver aberta) até o banco confirmar; confirmado, a baixa é feita e o ticket libera a saída sem o operador apertar nada. Se o tempo esgotar, o operador consulta de novo ou registra outra forma. A confirmação é só pela consulta: a hospedagem não aceita o webhook do Inter. Decidido em 14/11/2026, depois do teste real do boleto: a emissão já atualiza sozinha, mas a confirmação do pagamento na tela da cobrança precisou do botão "Atualizar" (ali a baixa vem pela consulta de 10 em 10 minutos).
- Venda de serviço: placa, serviço, adicionais → ordem de serviço com preço da tabela.
- Caixa: sangria, suprimento, pagamento e fechamento com o dinheiro contado.
- Consulta: veículos no pátio, mensalista ativo, convênio da placa.

**Quem atendeu (identificação no PDV)**

Quem fez cada ação:

- **Por PIN, sempre:** o operador é identificado pelo próprio PIN (30/11/2026; não existe o modo "operador de caixa"). O aparelho do balcão fica sempre conectado como aparelho, sem login de pessoa. Cada ação (entrada, saída, venda, recebimento, mudança de etapa da lavagem) pede o PIN de 4 dígitos de quem está atendendo, e a ação fica no nome dessa pessoa. Quem digitou é o responsável; cada um cuida do próprio PIN.
- **Tempo de memória do PIN**: configurável, de "a cada ação" (padrão) até alguns minutos; tocar em "trocar" pede o PIN de novo na hora.
- **Regras do PIN**:
  - a pessoa escolhe o próprio PIN; PINs óbvios (0000, 1234, 1111...) são recusados;
  - PIN é único na empresa; se alguém escolher um PIN que já é de outra pessoa, o sistema responde só "PIN indisponível, escolha outro" e **cancela o PIN antigo** (que acabou de ser descoberto); o dono cadastra um novo no próximo uso;
  - 5 PINs errados seguidos travam o aparelho por 1 minuto e vão para o registro de atividades;
  - sem internet, o aparelho só pega erro de digitação por uma dica curta do PIN; o PIN vai trancado com a ação e quem confere é o servidor, quando a internet volta (docs/15-plano-pdv.md, PIN sem internet).
- **Caixa**: uma gaveta só (o valet tem a própria), com **um fechamento por dia**, feito pelo gerente: ele informa o dinheiro contado e o troco que fica; o sistema mostra o esperado e guarda a diferença. O caixa seguinte abre sozinho com esse troco. Cada recebimento continua com o nome de quem digitou o PIN. Detalhes em [15-plano-pdv.md](15-plano-pdv.md), seção 8e.
- O sistema registra quem **digitou**: a regra de uso é "cada um registra o que fez". Se um dia precisar, a etapa da lavagem ganha um campo "executado por".

**Modo de emergência (sem internet)**

O PDV não tem banco próprio: com internet, toda operação vai direto para o ERP pela API e o servidor calcula com os dados do momento. A cópia local só serve para quando a internet cai.

- **Cópia local, atualizada ao iniciar a operação do dia** (e por um botão "Atualizar tabelas"): tarifas por tipo de veículo, tabela de serviços e lavagens, convênios, placas de mensalistas ativos e as dicas dos PINs (não revelam o PIN). Preço muda de um dia para o outro, não no meio do dia.

1. Sem internet, o PDV grava numa fila do aparelho as entradas, saídas, pagamentos e lavagens, cada um com seu UUID e a hora do aparelho.
2. Na saída, calcula a cobrança pela cópia local e cobra esse valor, marcado "a confirmar".
3. Quando a conexão volta, envia a fila em ordem; o servidor recalcula cada cobrança e aponta as diferenças para o gerente conferir (nunca altera sozinho o que foi cobrado).
4. Enviar o mesmo evento duas vezes não duplica nada: o UUID já existe e o servidor ignora a repetição.

**Ticket: uma página com link próprio**

**Ainda não construída** (parte 8.6): o ticket já sai com o QR deste endereço, que por enquanto serve para a leitura no balcão; o cliente que abrir o link não encontra a página.

Cada estadia ganha uma página pública com um código difícil de adivinhar (ex.: `/t/x7k2p9`): placa, hora de entrada, valor até agora e o QR Code da saída. Os canais só entregam essa mesma página:

- **Bobina (o padrão do negócio):** imprime os dados e um QR que aponta para a página.
- **QR na tela:** o cliente aponta a câmera do celular dele para a tela do PDV e abre a página. Sem custo e sem telefone.
- **WhatsApp ou SMS:** o servidor manda o link por um provedor de mensagens (modelo "utilidade", texto só informativo, sem promoção).

WhatsApp e QR na tela são opcionais, ligados por estacionamento nas configurações; no SaaS, o WhatsApp é módulo adicional com o custo das mensagens repassado. A placa continua sendo a identificação principal na saída.

**Desenho para não reescrever o PDV (app na Play Store depois)**

O PDV começa como PWA e mais tarde é empacotado como app Android (Capacitor), para imprimir por Bluetooth clássico e por rede/Wi-Fi. Para essa troca ser só empacotamento, quatro regras:

1. **PDV é um app separado da gestão:** projeto React próprio, sem Inertia, que só conversa com a API pelo token do aparelho.
2. **Impressão atrás de uma porta única:** o ticket é sempre montado do mesmo jeito (comandos ESC/POS gerados no PDV); só o transporte muda. Agora: Bluetooth pelo navegador (só impressoras BLE). No app: Bluetooth clássico e rede (porta 9100).
3. **Armazenamento local atrás de outra porta:** a fila do modo de emergência fica no IndexedDB, que funciona igual dentro do app; trocar por SQLite nativo, se precisar, não mexe no resto.
4. **O servidor é a autoridade do dinheiro:** com internet, quem calcula é sempre o servidor. O PDV só calcula sem internet, com um tarifador em JavaScript que repete o do servidor; uma lista única de casos de teste ("carro, entrou 08:00, saiu 10:17, convênio X → R$ Y") roda nos dois, e se um errar a publicação para.

Impressoras no SaaS: lista de modelos homologados (testados), não "qualquer impressora". O provedor de WhatsApp/SMS também fica atrás de uma porta única, para trocar de fornecedor sem mexer no PDV.
