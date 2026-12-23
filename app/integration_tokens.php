<?php
declare(strict_types=1);

require_once __DIR__ . '/integration_contract.php';
require_once __DIR__ . '/notifications.php';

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

function integrationTokenKey(string $tenantId, bool $create): string
{
    if ($tenantId === 'legacy') {
        $path = null;
    } else {
        if (!preg_match('/^[a-f0-9]{32}$/D', $tenantId)) throw new RuntimeException('Hotel inv�lido.');
        $dir = tenantStoragePath();
        if ($create && !is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Armazenamento de chaves indispon�vel.');
        }
        $path = $dir . '/' . $tenantId . '.key';
    }
    return hash_hkdf('sha256', loadSecretKey($path, $create), SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'cashplus/integration-token/v1/' . $tenantId);
}

function integrationTokenRecord(PDO $platform, string $tenantId, mixed $id): array
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new ValidationException('Token inv�lido.');
    }
    $row = queryOne($platform, 'SELECT id,token_hash,token_ciphertext FROM platform_integration_tokens
        WHERE id=? AND tenant_id=? AND revoked_at IS NULL', [$id,$tenantId]);
    if (!$row) throw new ValidationException('Token indispon�vel.');
    if (empty($row['token_ciphertext'])) {
        throw new ValidationException('Este token antigo n�o pode ser recuperado. Crie um novo token.');
    }
    return $row;
}

function revealIntegrationToken(PDO $platform, string $tenantId, mixed $id): string
{
    $row = integrationTokenRecord($platform, $tenantId, $id);
    $token = openSecret($row['token_ciphertext'], integrationTokenKey($tenantId, false));
    if (!preg_match('/^cpint_[a-f0-9]{64}$/D', $token) || !hash_equals($row['token_hash'], hash('sha256', $token))) {
        throw new RuntimeException('N�o foi poss�vel recuperar o token.');
    }
    return $token;
}

function queueIntegrationTokenReveal(string $tenantId, int $userId, string $id): void
{
    $_SESSION['integration_token_reveal'] = ['tenant_id'=>$tenantId,'user_id'=>$userId,'id'=>$id];
}

function createIntegrationToken(PDO $platform, string $tenantId, mixed $name, mixed $requested, int $actor): string
{
    $name = inputText($name, 100);
    $available = array_keys(integrationScopes());
    if (!is_array($requested) || !$requested) throw new ValidationException('Selecione pelo menos uma permiss�o.');
    foreach ($requested as $scope) {
        if (!is_string($scope) || !in_array($scope, $available, true)) throw new ValidationException('Permiss�o inv�lida.');
    }
    $scopes = array_values(array_unique($requested));
    $id = bin2hex(random_bytes(16));
    $token = 'cpint_' . bin2hex(random_bytes(32));
    $ciphertext = sealSecret($token, integrationTokenKey($tenantId, true));
    atomic($platform, function () use ($platform,$tenantId,$name,$scopes,$actor,$id,$token,$ciphertext): void {
        executeSql($platform, 'INSERT INTO platform_integration_tokens(id,tenant_id,name,token_hash,token_suffix,scopes,created_by,created_at,token_ciphertext)
            VALUES (?,?,?,?,?,?,?,?,?)', [$id,$tenantId,$name,hash('sha256',$token),substr($token,-4),
            json_encode($scopes, JSON_THROW_ON_ERROR),$actor,utcNow(),$ciphertext]);
        platformAudit($platform, null, 'integration.token_create', $tenantId . ':' . $id);
    });
    return $token;
}

function revokeIntegrationToken(PDO $platform, string $tenantId, mixed $id): void
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new ValidationException('Token inv�lido.');
    atomic($platform, function () use ($platform,$tenantId,$id): void {
        if (!executeSql($platform, 'UPDATE platform_integration_tokens SET revoked_at=? WHERE id=? AND tenant_id=? AND revoked_at IS NULL',
            [utcNow(),$id,$tenantId])) throw new ValidationException('Token indispon�vel.');
        platformAudit($platform, null, 'integration.token_revoke', $tenantId . ':' . $id);
    });
}

