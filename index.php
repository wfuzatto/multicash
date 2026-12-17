<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');

try {
    require_once __DIR__ . '/app/admin.php';
    require_once __DIR__ . '/app/api.php';
    require_once __DIR__ . '/app/tenancy.php';
    require_once __DIR__ . '/app/platform_web.php';
    $platform = platformDatabase();
    $tenant = null;
    if (isset($_GET['tenant'])) {
        $tenant = is_string($_GET['tenant']) ? platformTenant($platform, $_GET['tenant']) : null;
        if (!$tenant || $tenant['status'] !== 'active' || !is_file(tenantDatabasePath($tenant))) {
            if (isset($_GET['api'])) apiResponse(404, ['error' => 'Empresa indisponível.']);
            http_response_code(404);
            exit('Hotel indisponível.');
        }
    } elseif (isset($_GET['api']) || isset($_GET['portal'])) {
        // Existing PMS integrations and private links remain valid for the original hotel.
        $tenant = queryOne($platform, "SELECT * FROM tenants WHERE id='legacy' AND status='active'");
        if (!$tenant || !is_file(tenantDatabasePath($tenant))) {
            if (isset($_GET['api'])) apiResponse(404, ['error' => 'Informe o código do hotel.']);
            http_response_code(404);
            exit('Portal indisponível.');
        }
    }
    if ($tenant) {
        $db = activateTenant($tenant);
        if (isset($_GET['api'])) handleApi($db, is_string($_GET['api']) ? $_GET['api'] : '');
        runWeb($db);
    } else {
        runPlatform($platform);
    }
} catch (Throwable $e) {
    error_log('Cashplus: ' . get_class($e) . ' ' . $e->getMessage());
    http_response_code(500);
    echo 'Não foi possível abrir o Cashplus. Consulte o log do servidor.';
}
