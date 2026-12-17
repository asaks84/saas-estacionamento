# Auditoria de segurança

Registro das auditorias de segurança do ERP. Cada auditoria entra **no topo**, com escopo, achados e situação de cada um.

---

## 10/12/2026 — Conversa sobre proteção depois do "Black October" (sem código, trazida do ERP Local)

- **Contexto:** "Black October" é o nome dado a outubro de 2026, com vários incidentes e falhas graves divulgados em poucos dias (PHP2Shell, bibliotecas envenenadas, chaves de longa duração guardadas juntas, ataques em massa com IA).
- **PHP2Shell (CVE-2026-109618/109619, PHP 8.3 antes do 8.3.36):** o servidor futuro do SaaS precisa estar no 8.3.36 ou mais novo. O PHP do WAMP deste PC é anterior (só atende o PC; atualizar quando der).
- **Certificado A1 da NFS-e:** não dá para usar o certificado instalado no navegador no lugar do guardado no servidor: a API do Sistema Nacional exige o certificado na conexão (TLS mútuo) e na assinatura da DPS, e as duas coisas acontecem no servidor.

### Próximos passos (a fazer, sem data)

1. **Verificação em duas etapas no login**, pelo menos para o acesso total (hoje é só senha). No SaaS, ainda mais importante (várias empresas).
2. **Senha do certificado por lote de notas:** o servidor guarda o .pfx original trancado com a senha (não mais a chave aberta protegida só pela `APP_KEY`); na emissão o navegador abre o .pfx com a senha (node-forge, como na configuração) e manda a chave só para aquele lote, sem gravar. Protege contra vazamento do banco, do backup ou do `.env` e contra login roubado.

---

## 08/12/2026 — Auditoria rápida dos comandos agendados e das bibliotecas

- **Perfil:** rápido (uma passada só, lendo o código; nada executado além das ferramentas de auditoria de bibliotecas).
- **Versão revisada:** commit `3a98bb5`.
- **Escopo:** as 6 tarefas de `routes/console.php` (`pagar:gerar-fixas`, `inter:emitir`, `inter:consultar`, `whatsapp:regua`, `backup:banco`, `lgpd:limpar`) e os serviços que elas chamam; comandos manuais (`erp:instalar`, `backup:abrir`, `legado:*`) só por cima; bibliotecas do PHP (`composer audit`, `composer outdated`) e do navegador (`npm audit`).
- **Fora do escopo:** configuração do servidor e do cron no hPanel, bibliotecas de desenvolvimento (testes, formatação), que não vão para a produção.

### Resumo

| # | Gravidade | Achado | Situação |
|---|---|---|---|
| 1 | Alta (atualizar) | Laravel 13.40.0 tem 16 alertas de segurança corrigidos no 13.44.1 (e Symfony 7.4.23 tem 4, corrigidos no 7.4.24) | Corrigido em 08/12/2026 |
| 2 | Média | Leitor de PDF (`smalot/pdfparser` 2.13.1) trava com PDF malicioso; corrigido no 2.15.0 | Corrigido em 08/12/2026 |
| 3 | Média | Boleto pago cuja baixa falha uma vez fica sem baixa para sempre, e o erro só vai para o log | Corrigido em 08/12/2026 |
| 4 | Baixa | Aviso de cobrança do WhatsApp pode sair duas vezes (botão "Enviar todos" junto com o agendador, ou clique duplo) | Corrigido em 08/12/2026 |
| 5 | Informativo | `node-forge` 1.4.3 tem um alerta baixo que não atinge o uso do ERP | Corrigido em 08/12/2026 |

**Correções (08/12/2026):**
- 1 e 2: Laravel 13.40.0 → 13.45.0 (Symfony 7.4.25/7.4.24 junto) e `smalot/pdfparser` 2.13.1 → 2.15.0. O `composer.json` passou a exigir `^13.44.1` e `^2.15`, para não voltar a uma versão com falha. `composer audit`: nenhum alerta.
- 5: `node-forge` 1.4.3 → 1.4.4, mínimo `^1.4.4` no `package.json`. `npm audit`: nenhum alerta.
- 3: a baixa automática que falha grava o motivo no boleto (`Boletos::ERRO_BAIXA`, aparece na cobrança), e a `rotina` tenta de novo, sem consultar o Inter, os boletos "recebido" sem pagamento (fora os "marcados como recebido" direto no Inter). Teste em `InterTest`.
- 4: `Regua::enviar` pega uma trava curta por aviso (`Cache::lock`) e relê o aviso antes de mandar; o segundo envio do mesmo aviso não sai. Teste em `WhatsAppTest`.
- A publicação instala as bibliotecas pelo `composer.lock` e pelo `package-lock.json`, então leva as versões novas sozinha. No PC do Cauê: `composer install` e `npm install` para ficar igual.

