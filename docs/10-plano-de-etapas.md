# Plano de etapas e virada

> Parte da documentação do sistema. Índice: [docs/README.md](README.md)

A migração vai em oito etapas, cada uma utilizável antes da próxima; o sistema atual só é desligado depois que os números dos dois baterem por algumas semanas.

1. **Fundação:** projeto Laravel, login, níveis de acesso, empresa e unidade, layout atual, script de migração dos dados com relatório de comparação.
2. **Cadastros e configurações:** clientes, veículos, contratos de mensalidade, fila de cadastro, tipos de veículo, tarifas, serviços, convênios, usuários.
3. **Dinheiro:** ordens de serviço, geração de mensalidades e primeira cobrança, baixa unificada com forma de pagamento, importação de extrato, cobranças, contas em aberto e relatórios. (O fechamento de convênio foi para a etapa 4.)
    - Portão: totais em aberto e recebidos iguais aos do sistema atual.
4. **Operação na gestão:** estadias com entrada e saída, venda de lavagens e serviços (com etapa da lavagem), fechamento de convênio.
5. **Paralelo e virada:** sistema novo num subdomínio, usado lado a lado com o atual; depois da virada, o CodeIgniter fica só para consulta.
    - Portão: algumas semanas sem diferença nos relatórios; backup e plano de volta prontos.
6. **Gestão de gastos e contas a pagar:** funcionários, holerites, fornecedores, contas a pagar, fluxo de caixa e resultado do mês.
7. **Integrações:** boleto com Pix e baixa automática pelo Inter, avisos e link de pagamento pelo WhatsApp (antes da etapa 8; o PDV usa o envio de ticket por WhatsApp).
8. **API e PDV:** aparelhos, identificação por PIN, caixa com um fechamento por dia e conferência, estadias e vendas pelo celular, modo de emergência, ticket como página com link.

Durante as etapas 1 a 5 o sistema anterior foi o oficial; desde a virada (24/11/2026) o oficial é o ERP.

## Situação

| Etapa | Situação |
|---|---|
| 1. Fundação | pronta para conferência (09/11/2026) |
| 2. Cadastros e configurações | pronta para conferência (10/11/2026) |
| 3. Dinheiro | pronta para conferência (10/11/2026); portão cumprido com os dados reais (cópia local): ordens, em aberto e recebido mês a mês iguais |
| 4. Operação na gestão | pronta para conferência (10/11/2026): estadias (entrada, saída pelo tarifador, convênio), lavagens e serviços com quadro de etapas, fechamento de convênio pela cobrança |
| 5. Paralelo e virada | **concluída (24/11/2026)**: paralelo de 12/11 a 24/11/2026 com o espelho de hora em hora; na virada o espelho e a tela Sistema › Conferência saíram, o ERP passou a ser o oficial e o sistema atual ficou só para consulta. Pendente da virada: criptografia de CPF, celular e e-mail (decisão de 14/11/2026) |
| 6. Gastos e contas a pagar | pronta para conferência (12/11/2026): plano de contas, fornecedores e contas a pagar (parcelas, fixas, pagamento, comprovante) prontos; funcionários, recibos de salário, diárias e leitura de boleto/guia (com OCR) prontos; resultado do mês e fluxo de caixa prontos; fatura do cartão pronta — etapa concluída (12/11/2026) |
| 7. Integrações (Inter e WhatsApp) | em andamento: boleto com Pix do Inter **confirmado em produção (14/11/2026)**: emissão, Pix, pagamento real e baixa automática; regras por empresa e por cliente, vencimento editável, desconto negociado. WhatsApp: régua de cobrança pronta (16/11/2026), no modo manual e pela API oficial; credenciais definitivas ligadas (17/11/2026, número do estacionamento, token permanente); editor de mensagens com versões, cabeçalho e rodapé (16/11/2026); modelos aprovados pela Meta e **primeiro aviso real pela API confirmado (17/11/2026)**: entregue com o botão da cobrança, situação atualizada pelo webhook; envio automático ainda desligado (envio pela tela nos primeiros dias). Recadastro em lote descartado (17/11/2026); respostas dos clientes chegam no app do WhatsApp Business (número em coexistência) |
| 8. API e PDV | plano aberto (17/11/2026) em [15-plano-pdv.md](15-plano-pdv.md): primeira versão com um aparelho; entra junto da virada; em construção: 8.1 (aparelhos, pareamento, PIN e teste de impressão) e 8.2 (estadia no PDV) prontas em 17/11/2026; 8.3 (caixa), 8.4 (lavagem) e 8.5 (Pix com QR) prontas em 18/11/2026; visual do app e editor de impressão (8.8) prontos em 19/11/2026; 8.7 (modo sem internet) encerrada em 19/11/2026 com estadias sem internet. Falta 8.6 (página do ticket) |

## Arremates (para depois)

Ideias registradas para a fase de acabamento, sem data:

- **Página da cobrança (link do aviso):** o próprio cliente gerar um Pix para pagar ali, quando a cobrança não tem boleto (Pix imediato do Inter, o mesmo da parte 8.5 do PDV). Pedido em 17/11/2026, depois do primeiro aviso real pela API.
