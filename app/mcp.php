<?php
declare(strict_types=1);

function mcpOrigin(string $url): ?string
{
    $p = parse_url($url);
    if (!$p || !isset($p['scheme'],$p['host']) || !in_array(strtolower($p['scheme']), ['http','https'], true) ||
        isset($p['user']) || isset($p['pass'])) return null;
    return strtolower($p['scheme'] . '://' . $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
}

function mcpOriginAllowed(string $origin, string $publicUrl): bool
{
    if ($origin === '' || $origin === 'null' || !preg_match('~^https?://[a-z0-9.-]+(?::[0-9]{1,5})?$~iD', $origin)) return false;
    $allowed = [$publicUrl, ...array_filter(array_map('trim', explode(',', multicashEnv('MCP_ALLOWED_ORIGINS') ?: '')))];
    foreach ($allowed as $url) if (mcpOrigin($url) === strtolower($origin)) return true;
    return false;
}

function mcpReply(mixed $id, array|stdClass $result): never
{
    apiResponse(200, ['jsonrpc'=>'2.0','id'=>$id,'result'=>$result]);
}

function mcpError(mixed $id, int $code, string $message, int $status = 200): never
{
    apiResponse($status, ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]]);
}

function handleMcp(PDO $db, array $token): never
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null) {
        $url = queryOne($db, 'SELECT public_url FROM settings WHERE id=1')['public_url'] ?? '';
        if (!is_string($origin) || !mcpOriginAllowed($origin, $url)) apiResponse(403, ['error'=>'Origem não permitida.']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiResponse(405, ['error'=>'Este servidor MCP responde por POST JSON.']);
    }
    if (!preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) apiResponse(415, ['error'=>'Envie application/json.']);
    $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
    $versions = ['2025-11-25','2025-06-18','2025-03-26'];
    if ($version !== null && !in_array($version, $versions, true)) mcpError(null, -32600, 'Versão MCP não suportada.', 400);
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if ($raw === false || strlen($raw) > 16384) apiResponse(413, ['error'=>'Corpo muito grande.']);
    $message = json_decode($raw, true);
    if (!is_array($message) || !str_starts_with(ltrim($raw), '{')) mcpError(null, -32700, 'JSON inválido.', 400);
    $id = $message['id'] ?? null;
    if (($message['jsonrpc'] ?? '') !== '2.0' || !is_string($message['method'] ?? null) ||
        (array_key_exists('id', $message) && !is_int($id) && !is_string($id))) mcpError(null, -32600, 'Requisição inválida.', 400);
    $method = $message['method'];
    $params = $message['params'] ?? [];
    if (!is_array($params)) mcpError($id, -32602, 'Parâmetros inválidos.');
    if (!array_key_exists('id', $message)) {
        http_response_code(202);
        header('Cache-Control: no-store');
        exit;
    }
    if ($method === 'initialize') {
        if (!is_string($params['protocolVersion'] ?? null) || !is_array($params['capabilities'] ?? null) ||
            !is_array($params['clientInfo'] ?? null)) mcpError($id, -32602, 'Inicialização inválida.');
        $chosen = in_array($params['protocolVersion'], $versions, true) ? $params['protocolVersion'] : $versions[0];
        mcpReply($id, ['protocolVersion'=>$chosen,'capabilities'=>['tools'=>new stdClass()],
            'serverInfo'=>['name'=>'multicash','version'=>'1.0.0']]);
    }
    if ($method === 'ping') mcpReply($id, new stdClass());
    $contracts = integrationContracts();
    if ($method === 'tools/list') {
        if (isset($params['cursor'])) mcpError($id, -32602, 'Cursor inválido.');
        $tools = [];
        foreach ($contracts as $action => $contract) {
            if (!integrationAllows($token, $contract['scope'])) continue;
            $tools[] = ['name'=>'multicash_' . $action,'description'=>$contract['title'] . '. ' . $contract['description'],
                'inputSchema'=>$contract['schema'],'annotations'=>['readOnlyHint'=>in_array($action, ['balance','validate'], true),
                    'destructiveHint'=>$action === 'redeem','idempotentHint'=>true,'openWorldHint'=>false]];
        }
        mcpReply($id, ['tools'=>$tools]);
    }
    if ($method === 'tools/call') {
        $name = $params['name'] ?? '';
        // Existing integrations may still use the former tool prefix.
        $action = !is_string($name) ? '' : (str_starts_with($name, 'multicash_') ? substr($name, 10) :
            (str_starts_with($name, 'cashplus_') ? substr($name, 9) : ''));
        if (!isset($contracts[$action])) mcpError($id, -32602, 'Ferramenta desconhecida.');
        $args = $params['arguments'] ?? [];
        if (!is_array($args)) mcpError($id, -32602, 'Argumentos inválidos.');
        try {
            if (!integrationAllows($token, $contracts[$action]['scope'])) throw new IntegrationForbidden('Permissão insuficiente.');
            $errors = integrationSchemaErrors($contracts[$action]['schema'], $args);
            if ($errors) throw new ValidationException(implode(' ', $errors));
            $result = integrationExecute($db, $action, $args, $token);
            mcpReply($id, ['content'=>[['type'=>'text','text'=>json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]],
                'structuredContent'=>$result,'isError'=>false]);
        } catch (ValidationException|IntegrationForbidden $e) {
            mcpReply($id, ['content'=>[['type'=>'text','text'=>$e->getMessage()]],'isError'=>true]);
        } catch (Throwable $e) {
            error_log('Multicash MCP: ' . get_class($e));
            mcpReply($id, ['content'=>[['type'=>'text','text'=>'Falha interna.']],'isError'=>true]);
        }
    }
    mcpError($id, -32601, 'Método desconhecido.');
}
