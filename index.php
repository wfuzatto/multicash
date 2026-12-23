<?php
declare(strict_types=1);

require_once __DIR__ . '/app/environment.php';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
$metaPage = ($_GET['page'] ?? '') === 'whatsapp_connect';
$csp = $metaPage
    ? "default-src 'self'; script-src 'self' https://connect.facebook.net https://www.facebook.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://*.facebook.com https://*.fbcdn.net; connect-src 'self' https://*.facebook.com https://*.facebook.net; frame-src https://*.facebook.com; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
    : "default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
header('Content-Security-Policy: ' . $csp);
header('Cache-Control: no-store');

try {
    if (is_file(multicashEnv('MAINTENANCE_PATH') ?: __DIR__ . '/storage/maintenance.flag')) {
        http_response_code(503);
        header('Retry-After: 120');
        exit('Multicash em manutenção. Tente novamente em instantes.');
    }
    require_once __DIR__ . '/app/admin.php';
    require_once __DIR__ . '/app/api.php';
    require_once __DIR__ . '/app/mcp.php';
    require_once __DIR__ . '/app/tenancy.php';
    require_once __DIR__ . '/app/platform_web.php';
    $platform = platformDatabase();
    PublicIds::useDatabase($platform);
    $tenant = null;
    $integration = null;
    $isApi = isset($_GET['api']);
    $isMcp = isset($_GET['mcp']);
    if ($isApi && $isMcp) apiResponse(400, ['error'=>'Rota ambígua.']);
    if ($isApi || $isMcp) {
        $integration = integrationTokenFromRequest($platform, $_SERVER);
        if ($integration) {
            $tenant = queryOne($platform, 'SELECT * FROM tenants WHERE id=?', [$integration['tenant_id']]);
            if (!$tenant || (isset($_GET['tenant']) && $_GET['tenant'] !== $tenant['slug'])) apiResponse(401, ['error'=>'Não autorizado.']);
        } elseif ($isMcp) {
            header('WWW-Authenticate: Bearer');
            apiResponse(401, ['error'=>'Token de integração inválido ou revogado.']);
        }
    }
    if ($tenant) {
        // Dedicated tokens determine their own hotel.
    } elseif (isset($_GET['tenant'])) {
        $tenant = is_string($_GET['tenant']) ? platformTenant($platform, $_GET['tenant']) : null;
        if (!$tenant || $tenant['status'] !== 'active' || !tenantDatabaseExists($tenant, $platform)) {
            if (isset($_GET['api'])) apiResponse(404, ['error' => 'Empresa indisponível.']);
            http_response_code(404);
            exit('Hotel indisponível.');
        }
    } elseif (isset($_GET['api'])) {
        $tenant = apiTenant($platform);
        if (!$tenant) apiResponse(401, ['error'=>'Não autorizado.']);
    } elseif (isset($_GET['portal'])) {
        // Existing private links remain valid for the original hotel.
        $tenant = queryOne($platform, "SELECT * FROM tenants WHERE id='legacy' AND status='active'");
        if (!$tenant || !tenantDatabaseExists($tenant, $platform)) {
            if (isset($_GET['api'])) apiResponse(404, ['error' => 'Informe o código do hotel.']);
            http_response_code(404);
            exit('Portal indisponível.');
        }
    } elseif (is_string($_GET['page'] ?? null) && in_array($_GET['page'], PAGES, true)) {
        sessionStart();
        $tenant = sessionTenant($platform);
        if ($tenant && !tenantOperational($platform, $tenant)) {
            header('Location: ?page=account_status', true, 303);
            exit;
        }
    }
    if ($tenant) {
        if (!tenantOperational($platform, $tenant)) {
            if ($isApi || $isMcp) apiResponse(403, ['error' => 'Assinatura não ativa.']);
            if (isset($_GET['portal'])) { http_response_code(404); exit('Portal indisponível.'); }
            header('Location: ?page=account_status', true, 303);
            exit;
        }
        $db = activateTenant($tenant, $platform);
        if ($isApi || $isMcp) {
            if (!tenantAllows('pms')) apiResponse(403, ['error'=>'Recurso indisponível no plano.']);
            if ($isMcp) handleMcp($db, $integration);
            handleApi($db, is_string($_GET['api']) ? $_GET['api'] : '', $integration);
        }
        $initialized = (bool) queryOne($db, 'SELECT id FROM users LIMIT 1');
        if ($initialized && (($_GET['page'] ?? '') === 'login' || ($_POST['action'] ?? '') === 'login')) {
            header('Location: ?page=login', true, 303);
            exit;
        }
        runWeb($db);
    } else {
        runPlatform($platform);
    }
} catch (Throwable $e) {
    error_log('Multicash: ' . get_class($e) . ' ' . $e->getMessage());
    http_response_code(500);
    echo 'Não foi possível abrir o Multicash. Consulte o log do servidor.';
}