### 1. Alta (atualizar) — Laravel 13.40.0 com 16 alertas

**Onde:** `composer.lock` (`laravel/framework` 13.40.0; `symfony/http-kernel` e `symfony/routing` 7.4.23, `symfony/mailer` 7.4.22).

**O que acontece:** entre 27/11 e 04/12/2026 saíram 16 alertas do Laravel (1 alto, 14 médios, 1 baixo) e 4 do Symfony. Todos corrigidos no Laravel 13.44.1 e no Symfony 7.4.24.

**Conferi os três que mais pesariam no ERP e nenhum tem gatilho no código hoje:**
- *`exists`/`unique` burlado com número ou verdadeiro/falso no MySQL* (GHSA-wwq3-m3j5-wv66): só vale para coluna de **texto**. Todos os nossos `exists` são sobre `id` (número); os `unique` em texto (login, nome, documento, placa) recusariam, não liberariam.
- *Valores do `where()` lidos como `NULL`, `NOT_NULL` ou `!valor`* (GHSA-ch34-gjmh-c4hp): só quando o valor vem do usuário. Os nossos são a empresa atual e `true`, nunca da tela.
- *Número com expoente gigante trava a validação* (GHSA-c25c-x5r7-2v5m, o alto): só em `multiple_of` ou `gt/gte/lt/lte` comparando com outro campo. Não usamos nenhum dos dois.

**Os outros não foram conferidos um a um** (IP falso pelo cabeçalho Host no TrustProxies, atribuição em massa por nome normalizado, validação de array vazio, `sometimes` aninhado, XSS em componentes Blade, links assinados etc.). A atualização é pequena (versão de correção, mesma linha 13) e resolve todos, então é mais barato atualizar do que provar que cada um não se aplica.

### 2. Média — leitor de PDF trava com arquivo malicioso

**Onde:** `app/Servicos/LeitorDocumento.php` (`textoPdf`: `Parser::parseFile()->getText()`), chamado por `DespesaController::ler` (ler boleto ou guia) e `FuncionarioController::lerRecibos` (ler holerites).

**O que acontece:** o 2.14.0 corrigiu uma lentidão quadrática (CVE-2026-134129) e o 2.15.0 uma recursão sem fim em `getText()` (GHSA-2fjp-6r8q-fg35). As duas estão justamente no caminho que o ERP usa, e o PDF vem de fora (boleto de fornecedor, holerite da contabilidade).

- **Quem consegue:** quem tem `contas_pagar` e envia o arquivo, ou um fornecedor que mande um PDF montado para isso.
- **O que causa:** a requisição prende um processo do PHP até estourar o tempo ou a memória; repetido, deixa o site lento na hospedagem compartilhada. Não vaza dado.

### 3. Média — boleto pago sem baixa não é tentado de novo

**Onde:** `app/Servicos/Inter/Boletos.php` (`atualizar`, `registrarPagamento`, `rotina`).

**O que acontece:** na consulta, o boleto é gravado como "recebido" **antes** de dar a baixa. Se a baixa falhar (por exemplo, nenhuma forma de pagamento do tipo boleto ou Pix ativa, ou o banco cair no meio), o erro vai só para o log do servidor (`Log::warning`). Na próxima consulta, `rotina` só olha boletos em aberto (`Boleto::ATIVAS`), então esse fica de fora para sempre. Só volta se alguém abrir a cobrança e apertar "atualizar".

- **Efeito:** o cliente pagou, mas a cobrança continua aberta, aparece como inadimplente e a régua do WhatsApp segue cobrando.
- **Não é falha de segurança**: é dinheiro que fica sem baixa sem ninguém ver.

