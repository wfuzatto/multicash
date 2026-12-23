<?php
declare(strict_types=1);

require_once __DIR__ . '/integration_contract.php';

function renderIntegrationDocs(PDO $platform): void
{
    $base = rtrim(platformPublicUrl($platform), '/');
    $contracts = integrationContracts();
    publicHead('Documentação da API e MCP');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-section"><div class="m-container"><div class="m-section-heading"><p class="m-eyebrow">Integrações</p>' .
        '<h1>Documentação da API e MCP</h1><p>Receba dados no ambiente do hotel com um token exclusivo.</p></div>';
    echo '<section class="panel"><h2>Primeiros passos</h2><ol><li>Entre no painel do hotel em Integrações PMS.</li>' .
        '<li>Crie um token com o nome da plataforma e selecione as permissões necessárias.</li>' .
        '<li>Copie o token e guarde-o no gerenciador de segredos da integração. Para tokens recuperáveis, o administrador pode usar Mostrar token para copiá-lo novamente.</li></ol>' .
        '<p>Envie o cabeçalho <code>Authorization: Bearer SEU_TOKEN</code> por HTTPS. O token identifica o hotel. ' .
        'Não inclua o token em URLs, arquivos versionados ou logs.</p><p><a href="openapi.php">Baixar especificação OpenAPI</a></p></section>';
    echo '<section class="panel"><h2>Endpoints REST</h2><p>Use POST com <code>Content-Type: application/json</code>. ' .
        'Os valores monetários são inteiros em centavos e as datas usam AAAA-MM-DD.</p>';
    foreach ($contracts as $action => $contract) {
        echo '<article class="panel"><h3>' . e($contract['title']) . '</h3><p><code>POST ' . e($base . '/api.php/' . $action) .
            '</code> · <code>' . e($contract['scope']) . '</code></p><p>' . e($contract['description']) . '</p><pre><code>' .
            e(json_encode($contract['example'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</code></pre></article>';
    }
    echo '<p>Se o servidor não aceitar caminhos após PHP, use <code>api.php?action=customer</code> e substitua a ação.</p>' .
        '<p>Respostas usam JSON. 401 indica token inválido, 403 indica permissão ou plano insuficiente, 422 indica dados inválidos ou conflito. ' .
        'Em falhas transitórias, repita a mesma referência com os mesmos dados.</p></section>';
    echo '<section class="panel"><h2>Validar antes de enviar</h2><p>Use <code>POST /api.php/validate</code> ou a ferramenta ' .
        '<code>multicash_validate</code> com as permissões <code>integration:validate</code> e da operação. ' .
        'A validação verifica a estrutura do JSON sem gravar dados. Regras de negócio, saldos e registros existentes ' .
        'são verificados na operação real.</p><p>Uma resposta com <code>valid: false</code> traz a lista de erros. ' .
        'O retorno <code>valid: true</code> confirma apenas a estrutura.</p></section>';
    echo '<section class="panel"><h2>Exemplo com curl</h2><pre><code>' . e('curl --request POST "' . $base . '/api.php/customer" \\' . "\n" .
        '  --header "Authorization: Bearer $MULTICASH_TOKEN" \\' . "\n" .
        '  --header "Content-Type: application/json" \\' . "\n" .
        '  --data \'{"external_id":"desbravador:123","name":"Cliente Exemplo"}\'') . '</code></pre>' .
        '<p>Defina <code>MULTICASH_TOKEN</code> com o token no ambiente seguro do processo. O exemplo usa sintaxe de shell Unix.</p></section>';
    echo '<section class="panel"><h2>MCP</h2><p>Endpoint HTTP JSON-RPC <code>' . e($base . '/mcp.php') . '</code>. ' .
        'Configure o mesmo cabeçalho Bearer no cliente MCP. A versão suportada é 2025-11-25, com negociação das versões 2025-06-18 e 2025-03-26. ' .
        'O servidor oferece initialize, tools/list e tools/call em respostas JSON, sem fluxo SSE ou sessão persistente. ' .
        'O token determina o hotel. Não envie tenant_id nos argumentos. O esquema anunciado é validado antes da operação. ' .
        'A consulta de saldo retorna cashback e pontos sem criar lançamentos.</p>' .
        '<p>As ferramentas <code>multicash_customer</code>, <code>multicash_reservation</code>, <code>multicash_checkout</code>, ' .
        '<code>multicash_review</code>, <code>multicash_balance</code>, <code>multicash_redeem</code> e <code>multicash_validate</code> respeitam as permissões do token. ' .
        'Clientes que exigem OAuth automático precisam de um adaptador compatível com Bearer fixo.</p></section>';
    $handoff = "Integre o Desbravador ao Multicash por HTTPS.\n" .
        "Documentação: $base/?page=integration_docs\nREST: $base/api.php/customer e $base/api.php/checkout\n" .
        "MCP opcional: $base/mcp.php\nAutenticação: Authorization: Bearer <TOKEN_DO_HOTEL> (guardar como segredo).\n" .
        "0. Em homologação, use validate com action e payload para conferir a estrutura sem gravar dados. Solicite a permissão integration:validate e a da operação.\n" .
        "1. Identifique o hóspede por external_id estável e envie name e contatos disponíveis em customer. Guarde customer_id retornado.\n" .
        "2. Ao confirmar o checkout, envie status=checked_out, stay_id único e estável, customer_id, total_cents, stay_type e checkout_date.\n" .
        "3. Reenvie a mesma referência e os mesmos dados após falhas transitórias. Trate 401, 403 e 422 sem repetir indefinidamente.\n" .
        "4. Valide filtros de saída, cancelamentos, valor elegível e identificadores em homologação antes de habilitar o envio. Não envie consentimento presumido.";
    echo '<section class="panel" id="desbravador"><h2>Texto para a integração Desbravador</h2>' .
        '<p>Copie as instruções abaixo para a equipe ou para a thread do conector.</p><pre><code>' . e($handoff) . '</code></pre></section>';
    echo '</div></main>';
    publicFooter();
    echo '</body></html>';
}
