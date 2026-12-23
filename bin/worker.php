<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/environment.php';
if (is_file(multicashEnv('MAINTENANCE_PATH') ?: dirname(__DIR__) . '/storage/maintenance.flag')) {
    fwrite(STDERR, "Multicash em manutenção.\n");
    exit(1);
}
require_once dirname(__DIR__) . '/app/worker.php';
require_once dirname(__DIR__) . '/app/tenancy.php';
try {
    $platform = platformDatabase();
    $filter = null;
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--tenant=')) $filter = substr($arg, 9);
    }
    $tenants = $filter === null ? queryRows($platform, "SELECT t.* FROM tenants t JOIN platform_subscriptions s ON s.tenant_id=t.id
        WHERE t.status='active' AND s.status='active' ORDER BY t.slug") :
        array_filter([platformTenant($platform, $filter)], static fn($t) => $t && tenantOperational($platform, $t));
    if ($filter !== null && !$tenants) throw new RuntimeException('Hotel indisponível.');
    $results = [];
    $failed = false;
    foreach ($tenants as $tenant) {
        try {
            $db = activateTenant($tenant, $platform);
            queueScheduled($db);
            $results[$tenant['slug']] = in_array('--queue-only', $argv, true) ? ['queue_only' => true] : processOutbox($db);
            $db = null;
        } catch (Throwable $e) {
            $results[$tenant['slug']] = ['error' => 'Falha ao processar a fila.'];
            error_log('Multicash worker: ' . $tenant['slug'] . ' ' . get_class($e));
            $failed = true;
        } finally {
            TenantContext::set(null);
        }
    }
    echo json_encode(['tenants' => $results], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Falha ao processar a fila.\n");
    exit(1);
}