**Correção sugerida:** em `rotina`, tentar de novo `registrarPagamento` para boletos "recebido" sem `pagamento_id` e sem o aviso de "marcado como recebido direto no Inter"; quando falhar, gravar a mensagem no `erro` do boleto, para aparecer na tela.

**Teste de regressão:** baixa que falha na primeira consulta é feita na seguinte; enquanto falha, o boleto mostra o erro.

### 4. Baixa — aviso do WhatsApp pode sair duas vezes

**Onde:** `app/Http/Controllers/AvisoController.php` (`enviarTodos`) e `app/Servicos/WhatsApp/Regua.php` (`rotina`, `enviar`).

**O que acontece:** o agendador e o botão "Enviar todos" leem os avisos pendentes e enviam um por um, sem reservar o aviso antes. Se rodarem ao mesmo tempo (ou o botão receber dois cliques), o mesmo aviso sai duas vezes. O `withoutOverlapping` do agendador só impede duas rodadas do próprio agendador.

- **Efeito:** o cliente recebe a mesma cobrança duas vezes, e a Meta pode cobrar as duas mensagens.

**Correção sugerida:** antes de mandar, "pegar" o aviso com uma gravação condicional (`Aviso::whereKey($id)->whereIn('situacao', [...])->update(['situacao' => 'enviando'])`); se não mudou nenhuma linha, outro já pegou e pula.

### 5. Informativo — `node-forge`

**Onde:** `resources/js/Pages/Configuracoes/Nfse.jsx` (lê o certificado `.pfx` no navegador e devolve certificado e chave em PEM).

**O que acontece:** o alerta (GHSA-w73w-hhm4-q25p, baixo) é sobre chave RSA de mais de dois primos e assinaturas. O ERP não assina nada no navegador, e certificado ICP-Brasil usa chave comum de dois primos. Não atinge; atualizar junto só para limpar o alerta.

### O que foi conferido e está ok

- **Isolamento por empresa:** as 6 tarefas rodam empresa por empresa com `EmpresaAtual::como()`; nenhuma consulta de negócio fica sem empresa.
- **Baixa do boleto:** trava a linha (`lockForUpdate`) e confere `pagamento_id` antes de baixar; a consulta do agendador e o botão "atualizar" não baixam duas vezes. Boleto "marcado como recebido" direto no Inter não vira dinheiro sozinho.
- **Contas fixas:** índice único (`recorrente_id`, `competencia`) impede conta duplicada, mesmo com a tela e o agendador ao mesmo tempo.
- **Backup:** fica em `storage/app/private/backups` (fora da pasta pública), guarda os dias configurados e é apagado depois disso; os nomes das tabelas vêm do banco e os valores passam por `quote`. A cópia do Drive sai criptografada (AES-256 com chave por PBKDF2-SHA256, 200 mil voltas, sal aleatório); arquivo adulterado não abre (o `gzip` acusa).
- **LGPD:** por empresa, com os mesmos bloqueios do botão de anonimizar; `--simular` para conferir antes.
- **Agendador:** o cron chama `schedule:run` pela linha de comando; nenhuma rota da web dispara tarefa.
- **Comandos manuais:** `erp:instalar` pede a senha (mínimo 6, sem senha padrão); nenhum é chamado pela web.
- **Bibliotecas abandonadas:** nenhuma.

### Limites desta auditoria

- Uma passada só; nenhum achado passou por revisão independente.
- Dos alertas do Laravel e do Symfony, só os três de maior peso foram conferidos contra o código.
- A configuração do cron, as permissões das pastas no servidor e o `.env` de produção não foram vistos.

---

## 08/12/2026 — Auditoria rápida das telas da gestão (rotas com login)

- **Perfil:** rápido (uma passada só, lendo o código; sem execução e sem revisão independente de cada achado). Continuação da auditoria de 21/11/2026, que deixou as telas da gestão de fora.
- **Versão revisada:** commit `99ab923`, sem alterações locais.
- **Escopo:** todas as rotas de `routes/web.php` dentro de `auth` (permissões das rotas e conferências dentro dos controladores), isolamento por empresa (escopo global, consultas diretas `DB::table`, modelos sem `PertenceAEmpresa`, validações `exists`/`unique`, vinculação de rotas), envio e download de arquivos, planilhas (CSV), HTML cru nas telas, SQL montado com texto, atribuição em massa, OAuth do backup.
- **Fora do escopo:** o que já foi auditado em 21/11 (rotas públicas e API do PDV), comandos agendados, bibliotecas, configuração do servidor.

