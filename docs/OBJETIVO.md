# Objetivo do Cashplus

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
| Múltiplos hotéis | Cadastro autônomo de hotéis, código de acesso, administrador por hotel e administração central de empresas. Cada hotel possui banco, chave de cifragem, usuários, integrações, portal e fila próprios. Suspensão bloqueia acesso, API, portal e worker. |
| Continuidade | O banco existente é incorporado como hotel `principal` sem mover dados ou invalidar os links e integrações legados. Solicitações comerciais existentes são copiadas para a administração central. |
| Evolução | Novas instruções do usuário ampliam este objetivo e o trabalho em andamento continua, preservando as funcionalidades existentes. |
| Espelho e publicação | Manter o código e a documentação sincronizados em [wfuzatto/multicash](https://github.com/wfuzatto/multicash) e publicar alterações validadas na Locaweb por FTP, com credenciais armazenadas nos Secrets do GitHub. |

## Limites de implantação

A entrega usa PHP e SQLite com registro central e banco separado por hotel. Integrações externas dependem de credenciais, aprovação de modelos, tarefa agendada e conexão com o PMS do hotel. A validação em produção inclui as condições específicas de infraestrutura e operação. O procedimento está em `README.md`.

## Plano de conclusão

- [x] Implementar os quatro pilares, os fluxos operacionais e a interface web.
- [x] Validar regras, API, páginas e migrações com testes automatizados.
- [x] Disponibilizar a apresentação comercial, o login separado e a gestão de solicitações de demonstração.
- [x] Implementar cadastro multitenant, isolamento por banco e chave, acesso por código e administração central.
- [x] Validar acesso cruzado, API, portal, migração legada e worker com hotéis independentes em testes automatizados.
- [x] Manter código e documentação no espelho GitHub com publicação automatizada.
- [x] Publicar na pasta FTP autorizada e conferir os arquivos enviados.
- [ ] Verificar a URL HTTPS, o PHP, as extensões, as permissões e a proteção de `storage/` na hospedagem.
- [ ] Configurar o administrador inicial e o agendamento do worker no servidor.
- [ ] Conectar o PMS real e validar um fluxo de reserva, checkout e saldo com dados de teste autorizados.
- [ ] Configurar os canais, aprovar os modelos e validar entregas de teste autorizadas.
- [ ] Validar análise de avaliações com uma fonte autorizada e registrar o resultado de aceite.

## Estado da publicação

O [run 50123960526](https://github.com/wfuzatto/multicash/actions/runs/50123960526) publicou a apresentação comercial e o login por FTP simples. A atualização multitenant passou pelos testes locais de domínio, HTTP, isolamento, migração e transporte FTP. O resultado da nova publicação deve ser conferido no [GitHub Actions](https://github.com/wfuzatto/multicash/actions). A URL HTTPS pública ainda precisa ser configurada em `LOCAWEB_SITE_URL` para verificar a aplicação na hospedagem. Os demais critérios de aceite permanecem pendentes.

O trabalho executável deve prosseguir. Quando um item depender de acesso ou dados indisponíveis, registre a dependência específica e avance os demais itens. A publicação sozinha não encerra o objetivo.
