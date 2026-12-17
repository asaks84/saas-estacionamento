# SaaS Estacionamento — regras do projeto

> **Este repositório é o SaaS** (criado em 25/11/2026, com o histórico do sistema que lhe deu origem).
> As regras do sistema abaixo continuam valendo. Particularidades do SaaS:
>
> - Planejamento e decisões da venda em `docs/saas/` (comece por `docs/saas/01-plano-comercializacao.md`); decisão do SaaS entra em `docs/saas/02-decisoes.md`.
> - **Sem publicação** (decisão de 25/11/2026): nada fica no ar por enquanto. Não há workflow de publicação nem scripts de servidor no repositório; a publicação será configurada de novo no servidor futuro do SaaS (`docs/14-publicacao.md`).
> - Pasta local: `C:\wamp64\www\saas`, com banco e `.env` próprios (nunca o banco nem o `.env` do Local).
> - **Repositório independente** (decisão de 25/11/2026): não recebe correções de outro repositório por merge (o remoto `upstream` foi retirado). Exceção (28/11/2026): funcionalidades novas do ERP Local (`C:\wamp64\www\erplocal`) que sirvam ao SaaS são trazidas à mão, adaptadas aos módulos; o que for só do Local (nome de tela, texto do cliente) fica genérico aqui. O remoto `origin` é o `saas-estacionamento`. A migração do Local para o SaaS fica sem prazo.
> - **Vários produtos SaaS, um repositório:** núcleo comum + módulos por ramo em `app/Modulos/<Nome>` e `resources/js/Modulos/<Nome>` (hoje só o Estacionamento). O núcleo nunca chama classe de módulo direto (só por `App\Modulos\Modulos`); o que for só de um ramo vai para o módulo. Guia completo, incluindo como criar um módulo: `docs/saas/04-multiplos-produtos.md`.

# Regras do projeto

Novo sistema do Local Estacionamento, em Laravel + Inertia + React + Bootstrap 5.3.
A documentação completa está em `docs/` (comece por `docs/README.md`), **sempre em arquivos Markdown (.md) dentro do projeto** — não usar documentos externos. **Ler a documentação relevante antes de qualquer mudança.**

## Como trabalhar com o dono (Cauê)

- Responder sempre em **português**, direto, com análise crítica honesta (apontar riscos e erros, não só concordar).
- O Cauê conhece JavaScript de frontend e não programa em PHP: explicar o lado do servidor em linguagem simples.
- Perguntar antes de decisões grandes ou ambíguas; registrar cada decisão em `docs/12-decisoes.md`.
- Toda alteração entra no topo do `HISTORICO.md`.
- Quando uma regra de negócio mudar, atualizar o documento correspondente em `docs/` no mesmo trabalho.

## Termos

Usar sempre os termos de `docs/00-glossario.md`: **ordem de serviço** (todo item que o cliente deve) e **cobrança** (agrupa as ordens e gera o boleto). Não usar "fatura" para o cliente.

## Regras de arquitetura (não negociáveis)

- `empresa_id` em toda tabela de negócio; `unidade_id` em tudo que acontece num pátio. Escopo global filtra por empresa em toda consulta, com testes que tentam ler dados de outra empresa.
- Uma regra, um lugar: tarifa, convênio, mensalidade, preço de serviço, baixa e cobrança são serviços únicos. Telas, API e relatórios só chamam esses serviços.
- Dinheiro nunca é apagado: cancelar/estornar com motivo, data e usuário.
- Lançamentos criados pelo PDV usam UUID; envio repetido não duplica.
- Veículo identificado por id interno; placa opcional e normalizada.
- Nada de texto comercial fixo no código (nome da empresa, preços, prazos): tudo configurável.
- Toda rota declara a permissão que exige; rota sem permissão é bloqueada por padrão.
- Sistema sempre em pt-BR, formatado pelo próprio sistema (nunca pelo locale do servidor ou do navegador).
- Tabelas e colunas em `snake_case` minúsculo.

