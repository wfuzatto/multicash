# Multicash

Plataforma web multitenant de fidelidade para hotéis, com cashback, clientes, pesquisas, campanhas, pontos e comunicação por e-mail e WhatsApp.

## Instalação no XAMPP

1. Coloque a pasta do projeto em `C:\xampp\htdocs\multicash`. Instalações existentes podem manter o nome da pasta.
2. Use PHP 8.2 ou superior com PDO MySQL, PDO SQLite, mbstring, sodium, OpenSSL e cURL habilitados. Confira as extensões com `C:\xampp\php\php.exe -m`.
3. Garanta permissão de gravação do Apache em `storage/`. O servidor deve aplicar os arquivos `.htaccess`. Em instalações com configuração própria, habilite `AllowOverride All` para esta pasta.
4. Inicie o Apache e abra [http://localhost/multicash/](http://localhost/multicash/). Em **Cadastrar hotel**, informe os dados essenciais e escolha o plano. A senha deve ter de 12 a 72 bytes.
5. O administrador central aprova o plano em **Administração da plataforma**. Depois da aprovação, a equipe entra com e-mail e senha. Ajuste percentuais, limites, validade e URL pública em Regras de cashback. O padrão inicial é 5%, resgate mínimo de R$ 10, máximo de R$ 500 e validade de 12 meses.
6. Configure os canais e a tarefa agendada antes de ativar notificações. Em produção, use HTTPS e restrinja o acesso ao painel à equipe autorizada.

O XAMPP é o ambiente local de desenvolvimento e testes. Use o MySQL local para testes e uma base separada na Locaweb para produção. O registro central e os dados dos hotéis ficam no MySQL configurado. As tabelas operacionais usam `tenant_id` para identificar cada hotel. As chaves de proteção permanecem em `storage/tenants/`.

## Configurar MySQL

Crie a base no MySQL do XAMPP ou no painel da hospedagem. O usuário precisa de permissões para criar e alterar tabelas e índices, criar referências e executar operações de dados nessa base. O servidor remoto exige TLS com certificado validável. Se necessário, informe o caminho local da CA em `ca`.

O comando `bin/mysql-configure.php --stage` recebe um objeto JSON pela entrada padrão com os campos `host`, `port`, `database`, `user`, `password`, `tls` e, opcionalmente, `ca`. Use `--check` para testar sem gravar. Para MySQL local em `127.0.0.1` ou `localhost`, `tls` pode ser falso. Envie a senha por entrada padrão segura. O arquivo protegido `storage/mysql-config.php` não é enviado ao GitHub nem pelo FTP.

Para servidores com certificado MySQL gerado automaticamente, pode-se informar `pin` com a impressão SHA-256 do certificado em hexadecimal. Confirme a impressão com o provedor por um canal confiável. A conexão confere a impressão na própria sessão TLS antes de autenticar. Se o certificado mudar, a configuração precisa ser atualizada. Sem `pin`, a conexão remota valida a cadeia e o nome do servidor pela CA do sistema ou pelo arquivo `ca`.

Após preparar a configuração, execute `C:\xampp\php\php.exe bin/mysql-migrate.php --apply --activate` no ambiente local. A migração copia os bancos SQLite existentes, verifica registros e referências, preserva os arquivos de origem e ativa o MySQL. Faça backup antes de migrar. Na hospedagem, execute o procedimento pelo acesso administrativo seguro disponível. A publicação por GitHub Actions e FTP não substitui a configuração privada do banco.

Sem configuração ativa, instalações antigas continuam em SQLite até a migração explícita. Não reutilize a base de produção nos testes locais.

## Administração da plataforma

O administrador da plataforma gerencia hotéis, suspensões e solicitações comerciais em `?page=platform`. O acesso fica em **Administração da plataforma** no rodapé público. Esse perfil é separado dos administradores dos hotéis.

A tela de entrada da plataforma exibe apenas o acesso por e-mail e senha. A configuração de uma instalação nova permanece disponível pelo endereço direto protegido.

Crie o primeiro administrador local em `?page=platform_setup` ou pelo CLI, com a senha fornecida pela entrada padrão.

```powershell
[System.Net.NetworkCredential]::new('', (Read-Host 'Senha' -AsSecureString)).Password | & C:\xampp\php\php.exe bin/platform-setup.php admin@example.com "Administrador"
```

O operador de produção pode usar o token HTTPS descrito em [docs/PUBLICACAO.md](docs/PUBLICACAO.md). Após o cadastro, remova o Secret do token. Configure a URL pública na administração central antes de cadastrar hotéis. A variável `CASHPLUS_PUBLIC_URL` tem prioridade e pode ser usada no servidor. A URL salva vale para novos hotéis. Hotéis existentes ajustam a própria URL em Regras de cashback.

Cada cadastro tem usuários, clientes, saldos, regras, credenciais, chaves de API, mensagens e filas independentes. O painel central mostra os cadastros e o plano escolhido. A aprovação libera os recursos do plano, e a suspensão bloqueia acesso, API, portal e processamento automático. O administrador central pode editar nome, descrição, preço e disponibilidade dos planos. Os preços iniciais são sob consulta. Cobrança e verificação de e-mail ainda não são automáticas.

| Plano inicial | Recursos |
| --- | --- |
| Essencial | Clientes, cashback, extratos e relatórios. |
| Gestão | Essencial, comunicação, pesquisas, avaliações e integração PMS. |
| Completo | Gestão, campanhas, sorteios, pontos e vouchers. |

Ambientes anteriores mantêm acesso integral como plano legado. E-mails novos são únicos na plataforma. Se um e-mail antigo estiver associado a vários ambientes com a mesma senha, a seleção de empresa ocorre após a autenticação.

## Uso diário

### Cadastro de hotéis e clientes

Entrar, cadastrar hotel e cadastrar cliente compartilham a mesma página e o mesmo cartão. As abas e a seleção do hotel mudam o conteúdo por JavaScript e CSS, sem recarregar a página. Os links diretos continuam disponíveis e os formulários são processados no servidor.

Em `?page=register`, o responsável cadastra o hotel, escolhe o plano e aguarda a aprovação da plataforma. O acesso da equipe fica em `?page=login`.

Em `?page=customer_register`, o cliente digita pelo menos 3 letras ou números do nome do hotel ativo e seleciona uma sugestão. A página não carrega a lista completa. A busca retorna até 8 resultados por consulta e limita tentativas por endereço. Sem JavaScript, o botão Buscar hotel apresenta as sugestões na página. O cliente informa nome, CPF, sexo, e-mail e, se desejar, WhatsApp. A opção de sexo inclui Prefiro não informar. O cadastro exige concordância e permite autorizar cada canal separadamente. Em **Clientes**, a equipe também pode copiar o link de cadastro direto do hotel.

O cadastro público não altera registros existentes com o mesmo CPF ou e-mail e não concede saldo. Para consultar uma carteira existente, o cliente solicita à equipe do hotel o link privado do portal. O cadastro público não verifica a posse do e-mail ou telefone.

A apresentação pública está na raiz do site. O login da equipe fica em `?page=login`. O formulário de demonstração registra nome, hotel, e-mail e telefone opcional após autorização de contato. O administrador da plataforma consulta, marca ou exclui esses pedidos.

- Em Clientes, pesquise por nome, CPF, e-mail ou identificador do PMS. Nome, CPF e sexo são obrigatórios no cadastro manual. A opção Prefiro não informar está disponível. Registre a autorização de cada canal quando obtida.
- Em Registrar checkout, informe o identificador único da estadia e o valor elegível. O crédito é liberado no registro da saída. A integração PMS pode registrar a saída pela API.
- Em Usar cashback, informe o nome ou CPF e o valor a utilizar. O sistema verifica o saldo e os limites por operação. Se a regra percentual da compra estiver entre 0% e 100%, use a API com o valor da compra. Em Adicionar cashback, o administrador informa cliente, valor e motivo. O extrato mostra créditos, usos, vencimentos e estornos. Administradores podem cancelar uma estadia ou estornar uma movimentação elegível.
- Em Pesquisas, o administrador pode abrir Editar pesquisa para alterar título, pergunta, rótulo do comentário e prazo dos próximos convites. A escala de 0 a 10 permanece para o NPS.
- Na ficha do cliente, o link privado abre o portal com saldo, extrato e pesquisa de satisfação. Renove o link se ele for exposto.
- Em Regras por perfil, configure percentuais por categoria, tipo de estadia ou ambos. A regra mais específica prevalece. Pontos e bônus por indicação são opcionais e ficam desativados inicialmente.
- Em Catálogo de prêmios, cadastre itens em pontos e emita vouchers. Valide ou cancele vouchers na tela correspondente. Pontos são separados do cashback e não expiram.
- Em Sorteios, selecione o período e a categoria. A execução escolhe os contemplados entre os clientes elegíveis e enfileira as mensagens habilitadas.
- Em Campanhas, agende mensagens e atribua a campanha à estadia. O painel e os relatórios exibem indicadores e permitem exportar CSV.
- Em Reservas, registre a chegada e o status ou sincronize pelo PMS. O aviso pré-chegada usa a antecedência definida em Regras de cashback.
- Em Análise de avaliações, consulte temas e sinais de sentimento das pesquisas e das avaliações externas importadas. Administradores podem cadastrar avaliações ou importar CSV.

## Notificações e tarefa agendada

Em **Canais de envio**, configure o servidor SMTP com TLS, o usuário e o remetente. Para WhatsApp, abra **Conectar WhatsApp** e informe o ID e o segredo do aplicativo Meta, o ID da configuração de login e a versão Graph. Use **Entrar com a Meta** para autorizar a conta empresarial. Também é possível informar manualmente o ID do número, o WABA, a versão e o token em Canais de envio. Os segredos são cifrados no servidor.

A conexão pela Meta exige aplicativo habilitado para WhatsApp Embedded Signup, domínio HTTPS autorizado e as permissões de gerenciamento e mensagens. A Meta pode exigir cadastro do número, configuração de webhooks e outras etapas no painel do aplicativo. Consulte a [documentação oficial da Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation). Após uma nova conexão, os modelos de WhatsApp ficam desativados até nova sincronização e aprovação.

Em Notificações, escolha e-mail e WhatsApp separadamente para cada evento. Edite a mensagem e o assunto do e-mail. Use as variáveis mostradas na tela. Para WhatsApp, salve o nome e o idioma do modelo, envie-o à Meta ou sincronize um modelo existente. Ative o canal após a aprovação. Uma alteração no texto exige nova aprovação do modelo correspondente.

No Agendador de Tarefas do Windows, configure uma tarefa recorrente a cada minuto.

O script abaixo registra a tarefa para a conta Windows atual. Ela funciona enquanto essa conta estiver com sessão iniciada. Para execução sem sessão aberta, configure no Agendador uma conta de serviço com acesso à pasta e à rede.

```powershell
& .\bin\worker-task.ps1
```

Para remover a tarefa criada por este script, execute `& .\bin\worker-task.ps1 -Remove`. Se a política do Windows impedir scripts ou o registro da tarefa, use o Agendador com os parâmetros abaixo.

- Programa `C:\xampp\php\php.exe`
- Argumentos `C:\xampp\htdocs\cashplus\bin\worker.php`
- Iniciar em `C:\xampp\htdocs\cashplus`

O worker percorre os hotéis ativos, expira créditos, agenda avisos pré-chegada, reativações e campanhas e processa cada fila. Há até cinco tentativas com espera crescente. A fila verifica a autorização novamente antes de enviar. Consulte Fila de envios para acompanhar falhas e reprocessar itens esgotados. Para executar manualmente, use `C:\xampp\php\php.exe bin/worker.php` na pasta do projeto. A opção `--queue-only` agenda sem enviar e `--tenant=CODIGO` limita a execução a um hotel.

O aviso pré-chegada é enviado apenas para reservas confirmadas, da data configurada até o dia da chegada. Cancelamentos, check-in e alterações invalidam avisos ainda pendentes. Uma mudança de data pode gerar novo aviso. O mesmo cliente não recebe novamente o aviso já enviado para a mesma reserva e data.

Configure a URL pública em Regras de cashback para que os links enviados funcionem fora do servidor. O envio real depende de credenciais válidas, conectividade, aprovação dos modelos e autorizações dos clientes. A fila pode repetir um envio se o processo cair após a aceitação pelo provedor.

## Integração PMS

A página pública `?page=integration_docs` documenta REST, MCP, OpenAPI e o roteiro do Desbravador. Em **Integrações PMS**, crie um token separado por plataforma com os escopos necessários. Cada cartão tem seu próprio campo. O administrador pode usar **Mostrar token**, **Copiar token** e **Ocultar token** no mesmo cartão. O token identifica o hotel e pode ser revogado sem afetar os demais. Tokens antigos armazenados apenas como hash não podem ser recuperados. Crie um novo, atualize a integração e revogue o anterior. Consulte [docs/INTEGRACAO_API_DESBRAVADOR.md](docs/INTEGRACAO_API_DESBRAVADOR.md).

Os tokens recuperáveis são criptografados com a chave de proteção do hotel. Preserve e faça backup das chaves privadas junto à instalação. A perda da chave impede a recuperação dos tokens cifrados.

As rotas novas são `POST /api.php/{customer,reservation,checkout,review,balance,redeem,validate}` e `POST /mcp.php`. Envie `Authorization: Bearer SEU_TOKEN`. A especificação está em `/openapi.php`. A chave legada e as rotas `?api=...` permanecem compatíveis.

No MCP, inicialize a conexão por JSON-RPC e consulte `tools/list` para descobrir as ferramentas permitidas. Use `tools/call` para executá-las. O token identifica o hotel automaticamente nas tabelas compartilhadas. Não envie `tenant_id` nos argumentos. A consulta de saldo ignora créditos vencidos sem criar lançamentos. Os argumentos são validados conforme o esquema anunciado por cada ferramenta.

Para homologação, habilite `integration:validate` e a permissão da operação. Envie `{"action":"checkout","payload":{...}}` a `/api.php/validate` ou use `multicash_validate` no MCP. A resposta verifica a estrutura sem gravar dados. Regras de negócio, saldos e registros existentes são verificados no envio real.

Em Integrações PMS, gere uma chave de API. Guarde-a em local seguro, pois ela é exibida uma única vez. A rotação invalida a chave anterior. Configure o Apache para encaminhar o cabeçalho Authorization. Use HTTPS fora do ambiente local.

Todos os endpoints recebem POST com `Content-Type: application/json` e `Authorization: Bearer CHAVE`. A chave identifica o ambiente. O painel mostra os endpoints. URLs antigas com o parâmetro `tenant` continuam aceitas para integrações existentes.

| Endpoint | Corpo JSON | Resultado |
| --- | --- | --- |
| `?api=customer` | `external_id`, `name` na criação, `cpf`, `email` e `phone` opcionais | ID do cliente criado ou atualizado |
| `?api=checkout` | `status` com valor `checked_out`, `stay_id`, `reservation_external_id`, `total_cents`, `stay_type`, `checkout_date` e `campaign_id` opcional | ID da estadia, cliente, crédito em centavos e taxa em pontos-base |
| `?api=balance` | `customer_id` | Saldo em centavos e pontos |
| `?api=redeem` | `customer_id`, `cashback_cents`, `purchase_cents`, `reference` e `request_id` | ID da movimentação |
| `?api=reservation` | `external_id`, `customer_id`, `arrival_date` e `status` | ID e revisão da reserva |
| `?api=review` | `source`, `external_id`, `review_date`, `rating`, `rating_scale` opcional e `body` opcional | Confirmação da gravação |

No checkout, a referência da reserva é obrigatória e o titular é obtido da reserva sincronizada. O campo `customer` é aceito para conferir o titular com a permissão `customer:write`. O objeto deve conter `external_id` e `name` na criação. Pode incluir `cpf`, `email` e `phone`. O identificador externo vincula o cadastro. A sincronização atualiza os campos enviados e remove a autorização do canal se o contato mudar. Se o CPF já existir sem esse vínculo, vincule o ID no painel.

O endpoint de reserva também aceita `customer` no lugar de `customer_id`. Envie o identificador estável da reserva e o status `confirmed`, `cancelled`, `checked_in` ou `checked_out`. Sincronize alterações e cancelamentos para interromper avisos pendentes. As datas usam `AAAA-MM-DD`.

Exemplo de checkout com cliente já cadastrado.

```json
{
  "status": "checked_out",
  "stay_id": "PMS-2505371",
  "reservation_external_id": "PMS-RES-123",
  "total_cents": 100000,
  "stay_type": "Hospedagem",
  "checkout_date": "2026-12-17"
}
```

Use uma referência única e estável para cada estadia. Repetir o mesmo checkout ou o mesmo `request_id` de resgate com os mesmos dados retorna a operação existente. Dados divergentes são rejeitados. Datas usam `AAAA-MM-DD`. Uma taxa de 5% corresponde a 500 pontos-base. Erros de autenticação retornam 401 e dados inválidos retornam 422. O contrato é genérico e precisa ser conectado ao PMS do hotel.

O conector agendável para Desbravador e os passos de validação estão em [docs/DESBRAVADOR.md](docs/DESBRAVADOR.md).

O rastreamento local da fila e as limitações na identificação dos complementos estão em [docs/DESBRAVADOR_RASTREAMENTO.md](docs/DESBRAVADOR_RASTREAMENTO.md). A sincronização de clientes não concede consentimento. A alteração de um contato remove a autorização do canal correspondente.

## Análise de avaliações

As respostas do portal são analisadas junto com as avaliações externas recebidas pela API, pelo cadastro manual ou pelo CSV. A origem e o identificador formam uma chave única. Reenviar a mesma chave atualiza a avaliação.

Use nota maior que zero até 5 ou 10, com até duas casas decimais. `rating_scale` assume 5 quando omitido. Para importar, use CSV UTF-8 separado por ponto e vírgula, com até 1 MB e 1.000 linhas. Exemplo

~~~csv
source;external_id;review_date;rating;rating_scale;body
Booking;B123;2026-12-16;8.7;10;Quarto limpo e café ótimo
Google;G456;2026-12-16;2;5;Atendimento demorado
~~~

O painel identifica temas e sinais positivos, negativos, mistos ou indefinidos por palavras e negações em português. A classificação é uma ajuda para revisão humana e pode errar. A plataforma não busca avaliações diretamente no Google ou Booking. Configure um conector autorizado para enviá-las à API ou importe um arquivo.

## Testes

Na pasta do projeto, execute no PowerShell.

```powershell
& C:\xampp\php\php.exe tests/run.php
& C:\xampp\php\php.exe tests/http.php
& C:\xampp\php\php.exe tests/multitenant.php
& C:\xampp\php\php.exe tests/desbravador.php
& C:\xampp\php\php.exe tests/deploy.php
```

Os testes usam bancos temporários e não enviam mensagens externas. O teste HTTP inicia um servidor local na porta 18766.

## Espelho e publicação

O código é mantido em [wfuzatto/multicash](https://github.com/wfuzatto/multicash). Cada atualização da branch `main` executa os testes no GitHub Actions e publica os arquivos da aplicação por FTP na Locaweb. A publicação usa os Secrets e a URL descritos em [docs/PUBLICACAO.md](docs/PUBLICACAO.md).

O banco, as sessões e as credenciais locais permanecem fora do Git e nunca são enviados pelo workflow. A publicação preserva arquivos remotos que não pertencem ao manifesto da aplicação.

## Operação e backup

Faça backup da base MySQL e de `storage/` com acesso restrito. Preserve as chaves dos hotéis e a configuração privada. Para instalações SQLite legadas, pare o Apache e o worker antes de copiar os bancos e arquivos WAL/SHM. Teste a restauração conjunta.

No MySQL, os registros dos hotéis usam um único conjunto de tabelas `cp_s_*`, com `tenant_id` em cada registro. O cadastro central usa `cp_p_*`. Índices e referências incluem o hotel para manter o isolamento. O SQLite legado continua usando um arquivo por hotel.

Na atualização, as tabelas `cp_t_*` são renomeadas para `cp_a_*` e copiadas para a estrutura compartilhada. A migração compara os dados e verifica referências antes de liberar o acesso. O administrador da plataforma pode excluir os arquivos antigos em **Arquivos da migração**. A operação cria e verifica primeiro um backup cifrado em `storage/`. Preserve também `storage/secret.key` ou a chave fornecida em `CASHPLUS_SECRET_KEY`, além das chaves dos hotéis.

Para verificar o backup no servidor, use `php bin/mysql-archive.php --verify arquivo.cpa`. Para restaurar as tabelas arquivadas, configure uma base MySQL de recuperação e use `php bin/mysql-archive.php --restore arquivo.cpa --confirm`. A restauração recusa tabelas de destino existentes e não substitui os dados compartilhados. O diretório pode ser definido por `CASHPLUS_ARCHIVE_DIR`.

Para múltiplos servidores, compartilhe as chaves por meio de armazenamento protegido. Antes de publicar, valide HTTPS, acesso aos arquivos privados, backups, credenciais, consentimentos e regras comerciais e legais dos sorteios. Não exponha os bancos ou as chaves pela web.

## Acesso master em produção

O acesso da plataforma fica em `?page=platform_login` e utiliza e-mail e senha. Use uma conexão HTTPS com certificado válido para entrar em produção. O endereço temporário informado ainda apresenta problema de certificado, que deve ser corrigido antes de transmitir credenciais.



## Acesso ao painel

O endereço definitivo da administração é [https://multicash.inf.br/?page=platform_login](https://multicash.inf.br/?page=platform_login). Use HTTPS também no acesso dos hotéis. Se o login funcionar e o dashboard mostrar uma falha, consulte o log PHP da hospedagem antes de redefinir a senha.

## Identificadores públicos

Os links de fichas usam UUIDs, por exemplo `?page=customer&id=550e8400-e29b-41d4-a716-446655440000`. Os links numéricos antigos deixam de abrir. O painel cria o UUID ao apresentar o registro e mantém o mesmo valor nas próximas visitas.

O UUID é validado para o hotel e o tipo de registro. O acesso continua exigindo autenticação e permissões. As chaves internas e os identificadores da API e do MCP permanecem compatíveis com as integrações existentes.

## Configuração e compatibilidade

Novas instalações podem usar variáveis de ambiente com o prefixo `MULTICASH_`. O prefixo antigo continua aceito quando a variável nova não estiver definida. Chaves de cifragem, cookies, bloqueios e caminhos de dados existentes são preservados para manter o acesso às instalações anteriores. O MCP anuncia ferramentas com o prefixo `multicash_` e ainda aceita chamadas com o prefixo anterior.

## Dashboard e pesquisa de satisfação

O dashboard mostra os clientes únicos que usaram cashback no período, valores de vendas e cashback, distribuição das notas e NPS. O LTV exibido usa o histórico completo de estadias válidas.

Em **Pesquisa de satisfação → Editar pesquisa**, o administrador altera o título, a pergunta de recomendação e o comentário. Use **Adicionar pergunta** para criar perguntas de texto livre, escolha única ou várias alternativas. Informe de 2 a 10 alternativas, uma por linha. As perguntas adicionais são opcionais para o hóspede. As respostas ficam disponíveis na lista de pesquisas, com o texto vigente no momento do envio.

A tela de regras mantém os valores operacionais de reativação e pré-chegada existentes. O prazo do convite fica na edição da pesquisa.

## Categorias por diárias e acelerador

Em **Categorias**, informe o mínimo de diárias para as categorias automáticas. O sistema conta a união dos períodos de hospedagem do titular, da entrada até a véspera da saída. Quartos com datas sobrepostas não duplicam as diárias. Categorias sem mínimo continuam disponíveis para atribuição manual quando não há categorias automáticas ativas.

Em **Categorias → Vincular estadias antigas**, associe cada estadia sem entrada à reserva do mesmo titular. O vínculo recalcula a categoria sem gerar novo crédito. Registros antigos sem datas verificadas não entram na contagem.

Em **Acelerador de cashback**, informe o percentual e as datas inclusivas. A data de checkout determina a promoção. O percentual promocional prevalece sobre a regra de perfil, e o início mais recente prevalece em sobreposições.

A integração deve sincronizar a reserva com o titular e enviar um único checkout consolidado por reserva. O campo obrigatório `reservation_external_id` identifica a reserva. Integrações que enviavam somente `customer_id` no checkout precisam ser atualizadas antes de novos envios.