### Resumo

| # | Gravidade | Achado | Situação |
|---|---|---|---|
| 1 | Média | Quem tem a permissão `usuarios` ou `configuracoes` consegue virar acesso total | Corrigido em 08/12/2026 |
| 2 | Média | Quem tem `configuracoes` pode desviar o backup do servidor inteiro (ERP e sistema atual) para o próprio Google Drive | Corrigido em 08/12/2026 |
| 3 | Média | Sem `mensalidade_valor`, dá para baixar o valor de uma mensalidade encerrando e cadastrando de novo | Corrigido em 08/12/2026 (opção a) |
| 4 | Baixa | Comprovante de conta a pagar é guardado com a extensão que o navegador mandou e aberto na própria tela | Corrigido em 08/12/2026 |
| 5 | Baixa | Aparelho do PDV aceita unidade de outra empresa | Corrigido em 08/12/2026 |

Os achados 1 e 2 têm a mesma raiz: as chaves do grupo **Sistema** valiam, na prática, o mesmo que o nível fixo de acesso total, mas o catálogo e a tela de níveis não diziam isso.

**Correções (08/12/2026, decisão em `12-decisoes.md`):**
- 1: `configuracoes` e `usuarios` só valem no nível fixo (`Nivel::SO_ACESSO_TOTAL` em `app/Models/Nivel.php`). Saem da tela de níveis (com aviso), a validação recusa e, se estiverem gravadas num nível comum, `permite()` e o menu ignoram. A tela de edição não devolve a chave antiga, então salvar o nível limpa o que estava gravado.
- 2: além de exigir `configuracoes` (agora só acesso total), a tela de backup só abre na empresa dona do servidor, a primeira cadastrada (`BackupController::donoDoServidor`). Com uma segunda empresa, o administrador dela não alcança o backup do servidor inteiro.
- 4: o comprovante é guardado com a extensão deduzida do conteúdo (`guessExtension`) e aberto com tipo fixo (PDF ou imagem). Arquivo antigo com outra extensão é baixado, não aberto na tela, a menos que o conteúdo seja PDF ou imagem (lido pelo servidor): aí abre com esse tipo fixo (10/12/2026).
- 5: `unidade_id` do aparelho validado com `Rule::exists` filtrando a empresa.
- Testes de regressão em `tests/Feature/SegurancaGestaoTest.php`. O nível Gerente dos testes deixou de ter `configuracoes` (passou a ter `convenios`).
- 3 (opção a): `Contratos::criar` confere se o mesmo veículo ou cliente teve mensalidade encerrada nos últimos N dias (padrão 60, `mensalidade_recadastro_dias` em Empresa › Padrões de mensalidade) com valor maior que o novo; se sim, exige `mensalidade_valor`. Conta também encerramento de hoje ou agendado. Término por reajuste não conta, reconhecido pela nova versão (`anterior_id`) e não pelo motivo (texto livre). Os dois atalhos (motivo "Reajuste" digitado e encerramento de hoje com outro carro) foram achados na revisão do mesmo dia. Vale para as três entradas (veículo, cadastro de veículo e aprovação da fila). Testes em `ContratosTest`.

### 1. Média — `usuarios` ou `configuracoes` viram acesso total

**Onde:** `app/Http/Controllers/UsuarioController.php` (`store`, `update`, `validar`) e `app/Http/Controllers/NivelController.php` (`update`).

**O que acontece:**
- Com `usuarios`: a pessoa cria um usuário novo no nível fixo (acesso total) com uma senha que ela escolhe, ou troca a senha de um usuário de acesso total que já existe, e entra com ele. A única trava é "ninguém muda o próprio nível" e "sempre sobra um acesso total"; nenhuma impede dar a outro (ou a uma conta nova) mais do que a pessoa tem.
- Com `configuracoes`: a pessoa edita o próprio nível (que não é fixo) e marca todas as permissões, inclusive `usuarios`. `validar` só confere se as chaves existem no catálogo.