## Código

Organização, versões e o passo a passo de cada tela nova: `docs/13-desenvolvimento.md`. Resumo:

- Rota sempre dentro de `permissao:<chave>` (ou `permissao:livre`); chave nova em `config/permissoes.php`.
- Modelo de negócio com `use PertenceAEmpresa;`; `Rule::exists`/`Rule::unique` filtrando `empresa_id`.
- `Atividades::registrar()` em ação sensível; datas `criado_em`/`atualizado_em`.
- Telas em `resources/js/Pages` (telas de módulo em `resources/js/Modulos/<Nome>/Pages`), formatos só por `resources/js/lib/formato.js`, campos com `Components/Campo`.
- **Dinheiro:** toda ordem nasce por `App\Servicos\Ordens` (número da empresa via `Numeracao`); toda baixa passa por `App\Servicos\Baixa::receber()` (telas, extrato e, depois, PDV e Inter); cobrança só por `Cobrancas::emitir()`. Nunca apagar ordem ou pagamento: cancelar/estornar com motivo. Valor com sinal (crédito negativo) por `OrdemServico::SQL_VALOR`/`valorComSinal()`.
- **Contas a pagar:** só por `App\Servicos\Despesas` (lançar, alterar, pagar, desfazer, cancelar, gerar fixas); conta do plano só se for lançável (`PlanoContas::lancavel`). Nunca apagar despesa.
- **Folha e leitura de documentos:** recibos e diárias só por `App\Servicos\Folha`; leitura de boleto/guia/recibo só por `App\Servicos\LeitorDocumento` (o OCR roda no navegador, em `resources/js/lib/leitor.js`; o servidor só interpreta o texto). Leitura nunca grava: devolve sugestões para a pessoa conferir.
- **Fatura de cartão:** só por `App\Servicos\Cartoes`. A conta a pagar da fatura (`despesas.fatura_id`) não entra no resultado; entram as compras (`fatura_itens`). Não alterar o valor dessa conta à mão.
- **Datas na tela:** sempre pelo componente `CampoData` (digitação dd/mm/aaaa + calendário próprio em pt-BR); nunca `<input type="date">`.
- **Operação (módulo Estacionamento, `App\Modulos\Estacionamento\Servicos`):** estadia por `Estadias` (entrar, calcular, sair, cancelar); tabela de estadia vigente por `Tarifas::vigente()`; venda de lavagem/serviço por `Vendas::vender()`; divisão com convênio só por `Convenios::dividir()`; pagamento na hora por `Baixa::receberNaHora()` (núcleo).
- Rodar `php artisan test` antes de entregar (suítes Unit, Feature e Modulos); banco de teste `saas_teste` (o `erp_teste` é do ERP Local).
- O Cauê roda os comandos (composer, npm, artisan) no PC dele; as bibliotecas do PHP chegam a este ambiente por um zip da pasta `vendor` quando mudam (o site de pacotes do PHP é bloqueado aqui).

## Infraestrutura

- **Sem servidor e sem publicação por enquanto.** O que o servidor futuro precisa ter (publicação automática, homologação, cron, backup): `docs/14-publicacao.md`. Até lá, o código continua funcionando sem processo contínuo: filas e agendas pelo cron (`schedule:run` a cada minuto), Inter por consulta periódica.
- Ambiente no computador: WAMP em `C:\wamp64\www\saas` (Apache 2.4, PHP 8.3, MySQL 8.4).
- Nunca versionar `.env`, dumps de banco com dados de clientes (LGPD) ou chaves.

## Testes

- Testes automáticos obrigatórios para as regras de dinheiro (tarifador, mensalidade, baixa, cobrança, convênio), com casos reais do Local.
- Testar telas no navegador, no tamanho de celular e no tema escuro, com mais de um nível de acesso.

## Regras herdadas

- As regras de negócio que o sistema precisa preservar estão em `docs/05-regras-de-negocio.md`.
