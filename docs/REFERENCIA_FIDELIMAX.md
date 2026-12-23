# Referência Fidelimax

Referência analisada em 17/12/2026 a partir de `fidelimax.html` e do painel autenticado disponibilizado na sessão. A consulta não alterou configurações nem dados da conta.

## Menus observados

| Grupo | Itens |
| --- | --- |
| Dashboard | Indicadores de clientes, retenção, faturamento, frequência, resgates, NPS e crescimento |
| Programa | Regras de Funcionamento, Piloto Automático, Customizar Portal, Novidades, Visão Cliente, PDV |
| Recursos | Cashback, WhatsApp, Indicações de Amigos, Pesquisa de Satisfação, Categorias de Clientes, Vale Bônus, Acelerador, Sorteios, Vouchers, Etiquetas de Clientes, Envio de Nota, Widget, IA |
| Clientes | Meus Clientes, Transações, Validação de NFs, Aniversariantes, CRM |
| Bonificações | Catálogo de Prêmios, Clientes Bonificados, Bonificações, Futuros Premiados, Resgatar Voucher |
| Comunicações | Notificações, Campanhas, Datas Promocionais, E-mail Marketing, SMS Marketing, WhatsApp Marketing, Push |
| ChatMax | Conversas |
| Status | Desempenho, E-mail, SMS, WhatsApp, Satisfação do Cliente, Histórico |
| Relatórios | Clientes, Comunicação, Gerais |
| Integrações | Via API, Maquininha, Lojas Online, Delivery, Gestão e Finanças, CRM e Vendas, Provedores de internet, ERP de Gestão Escolar, Doações, Comunicações, Sistemas Parceiros, Catálogo de Prêmios |
| Configurações | SMTP, Tags, Extras, Envio de Arquivos, Configurações Avançadas |

## Comportamentos observados

- Regras de funcionamento incluem nome da moeda, relação entre reais gastos e pontos, bônus de cadastro e validade.
- O cadastro possui opções de participação, perfil e perguntas de mapeamento.
- O piloto automático apresenta recursos ativáveis com configuração individual.
- Clientes e transações possuem pesquisa, filtros, paginação e exportação.
- O catálogo e a validação de vouchers são separados da listagem de clientes bonificados.
- A API oferece integrações e webhooks. Os detalhes de contrato e os canais externos exigem implementação própria.

O mapa descreve a navegação observada. Os menus foram mapeados em conjunto e as telas relevantes ao hotel foram examinadas em maior detalhe. As demais telas não foram auditadas individualmente.

## Aplicação no Multicash

| Área da referência | Implementação |
| --- | --- |
| Dashboard e relatórios | Indicadores de visitas, frequência, receita, cashback, retorno, NPS e campanhas, com exportação CSV. |
| Clientes e transações | Busca, paginação, cadastro essencial, categorias, ficha, portal e extrato. |
| Regras e cashback | Percentuais por perfil e estadia, limites, validade, checkout, resgate e estorno. |
| Comunicação e status | E-mail e WhatsApp por evento, mensagens editáveis, modelos Meta, fila, tentativas e consentimento. |
| Satisfação e sorteios | Pesquisa por estadia e sorteio por período e categoria. |
| Bonificações e vouchers | Pontos opcionais, catálogo, emissão, validação e cancelamento de vouchers. |
| Integrações | API genérica autenticada para checkout, saldo e resgate. |
| Campanhas | Agendamento, atribuição por estadia e ROI estimado. |
| Avaliações e pré-chegada | Análise de pesquisas e avaliações recebidas por API, CSV ou cadastro. Avisos de chegada baseados nas reservas sincronizadas. |

O Multicash usa identidade visual própria e organiza a navegação em Visão geral, Operação, Programa, Relacionamento e Gestão. ChatMax, emissão ou validação fiscal, SMS, push, IA e conectores específicos do catálogo da referência permanecem fora da implementação atual.

## Referências técnicas de comunicação

- [Modelos de mensagens da WhatsApp Business Platform](https://developers.facebook.com/docs/graph-api/reference/whats-app-business-account/message_templates/)
- [Política do WhatsApp Business](https://business.whatsapp.com/policy/preview?lang=pt_BR)