- **Quem consegue:** um usuário de nível intermediário que recebeu `usuarios` (por exemplo, para destravar PIN ou ver o registro de atividades) ou `configuracoes` (para mexer em preços e serviços).
- **O que ganha:** todas as permissões: estornos, descontos, contas a pagar, NFS-e, credenciais do Inter.
- **Atenuante:** tudo fica no registro de atividades (`usuario_criado`, `usuario_alterado`, `nivel_alterado`).
- **A conferir:** quais níveis de produção têm `usuarios` ou `configuracoes` além do fixo. Se nenhum tiver, o risco hoje é zero, mas a tela deixa dar sem aviso.

**Correção sugerida:** a regra "ninguém concede o que não tem", conferida no servidor:
- `NivelController`: quem não é do nível fixo não grava permissão que ele mesmo não tem, e não edita o próprio nível.
- `UsuarioController`: quem não é do nível fixo não põe ninguém num nível com permissão que ele não tem, e não altera (senha, nível, PIN) um usuário cujo nível tenha permissão que ele não tem.

**Teste de regressão:** usuário com `usuarios` (sem acesso total) tenta criar usuário no nível fixo e trocar a senha de um acesso total: 403/erro. Usuário com `configuracoes` tenta pôr `usuarios` no próprio nível: erro.

### 2. Média — o backup do servidor inteiro pode ir para o Drive de quem tem `configuracoes`

**Onde:** `app/Http/Controllers/BackupController.php` (`salvar`, `conectar`, `retorno`), `app/Servicos/Backup/GoogleDrive.php` (`integracao()`, sem filtro de empresa), `app/Console/Commands/BackupBanco.php` (banco do ERP e do sistema atual).

**O que acontece:** a integração do Drive é uma só para o servidor (de propósito: "o backup é do servidor inteiro"). Mas a tela fica em `permissao:configuracoes`. Quem tem essa chave troca o ID do cliente do Google e a senha do backup (a senha antiga não é pedida), conecta a própria conta do Google e aperta "Fazer backup agora". O arquivo completo dos dois bancos (CPF, telefones, endereços, hashes de senha) vai para o Drive dela, aberto com a senha que ela escolheu.

- **Hoje (uma empresa):** é outra forma do achado 1, só que pior: entrega também o banco do sistema atual e sai do servidor, onde o registro de atividades não alcança.
- **Com mais de uma empresa (SaaS):** o administrador de qualquer empresa recebe os dados de todas. Aí passa a ser alta.

**Correção sugerida:** a tela de backup do Drive fica só para o nível fixo agora, e, antes de ter uma segunda empresa, só para o dono do servidor (por exemplo, uma chave no `.env` que diz qual usuário pode). Trocar a senha do backup deve pedir a senha atual.

**Teste de regressão:** usuário com `configuracoes` sem acesso total recebe 403 em `/configuracoes/backup*`.

### 3. Média — encerrar e recadastrar a mensalidade contorna `mensalidade_valor`

**Onde:** `routes/web.php` (`/mensalidades/{contrato}/encerrar` e `/veiculos/{veiculo}/mensalidade` em `permissao:livre`), `app/Http/Controllers/ContratoController.php` (`store`), `app/Servicos/Contratos.php` (`criar`, `encerrar`).

**O que acontece:** reajustar o valor exige `mensalidade_valor`. Mas qualquer usuário pode encerrar a mensalidade com data de ontem (só não pode ser antes do início) e cadastrar outra no mesmo veículo, com o valor que quiser. O efeito é o mesmo de um reajuste para baixo, sem a permissão.

- **Atenuante:** o registro de atividades guarda o encerramento e a nova mensalidade com o valor.
- **Por que é decisão de negócio:** cadastrar mensalista com valor livre é o dia a dia do balcão (decisão de 10/11/2026: sem a permissão, só não muda o valor da primeira cobrança). Não há tabela de preço de mensalidade para comparar.

**Opções:** (a) mensalidade nova num veículo (ou cliente) que teve mensalidade encerrada nos últimos N dias exige `mensalidade_valor` se o valor for menor que o da anterior; (b) encerrar com data passada exige `mensalidade_valor`; (c) aceitar o risco e só mostrar o caso num relatório de conferência.

### 4. Baixa — comprovante guardado com a extensão do navegador

**Onde:** `app/Servicos/Despesas.php` (`guardarComprovante`: `getClientOriginalExtension()`), `app/Http/Controllers/DespesaController.php` (`comprovante`: `Storage::response`, abre na própria aba).

