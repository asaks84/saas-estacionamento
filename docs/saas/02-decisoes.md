# Registro de decisões

> Parte da documentação do projeto SaaS. Índice: [docs/README.md](../README.md)

Cada decisão da venda entra aqui, a mais nova em cima, com data e motivo.

| Data | Decisão | Motivo |
|---|---|---|
| 17/12/2026 | **Banco de teste próprio do SaaS:** `saas_teste` e `saas_teste_legado` (antes, `erp_teste`, o mesmo do ERP Local) | Os testes dos dois rodando ao mesmo tempo apagavam as tabelas um do outro (aconteceu em 16/12/2026) |
| 28/11/2026 | **Funcionalidades novas do ERP Local que sirvam ao SaaS são trazidas para cá**, à mão e adaptadas aos módulos (sem merge: a ligação `upstream` continua cortada). Comportamento igual ao do Local; o que é só do Local (nomes de tela, textos do cliente) fica genérico aqui. Primeiras: modalidades de estadia, adicional "até", relatório de recebimentos, contratos de serviço e valet | Pedido do Cauê: o que é construído para o Local são serviços que o SaaS também vende |
| 28/11/2026 | **Contratos de serviço no núcleo, valet no módulo.** O contrato de serviço (valor combinado, datas que viram ordens) serve a qualquer ramo e mantém esse nome; o valet do estacionamento (tag, modo valet do aparelho com caixa próprio, valet ligado ao contrato) mora no módulo e entra no núcleo pelos pontos de extensão `contratoServico`, `contratoServicoAlterado` e `modosPdv` ([04](04-multiplos-produtos.md)) | No Local a tela de contratos virou "Valet"; num SaaS para vários ramos isso seria texto de um cliente no núcleo |
| 25/11/2026 | **Publicação retirada:** sem workflow de publicação e sem scripts de servidor no repositório; nada fica no ar agora. Reconfigurar no servidor futuro do SaaS ([docs/14](../14-publicacao.md)) | O que existia publicava no servidor de outro sistema; o SaaS ainda não tem servidor |
| 25/11/2026 | **PDV por módulo, com base comum:** o app do celular é um só; caixa, Pix, PIN, impressão e a base do modo sem internet são do núcleo, e cada módulo encaixa as telas de atendimento, os números do Início, o modo sem internet dele e os dados dos papéis impressos. Detalhes em [04-multiplos-produtos.md](04-multiplos-produtos.md#31-pdv-um-app-só-cada-módulo-com-as-suas-telas) | Cada ramo tem uma entrada diferente (veículo, horário, reserva), mas copiar caixa, Pix e modo sem internet em cada módulo obrigaria repetir cada correção |
| 25/11/2026 | **Tudo num repositório só**, organizado em núcleo + módulos por ramo (`app/Modulos/<Nome>`, `resources/js/Modulos/<Nome>`, `tests/Modulos/<Nome>`). O estacionamento virou o primeiro módulo. Estrutura e como criar um módulo em [04-multiplos-produtos.md](04-multiplos-produtos.md) | Preparar para N produtos com o mesmo núcleo, sem copiar as regras de dinheiro |
| 25/11/2026 | **Cortada a ligação com o repositório de origem** (`upstream`): este repositório não recebe mais as correções de lá; correção urgente que valha para os dois é feita nos dois. A migração do Local para dentro do SaaS fica **sem prazo** | Mover as pastas para os módulos faria quase todo merge do Local dar conflito |
| 25/11/2026 | Novos SaaS (agendamento de serviços, locação de espaços e outros) saem deste sistema: **um sistema só, com núcleo comum e módulos por ramo** ligados por empresa, cada produto com marca e domínio próprios. Detalhes em [04-multiplos-produtos.md](04-multiplos-produtos.md) | As regras de dinheiro são o que há de mais testado; uma cópia por produto obrigaria repetir cada correção em vários lugares |

## Em aberto

- Planos, preços, implantação e pacotes de WhatsApp: proposta em [05-precificacao.md](05-precificacao.md#6-pontos-para-decidir).

Vindas do [plano de comercialização](01-plano-comercializacao.md#5-perguntas-em-aberto):

- Vender como SaaS (um sistema para todos) ou instalação por cliente?
- Vender por uma empresa nova (CNPJ separado) ou pelo próprio Local?
- Algum estacionamento interessado em ser piloto?
- Quem faz o suporte e a manutenção técnica depois da venda?
- Entrada por endereço por empresa (`cliente.dominio.com.br`) ou por e-mail?
- Nome e domínio do produto?
