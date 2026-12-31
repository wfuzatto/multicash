# Integração agendada com Desbravador

## Referências analisadas

As tarefas apresentadas executam `DSLPlugin.exe` com os argumentos `-Fidelimax_Clientes`, `-Fidelimax_Pontuacao` e `-RdStation_Conversion_40`. O arquivo `DesbravadorBI.rar` contém o executável compilado, configurações e um banco SQLite de processos. Os exemplos desse banco fazem referência a tabelas PostgreSQL como `hospedagens`, `hospedes`, `reserva`, `detreserva` e `lancamentos`. Os três processos das imagens não estavam presentes no banco de exemplo.

O conector Multicash é uma tarefa de linha de comando independente. A implementação não altera o executável ou os processos existentes do fornecedor. A consulta definitiva depende do esquema e dos critérios de checkout da instalação real.

## Preparação

1. No Multicash, aprove o plano Gestão ou Completo e gere a chave em Integrações PMS.
2. No servidor Windows, habilite `pdo_pgsql` no PHP e use uma conta PostgreSQL com permissão somente de leitura nas tabelas necessárias.
3. Configure as variáveis de ambiente da conta que executará a tarefa. Guarde senha e chave em armazenamento protegido, fora do repositório.

| Variável | Conteúdo |
| --- | --- |
| `CASHPLUS_DESBRAVADOR_DSN` | DSN PostgreSQL com host, porta e banco |
| `CASHPLUS_DESBRAVADOR_USER` e `CASHPLUS_DESBRAVADOR_PASSWORD` | Credenciais somente leitura |
| `CASHPLUS_DESBRAVADOR_SQL` | Caminho absoluto do arquivo SQL revisado |
| `CASHPLUS_API_URL` | URL base HTTPS do Multicash |
| `CASHPLUS_API_KEY` | Chave da empresa exibida no painel |

## Inspeção e simulação

Execute na pasta do projeto. A inspeção lista nomes e tipos de colunas das tabelas de referência, sem consultar dados de hóspedes.

```powershell
& C:\xampp\php\php.exe bin/desbravador-multicash.php --inspect
& C:\xampp\php\php.exe bin/desbravador-multicash.php --dry-run --limit=100
```

O SQL deve ser uma consulta `SELECT` ou `WITH` validada no ambiente. A conexão opera em transação somente leitura. A consulta deve retornar uma linha por estadia e estes aliases.

| Coluna | Contrato |
| --- | --- |
| `status` | `checked_out` somente para saídas efetivamente concluídas |
| `stay_id` | Identificador estável e único do checkout consolidado da reserva |
| `external_customer_id` | Identificador estável do titular da reserva |
| `name` | Nome do titular |
| `total_cents` | Valor elegível em centavos inteiros |
| `stay_type` | Tipo de estadia usado nas regras |
| `reservation_id` | Identificador estável da reserva, compartilhado pelos quartos |
| `arrival_date` | Data de entrada AAAA-MM-DD |
| `checkout_date` | Data de saída no formato AAAA-MM-DD |
| `cpf`, `email`, `phone` | Opcionais, quando disponíveis e válidos |

Confirme os filtros de saída, cancelamentos, composição do valor, identificadores e datas com a equipe do PMS. A simulação não envia dados. A consulta deve selecionar um período controlado e ser dimensionada para a base real.

## Envio e agendamento

Após conferir a simulação e autorizar o teste operacional, execute com `--send`. O comando envia checkouts à API e pode gerar créditos reais no ambiente apontado.

```powershell
& C:\xampp\php\php.exe bin/desbravador-multicash.php --send
```

Para agendar, configure o Agendador de Tarefas com o executável PHP, o caminho absoluto do script e `--send`. Use a conta de serviço com as variáveis configuradas e diretório inicial na pasta do Multicash. Monitore o código de saída e o resumo JSON. O processo evita execuções simultâneas locais.

Reenvios com o mesmo identificador e os mesmos dados são idempotentes. Alterações divergentes exigem revisão da estadia no Multicash. O conector não presume consentimento para mensagens. Falhas devem ser investigadas antes de ampliar o período de sincronização.

O conector sincroniza cliente titular, reserva e checkout nessa ordem. A consulta deve consolidar os quartos em uma linha por reserva e identificar o titular real. O token precisa de `customer:write`, `reservation:write` e `checkout:write`.