**O que acontece:** a regra `mimes:pdf,jpg,...` olha o **conteúdo** do arquivo, não o nome (conferido em `ValidatesAttributes::validateMimes`). Um arquivo que começa como PDF mas se chama `x.html` passa e é guardado como `.html`. Ao abrir o comprovante, o servidor responde como página do próprio ERP.

- **Quem consegue:** quem tem `contas_pagar`; a vítima é outra pessoa com `contas_pagar` que abre o comprovante.
- **Por que é baixa:** em produção a CSP bloqueia script embutido (`script-src 'self' 'nonce-…'`), então sobra só HTML falso dentro do domínio (por exemplo, uma tela imitando o login). No computador local, sem CSP, o script rodaria.
- O mesmo padrão existe na fatura do cartão (`Cartoes::importar`), mas ali o arquivo é baixado, não aberto (`download`), e a regra `extensions:ofx,csv,txt` confere o nome.

**Correção sugerida:** guardar com a extensão deduzida do conteúdo (`$f->guessExtension()`) e, ao servir, mandar o tipo fixo dessa extensão (PDF ou imagem).

**Teste de regressão:** enviar um PDF chamado `teste.html` como comprovante: fica guardado como `.pdf` e volta como `application/pdf`.

### 5. Baixa — aparelho aceita unidade de outra empresa

**Onde:** `app/Http/Controllers/AparelhoController.php` (`store` e `update`: `exists:unidades,id` sem filtro de empresa).

**O que acontece:** o aparelho grava o `unidade_id` de uma unidade de outra empresa. Não dá acesso a dados dela (todas as consultas do PDV continuam filtradas pela empresa do aparelho); só deixa o aparelho preso numa unidade que não existe para ele. Hoje, com uma empresa só, não acontece.

**Correção sugerida:** `Rule::exists('unidades', 'id')->where('empresa_id', …)`, como em `UsuarioController`.

### O que foi conferido e está ok

- **Bloqueio por padrão:** `PermissaoDeclarada` barra rota sem permissão declarada; `Permissao` confere usuário ativo e acesso à gestão em toda requisição.
- **Isolamento por empresa:** escopo global fecha a consulta quando não há empresa; troca de `empresa_id` num registro é bloqueada. A vinculação de rotas (`{cliente}`, `{despesa}`…) passa pelo escopo, então ID de outra empresa dá 404.
- **Consultas diretas (`DB::table`):** as de relatório e resultado filtram `empresa_id`; as outras partem de registros já filtrados. `NumeracaoClientes` (sem filtro) só é chamada por comando.
- **Modelos sem `PertenceAEmpresa`** (itens de cobrança, pagamento e fatura, faixas e pacotes de tarifa, modelo de veículo): só são lidos a partir do registro pai, já filtrado.
- **IDs vindos da tela** (`forma_pagamento_id`, `fornecedor_id`, `conta_id` etc. validados só como número): os serviços buscam pelo modelo filtrado (`FormaPagamento::find`, `PlanoContas::lancavel`…) antes de gravar. Rotas aninhadas conferem o pai (`ContratoServicoController`).
- **Conferências dentro do controlador** nas rotas livres: débito/crédito exigem `contas_editar`; desconto exige `desconto` (em `Baixa`, `Cobrancas` e na emissão); valor da primeira cobrança exige `mensalidade_valor`; anotação só do próprio autor.
- **SQL:** nenhum trecho montado com texto da tela; buscas usam parâmetros.
- **Atribuição em massa:** nenhum `create`/`update` com `$request->all()`; nenhum modelo com `$guarded = []`.
- **XSS:** nenhum HTML cru com dados; logo da impressão é redesenhada pelo servidor (`imagecreatefromstring`).
- **Planilhas (CSV):** `Csv::baixar` neutraliza texto que começa com `=`, `+`, `-` ou `@` (nomes vindos do cadastro público).
- **OAuth do Google:** `state` aleatório conferido com `hash_equals`.
- **Arquivos:** guardados fora da pasta pública, com nome UUID; o download confere a permissão da rota e o registro pela empresa.

### Limites desta auditoria

