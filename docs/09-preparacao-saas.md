# Preparação para SaaS

> Parte da documentação do sistema. Índice: [docs/README.md](README.md)

O produto sai pronto para receber outras empresas sem reescrever nada; o que só faz sentido com cliente pagante fica para depois.

| Item | Agora (no produto) | Depois (ao vender) |
|---|---|---|
| Empresa e unidade | Em todas as tabelas, com filtro e testes | Tela de cadastro de nova empresa |
| Configurações | Tudo por tela: preços, tipos, níveis, convênios, logo, nome, regras de mensalidade | Modelos prontos para novas empresas |
| Integrações | Credenciais do Inter e do WhatsApp por empresa, criptografadas | Assistente de configuração para o cliente |
| Nota fiscal | NFS-e do Local pelo Sistema Nacional (pronta) | Outras cidades e regimes |
| Centro de custo e vagas | Não construídos (adiados em 30/11/2026) | Centro de custo; capacidade e ocupação por unidade |
| Cobrança dos clientes | Não existe | Plano mensal, suspensão por falta de pagamento |
| Hospedagem | Hostinger compartilhada | VPS ou nuvem, com monitoramento |
| Suporte | Você mesmo | Painel para entrar na conta do cliente com registro |
| Contrato | Termos do Local | Termos de uso e de tratamento de dados (LGPD) |

**Textos fixos que precisam virar configuração:** "Local Estacionamento" e o logo em telas e impressos, mês comercial de 30 dias, dia de vencimento padrão 5, mensagens de cobrança.

**Plano para a venda:** lacunas encontradas no código, fases e riscos em [saas/01-plano-comercializacao.md](saas/01-plano-comercializacao.md) (rascunho de 25/11/2026).
