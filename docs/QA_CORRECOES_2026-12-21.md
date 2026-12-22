# QA das correções operacionais

## Escopo

Cadastro de clientes, pesquisa de satisfação, crédito manual, resgate de balcão, configuração de canais e integração PMS existente. Os testes foram executados com bancos e credenciais descartáveis.

## Verificações locais

| Verificação | Resultado |
| --- | --- |
| Aplicação SQLite | 27 testes aprovados |
| Smoke HTTP | 82 verificações aprovadas |
| Isolamento multitenant | 96 verificações aprovadas |
| MySQL em MariaDB 10.4 | 26 verificações aprovadas |
| Migração SQLite para MySQL | Aprovada |
| Desbravador e publicação | Testes locais aprovados |
| Interface no navegador | Cadastro, busca, crédito e resgate de teste aprovados |
| Conexão Meta | Troca de token e validação de conta simuladas |

A verificação no navegador encontrou e corrigiu a ausência do ícone do painel e a referência longa no extrato de resgate. O CI identificou que a versão publicada verificava alteração de contato apenas na pré-chegada. A verificação foi estendida a todos os eventos.

A suíte MySQL inclui atualização de um hotel da versão anterior, preservação de clientes, busca e crédito manual. O smoke HTTP cobre as páginas do painel, a edição da pesquisa, o portal, crédito, resgate e a API existente.

## Limites

Não houve envio de mensagens, login real na Meta nem envio real do PMS. O login Meta depende de aplicativo habilitado, HTTPS e permissões. O teste real de SMTP e WhatsApp depende das credenciais e dos modelos aprovados. O resgate sem valor de compra fica indisponível quando há uma regra percentual entre 0% e 100%.

A validação da publicação e a aceitação do PMS devem ser registradas após o deploy.