- Uma passada só; nenhum achado passou por revisão independente.
- Nada foi executado; as conclusões vêm da leitura do código.
- As regras de cálculo (tarifa, convênio, cobrança) não foram revisadas como segurança; os testes automáticos de dinheiro cobrem a parte de valor.
- Os níveis e permissões cadastrados em produção não foram vistos (achados 1 e 2).

---

## 21/11/2026 — Auditoria rápida das rotas públicas e da API do PDV

- **Perfil:** rápido (uma passada só, lendo o código; sem execução e sem revisão independente de cada achado).
- **Versão revisada:** commit `e6c7e6c` (com alterações locais em `deploy/rsync-excluir.txt`, fora do escopo).
- **Escopo:** rotas públicas de `routes/web.php` (`/login`, `/cadastro`, `/atualizar`, `/c/`, `/privacidade`, webhook do WhatsApp), toda a API do PDV (`routes/api.php`).
- **Fora do escopo:** telas da gestão (rotas com login), configuração do servidor, bibliotecas.
- **Webhook do Inter:** não existe. O Inter funciona só por consulta a cada 10 minutos (`routes/console.php`), então não havia o que auditar.

### Resumo

| # | Gravidade | Achado | Situação |
|---|---|---|---|
| 1 | Média | O celular recebe a versão protegida dos PINs de todos, e ela se quebra em minutos | Corrigido em 21/11/2026 |
| 2 | Média | A fila sem internet aceita qualquer autor, sem PIN, e saída com data de até 7 dias atrás | Corrigido em 21/11/2026 |
| 3 | Baixa | A assinatura do webhook do WhatsApp é opcional | Corrigido em 21/11/2026 (conferir se a chave está preenchida em produção) |

**Correções (21/11/2026, decisão em `12-decisoes.md`):**
- 1: o pacote leva só uma dica do PIN (2 caracteres da versão sem internet; gerente 1), que vale para dezenas ou centenas de PINs. O celular não guarda mais nenhuma versão completa.
- 2: cada ação da fila leva o PIN trancado com a chave pública do servidor (RSA por empresa) e preso ao uuid da ação. Quem fez sai do PIN conferido no servidor; o `usuario_id` do celular é ignorado. PIN errado, ausente ou de outra ação vira pendência. Saída que chega mais de 60 minutos depois de feita é lançada e vai para conferência.
- 3: o webhook recusa avisos quando a chave secreta do aplicativo está vazia, e a chave é obrigatória na tela de configuração.
- Testes de regressão em `PdvSemInternetTest`, `WhatsAppTest` e `tests/js/pin.test.mjs`.
- Observação menor (também em 21/11/2026): o cadastro de PIN trava depois de 5 senhas erradas por minuto (por login e IP), como a tela de login; com o código de cadastro, 5 códigos errados por minuto por IP. PIN recusado pelas regras não conta.

Os achados 1 e 2 têm a mesma causa: no modo sem internet, o servidor confia no celular. A correção do 2 (conferir o PIN na sincronização) é o que permite resolver o 1 sem quebrar o funcionamento offline. É uma mudança de regra do PDV: decidir e registrar em `12-decisoes.md` antes de corrigir.

### 1. Média — o celular recebe os PINs de todos, e eles se descobrem em minutos

**Onde:** `app/Servicos/Pdv/SemInternet.php` (montagem do pacote, campos `usuarios[].h` e `pin_sal`); rota `GET /api/pdv/pacote`.

**O que acontece:** para funcionar sem internet, o pacote manda para o celular a versão protegida (PBKDF2, 100 mil rodadas) do PIN de cada usuário da unidade, gerentes incluídos, junto com o sal. O PIN tem 4 números, cerca de 10 mil combinações. Como o sal é o mesmo para a empresa inteira, uma única passada pelas 10 mil combinações revela os PINs de todos ao mesmo tempo. Estimativa (sem medição): alguns minutos num PC comum.

- **Quem consegue:** qualquer operador com um celular pareado, ou quem pegar o celular de um operador.
- **O que ganha:** o PIN de gerente, que vale também online para retirada, fechamento de caixa e cancelamento (`CaixaPdvController`, `EstadiaPdvController::cancelar`). O registro de atividades mostra o gerente como autor.
- **Por que a trava não ajuda:** a trava de 5 erros por minuto (`Pins::conferir`) não vale para quem testa no próprio computador.

