<?php
declare(strict_types=1);

require_once __DIR__ . '/integration_contract.php';

class IntegrationForbidden extends RuntimeException {}
class IntegrationNotFound extends RuntimeException {}

function integrationBearer(array $server): ?string
{
    $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return is_string($header) && preg_match('/^Bearer (cpint_[a-f0-9]{64})$/D', $header, $m) ? $m[1] : null;
}

function integrationTokenFromRequest(PDO $platform, array $server): ?array
{
    $token = integrationBearer($server);
    if ($token === null) return null;
    return queryOne($platform, 'SELECT * FROM platform_integration_tokens WHERE token_hash=? AND revoked_at IS NULL',
        [hash('sha256', $token)]);
}

function integrationAllows(array $token, string $scope): bool
{
    $scopes = json_decode($token['scopes'] ?? '', true);
    return is_array($scopes) && in_array($scope, $scopes, true);
}

function createIntegrationToken(PDO $platform, string $tenantId, mixed $name, mixed $requested, int $actor): string
{
    $name = inputText($name, 100);
    $available = array_keys(integrationScopes());
    if (!is_array($requested) || !$requested) throw new ValidationException('Selecione pelo menos uma permissão.');
    foreach ($requested as $scope) {
        if (!is_string($scope) || !in_array($scope, $available, true)) throw new ValidationException('Permissão inválida.');
    }
    $scopes = array_values(array_unique($requested));
    $id = bin2hex(random_bytes(16));
    $token = 'cpint_' . bin2hex(random_bytes(32));
    atomic($platform, function () use ($platform,$tenantId,$name,$scopes,$actor,$id,$token): void {
        executeSql($platform, 'INSERT INTO platform_integration_tokens(id,tenant_id,name,token_hash,token_suffix,scopes,created_by,created_at)
            VALUES (?,?,?,?,?,?,?,?)', [$id,$tenantId,$name,hash('sha256',$token),substr($token,-4),
            json_encode($scopes, JSON_THROW_ON_ERROR),$actor,utcNow()]);
        platformAudit($platform, null, 'integration.token_create', $tenantId . ':' . $id);
    });
    return $token;
}

function revokeIntegrationToken(PDO $platform, string $tenantId, mixed $id): void
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ValidationException('Token inválido.');
    atomic($platform, function () use ($platform,$tenantId,$id): void {
        if (!executeSql($platform, 'UPDATE platform_integration_tokens SET revoked_at=? WHERE id=? AND tenant_id=? AND revoked_at IS NULL',
            [utcNow(),$id,$tenantId])) throw new ValidationException('Token indisponível.');
        platformAudit($platform, null, 'integration.token_revoke', $tenantId . ':' . $id);
    });
}

function renderIntegrationTokens(): void
{
    $tenant = TenantContext::get();
    if (!$tenant) return;
    $rows = queryRows(platformDatabase(), 'SELECT id,name,token_suffix,scopes,created_at,revoked_at FROM platform_integration_tokens
        WHERE tenant_id=? ORDER BY created_at DESC', [$tenant['id']]);
    echo '<section class="panel"><h2>Tokens de integração</h2><p class="muted">Crie um token separado para cada plataforma e selecione apenas as permissões necessárias.</p>';
    if (isset($_SESSION['new_integration_token'])) {
        $new = $_SESSION['new_integration_token'];
        unset($_SESSION['new_integration_token']);
        if (($new['tenant_id'] ?? '') === $tenant['id'] && ($new['user_id'] ?? null) === (int) ($_SESSION['uid'] ?? 0)) {
            field('new_integration_token', 'Copie o token agora', $new['token'], 'text', ['readonly'=>true,'autocomplete'=>'off']);
            echo '<p class="muted">Este token será exibido apenas uma vez.</p>';
        }
    }
    formStart('integration_token_create', 'integrations');
    field('token_name', 'Nome da integração', '', 'text', ['required'=>true,'maxlength'=>100,'placeholder'=>'Desbravador']);
    echo '<fieldset><legend>Permissões</legend>';
    foreach (integrationScopes() as $scope => $label) {
        $checked = in_array($scope, ['customer:write','reservation:write','checkout:write'], true);
        echo '<label class="check"><input' . attrs(['type'=>'checkbox','name'=>'scopes[]','value'=>$scope,'checked'=>$checked]) .
            '><span>' . e($label) . ' <small>(' . e($scope) . ')</small></span></label>';
    }
    echo '</fieldset>';
    button('Criar token');
    formEnd();
    foreach ($rows as $row) {
        echo '<div class="panel"><strong>' . e($row['name']) . '</strong> · …' . e($row['token_suffix']) .
            ' · ' . ($row['revoked_at'] ? 'Revogado' : 'Ativo') . '<p class="muted">' . e($row['scopes']) . '</p>';
        if (!$row['revoked_at']) actionButton('integration_token_revoke', 'integrations', 'Revogar token', null, ['token_id'=>$row['id']], true);
        echo '</div>';
    }
    echo '<p><a href="?page=integration_docs">Abrir documentação da API e MCP</a></p></section>';
}
