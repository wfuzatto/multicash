# Objetivo do Multicash

## Marca e identificadores p�blicos

- [x] Atualizar a marca Multicash na interface, documenta��o e integra��o MCP.
- [x] Usar UUIDs nos links de registros, com valida��o por hotel e recurso.
- [x] Preservar relacionamentos internos e integra��es existentes.
- [x] Validar migra��es, links, isolamento e compatibilidade em SQLite e MySQL.
- [x] Confirmar a publica��o na hospedagem. O [run 51215583139](https://github.com/wfuzatto/multicash/actions/runs/51215583139) concluiu a valida��o e a publica��o FTP. A p�gina p�blica em HTTPS exibiu a marca Multicash.

## Estrutura compartilhada do MySQL

- [x] Usar tabelas operacionais compartilhadas com `tenant_id`, �ndices e refer�ncias por hotel.
- [x] Validar migra��o, isolamento, recupera��o de falhas e backup em MariaDB local, inclusive com TLS.
- [x] Confirmar a publica��o e a migra��o na hospedagem. O [run 51168566186](https://github.com/wfuzatto/multicash/actions/runs/51168566186) concluiu a publica��o FTP. A p�gina inicial e o painel do Hotel Fazenda Vista Alegre abriram por HTTPS.
- [x] Excluir as 46 tabelas arquivadas ap�s autoriza��o e verifica��o do backup cifrado.
- [x] Revalidar o MCP com tabelas compartilhadas, tokens legados, escopos, isolamento e checkout idempotente.
- [x] Validar argumentos MCP e manter a consulta de saldo sem grava��es.
- [x] Publicar a revis�o do MCP e conferir a publica��o no [run 51206039729](https://github.com/wfuzatto/multicash/actions/runs/51206039729).

## Recupera��o de tokens de integra��o

- [x] Exibir o campo e os controles de mostrar, copiar e ocultar no cart�o de cada token. Validar a separa��o dos cart�es e a prote��o por hotel.
- [x] Confirmar a publica��o dos cart�es no [run 51209531908](https://github.com/wfuzatto/multicash/actions/runs/51209531908).

- [x] Permitir ao administrador mostrar e copiar novamente tokens novos, com prote��o por hotel.
- [x] Informar a necessidade de criar um novo token quando o anterior s� possui hash.
- [x] Confirmar a publica��o e a exibi��o na hospedagem. O [run 51160846413](https://github.com/wfuzatto/multicash/actions/runs/51160846413) concluiu a valida��o e a publica��o. A p�gina do hotel exibiu o aviso para o token legado.

## Ajustes solicitados em 21/12/2026

- [x] Disponibilizar edi��o dos textos e prazo da pesquisa em Pesquisas.
- [x] Simplificar o cadastro com CPF obrigat�rio e sele��o de sexo.
- [x] Disponibilizar cr�dito manual com registro no extrato e estorno.
- [x] Simplificar o uso de cashback por nome ou CPF e valor, respeitando os limites aplic�veis.
- [x] Organizar a configura��o de e-mail e WhatsApp e oferecer conex�o pela Meta.
- [x] Executar testes locais de aplica��o, HTTP, isolamento e MySQL com dados de teste.
- [x] Publicar as corre��es na Locaweb e conferir as p�ginas p�blicas por HTTPS. O [run 50950608968](https://github.com/wfuzatto/multicash/actions/runs/50950608968) concluiu a publica��o com verifica��o FTP.
- [ ] Validar a conex�o real da Meta com um aplicativo habilitado e credenciais do hotel.
- [ ] Executar o teste real do PMS ap�s a valida��o da publica��o.

## Estado do objetivo

**Em andamento at� a aceita��o em produ��o.** A implementa��o local e o espelho s�o etapas do projeto. Cada nova instru��o amplia o escopo e a execu��o continua a partir do estado registrado. A conclus�o exige evid�ncias de funcionamento na hospedagem.

Entregar uma plataforma web de fidelidade para hot�is, execut�vel no XAMPP, que permita administrar o relacionamento com h�spedes e o cashback desde o checkout at� o resgate. A interface deve ser limpa, organizada e did�tica, com cadastro e consulta simples e mensagens edit�veis por canal.

## Quatro pilares

1. Cashback com percentual, validade e cr�dito ap�s checkout.
2. Comunica��o por WhatsApp e e-mail ap�s checkout, no uso do saldo, na reativa��o e antes da chegada.
3. Pesquisa de satisfa��o ap�s checkout com an�lise das respostas.
4. An�lise de avalia��es internas e externas recebidas pela plataforma, com temas e sinais de sentimento para a equipe.

## Escopo e crit�rios de aceite

| Premissa | Entrega verific�vel |
| --- | --- |
| Cashback | Percentual padr�o e por categoria ou tipo de estadia, limites de resgate, validade, cr�dito ap�s checkout, extrato e estorno. |
| Comunica��o autom�tica | Mensagens de cr�dito, uso e reativa��o, al�m de pesquisas, sorteios e campanhas. E-mail e WhatsApp podem ser ativados e editados separadamente por evento. |
| Satisfa��o | Pesquisa enviada ap�s checkout conforme o atraso configurado, resposta �nica por estadia e indicador NPS. |
| An�lise de avalia��es | Classifica��o autom�tica de coment�rios internos e externos recebidos, com temas, sinais de sentimento e notas nas escalas 5 ou 10. |
| Pr�-chegada | Reservas confirmadas sincronizadas pelo PMS ou registradas no painel geram avisos na anteced�ncia configurada. Altera��es e cancelamentos invalidam a fila pendente. |
| Sorteios | Sele��o de participantes por per�odo e categoria, escolha dos contemplados e mensagens aos participantes autorizados. |
| PMS | API autenticada para receber checkouts e consultar ou utilizar saldo, com refer�ncias idempotentes. |
| Consulta de saldo | Portal privado do cliente com saldo e extrato e painel da equipe para pesquisar e cadastrar clientes. |
| M�tricas | Visitas por pessoa, frequ�ncia, valor gasto, cashback gerado e utilizado, retorno e ROI estimado de campanhas. |
| Organiza��o | Navega��o por opera��o, programa, relacionamento e gest�o, com formul�rios claros e cadastro de dados essenciais. |
| Apresenta��o comercial | P�gina p�blica responsiva para apresentar o produto, com solicita��o de demonstra��o e acesso a uma p�gina de login separada. A equipe consulta e gerencia os contatos comerciais no painel. |
| M�ltiplos hot�is | No MySQL, os dados operacionais compartilham tabelas com `tenant_id`, �ndices e refer�ncias por hotel. Chaves, usu�rios, integra��es, portal e fila permanecem isolados. O login usa e-mail e senha, sem c�digo de hotel. A administra��o central aprova o plano escolhido, recusa, suspende ou reativa o acesso. |
| Planos | O administrador central edita nome, descri��o, pre�o e disponibilidade dos planos. O cadastro seleciona um plano e permanece pendente at� a aprova��o. Cobran�a autom�tica e verifica��o de e-mail dependem de evolu��o posterior. |
| Desbravador | Disponibilizar conector agend�vel para checkouts por consulta PostgreSQL somente leitura, com simula��o, envio autenticado e refer�ncias idempotentes. Validar o mapeamento com a base real antes de habilitar o envio. |
| Complementos Desbravador | Rastrear os processos existentes com evid�ncias, mapear cadastro, pontua��o e convers�o para o Multicash e validar em ambiente interno antes de qualquer envio. |
| Cadastro p�blico de clientes | Permitir que o cliente escolha um hotel ativo ou use seu link direto, registre seus dados e autorize cada canal separadamente, sem alterar cadastros existentes. |
| Continuidade | O banco existente � incorporado como hotel `principal` sem mover dados ou invalidar os links e integra��es legados. Solicita��es comerciais existentes s�o copiadas para a administra��o central. |
| Evolu��o | Novas instru��es do usu�rio ampliam este objetivo e o trabalho em andamento continua, preservando as funcionalidades existentes. |
| Cadastro p�blico de clientes | Permitir que o cliente escolha um hotel ativo ou use seu link direto, registre seus dados e autorize cada canal separadamente, sem alterar cadastros existentes. |
| Integra��es externas | Disponibilizar REST e MCP com tokens independentes por hotel e plataforma, escopos, revoga��o, documenta��o p�blica e roteiro de integra��o Desbravador. |
| Divis�o visual dos cadastros | Exibir Hotel e Cliente em cart�es de navega��o responsivos nas telas p�blicas de cadastro. |
| P�gina �nica de acesso | Reunir login e os dois cadastros no mesmo cart�o responsivo, com troca de formul�rio e sele��o de hotel sem recarga. Preservar links diretos e envio pelo servidor. |
| Busca de hot�is | Oferecer sugest�es por nome no cadastro do cliente, sem carregar o diret�rio completo, com limite de resultados e tentativas. |
| Homologa��o da integra��o | Validar a estrutura de payloads via REST e MCP sem grava��o, respeitando os escopos do token. |
| Espelho e publica��o | Manter o c�digo e a documenta��o sincronizados em [wfuzatto/multicash](https://github.com/wfuzatto/multicash) e publicar altera��es validadas na Locaweb por FTP, com credenciais armazenadas nos Secrets do GitHub. |

## Limites de implanta��o

A entrega usa PHP e MySQL com registro central e tabelas operacionais compartilhadas por `tenant_id`. O XAMPP � usado para desenvolvimento e testes. O GitHub Actions publica por FTP na Locaweb. SQLite permanece dispon�vel para migra��o de instala��es legadas. Integra��es externas dependem de credenciais, aprova��o de modelos, tarefa agendada e conex�o com o PMS do hotel. O procedimento est� em `README.md`.

## Plano de conclus�o

- [x] Implementar os quatro pilares, os fluxos operacionais e a interface web.
- [x] Validar regras, API, p�ginas e migra��es com testes automatizados.
- [x] Disponibilizar a apresenta��o comercial, o login separado e a gest�o de solicita��es de demonstra��o.
- [x] Implementar cadastro multitenant, isolamento por hotel e chave, acesso por e-mail e aprova��o central do plano.
- [x] Implementar conector agend�vel do Desbravador e testes locais de mapeamento e valida��o.
- [x] Rastrear os v�nculos dispon�veis no backup T1 e disponibilizar sincroniza��o autenticada de clientes.
- [ ] Conferir as defini��es originais dos tr�s processos exportados e validar os gatilhos e regras de neg�cio.
- [ ] Validar a consulta de checkout com a base real do Desbravador e habilitar a tarefa ap�s aprova��o operacional.
- [x] Validar acesso cruzado, API, portal, migra��o legada e worker com hot�is independentes em testes automatizados.
- [x] Manter c�digo e documenta��o no espelho GitHub com publica��o automatizada.
- [x] Publicar na pasta FTP autorizada e conferir os arquivos enviados.
- [x] Confirmar a publica��o da vers�o com aprova��o de planos e conector Desbravador.
- [x] Confirmar a publica��o da melhoria visual do painel central.
- [ ] Verificar a URL HTTPS, o PHP, as extens�es, as permiss�es e a prote��o de `storage/` na hospedagem.
- [ ] Configurar o administrador inicial e o agendamento do worker no servidor.
- [ ] Conectar o PMS real e validar um fluxo de reserva, checkout e saldo com dados de teste autorizados.
- [ ] Configurar os canais, aprovar os modelos e validar entregas de teste autorizadas.
- [ ] Validar an�lise de avalia��es com uma fonte autorizada e registrar o resultado de aceite.

## P�gina �nica de acesso

- [x] Unificar login e cadastros de hotel e cliente, com sele��o de hotel na mesma p�gina. Validado por testes HTTP e troca de abas no navegador local.
- [x] Confirmar a publica��o e a troca de abas na hospedagem. O [run 50437496841](https://github.com/wfuzatto/multicash/actions/runs/50437496841) concluiu a publica��o por FTP. O acesso, o formul�rio de hotel e o cadastro de cliente foram conferidos na p�gina p�blica.

## Estado da publica��o

O [run 50137763783](https://github.com/wfuzatto/multicash/actions/runs/50137763783) validou e publicou por FTP a aprova��o de planos e o conector Desbravador. O [run 50138845974](https://github.com/wfuzatto/multicash/actions/runs/50138845974) publicou a melhoria visual do painel central. A leitura por SHA-256 passou em ambos. A verifica��o HTTPS depende de `LOCAWEB_SITE_URL`.

O [run 50130519325](https://github.com/wfuzatto/multicash/actions/runs/50130519325) aprovou a valida��o e publicou a vers�o multitenant por FTP. A leitura dos arquivos por SHA-256 passou. A URL HTTPS p�blica ainda precisa ser configurada em `LOCAWEB_SITE_URL` para verificar a aplica��o na hospedagem. Os demais crit�rios de aceite permanecem pendentes.

O trabalho execut�vel deve prosseguir. Quando um item depender de acesso ou dados indispon�veis, registre a depend�ncia espec�fica e avance os demais itens. A publica��o sozinha n�o encerra o objetivo.

## Roteamento da publica��o

- [x] Investigar o destino FTP e a resposta da URL tempor�ria.
- [x] Corrigir o destino padr�o para `public_html` e validar a correspond�ncia com a URL antes do envio.
- [x] Confirmar a publica��o e a resposta da aplica��o na URL tempor�ria.
- [ ] Configurar e validar HTTPS com certificado v�lido.

O [run 50144719941](https://github.com/wfuzatto/multicash/actions/runs/50144719941) confirmou a correspond�ncia entre FTP e URL antes do envio e validou a aplica��o ap�s a publica��o. A p�gina inicial e o login foram conferidos no navegador.

## Acesso � administra��o

- [x] Remover a chamada de configura��o inicial da tela de login da plataforma.

## Acesso do administrador master

- [x] Atualizar o acesso do administrador master da plataforma em produ��o por manuten��o autenticada, sem versionar credenciais.
- [ ] Disponibilizar HTTPS com certificado v�lido antes do uso do login em produ��o.

## Banco MySQL online

- [x] Diagnosticar o acesso ao MySQL informado e conferir a autentica��o na base central atualmente utilizada.
- [x] Implementar e testar persist�ncia MySQL, isolamento multitenant e migra��o dos dados SQLite.
- [x] Validar a conex�o TLS com o MySQL da Locaweb e ativar a migra��o na base `multicash`.
- [x] Conferir o acesso do administrador master na base migrada.
- [ ] Confirmar a impress�o digital do certificado MySQL com o provedor por canal independente.


## Dashboard do hotel em MySQL

- [x] Reproduzir a falha na hospedagem e corrigir o alias SQL reservado na consulta de m�tricas.
- [x] Adicionar teste HTTP do dashboard � su�te MySQL.
- [x] Confirmar a publica��o e o carregamento do dashboard na hospedagem. O [run 50387436291](https://github.com/wfuzatto/multicash/actions/runs/50387436291) publicou a corre��o e a verifica��o somente de leitura confirmou o dashboard dos hot�is ativos.


## Navega��o e cart�es de integra��o

- [x] Reorganizar o menu lateral em grupos recolh�veis e uma barra compacta expans�vel, preservando as permiss�es e rotas atuais.
- [x] Reunir mostrar/ocultar token em um �nico controle por cart�o, alinhar c�pia ao campo e revoga��o � direita.
- [x] Executar os testes locais de interface, API e multitenancy. Publica��o e testes MySQL remotos aguardam o workflow do reposit�rio.

- [x] Validar UUIDs de recursos e clientes antes de renderizar a p�gina, evitando que a sa�da HTML antecipada impe�a o status HTTP 404.

