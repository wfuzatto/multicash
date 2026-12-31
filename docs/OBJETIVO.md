# Objetivo do Multicash

## Marca e identificadores públicos

- [x] Atualizar a marca Multicash na interface, documentação e integração MCP.
- [x] Usar UUIDs nos links de registros, com validação por hotel e recurso.
- [x] Preservar relacionamentos internos e integrações existentes.
- [x] Validar migrações, links, isolamento e compatibilidade em SQLite e MySQL.
- [x] Confirmar a publicação na hospedagem. O [run 51215583139](https://github.com/wfuzatto/multicash/actions/runs/51215583139) concluiu a validação e a publicação FTP. A página pública em HTTPS exibiu a marca Multicash.

## Estrutura compartilhada do MySQL

- [x] Usar tabelas operacionais compartilhadas com `tenant_id`, índices e referências por hotel.
- [x] Validar migração, isolamento, recuperação de falhas e backup em MariaDB local, inclusive com TLS.
- [x] Confirmar a publicação e a migração na hospedagem. O [run 51168566186](https://github.com/wfuzatto/multicash/actions/runs/51168566186) concluiu a publicação FTP. A página inicial e o painel do Hotel Fazenda Vista Alegre abriram por HTTPS.
- [x] Excluir as 46 tabelas arquivadas após autorização e verificação do backup cifrado.
- [x] Revalidar o MCP com tabelas compartilhadas, tokens legados, escopos, isolamento e checkout idempotente.
- [x] Validar argumentos MCP e manter a consulta de saldo sem gravações.
- [x] Publicar a revisão do MCP e conferir a publicação no [run 51206039729](https://github.com/wfuzatto/multicash/actions/runs/51206039729).

## Recuperação de tokens de integração

- [x] Exibir o campo e os controles de mostrar, copiar e ocultar no cartão de cada token. Validar a separação dos cartões e a proteção por hotel.
- [x] Confirmar a publicação dos cartões no [run 51209531908](https://github.com/wfuzatto/multicash/actions/runs/51209531908).

- [x] Permitir ao administrador mostrar e copiar novamente tokens novos, com proteção por hotel.
- [x] Informar a necessidade de criar um novo token quando o anterior só possui hash.
- [x] Confirmar a publicação e a exibição na hospedagem. O [run 51160846413](https://github.com/wfuzatto/multicash/actions/runs/51160846413) concluiu a validação e a publicação. A página do hotel exibiu o aviso para o token legado.

## Ajustes solicitados em 21/12/2026

- [x] Disponibilizar edição dos textos e prazo da pesquisa em Pesquisas.
- [x] Simplificar o cadastro com CPF obrigatório e seleção de sexo.
- [x] Disponibilizar crédito manual com registro no extrato e estorno.
- [x] Simplificar o uso de cashback por nome ou CPF e valor, respeitando os limites aplicáveis.
- [x] Organizar a configuração de e-mail e WhatsApp e oferecer conexão pela Meta.
- [x] Executar testes locais de aplicação, HTTP, isolamento e MySQL com dados de teste.
- [x] Publicar as correções na Locaweb e conferir as páginas públicas por HTTPS. O [run 50950608968](https://github.com/wfuzatto/multicash/actions/runs/50950608968) concluiu a publicação com verificação FTP.
- [ ] Validar a conexão real da Meta com um aplicativo habilitado e credenciais do hotel.
- [ ] Executar o teste real do PMS após a validação da publicação.

## Estado do objetivo

**Em andamento até a aceitação em produção.** A implementação local e o espelho são etapas do projeto. Cada nova instrução amplia o escopo e a execução continua a partir do estado registrado. A conclusão exige evidências de funcionamento na hospedagem.

Entregar uma plataforma web de fidelidade para hotéis, executável no XAMPP, que permita administrar o relacionamento com hóspedes e o cashback desde o checkout até o resgate. A interface deve ser limpa, organizada e didática, com cadastro e consulta simples e mensagens editáveis por canal.

## Quatro pilares

1. Cashback com percentual, validade e crédito após checkout.
2. Comunicação por WhatsApp e e-mail após checkout, no uso do saldo, na reativação e antes da chegada.
3. Pesquisa de satisfação após checkout com análise das respostas.
4. Análise de avaliações internas e externas recebidas pela plataforma, com temas e sinais de sentimento para a equipe.

## Escopo e critérios de aceite

| Premissa | Entrega verificável |
| --- | --- |
| Cashback | Percentual padrão e por categoria ou tipo de estadia, limites de resgate, validade, crédito após checkout, extrato e estorno. |
| Comunicação automática | Mensagens de crédito, uso e reativação, além de pesquisas, sorteios e campanhas. E-mail e WhatsApp podem ser ativados e editados separadamente por evento. |
| Satisfação | Pesquisa enviada após checkout conforme o atraso configurado, resposta única por estadia e indicador NPS. |
| Análise de avaliações | Classificação automática de comentários internos e externos recebidos, com temas, sinais de sentimento e notas nas escalas 5 ou 10. |
| Pré-chegada | Reservas confirmadas sincronizadas pelo PMS ou registradas no painel geram avisos na antecedência configurada. Alterações e cancelamentos invalidam a fila pendente. |
| Sorteios | Seleção de participantes por período e categoria, escolha dos contemplados e mensagens aos participantes autorizados. |
| PMS | API autenticada para receber checkouts e consultar ou utilizar saldo, com referências idempotentes. |
| Consulta de saldo | Portal privado do cliente com saldo e extrato e painel da equipe para pesquisar e cadastrar clientes. |
| Métricas | Visitas por pessoa, frequência, valor gasto, cashback gerado e utilizado, retorno e ROI estimado de campanhas. |
| Organização | Navegação por operação, programa, relacionamento e gestão, com formulários claros e cadastro de dados essenciais. |
| Apresentação comercial | Página pública responsiva para apresentar o produto, com solicitação de demonstração e acesso a uma página de login separada. A equipe consulta e gerencia os contatos comerciais no painel. |
| Múltiplos hotéis | No MySQL, os dados operacionais compartilham tabelas com `tenant_id`, índices e referências por hotel. Chaves, usuários, integrações, portal e fila permanecem isolados. O login usa e-mail e senha, sem código de hotel. A administração central aprova o plano escolhido, recusa, suspende ou reativa o acesso. |
| Planos | O administrador central edita nome, descrição, preço e disponibilidade dos planos. O cadastro seleciona um plano e permanece pendente até a aprovação. Cobrança automática e verificação de e-mail dependem de evolução posterior. |
| Desbravador | Disponibilizar conector agendável para checkouts por consulta PostgreSQL somente leitura, com simulação, envio autenticado e referências idempotentes. Validar o mapeamento com a base real antes de habilitar o envio. |
| Complementos Desbravador | Rastrear os processos existentes com evidências, mapear cadastro, pontuação e conversão para o Multicash e validar em ambiente interno antes de qualquer envio. |
| Cadastro público de clientes | Permitir que o cliente escolha um hotel ativo ou use seu link direto, registre seus dados e autorize cada canal separadamente, sem alterar cadastros existentes. |
| Continuidade | O banco existente é incorporado como hotel `principal` sem mover dados ou invalidar os links e integrações legados. Solicitações comerciais existentes são copiadas para a administração central. |
| Evolução | Novas instruções do usuário ampliam este objetivo e o trabalho em andamento continua, preservando as funcionalidades existentes. |
| Cadastro público de clientes | Permitir que o cliente escolha um hotel ativo ou use seu link direto, registre seus dados e autorize cada canal separadamente, sem alterar cadastros existentes. |
| Integrações externas | Disponibilizar REST e MCP com tokens independentes por hotel e plataforma, escopos, revogação, documentação pública e roteiro de integração Desbravador. |
| Divisão visual dos cadastros | Exibir Hotel e Cliente em cartões de navegação responsivos nas telas públicas de cadastro. |
| Página única de acesso | Reunir login e os dois cadastros no mesmo cartão responsivo, com troca de formulário e seleção de hotel sem recarga. Preservar links diretos e envio pelo servidor. |
| Busca de hotéis | Oferecer sugestões por nome no cadastro do cliente, sem carregar o diretório completo, com limite de resultados e tentativas. |
| Homologação da integração | Validar a estrutura de payloads via REST e MCP sem gravação, respeitando os escopos do token. |
| Espelho e publicação | Manter o código e a documentação sincronizados em [wfuzatto/multicash](https://github.com/wfuzatto/multicash) e publicar alterações validadas na Locaweb por FTP, com credenciais armazenadas nos Secrets do GitHub. |

## Limites de implantação

A entrega usa PHP e MySQL com registro central e tabelas operacionais compartilhadas por `tenant_id`. O XAMPP é usado para desenvolvimento e testes. O GitHub Actions publica por FTP na Locaweb. SQLite permanece disponível para migração de instalações legadas. Integrações externas dependem de credenciais, aprovação de modelos, tarefa agendada e conexão com o PMS do hotel. O procedimento está em `README.md`.

## Plano de conclusão

- [x] Implementar os quatro pilares, os fluxos operacionais e a interface web.
- [x] Validar regras, API, páginas e migrações com testes automatizados.
- [x] Disponibilizar a apresentação comercial, o login separado e a gestão de solicitações de demonstração.
- [x] Implementar cadastro multitenant, isolamento por hotel e chave, acesso por e-mail e aprovação central do plano.
- [x] Implementar conector agendável do Desbravador e testes locais de mapeamento e validação.
- [x] Rastrear os vínculos disponíveis no backup T1 e disponibilizar sincronização autenticada de clientes.
- [ ] Conferir as definições originais dos três processos exportados e validar os gatilhos e regras de negócio.
- [ ] Validar a consulta de checkout com a base real do Desbravador e habilitar a tarefa após aprovação operacional.
- [x] Validar acesso cruzado, API, portal, migração legada e worker com hotéis independentes em testes automatizados.
- [x] Manter código e documentação no espelho GitHub com publicação automatizada.
- [x] Publicar na pasta FTP autorizada e conferir os arquivos enviados.
- [x] Confirmar a publicação da versão com aprovação de planos e conector Desbravador.
- [x] Confirmar a publicação da melhoria visual do painel central.
- [ ] Verificar a URL HTTPS, o PHP, as extensões, as permissões e a proteção de `storage/` na hospedagem.
- [ ] Configurar o administrador inicial e o agendamento do worker no servidor.
- [ ] Conectar o PMS real e validar um fluxo de reserva, checkout e saldo com dados de teste autorizados.
- [ ] Configurar os canais, aprovar os modelos e validar entregas de teste autorizadas.
- [ ] Validar análise de avaliações com uma fonte autorizada e registrar o resultado de aceite.

## Página única de acesso

- [x] Unificar login e cadastros de hotel e cliente, com seleção de hotel na mesma página. Validado por testes HTTP e troca de abas no navegador local.
- [x] Confirmar a publicação e a troca de abas na hospedagem. O [run 50437496841](https://github.com/wfuzatto/multicash/actions/runs/50437496841) concluiu a publicação por FTP. O acesso, o formulário de hotel e o cadastro de cliente foram conferidos na página pública.

## Estado da publicação

O [run 50137763783](https://github.com/wfuzatto/multicash/actions/runs/50137763783) validou e publicou por FTP a aprovação de planos e o conector Desbravador. O [run 50138845974](https://github.com/wfuzatto/multicash/actions/runs/50138845974) publicou a melhoria visual do painel central. A leitura por SHA-256 passou em ambos. A verificação HTTPS depende de `LOCAWEB_SITE_URL`.

O [run 50130519325](https://github.com/wfuzatto/multicash/actions/runs/50130519325) aprovou a validação e publicou a versão multitenant por FTP. A leitura dos arquivos por SHA-256 passou. A URL HTTPS pública ainda precisa ser configurada em `LOCAWEB_SITE_URL` para verificar a aplicação na hospedagem. Os demais critérios de aceite permanecem pendentes.

O trabalho executável deve prosseguir. Quando um item depender de acesso ou dados indisponíveis, registre a dependência específica e avance os demais itens. A publicação sozinha não encerra o objetivo.

## Roteamento da publicação

- [x] Investigar o destino FTP e a resposta da URL temporária.
- [x] Corrigir o destino padrão para `public_html` e validar a correspondência com a URL antes do envio.
- [x] Confirmar a publicação e a resposta da aplicação na URL temporária.
- [ ] Configurar e validar HTTPS com certificado válido.

O [run 50144719941](https://github.com/wfuzatto/multicash/actions/runs/50144719941) confirmou a correspondência entre FTP e URL antes do envio e validou a aplicação após a publicação. A página inicial e o login foram conferidos no navegador.

## Acesso à administração

- [x] Remover a chamada de configuração inicial da tela de login da plataforma.

## Acesso do administrador master

- [x] Atualizar o acesso do administrador master da plataforma em produção por manutenção autenticada, sem versionar credenciais.
- [ ] Disponibilizar HTTPS com certificado válido antes do uso do login em produção.

## Banco MySQL online

- [x] Diagnosticar o acesso ao MySQL informado e conferir a autenticação na base central atualmente utilizada.
- [x] Implementar e testar persistência MySQL, isolamento multitenant e migração dos dados SQLite.
- [x] Validar a conexão TLS com o MySQL da Locaweb e ativar a migração na base `multicash`.
- [x] Conferir o acesso do administrador master na base migrada.
- [ ] Confirmar a impressão digital do certificado MySQL com o provedor por canal independente.


## Dashboard do hotel em MySQL

- [x] Reproduzir a falha na hospedagem e corrigir o alias SQL reservado na consulta de métricas.
- [x] Adicionar teste HTTP do dashboard à suíte MySQL.
- [x] Confirmar a publicação e o carregamento do dashboard na hospedagem. O [run 50387436291](https://github.com/wfuzatto/multicash/actions/runs/50387436291) publicou a correção e a verificação somente de leitura confirmou o dashboard dos hotéis ativos.


## Navegação e cartões de integração

- [x] Reorganizar o menu lateral em grupos recolhíveis e uma barra compacta expansível, preservando as permissões e rotas atuais.
- [x] Reunir mostrar/ocultar token em um único controle por cartão, alinhar cópia ao campo e revogação à direita.
- [x] Executar os testes locais de interface, API e multitenancy. Publicação e testes MySQL remotos aguardam o workflow do repositório.

- [x] Validar UUIDs de recursos e clientes antes de renderizar a página, evitando que a saída HTML antecipada impeça o status HTTP 404.

## Navegação do painel sem recarga

- [x] Manter o menu lateral e o painel visíveis ao navegar entre áreas, atualizando o conteúdo com JavaScript e preservando URLs, histórico do navegador e abertura direta de páginas.
- [x] Abrir fichas e ações frequentes em uma gaveta lateral para reduzir trocas de contexto. Os formulários continuam usando as validações e ações existentes no servidor.
- [x] Manter o fluxo da administração da plataforma na mesma página durante as ações de formulário.
- [x] Validar respostas parciais autenticadas, isolamento multitenant e os testes existentes de domínio, HTTP, MCP, publicação e transporte FTP.

- [x] Restaurar a barra lateral expandida do estilo original, com categorias e links sempre visíveis. O menu móvel continua abrindo por botão, e a navegação continua sem recarga.

## Ajustes solicitados pelo cliente no dashboard e na pesquisa

- [x] Substituir frequência e taxa de retorno no dashboard por resumos de clientes, vendas, cashback e satisfação.
- [x] Mostrar clientes únicos que utilizaram cashback e retirar a análise de avaliações do menu e dos atalhos.
- [x] Simplificar regras de cashback, preservando os parâmetros operacionais existentes.
- [x] Permitir editar perguntas adicionais de texto, escolha única e múltipla, e consultar as respostas.
- [x] Validar domínio, HTTP, isolamento e sintaxe localmente.
- [x] Confirmar os testes MySQL e a publicação pelo workflow. O [run 52971558569](https://github.com/wfuzatto/multicash/actions/runs/52971558569) concluiu a validação e a publicação FTP.

## Titular, diárias e acelerador

- [x] Retirar Estadias e Registrar checkout do menu de operação e bloquear checkout manual.
- [x] Configurar categorias por diárias únicas do titular e permitir vincular estadias antigas.
- [x] Exigir reserva vinculada para checkout via API e oferecer acelerador por período.
- [x] Cobrir titular, sobreposição de diárias e promoção com testes locais.
- [x] Confirmar validação MySQL e publicação FTP. O [run 52975117283](https://github.com/wfuzatto/multicash/actions/runs/52975117283) concluiu as duas etapas.