function renderIntegrationTokens(): void
{
    $tenant = TenantContext::get();
    if (!$tenant) return;
    $platform = platformDatabase();
    $rows = queryRows($platform, 'SELECT id,name,token_suffix,scopes,created_at,revoked_at,token_ciphertext FROM platform_integration_tokens
        WHERE tenant_id=? ORDER BY created_at DESC', [$tenant['id']]);
    echo '<section class="panel"><h2>Tokens de integra��o</h2><p class="muted">Crie um token separado para cada plataforma e selecione apenas as permiss�es necess�rias.</p>';
    $revealedId = null;
    $revealedToken = '';
    $revealErrorId = null;
    if (isset($_SESSION['integration_token_reveal'])) {
        $request = $_SESSION['integration_token_reveal'];
        unset($_SESSION['integration_token_reveal']);
        if (($request['tenant_id'] ?? '') === $tenant['id'] && ($request['user_id'] ?? null) === (int) ($_SESSION['uid'] ?? 0)) {
            try {
                $revealedToken = revealIntegrationToken($platform, $tenant['id'], $request['id'] ?? null);
                $revealedId = $request['id'];
            } catch (RuntimeException $e) {
                $revealErrorId = $request['id'] ?? null;
            }
        }
    }
    formStart('integration_token_create', 'integrations');
    field('token_name', 'Nome da integra��o', '', 'text', ['required'=>true,'maxlength'=>100,'placeholder'=>'Desbravador']);
    echo '<fieldset><legend>Permiss�es</legend>';
    foreach (integrationScopes() as $scope => $label) {
        $checked = in_array($scope, ['customer:write','reservation:write','checkout:write'], true);
        echo '<label class="check"><input' . attrs(['type'=>'checkbox','name'=>'scopes[]','value'=>$scope,'checked'=>$checked]) .
            '><span>' . e($label) . ' <small>(' . e($scope) . ')</small></span></label>';
    }
    echo '</fieldset>';
    button('Criar token');
    formEnd();
    foreach ($rows as $row) {
        $canReveal = !$row['revoked_at'] && !empty($row['token_ciphertext']);
        $value = $canReveal && $revealedId === $row['id'] ? $revealedToken : '';
        echo '<div class="panel" data-integration-token-card><strong>' . e($row['name']) . '</strong> � .' . e($row['token_suffix']) .
            ' � ' . ($row['revoked_at'] ? 'Revogado' : 'Ativo') . '<p class="muted">' . e($row['scopes']) . '</p>';
        echo '<div class="integration-token-row">';
        field('integration_token_' . $row['id'], 'Token de integra��o', $value, 'text', [
            'readonly'=>true,'disabled'=>!$canReveal,'autocomplete'=>'off','spellcheck'=>'false',
            'data-integration-token-value'=>true,'placeholder'=>$row['revoked_at'] ? 'Token revogado' : str_repeat(chr(8226), 12) . $row['token_suffix']]);
        if ($canReveal) {
            echo '<button type="button" class="secondary small" data-copy-integration-token' . ($value === '' ? ' disabled' : '') . '>Copiar token</button>';
        }
        echo '</div><div class="integration-token-controls">';
        if (!$row['revoked_at']) {
            echo '<div class="integration-token-primary-actions">';
            if ($canReveal) {
                formStart('integration_token_reveal', 'integrations');
                hiddenField('token_id', $row['id']);
                button($value === '' ? 'Mostrar token' : 'Ocultar token', 'secondary small', ['data-toggle-integration-token'=>true]);
                formEnd();
                if ($revealErrorId === $row['id']) echo '<span class="muted" role="status">N�o foi poss�vel recuperar o token. Verifique a chave de prote��o.</span>';
            } else {
                echo '<p class="muted">Token antigo sem c�pia recuper�vel. Crie um novo para poder mostr�-lo.</p>';
            }
            echo '</div>';
            actionButton('integration_token_revoke', 'integrations', 'Revogar token', null, ['token_id'=>$row['id']], true);
        } else {
            echo '<span></span>';
        }
        echo '<span class="muted integration-token-status" role="status" data-copy-token-status></span></div></div>';
    }
    echo '<p><a href="?page=integration_docs">Abrir documenta��o da API e MCP</a></p></section>';
}

