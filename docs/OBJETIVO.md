# Objetivo do Cashplus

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
| Evolução | Novas instruções do usuário ampliam este objetivo e o trabalho em andamento continua, preservando as funcionalidades existentes. |
| Espelho e publicação | Manter o código e a documentação sincronizados em [wfuzatto/multicash](https://github.com/wfuzatto/multicash) e publicar alterações validadas na Locaweb por FTPS com segredos protegidos. |

## Limites de implantação

A entrega local usa PHP e SQLite para uma empresa por banco. Integrações externas dependem de credenciais, aprovação de modelos, tarefa agendada e conexão com o PMS do hotel. A validação em produção inclui as condições específicas de infraestrutura e operação. O procedimento está em `README.md`.
