# Integração externa Multicash

## Configuração

No painel do hotel, abra **Integrações PMS**, crie um token com o nome da plataforma e selecione os escopos necessários. Copie o token e guarde-o no gerenciador de segredos do conector. Para tokens recuperáveis, o administrador pode usar **Mostrar token**, **Copiar token** e **Ocultar token** no próprio cartão. O banco guarda o hash e uma cópia cifrada dos tokens novos. Revogue o token quando deixar de ser usado. Cada token pertence a um único hotel.

Use HTTPS e o cabeçalho `Authorization: Bearer SEU_TOKEN`. Nunca envie o token na URL, em logs ou no Git. A chave PMS antiga continua compatível com a API legada. Os novos tokens também funcionam no MCP.

A documentação pública fica em `/?page=integration_docs`, a especificação em `/openapi.php` e o MCP em `/mcp.php`. O servidor MCP aceita JSON-RPC por POST, negocia a versão 2025-11-25 e versões anteriores indicadas na página. Não oferece OAuth automático nem SSE. O cliente deve permitir um cabeçalho Bearer fixo. Origens de navegador são verificadas contra a URL pública e a lista opcional `CASHPLUS_MCP_ALLOWED_ORIGINS`, separada por vírgulas.

## Operações

Todas as rotas REST recebem JSON por POST. Se o servidor não aceitar `PATH_INFO`, use `/api.php?action=customer` e substitua a ação. O esquema completo está em `/openapi.php`.

| Rota | Escopo | Finalidade |
| --- | --- | --- |
| `/api.php/customer` | `customer:write` | Criar ou atualizar pelo `external_id` |
| `/api.php/reservation` | `reservation:write` | Sincronizar reserva e cancelamento |
| `/api.php/checkout` | `checkout:write` | Registrar saída concluída e calcular cashback |
| `/api.php/review` | `review:write` | Sincronizar avaliação por origem e identificador |
| `/api.php/balance` | `balance:read` | Consultar saldo e pontos |
| `/api.php/redeem` | `redeem:write` | Utilizar cashback com `request_id` estável |
| `/api.php/validate` | `integration:validate` e escopo da operação | Conferir a estrutura do JSON sem gravar dados |

Antes de habilitar o envio, o conector pode executar uma validação estrutural com o corpo abaixo. O token também precisa da permissão de checkout. A resposta `valid: true` confirma a estrutura. Regras de negócio, referências existentes e saldo são verificados no envio real.

```json
{"action":"checkout","payload":{"status":"checked_out","stay_id":"desbravador:estadia-123","reservation_external_id":"desbravador:reserva-123","total_cents":100000,"stay_type":"Hospedagem","checkout_date":"2026-12-17"}}
```

Em caso de `valid: false`, consulte `errors` e corrija os campos. A ferramenta MCP equivalente é `multicash_validate`.

Sincronize a reserva com o titular antes do checkout. Use `reservation_external_id` no checkout e envie o valor consolidado da reserva uma única vez. Em reserva, prefira `customer_id` retornado por `customer`. O objeto `customer` também é aceito quando o token possui `customer:write`. Valores são inteiros em centavos de real. Datas usam `AAAA-MM-DD`. Nenhum consentimento de comunicação é inferido pela integração. A mudança de e-mail ou telefone remove a autorização do canal alterado.

Exemplo de cliente

```json
{"external_id":"desbravador:123","name":"Cliente Exemplo","email":"cliente@example.com"}
```

Resposta

```json
{"customer_id":1}
```

Exemplo de checkout

```json
{"status":"checked_out","stay_id":"desbravador:estadia-123","reservation_external_id":"desbravador:reserva-123","total_cents":100000,"stay_type":"Hospedagem","checkout_date":"2026-12-17"}
```

Resposta ilustrativa com regra de 5%

```json
{"stay_id":1,"customer_id":1,"cashback_cents":5000,"rate_bps":500}
```

## MCP

Após `initialize` e `notifications/initialized`, use `tools/list` para descobrir as ferramentas permitidas pelo token. Para executar uma ferramenta, envie `tools/call` com `name` e `arguments`. Os nomes são `multicash_customer`, `multicash_reservation`, `multicash_checkout`, `multicash_review`, `multicash_balance`, `multicash_redeem` e `multicash_validate`.

O token seleciona o hotel. Não inclua `tenant_id` nos argumentos. O servidor verifica o esquema publicado antes da operação. `multicash_balance` retorna cashback e pontos sem gerar lançamentos de expiração.

```json
{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"multicash_customer","arguments":{"external_id":"desbravador:123","name":"Cliente Exemplo"}}}
```

Envie `Content-Type: application/json`, `Accept: application/json, text/event-stream` e o cabeçalho Bearer. Depois da negociação, envie `MCP-Protocol-Version: 2025-11-25` quando essa for a versão escolhida.

## Orientação para o Desbravador

1. Confirme na instalação real os identificadores estáveis de hóspede e estadia, a data de saída, o status de checkout e o valor elegível. Revise cancelamentos, estornos e a composição do valor com a operação do hotel.
2. Em homologação, valide a estrutura com `validate` antes de gravar. Em seguida, envie o titular e a reserva antes do checkout. Use a referência da reserva para enviar apenas saídas concluídas com `status=checked_out` e `stay_id` único e estável. Prefixe as referências com `desbravador:`.
3. Em falhas transitórias, repita os mesmos dados e a mesma referência. Checkouts divergentes com a mesma referência são recusados. Consulte o corpo da resposta em 422 e corrija o mapeamento antes de reenviar.
4. Trate 401 como token inválido ou revogado, 403 como falta de permissão ou plano e 422 como validação ou conflito. Use retentativas limitadas para falhas de rede e 5xx. Registre identificadores técnicos e status sem tokens ou dados pessoais.
5. Faça primeiro uma simulação somente leitura e valide os resultados com o hotel. Habilite envios reais somente após aprovação operacional. O contrato não determina o SQL do fornecedor nem concede consentimento de mensagens.
