# Memória técnica do Multicash

## Marca e UUIDs públicos

- `platform_public_ids` associa UUIDs v4 a hotel, recurso e ID interno. O registro é criado sob demanda e reutilizado em novas requisições.
- `app/public_ids.php` valida o formato e resolve a associação no hotel atual. Links numéricos de fichas retornam 404. A autorização existente continua obrigatória.
- O SQLite da plataforma migra para a versão 6, o SQLite operacional para a versão 8 e o MySQL para as versões 4 da plataforma e 2 do esquema compartilhado. Apenas o nome padrão antigo do programa é atualizado.
- O MCP anuncia `multicash_` e aceita o prefixo anterior em chamadas existentes. IDs internos da API e do MCP continuam estáveis.
- `MULTICASH_*` tem prioridade sobre `CASHPLUS_*`. O prefixo anterior, as chaves de cifragem, cookies, bloqueios e caminhos antigos permanecem disponíveis para compatibilidade.
- O [run 51215583139](https://github.com/wfuzatto/multicash/actions/runs/51215583139) concluiu os testes e a publicação FTP com conferência dos arquivos. A página pública de `https://multicash.inf.br/` abriu com a marca atualizada. O painel autenticado em produção não foi alterado durante essa verificação.

## Campos dos tokens nos cartões

- Cada cartão apresenta seu próprio campo. A exibição por JavaScript usa o POST autenticado existente, com CSRF, verificação de hotel, auditoria e resposta sem cache. Sem JavaScript, a solicitação retorna ao cartão correspondente.
- O campo começa vazio após recarregar a página. A cópia e a ocultação operam apenas no cartão selecionado. Tokens revogados ou antigos sem cópia cifrada não são exibidos.
- Os testes HTTP cobrem dois cartões, autorização e CSRF. A interface foi validada no Chrome com dois tokens de teste.
- O [run 51209531908](https://github.com/wfuzatto/multicash/actions/runs/51209531908) concluiu a validação e a publicação FTP com verificação dos arquivos.

## Tabelas compartilhadas no MySQL

- O MySQL usa `cp_p_*` para a plataforma e `cp_s_*` para todos os hotéis. O identificador `tenant_id` integra as chaves primárias, índices únicos e referências entre tabelas operacionais.
- `app/mysql-shared.php` aplica o escopo às consultas, gravações e junções do adaptador. Os bloqueios de escrita continuam separados por hotel.
- A atualização congela as tabelas antigas com uma renomeação para `cp_a_*`, copia os registros em transação e verifica hashes, contagens e referências.
- `app/mysql-archive.php` cria um backup cifrado e autenticado das tabelas antigas antes da exclusão. A restauração por CLI recusa sobrescrever tabelas existentes. O procedimento está em `README.md`.
- `tests/mysql-shared-migration.php` verifica a migração de dois hotéis com IDs coincidentes, isolamento, limpeza, rejeição de chave incorreta e restauração. O teste usa uma base local vazia dedicada.
- A validação local executou 27 testes de domínio, 82 verificações HTTP, 102 verificações multitenant e 36 verificações MySQL. Os testes de migração e TLS com impressão digital também passaram.
- O [run 51168566186](https://github.com/wfuzatto/multicash/actions/runs/51168566186) concluiu a publicação FTP. A página inicial e o dashboard do Hotel Fazenda Vista Alegre abriram por HTTPS com dados existentes. Após autorização, o painel verificou o backup cifrado e removeu as 46 tabelas arquivadas.
- O MCP continua usando os tokens da plataforma para selecionar o hotel. Testes HTTP com dois hotéis em MySQL validam IDs externos coincidentes, bloqueio de acesso cruzado, escopos, revogação e checkout idempotente. Os argumentos MCP são verificados pelo esquema publicado e a consulta de saldo ignora créditos vencidos sem gravar lançamentos. REST usa a mesma consulta de saldo.
- O [run 51206039729](https://github.com/wfuzatto/multicash/actions/runs/51206039729) concluiu os testes, incluindo MySQL com TLS, e a publicação por FTP com verificação dos arquivos.
- O SQLite legado mantém arquivos separados por hotel.

## Página única de acesso e cadastro

- `app/public_auth.php` reúne os formulários Entrar, Hotel e Cliente no mesmo cartão. As rotas existentes abrem a aba correspondente e aceitam os mesmos envios ao servidor.
- `assets/public-auth.js` alterna os formulários e a seleção de hotel sem recarga, atualiza o endereço e responde à navegação do navegador. `assets/marketing.css` define a apresentação responsiva.
- A busca continua em `assets/hotel-search.js`, com sugestões limitadas. Sem JavaScript, os links e a busca pelo servidor continuam disponíveis.


## Busca de hotéis e validação de integração

- O cadastro público consulta `?page=hotel_search&q=...` após pelo menos 3 letras ou números. A busca retorna até 8 hotéis ativos com assinatura ativa, sem carregar a lista completa na página. Há limite de tentativas por endereço e alternativa sem JavaScript.
- `assets/hotel-search.js` oferece sugestões com navegação por teclado e cancela buscas anteriores.
- `POST /api.php/validate` e `multicash_validate` verificam a estrutura do payload sem gravar dados. Exigem `integration:validate` e o escopo da operação. As regras de negócio permanecem na operação real.
- Clientes aninhados em reserva e checkout usam a mesma sincronização por identificador externo da operação de cliente.


## API e MCP de integração

- `app/integration_tokens.php` cria tokens aleatórios por hotel, guarda apenas o hash e controla escopos e revogação. O token aparece uma vez para o administrador que o criou.
- A versão 4 da plataforma adiciona a tabela de tokens. O MySQL atualiza a versão do esquema da plataforma de forma aditiva e preserva as chaves legadas.
- `app/integration_operations.php` compartilha as operações REST e MCP. O MCP responde por JSON-RPC HTTP, filtra ferramentas por escopo e verifica a origem quando presente.
- `api.php`, `mcp.php` e `openapi.php` são os pontos de entrada. A documentação pública e o texto para a thread do Desbravador ficam em `?page=integration_docs`.
- Os testes multitenant cobrem emissão, hash, exibição única, isolamento, escopos, revogação, REST, MCP e OpenAPI. A validação do SQL da instalação real do Desbravador permanece pendente.
- Os cadastros públicos usam cartões de navegação em `app/public_auth.php` e `assets/marketing.css`.

## Estado em 17/12/2026

O projeto está implementado em PHP 8.2 com PDO SQLite e interface web em português. A pasta de trabalho é `C:\xampp\htdocs\cashplus`. A instalação local responde em [http://localhost/cashplus/](http://localhost/cashplus/). O esquema atual do banco é a versão 6, com migração automática da versão 5.

A referência Fidelimax foi consultada em modo de leitura e seu mapa está em `docs/REFERENCIA_FIDELIMAX.md`. O espelho definido é [wfuzatto/multicash](https://github.com/wfuzatto/multicash). Ele estava público e vazio na primeira verificação.

## Arquitetura

- A plataforma é multitenant. `app/tenancy.php` mantém o registro central em `storage/platform.sqlite` e provisiona um SQLite e uma chave próprios em `storage/tenants/` para cada novo hotel.
- O identificador interno vincula a sessão ao banco. O login usa e-mail e senha. A chave Bearer identifica a empresa na API. Links privados e URLs antigas continuam compatíveis.
- `app/platform_web.php` oferece cadastro, login e administração central independente. Cada cadastro seleciona um plano e aguarda aprovação. O primeiro administrador da plataforma é criado por CLI ou por configuração inicial protegida. Contatos comerciais pertencem à plataforma.
- O banco antigo continua em `storage/cashplus.sqlite` como ambiente legado. A chave antiga permanece em `storage/secret.key` ou na configuração anterior. Os links antigos do portal permanecem disponíveis.
- O worker percorre os hotéis ativos e mantém fila, credenciais e regras isoladas. Os testes em `tests/multitenant.php` cobrem criação, sessões cruzadas, API, portais, suspensão, chaves distintas, legado e worker.

- `index.php` e `app/controller.php` recebem as requisições. `app/views.php`, `app/pages.php` e `app/management.php` renderizam o painel e o portal.
- `app/database.php` abre o SQLite, ativa chaves estrangeiras e WAL e executa migrações. `app/schema.sql` cria o banco novo. Os arquivos `app/migrate-2.sql` a `app/migrate-6.sql` atualizam bancos anteriores.
- `app/commercial.php` apresenta a página pública e registra pedidos de demonstração no banco central. `?page=login` abre o acesso da equipe. Administradores da plataforma consultam, marcam e excluem solicitações.
- `app/loyalty.php` concentra clientes, regras, checkout, resgates, vencimentos, estornos, pesquisas e indicações. Valores monetários usam centavos inteiros. Percentuais usam pontos-base.
- O extrato é imutável. Lotes de crédito controlam validade e consumo pelo vencimento mais próximo. Operações financeiras usam transações de escrita serializadas. A mesma referência com os mesmos dados é idempotente.
- `app/rewards.php` controla pontos, catálogo, estoque e vouchers. Pontos são separados do cashback e não expiram.
- `app/notifications.php` renderiza mensagens e integra SMTP com TLS e modelos da API oficial do WhatsApp. `app/worker.php` agenda eventos, verifica consentimento e processa a fila. Credenciais são cifradas com uma chave em `storage/`.
- `app/engagement.php` sincroniza reservas, prepara avisos pré-chegada e classifica comentários por palavras e negações em português. `app/engagement_pages.php` apresenta reservas e análise de avaliações.
- Avaliações externas entram pelo painel, CSV ou API. Origem e identificador evitam duplicidade. Notas usam escalas 5 ou 10 com até duas casas decimais.
- `app/api.php` oferece checkout, saldo e resgate por POST autenticado com chave Bearer. O contrato é genérico para integração com o PMS.
- `app/reports.php` calcula métricas e exporta CSV. A receita de campanha é atribuída na estadia. O ROI estimado usa receita menos custos de campanha e cashback, dividido pelos custos.
- O acesso usa sessões, CSRF, senhas com hash, controle de papéis e auditoria. Administradores gerenciam regras, canais, usuários e estornos. Operadores realizam as operações permitidas no painel.
- `.github/workflows/publish.yml` valida a branch `main` e publica arquivos permitidos por FTP. `.github/scripts/deploy.php` verifica o destino e, se configurada a URL, a proteção HTTPS. Dados e credenciais de `storage/` ficam fora da publicação.
- O workflow usa os Secrets existentes `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `FTP_PATH` e `FTP_PORT`. Os arquivos enviados são relidos por FTP e conferidos por SHA-256. A verificação HTTPS usa a URL opcional `LOCAWEB_SITE_URL`.
- A configuração inicial remota exige HTTPS e token de uso inicial. As instruções e os nomes dos Secrets estão em `docs/PUBLICACAO.md`.

## Regras e limites

- Padrão inicial de 5% de cashback, mínimo de R$ 10 para resgate, máximo de R$ 500 por operação, até 100% da compra e validade de 12 meses. É possível alterar os valores no painel.
- A regra mais específica vence. Em empate, o tipo de estadia tem prioridade e depois a regra mais recente.
- O checkout registra a saída e libera o crédito. Checkouts futuros são recusados. Um cancelamento de crédito depende de saldo suficiente para reversão.
- O bônus de indicação ocorre uma vez no cadastro do indicado, quando habilitado. Pontos por estadia são opcionais e começam desativados.
- Pesquisas são vinculadas à estadia e aceitam uma resposta por estadia. O portal usa link privado renovável.
- A pré-chegada considera reservas confirmadas entre hoje e a antecedência configurada. Revisões de reserva invalidam avisos pendentes. Um aviso já enviado não é repetido para o mesmo cliente, reserva e data.
- A análise de texto é heurística e precisa de revisão humana em casos ambíguos. A plataforma não consulta diretamente os provedores de avaliações.
- A frequência divide os dias distintos de visita pelo número de clientes no período. A taxa de retorno considera clientes com pelo menos dois dias de visita no período.
- A fila revalida a autorização do canal antes do envio e permite cinco tentativas. Uma falha após a aceitação pelo provedor pode resultar em repetição.

## Validação

- `php tests/run.php` cobre validação, idempotência, regras, limites, resgate, estorno, vencimento, pontos, indicação, vouchers, pesquisa, consentimento, fila, migração, sorteios, campanhas e autenticação.
- `php tests/http.php` usa um servidor temporário e banco isolado para validar páginas, configuração inicial, CSRF, cadastro, checkout, portal e API.
- A sintaxe dos arquivos PHP foi verificada com `php -l`. O painel foi conferido no navegador com dados sintéticos em uma cópia temporária, removida após a verificação. A instalação local não recebeu usuários de teste.
- A proteção HTTP de `storage/` foi conferida no Apache local.
- Os 20 testes de domínio, as 53 verificações HTTP e a sintaxe de 21 arquivos PHP passaram. Os testes incluem pré-chegada, revisão de reservas, consentimento, importação, classificação e migrações.
- As novas telas de reservas, avaliações e notificações foram conferidas no navegador em uma cópia isolada com dados sintéticos, removida após a verificação.
- O instalador `bin/worker-task.ps1` passou na validação de sintaxe e na simulação. O ambiente de execução negou acesso ao Agendador do Windows, por isso a tarefa ainda precisa ser registrada no Windows de destino.
- `php tests/deploy.php` valida o manifesto, a configuração FTP e a autorização da configuração inicial remota.
- `python3 tests/ftp_transport.py` testa em loopback o envio FTP simples, a renomeação, a leitura de retorno e a verificação do destino com o PHP disponível no PATH.

## Pendências de implantação

- Criar o administrador, ajustar a URL pública, registrar a tarefa do worker conforme o `README.md` e cadastrar credenciais válidas de SMTP e WhatsApp.
- Validar a entrega real com o provedor e aprovar os modelos do WhatsApp. Nenhuma mensagem externa foi enviada nos testes.
- Conectar o PMS real ao contrato descrito no `README.md`. Não há conector específico de fornecedor instalado.
- Conectar fontes externas de avaliações por um conector autorizado ou importar CSV. A busca direta nesses provedores ainda não está implementada.
- Validar HTTPS, permissões, backup, restauração, retenção de dados e regras comerciais e legais antes de disponibilizar em produção.
- A arquitetura separa bancos SQLite por hotel. Para alta concorrência ou múltiplos servidores, avaliar armazenamento compartilhado ou migração para um banco de servidor. O cadastro ainda não inclui cobrança ou verificação de e-mail.
- A publicação na Locaweb depende dos Secrets, da pasta FTP e da URL HTTPS descritos em `docs/PUBLICACAO.md`. A integração não permite ler valores dos Secrets existentes.
- A primeira execução do GitHub Actions aprovou a validação e interrompeu a publicação antes do FTPS por diferença nos nomes dos Secrets. O workflow foi ajustado aos nomes informados na imagem do usuário.
- O [run 50106980852](https://github.com/wfuzatto/multicash/actions/runs/50106980852) aprovou a validação. As duas tentativas de publicação falharam antes do envio com cURL 6, pois o host de `FTP_SERVER` não foi resolvido pelo DNS do executor. Nenhum arquivo foi enviado. O host deve ser conferido no painel da Locaweb e o workflow executado novamente após a atualização do Secret.
- O diagnóstico da publicação agora identifica falhas de DNS, conexão, TLS, autenticação e diretório sem registrar credenciais. A publicação e a verificação em produção continuam pendentes.
- A nova tentativa do [run 50108065847](https://github.com/wfuzatto/multicash/actions/runs/50108065847), solicitada após uso de URL temporária, repetiu o cURL 6. A validação passou e a publicação parou antes de enviar arquivos. A URL pública temporária serve à verificação HTTPS; a conexão FTPS depende do host em `FTP_SERVER`.
- No [run 50111747031](https://github.com/wfuzatto/multicash/actions/runs/50111747031), a validação passou e a publicação falhou com cURL 64 antes do envio. O nível TLS solicitado pelo cliente não foi aceito. Conferir host, porta e FTPS explícito com a hospedagem. O diagnóstico agora identifica esse código sem registrar credenciais.
- A pedido do usuário, a publicação foi ajustada para FTP simples, seguindo o transporte usado em `zapapi/bin/whatsapp_ftp_public_html.py`. O workflow define `FTP_PROTOCOL=ftp`. O transporte não cifra a conexão, portanto credenciais e arquivos podem ser interceptados. FTPS explícito continua disponível no script quando configurado deliberadamente.
- O [run 50114171983](https://github.com/wfuzatto/multicash/actions/runs/50114171983) aprovou a validação e falhou no diretório FTP com cURL 9. A rotina agora preserva o caminho absoluto de `FTP_PATH` e tenta criar diretórios ausentes, conforme o padrão do ZapAPI. O teste em loopback simula uma pasta de login distinta da raiz do servidor.
- O [run 50114936046](https://github.com/wfuzatto/multicash/actions/runs/50114936046) concluiu `verify` e `publish` com sucesso. O servidor recebeu os arquivos por FTP e a rotina os releu e conferiu por SHA-256. `LOCAWEB_SITE_URL` não estava configurada nessa execução, portanto a verificação HTTPS permanece pendente.
- A apresentação comercial foi conferida no navegador em desktop e celular, e o login em desktop, com banco isolado. Os testes cobrem consentimento, duplicidade, acesso ao painel, login e migração 5→6. A contratação e a cobrança automática permanecem fora do escopo implementado.
- O envio FTP prioriza arquivos SQL, recursos visuais e dependências antes dos controladores que os utilizam, reduzindo a janela de versões incompatíveis durante a atualização.
- O [run 50123960526](https://github.com/wfuzatto/multicash/actions/runs/50123960526) concluiu a validação e a publicação FTP da apresentação e do login. A leitura por SHA-256 passou. A verificação HTTPS segue pendente de `LOCAWEB_SITE_URL`.

## Validação da evolução multitenant

- Passaram 22 testes de domínio, 70 verificações HTTP e 30 verificações multitenant. A sintaxe PHP, o teste de publicação e o transporte FTP em loopback também passaram.
- O Apache local respondeu com HTTP 200 para a apresentação, o cadastro, o login e o acesso da administração central.
- O cadastro cria ambientes independentes. A configuração inicial do administrador central e a URL pública devem ser realizadas pelo operador da plataforma. Cadastro público ainda não exige confirmação de e-mail ou pagamento.
- O [run 50130519325](https://github.com/wfuzatto/multicash/actions/runs/50130519325) concluiu a validação e a publicação FTP da versão multitenant, com leitura por SHA-256. A verificação HTTPS permanece pendente de `LOCAWEB_SITE_URL`.

## Cadastro e aprovação de planos

- A migração do registro central para a versão 3 cria planos, assinaturas, diretório de e-mails e diretório de chaves de API. Os ambientes existentes recebem acesso integral legado e mantêm seus bancos.
- O cadastro público solicita o plano e cria um ambiente pendente. O administrador central aprova, recusa, suspende e reativa em `?page=platform`. O acesso aos módulos é validado também no servidor e no worker.
- Os planos iniciais são Essencial, Gestão e Completo. Preços ficam sob consulta até edição pelo administrador. Cobrança e verificação de e-mail não são automáticas.
- A análise do arquivo DesbravadorBI e das três tarefas está em `docs/DESBRAVADOR.md`. O conector independente valida dados em modo de simulação e permite envio explícito. A consulta definitiva e o agendamento dependem da base real.
- A validação local de 17/12/2026 aprovou 22 testes de domínio, 70 verificações HTTP, 33 verificações multitenant, os testes do conector e da publicação, a sintaxe PHP e o transporte FTP em loopback. Nenhum envio externo ou lançamento no PMS foi feito.
- O [run 50137763783](https://github.com/wfuzatto/multicash/actions/runs/50137763783) concluiu a validação e a publicação FTP com conferência SHA-256. A URL HTTPS não estava configurada. O painel central ganhou indicadores de status, ações destacadas e cartões de planos responsivos em atualização posterior.

- O [run 50138845974](https://github.com/wfuzatto/multicash/actions/runs/50138845974) validou e publicou o painel atualizado por FTP, com leitura SHA-256. A verificação HTTPS permanece pendente de URL pública.

## Roteamento FTP

- A URL temporária informada respondeu HTTP 403 na raiz e 404 em `index.php` e no SVG. HTTPS apresentou erro de nome do certificado.
- O [diagnóstico FTP](https://github.com/wfuzatto/multicash/actions/runs/50143516727) confirmou que `FTP_PATH` apontava para `/home/<login FTP>`, com `index.php` idêntico ao GitHub. `public_html` estava acessível na raiz FTP e sem índice PHP ou HTML.
- O workflow passou a usar `CASHPLUS_FTP_PATH`, com padrão `public_html`. Antes de enviar a aplicação, confere um arquivo temporário pela URL pública e o remove. Após o envio, verifica a página e arquivos privados. O HTTPS depende de certificado válido.
- Os testes locais de transporte, rota e limpeza, diagnóstico e configuração passaram em loopback. Os arquivos antigos da pasta pessoal foram preservados para revisão.
- O [run 50144719941](https://github.com/wfuzatto/multicash/actions/runs/50144719941) concluiu a publicação em `public_html` após confirmar a rota por arquivo temporário. A página inicial e o login responderam no navegador pelo endereço HTTP informado. O certificado HTTPS ainda apresentou nome incompatível.

## Login da administração

- A tela `?page=platform_login` não exibe o link de configuração inicial. O endereço direto de instalação permanece protegido e indisponível após a criação do administrador.
- O teste HTTP verifica a ausência do link mesmo em uma instalação vazia.
- O [run 50156720975](https://github.com/wfuzatto/multicash/actions/runs/50156720975) validou e publicou a alteração. O navegador confirmou a ausência do link na tela de acesso à plataforma.

## Manutenção do acesso master em 17/12/2026

- A conta master da plataforma foi cadastrada ou atualizada na base central por manutenção autenticada. A senha foi transmitida cifrada e não foi incluída no código ou na documentação.
- O servidor marcou a operação como processada. O acesso temporário foi removido e a rota passou a responder HTTP 404. A limpeza concluiu no [run 50161787858](https://github.com/wfuzatto/multicash/actions/runs/50161787858).
- Os testes locais passaram com 24 testes de aplicação e 74 verificações HTTP. O login com a senha não foi enviado pelo endereço HTTP. O certificado HTTPS do domínio temporário ainda precisa ser corrigido.

## Diagnóstico de banco e login em 17/12/2026

- A aplicação publicada usa SQLite para a plataforma e bancos SQLite por empresa. Não há conexão MySQL configurada na aplicação.
- Uma verificação autenticada e somente de leitura na hospedagem confirmou a existência da conta master e a correspondência da senha informada com o hash da plataforma. O formulário completo de login não foi submetido por HTTP.
- A tentativa de conexão PDO ao servidor MySQL falhou durante TLS, com código 2002. O nome e a visibilidade da base não foram confirmados. Nenhuma configuração ou tabela MySQL foi alterada.
- A rotina temporária de diagnóstico foi removida e sua rota respondeu 404 após a [limpeza](https://github.com/wfuzatto/multicash/actions/runs/50167435459). Os testes locais aprovaram 24 testes e 74 verificações HTTP.
- Para uma migração, confirmar o nome da base e a cadeia de certificados aceita pelo provedor. Preservar os bancos atuais até validar a transferência e o isolamento dos tenants.

## Persistência MySQL e publicação

- Implementado MySQL para plataforma e empresas, com tabelas por escopo, transações serializadas e chaves estrangeiras. SQLite permanece como origem de migração.
- A configuração privada fica em `storage/mysql-config.php`. O FTP preserva `storage/` e o Git ignora seus dados. A migração verifica contagens, resumos dos registros e referências, mantendo os arquivos SQLite de origem.
- Testes em MariaDB 10.4 no XAMPP validaram login HTTP, aprovação, isolamento, cashback, avaliações, métricas e migração com legado. O workflow passou a testar também em MariaDB 10.11.
- O XAMPP é o ambiente de desenvolvimento e testes. A publicação segue pelo GitHub Actions e FTP. A conexão de produção depende de validar o TLS e o nome da base na hospedagem.

- O diagnóstico da hospedagem identificou certificado MySQL 5.7 gerado automaticamente, sem o nome do servidor. Adicionado suporte a TLS com impressão SHA-256 fixada na própria sessão e testes de rejeição de certificado incorreto. A impressão deve ser confirmada com o provedor por canal independente.

## Ativação do MySQL na Locaweb

- A conexão autenticada à base `multicash` foi validada pela hospedagem. O certificado do MySQL é gerado automaticamente e não contém o hostname.
- A impressão SHA-256 foi obtida na primeira conexão à hospedagem e fixada na configuração privada. A sessão TLS confere essa impressão antes da autenticação. A origem da impressão ainda deve ser confirmada com o provedor por canal independente.
- A migração concluiu a cópia verificada da plataforma. Os arquivos SQLite originais foram preservados. O sistema passou a usar MySQL, com 11 tabelas Multicash na base neste momento.
- A consulta ao mesmo registro e a verificação da senha do administrador master foram aprovadas em produção. A página de login respondeu HTTP 200. A configuração privada respondeu HTTP 403.
- Os testes locais e do GitHub Actions passaram em MySQL/MariaDB com TLS e impressão fixada. O endereço público ainda usa HTTP. É necessário configurar HTTPS válido antes de enviar credenciais pelo navegador.

## Correção do dashboard MySQL em 18/12/2026

- O diagnóstico somente de leitura na hospedagem reproduziu o erro SQL 1064 na consulta de cashback. O alias `generated` conflita com uma palavra reservada do MySQL.
- A consulta usa agora `credit_total` e `redeem_total` e mantém os campos públicos `generated` e `used` no retorno PHP. O teste HTTP MySQL cobre a abertura do dashboard após o login do hotel.
- O [run 50387436291](https://github.com/wfuzatto/multicash/actions/runs/50387436291) concluiu a validação e a publicação. O [diagnóstico posterior](https://github.com/wfuzatto/multicash/actions/runs/50388618706) renderizou o dashboard dos dois hotéis ativos sem erros e removeu o endpoint temporário.

## Cadastro público de clientes

- A rota `?page=customer_register` busca hotéis com assinatura ativa por nome, com até 8 sugestões por consulta. O link `?tenant=...&page=customer_register` abre o formulário do hotel e está disponível no painel de Clientes.
- O envio usa CSRF e limitação de tentativas por endereço. Nome, CPF, sexo e e-mail são obrigatórios, e o telefone é opcional. A opção Prefiro não informar está disponível. As autorizações de e-mail e WhatsApp são independentes e começam desmarcadas.
- A transação evita duplicidade por CPF ou e-mail no mesmo hotel. Um cadastro repetido não altera dados, não revela o link privado e não concede saldo. A posse dos contatos não é verificada automaticamente.

## Correções operacionais em 21/12/2026

- O esquema SQLite passou à versão 7 e o escopo de hotel no MySQL à versão 2. A migração acrescenta campos sem substituir os dados existentes.
- O cadastro manual e público exige CPF válido e seleção de sexo. O recebimento pelo PMS continua aceitando registros legados sem esses campos.
- A edição da pesquisa usa configurações por hotel. Os textos são exibidos no portal com escape HTML e a escala de NPS permanece de 0 a 10.
- O crédito manual usa lotes, auditoria e chave idempotente. O resgate de balcão verifica saldo e limites absolutos. Quando há limite percentual inferior a 100%, o valor da compra é exigido pela integração.
- A conexão WhatsApp usa o login incorporado da Meta. O código é trocado no servidor, o token e as permissões são validados e o número é conferido na conta autorizada. O segredo e o token ficam cifrados. A conexão desativa os modelos até sincronização e aprovação.
- O worker confere o contato atual para todos os eventos antes de enviar. Mensagens destinadas ao contato anterior são descartadas.
- A configuração SMTP, as mensagens por evento, o consentimento e a fila permanecem separados. O teste local usa respostas simuladas da Meta e não envia mensagens.
- O [run 50950608968](https://github.com/wfuzatto/multicash/actions/runs/50950608968) aprovou os testes e a publicação por FTP com conferência SHA-256. As páginas públicas foram abertas por HTTPS. A validação autenticada em produção e o envio real do PMS permanecem pendentes.
- Evidências locais e limites do QA em [QA_CORRECOES_2026-12-21.md](QA_CORRECOES_2026-12-21.md).
# Recuperação de tokens de integração

- O token novo conserva o hash SHA-256 para autenticação e uma cópia cifrada com Sodium, usando uma chave derivada da chave privada do hotel.
- A exibição exige sessão de administrador, solicitação POST com CSRF e vínculo com o hotel. O valor não aparece na listagem até ser solicitado e a auditoria registra somente o identificador.
- Tokens anteriores armazenados apenas como hash exigem substituição. Tokens revogados não são exibidos. O esquema central SQLite está na versão 5 e o MySQL na versão 3.
- Os testes multitenant verificam a recuperação, a ausência de exposição automática e o bloqueio de acesso cruzado e de tokens revogados.
- O [run 51160846413](https://github.com/wfuzatto/multicash/actions/runs/51160846413) concluiu os testes com MySQL e a publicação FTP. A página autenticada mostrou a orientação para o token legado.



## Navegação compacta e tokens

- A navegação do painel é renderizada em grupos HTML `<details>` filtrados pelas permissões existentes. O grupo da página atual inicia aberto. A barra estreita expande por foco, ponteiro ou botão do cabeçalho, e o menu vira gaveta em telas pequenas.
- Cada cartão de integração mantém o campo de token vazio inicialmente. O controle único alterna mostrar e ocultar, copiar fica alinhado ao campo, e revogar ocupa o lado direito da linha de ações. A revelação autenticada continua por POST.
- `app/controller.php` valida UUIDs de `id` e `customer` antes de `renderPage()`. A validação antecipada preserva o status 404 antes de qualquer saída HTML e impede que IDs numéricos ou UUIDs de outro hotel passem como válidos.

## Navegação sem recarga no painel

- `assets/app.js` intercepta links internos do menu lateral e da área de trabalho. Ele consulta a rota autenticada com `X-Multicash-Panel: 1`, atualiza a área de conteúdo, título e estado ativo do menu, sem substituir o shell.
- `app/views.php::renderPage()` retorna JSON com o fragmento HTML apenas para requisições GET com esse cabeçalho. Requisições comuns continuam recebendo a página completa e mantêm compatibilidade com acesso direto e sem JavaScript.
- Rotas frequentes de ficha e ação abrem em uma gaveta lateral nativa. Envio de formulários usa `FormData`, mantém CSRF e autorização do servidor e acompanha redirecionamentos para atualizar o conteúdo. Histórico, voltar/avançar, links externos, downloads e exportações permanecem com o comportamento apropriado.
- A administração da plataforma atualiza o formulário e a mensagem de resultado sem recarregar a página. A configuração Meta é inicializada novamente quando o conteúdo muda.
- `tests/multitenant.php` verifica fragmentos do painel e ficha em resposta parcial. Verificações locais em 22/12/2026 passaram com 29 testes de domínio, 82 HTTP, 125 multitenant, integração Desbravador, publicação e os dois testes FTP em loopback.

## Menu lateral restaurado

- O menu voltou ao layout expandido original, com categorias e links em lista vertical permanente. O modo compacto por hover e as categorias recolhíveis foram removidos.
- Em telas estreitas, o botão Menu abre a lista lateral. Ao escolher uma rota, o menu se fecha e o conteúdo muda sem recarregar a página.
- A verificação multitenant confirma as seções visíveis e garante que o markup de menu recolhível não retorne.

## Dashboard e perguntas de satisfação

- O dashboard agrupa clientes, vendas, cashback e satisfação. O indicador de uso conta clientes distintos com resgate no período sem estorno. Indicações contam cadastros indicados no período. Ticket médio divide faturamento pelas estadias válidas. LTV histórico divide o faturamento de todas as estadias válidas pelos clientes distintos.
- A análise de avaliações saiu do menu e dos atalhos. As rotas e os registros anteriores continuam disponíveis para compatibilidade.
- Os parâmetros de reativação e pré-chegada permanecem no banco com seus valores existentes. A edição das regras simplificadas os preserva.
- A migração SQLite 9 e a versão 3 do esquema MySQL compartilhado acrescentam configuração de perguntas e respostas em JSON. O servidor valida alternativas, versões e vínculo da pesquisa com a estadia. As respostas guardam o enunciado original.

## Titular, diárias e acelerador

- O checkout da API exige reserva sincronizada e credita o titular cadastrado. Uma reserva aceita um único checkout consolidado. Alterar titular ou cancelar reserva com crédito exige estorno prévio.
- As categorias com mínimo usam a união dos intervalos [entrada, saída), evitando contar quartos sobrepostos. O cálculo inclui a estadia em processamento. A reconciliação de históricos associa reservas verificadas sem alterar créditos antigos.
- O acelerador usa a data de checkout e percentual absoluto. Entre promoções simultâneas prevalece a de início mais recente. Sem promoção aplica-se a regra de perfil ou o padrão.
- SQLite 10 e MySQL compartilhado 4 acrescentam os campos de período, vínculo e mínimo de diárias. A integração Desbravador exige mapeamento do titular e reserva no SQL de origem.