**Correção sugerida:** parar de mandar uma versão do PIN que permita conferência exata. O celular aceita o PIN sem conferir, ou confere só uma "dica" curta que muitos PINs compartilham. A conferência de verdade acontece no servidor, na sincronização (achado 2). No mínimo, tirar do pacote os usuários gerentes, porque o modo sem internet só faz entrada e saída.

**Teste de regressão:** o pacote não contém nenhum dado que permita confirmar um PIN exato (nem o de gerente).

### 2. Média — a fila sem internet aceita qualquer autor, sem PIN, e saída com data de até 7 dias atrás

**Onde:** `app/Servicos/Pdv/SemInternet.php` (`executar`, `quando`, `DIAS_MAX`; a conferência da saída enviada tarde em `app/Modulos/Estacionamento/Servicos/Pdv/EstadiasSemInternet.php`); rota `POST /api/pdv/sincronizar`.

**O que acontece:** o servidor aceita o `usuario_id` que o celular informar, sem conferir PIN nenhum. A hora da ação (`feita_em`) também vem do celular e pode ser de até 7 dias atrás. Na tela online, a saída só pode voltar 20 minutos (`PdvController::momento`).

**Cenário:** o carro ficou 10 horas; o operador manda pela fila uma saída "1 hora depois da entrada", em nome de outro colega. O servidor calcula a tarifa nessa hora inventada, o valor cobrado bate com o cálculo, a ação entra como **ok** e não aparece nas pendências. Resultado: cobrança menor que a devida, com a autoria atribuída a outra pessoa.

**Correção sugerida:** cada ação da fila leva o PIN digitado no celular, e o servidor confere esse PIN com o `usuario_id`; se não bater, a ação vira pendente. Toda saída cuja hora fique muito antes do momento da sincronização deveria virar pendência para alguém conferir, e não entrar direto como ok.

**Teste de regressão:** ação da fila com PIN errado ou sem PIN fica pendente; saída com hora muito antiga fica pendente mesmo com o valor batendo.

### 3. Baixa — a assinatura do webhook do WhatsApp é opcional

**Onde:** `app/Http/Controllers/WhatsAppWebhookController.php` (`receber`) e `app/Http/Controllers/WhatsAppController.php` (`credenciais`, campo `app_secret` opcional).

**O que acontece:** sem a "chave secreta do app" preenchida, a assinatura não é conferida. Qualquer pessoa que saiba o ID da conta (`waba_id`) pode mandar avisos falsos de mudança nos modelos de mensagem, por exemplo "DISABLED" ou "REJECTED" (`Modelos::atualizarSituacao`), o que pode atrapalhar os avisos de cobrança. Falsificar o status de entrega de uma mensagem é bem mais difícil, porque exige o ID da mensagem.

**A conferir:** se a `app_secret` está preenchida em produção (a configuração não está no código).

**Correção sugerida:** tornar `app_secret` obrigatório e recusar o webhook quando ela estiver vazia.

### O que foi conferido e está ok

- **Login:** mensagem igual para login inexistente e senha errada, tempo de resposta igualado, limite de 5 tentativas por minuto por login + IP, sessão renovada ao entrar.
- **`/c/{token}`:** código de 24 caracteres aleatórios. A página mostra só o primeiro nome, os itens e os dados do boleto.
- **`/atualizar/{token}`:** código de 40 caracteres. A conferência pela placa trava o link por 30 minutos depois de 5 erros; a liberação fica na sessão de cada link.
- **`/cadastro`:** campo escondido contra robôs, limite de 10 envios por hora por IP; só cria cadastro pendente.
- **Pareamento do PDV:** código de 6 dígitos que vale 15 minutos, limite de 10 tentativas por minuto; token de 64 caracteres, no banco só o hash; a empresa vem do aparelho, não da requisição.
- **XSS:** nenhum `dangerouslySetInnerHTML` com dados das telas (o único `innerHTML` é do componente de ícones).

**Observação menor (corrigida em 21/11/2026):** `POST /api/pdv/pin/cadastrar` também confere login e senha, com limite de 20 por minuto por IP, mais folgado que o da tela de login (5 por minuto). Vale alinhar os dois.

### Limites desta auditoria

- Uma passada só; nenhum achado passou por revisão independente.
- Nada foi executado; as conclusões vêm da leitura do código.
- As telas da gestão (rotas com login) não foram revisadas.
