# Segurança, permissões e LGPD

> Parte da documentação do sistema. Índice: [docs/README.md](README.md)

Tudo o que o sistema atual já protege continua protegido, agora como parte do framework e não como código espalhado por tela.

- **Permissões centrais:** cada rota declara a permissão que exige (Gates do Laravel); uma tela nova sem permissão declarada é bloqueada por padrão. A matriz de níveis que você configura hoje vira a mesma tela.
- **Isolamento por empresa:** um filtro global aplica `empresa_id` em toda consulta; testes automáticos tentam ler dados de outra empresa e precisam falhar.
- **Login e sessão:** senhas com hash forte (as atuais continuam valendo), sessão com troca de código, limite de tentativas, proteção CSRF em todo formulário.
- **Cabeçalhos:** CSP, HTTPS obrigatório, Cloudflare na frente como hoje, IP real só dos endereços do Cloudflare.
- **Segredos:** senha do banco, chaves do Inter e do WhatsApp em variáveis de ambiente; credenciais por empresa guardadas criptografadas no banco.
- **Aparelhos do PDV:** token próprio por celular, revogável na hora se o aparelho sumir.
- **Registro:** log de atividades para toda ação com dinheiro, permissão e acesso negado.
- **Backup:** diário, automático, guardado fora do servidor.

**LGPD:** o sistema guarda CPF, placa, telefone e endereço. Ficam previstos o consentimento do cadastro público (já existe), exportação dos dados de um cliente e anonimização quando ele pedir para ser apagado, sem perder o histórico financeiro.

## Catálogo de permissões (herdado do sistema atual)

O dia a dia (clientes, estadias, lavagens, receber contas, gerar e imprimir mensalidades) vale para todos. O nível fixo "Administrador" tem tudo.

| Grupo | Chave | Permite |
|---|---|---|
| Operação | `contas_editar` | Alterar e excluir contas (valor e vencimento) |
| Operação | `desconto` | Dar desconto em pagamentos |
| Operação | `mensalidade_valor` | Mudar o valor da mensalidade e da primeira cobrança (cortesia) |
| Operação | `excluir_cadastro` | Remover clientes e veículos |
| Operação | `aprovar` | Aprovar cadastros da fila de espera |
| Operação | `pdv_gerente` | Gerente no PDV: cancelar, retirada, suprimento e fechamento do caixa |
| Operação | `patio_corrigir` | Corrigir no pátio: placa, modelo e tamanho, cancelar e encerrar entradas esquecidas, pendências do PDV |
| Gestão | `contas_aberto` | Contas em aberto e inadimplência (valores no Início) |
| Gestão | `rel_mensalistas` | Relatórios de mensalistas (sem receita) |
| Gestão | `faturamento` | Faturamento: recebimentos, contas recebidas e receita |
| Gestão | `extrato` | Importar extrato bancário |
| Gestão | `convenios` | Configurar convênios |
| Gestão | `contratos_servico` | Contratos de serviço fixo: criar, reajustar, marcar datas, gerar a cobrança de cada data e cancelar datas |
| Gestão | `contas_pagar` | Contas a pagar: lançar e pagar despesas, folha e recibos |
| Gestão | `resultado` | Resultado do mês e fluxo de caixa |
| Gestão | `nfse` | Notas fiscais (NFS-e): emitir, cancelar e configurar |
| Sistema | `configuracoes` | Configurações: empresa, unidades, níveis de acesso, preços e serviços |
| Sistema | `usuarios` | Usuários e registro de atividades |

A lista que vale é a de `config/permissoes.php`; chave nova entra lá e aqui.

**Só o acesso total:** `configuracoes` e `usuarios` (grupo Sistema) não aparecem na tela de níveis e só valem no nível fixo (`Nivel::SO_ACESSO_TOTAL`), mesmo que estejam gravadas num nível comum. Quem cadastra usuários ou mexe nas configurações (níveis, backup, credenciais) consegue dar a si mesmo todas as outras permissões. A tela de backup do Drive fica, além disso, só na empresa dona do servidor, porque o backup é do servidor inteiro (decisão de 08/12/2026).

## Lições do sistema atual

- Sessão por inatividade deve considerar todas as abas abertas (no atual, uma aba parada derruba as outras).
- Formulário de login precisa renovar o código CSRF antes de enviar (tela aberta por horas).
- Nunca depender de locale do servidor para textos em português.
