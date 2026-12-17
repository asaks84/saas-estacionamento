# Precificação (rascunho)

> Parte da documentação do projeto SaaS. Índice: [docs/README.md](../README.md)
>
> **Situação: rascunho para decisão (25/11/2026).** Nada daqui está decidido; os valores são propostas para o Cauê avaliar. Quando fechar, a decisão entra em [02-decisoes.md](02-decisoes.md).
>
> **Planilha com as contas:** [`precificacao.xlsx`](precificacao.xlsx), nesta pasta (cópia de 25/11/2026), e a versão online [Precificação do SaaS](https://claude.ai/artifact/W6vR19WaiZTG2UkEx2gscM), que é privada. Abas: Resultado, Planos, Implantação, WhatsApp, Custos e Projeção. As células amarelas são as premissas. Se mudar a online, baixe de novo e substitua o arquivo.

## 1. Mercado

Sistemas de estacionamento no Brasil cobram, em geral, **R$ 20 a R$ 160 por mês**, quase sempre por número de vagas, com WhatsApp e nota fiscal como adicionais (pesquisa nas páginas comerciais em 25/11/2026; podem estar desatualizadas):

| Faixa | Exemplos |
|---|---|
| R$ 20–50 | ParkFlow (R$ 20–40), VibraSoft (R$ 26,90 + R$ 10,90 de WhatsApp), Estacione (R$ 39,90–79,90 por vagas) |
| R$ 50–160 | Jump Park (R$ 49–159), SelfParking (R$ 69–149; também 4% sobre transações), PARKEER (a partir de R$ 90) |

- **Implantação:** os concorrentes baratos não cobram (o Jump Park diz "sem taxa de adesão"; no SelfParking não aparece). Teste grátis de 7 a 15 dias é comum.
- **Equipamento:** nenhum dá. O cliente usa o próprio celular ou a maquininha da empresa de cartão.
- **Diferencial deste sistema:** não é só pátio. Tem cobrança com boleto e Pix do Inter com baixa automática, régua no WhatsApp, NFS-e, contas a pagar, folha, resultado e fluxo de caixa, e PDV que funciona sem internet. Por isso a proposta não compete na faixa de R$ 30.

## 2. Planos propostos

Os planos sobem pelo que o sistema faz. Por unidade (pátio), com 1 PDV por unidade.

| | Essencial | Intermediário | Completo |
|---|---|---|---|
| Mensalidade | R$ 109 | R$ 299 | R$ 349 |
| Implantação (remota) | R$ 590 | R$ 890 | R$ 1.490 |
| Operação, PDV, mensalistas, convênios, caixa do PDV | ✓ | ✓ | ✓ |
| NFS-e, banco Inter, contas a pagar, folha, resultado e fluxo de caixa da empresa | | ✓ | ✓ |
| Unidades e PDVs inclusos | 1 e 1 | 1 e 1 | 2 e 2 |

**Adicionais**

- PDV a mais: R$ 29 por mês.
- Unidade a mais: valor a definir (sugestão de R$ 50 a R$ 70; ver ponto 1 da seção 6).
- Impressora térmica: entra na implantação **só se o cliente não tiver uma**, cobrada à parte. Valores a confirmar (planilha: preço de R$ 450, custo de R$ 300). O celular é do cliente.
- Implantação presencial: à parte, com deslocamento quando for fora da cidade (planilha: R$ 300, a definir).

## 3. WhatsApp (régua de cobrança)

Vendido à parte, em **pacotes de mensagens por mês**, para qualquer plano.

- **Modelo:** o sistema vira parceiro da Meta (provedor de tecnologia). As mensagens saem pela conta da plataforma, mas com o **número de cada estacionamento**. O sistema conta as mensagens de cada cliente e cobra o que passar do pacote.
- **Custo:** a Meta cobra cerca de **R$ 0,035 por mensagem de utilidade** no Brasil. A régua manda de 2 a 3 mensagens por mensalista por mês.

| Pacote | Mensagens por mês | Serve para cerca de | Preço | Custo na Meta | Sugerido para |
|---|---|---|---|---|---|
| P | até 40 | 20 mensalistas | R$ 10,90 | ~R$ 1,40 | Essencial |
| M | até 150 | 70 mensalistas | R$ 29,90 | ~R$ 5,25 | Intermediário |
| G | até 400 | 180 mensalistas | R$ 59,90 | ~R$ 14 | Completo |
| GG | até 1.000 | 450 mensalistas | R$ 119,90 | ~R$ 35 | redes |

- **Excedente:** cada mensagem além do pacote é cobrada (planilha: R$ 0,20), com aviso ao chegar a 80% do pacote. Não para de enviar, porque a régua é cobrança.
- **O que falta no sistema:** o cadastro e a aprovação como parceiro da Meta; o cadastro do número do cliente pela conta da plataforma (hoje cada empresa cadastra a própria conta); a contagem de mensagens por empresa e a cobrança do excedente (painel da plataforma, Fase 2 do [plano](01-plano-comercializacao.md)).

## 4. Custos (estimativas)

| Item | Por mês | Observação |
|---|---|---|
| Servidor (VPS em SP, painel, backup, monitoramento) | R$ 250–500 | Com homologação ([docs/14](../14-publicacao.md)) |
| Contador e CNPJ | R$ 400–700 | Simples Nacional; imposto de 6% a 15% do faturamento (planilha: 10%) |
| Desenvolvedor PHP de sobreaviso | R$ 1.500–3.000 | O maior custo fixo; pago por hora no começo, o ponto de equilíbrio cai bastante |
| Ferramentas (e-mail, domínio, cobrança dos assinantes) | R$ 100–200 | |
| Variável por cliente | ~R$ 2 de cobrança, mais as mensagens na Meta | Inter e certificado da NFS-e são do cliente |

**Não incluído:** o tempo do Cauê (vender, implantar, suporte de "como faço") e um kit de demonstração e suporte (impressora e celular de teste, uns R$ 1.000–1.500 uma vez).

## 5. Viabilidade (com os valores da planilha em 25/11/2026)

**Premissas:** 18 clientes (10 Essencial, 6 Intermediário, 2 Completo), R$ 3.450 de custo fixo, R$ 5.000 de retirada, 3 clientes novos por mês e 3% de cancelamento por mês.

- **Receita recorrente:** ticket médio de cerca de **R$ 227** por cliente; sobram uns **R$ 198** depois de imposto, Meta e cobrança.
- **Sustentável pela operação, sem contar a implantação:** **18 clientes** cobrem o custo fixo (por volta do **7º mês**); **43 clientes** cobrem o custo fixo e a retirada (por volta do **19º mês**).
- **Até o 7º mês**, a operação sozinha fica no vermelho, uns **R$ 8.800** somados. A implantação cobre essa diferença enquanto entram clientes novos, mas esse dinheiro some se as vendas param.
- **Teto:** com 3 entradas e 3% de saídas por mês, a base para de crescer perto de **100 clientes**.
- **O que mais muda as datas:** o ritmo de vendas (com 2 novos por mês em vez de 3, o 7º mês vira o 10º), o mix de planos e o custo do desenvolvedor.

### Opções de implantação (aba Implantação da planilha)

| Opção | Ideia |
|---|---|
| Essencial sem taxa ou com taxa simbólica (ex.: R$ 190) | Competir com quem não cobra implantação; a configuração do Essencial seria guiada pelo próprio sistema |
| Taxa vira crédito | O cliente paga e recebe o valor de volta em desconto do 13º ao 24º mês, se ficar |
| Parcelar a implantação | Em 3 vezes no Intermediário e no Completo |
| Teste grátis de 14 dias no Essencial | Padrão do mercado |

**Efeito no caixa**, testado com crédito, 3 parcelas e 14 dias de teste ligados:

| | Sem as opções | Com as três |
|---|---|---|
| Primeiro mês positivo | 2º | 3º |
| Operação paga os custos fixos | 7º mês | 7º mês |
| Operação paga custos fixos e retirada | 19º mês | 23º mês |
| Pior saldo acumulado | −R$ 566 | −R$ 3.262 |
| Saldo em 24 meses | R$ 115 mil | R$ 98 mil |

A maior parte da perda vem do crédito devolvido.

## 6. Pontos para decidir

1. **Do Intermediário para o Completo são só R$ 50**, por uma segunda unidade inteira. O preço da unidade a mais precisa combinar com isso, ou o Completo sobe (R$ 399–449), ou ele ganha algo só dele.
2. **Do Essencial para o Intermediário o salto é grande** (R$ 109 → R$ 299). A venda precisa mostrar o ganho, por exemplo as horas que a baixa automática do Inter economiza.
3. **Implantação do Essencial:** manter R$ 590, baixar, zerar ou transformar em crédito.
4. **Quais opções de implantação usar:** crédito, parcelas, teste grátis.
5. **Valores ainda em aberto:** unidade a mais, impressora (preço e custo), implantação presencial, pacotes M/G/GG e o preço da mensagem excedente.
6. **Custos reais:** servidor, contador, desenvolvedor e ferramentas, para trocar as estimativas.
7. **Mercado:** quantos estacionamentos com o perfil do Local (mensalistas, lavagem, dor de cobrança) existem ao alcance. Esse número decide a viabilidade.
