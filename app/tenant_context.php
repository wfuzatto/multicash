<?php
declare(strict_types=1);

require_once __DIR__ . '/public_ids.php';
require_once __DIR__ . '/environment.php';

final class TenantContext
{
    private static ?array $tenant = null;

    public static function set(?array $tenant): void { self::$tenant = $tenant; }
    public static function get(): ?array { return self::$tenant; }
}

function platformPath(): string
{
    return multicashEnv('PLATFORM_DB_PATH') ?: dirname(__DIR__) . '/storage/platform.sqlite';
}

function legacyDatabasePath(): string
{
    return multicashEnv('DB_PATH') ?: dirname(__DIR__) . '/storage/cashplus.sqlite';
}

function tenantStoragePath(): string
{
    return dirname(platformPath()) . '/tenants';
}

function tenantDatabasePath(array $tenant): string
{
    if ($tenant['id'] === 'legacy') return legacyDatabasePath();
    if (!preg_match('/^[a-f0-9]{32}$/D', $tenant['id'])) throw new RuntimeException('Empresa inválida.');
    return tenantStoragePath() . '/' . $tenant['id'] . '.sqlite';
}

function tenantDatabaseExists(array $tenant, ?PDO $platform = null): bool
{
    if (!mysqlConfigured()) return is_file(tenantDatabasePath($tenant));
    $id = mysqlTenantId($tenant['id']);
    $db = $platform instanceof MulticashMysql ? $platform : mysqlOpen('platform');
    $q = $db->nativeQuery('SELECT COUNT(*) FROM cp_s_settings WHERE tenant_id=' . $db->quote($id));
    return (int) $q->fetchColumn() === 1;
}

function tenantDatabase(array $tenant, bool $create = false): PDO
{
    if (!mysqlConfigured()) return connectDatabase(tenantDatabasePath($tenant));
    $db = mysqlOpen('tenant:' . mysqlTenantId($tenant['id']));
    if ($create) {
        mysqlInstallSchema($db);
        mysqlSeedSharedTenant($db);
    }
    elseif (!mysqlSchemaReady($db)) {
        if (!tenantDatabaseExists($tenant)) throw new RuntimeException('Banco da empresa indisponível.');
        mysqlInstallSchema($db);
    }
    return $db;
}

function tenantKeyPath(): ?string
{
    $tenant = TenantContext::get();
    if (!$tenant || $tenant['id'] === 'legacy') return null;
    if (!preg_match('/^[a-f0-9]{32}$/D', $tenant['id'])) throw new RuntimeException('Empresa inválida.');
    return tenantStoragePath() . '/' . $tenant['id'] . '.key';
}

function tenantQuery(array $params): string
{
    $tenant = TenantContext::get();
    if (isset($params['id'])) {
        $resource = PublicIds::resource((string) ($params['page'] ?? ''));
        if ($resource !== null && is_numeric($params['id'])) {
            $params['id'] = PublicIds::forRecord($resource, (int) $params['id']);
        } elseif (!PublicIds::valid($params['id'])) {
            unset($params['id']);
        }
    }
    if (isset($params['customer']) && is_numeric($params['customer'])) {
        $params['customer'] = PublicIds::forRecord('customer', (int) $params['customer']);
    }
    if (isset($params['page'])) return '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    return '?' . http_build_query(($tenant ? ['tenant' => $tenant['slug']] : []) + $params, '', '&', PHP_QUERY_RFC3986);
}

function tenantPortalUrl(string $base, string $token): string
{
    $tenant = TenantContext::get();
    $params = ($tenant ? ['tenant'=>$tenant['slug']] : []) + ['portal'=>$token];
    return rtrim($base, '/') . '/?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function tenantAllows(string $feature): bool
{
    $tenant = TenantContext::get();
    if (!$tenant) return true;
    return in_array($feature, json_decode($tenant['features'] ?? '[]', true) ?: [], true);
}

function tenantFeatureFor(string $name): ?string
{
    if (in_array($name, ['notifications','notice','channels','whatsapp_connect','meta_connect_settings','meta_connect_complete','outbox','meta_submit','meta_sync','retry'], true)) return 'relationship';
    if (in_array($name, ['surveys','survey_settings','survey_settings_save','reviews','review','review_save','review_import','survey'], true)) return 'engagement';
    if (in_array($name, ['reservations','reservation','reservation_save','integrations','api_rotate','api_revoke','api',
        'integration_token_create','integration_token_revoke','integration_token_reveal'], true)) return 'pms';
    if (in_array($name, ['draws','draw','campaigns','campaign','rewards','reward','reward_redeem','vouchers',
        'reward_save','voucher_use','voucher_cancel'], true)) return 'advanced';
    return null;
}

function tenantNoticeAllowed(string $event): bool
{
    if (!tenantAllows('relationship')) return false;
    return match ($event) {
        'survey' => tenantAllows('engagement'),
        'prearrival' => tenantAllows('pms'),
        'draw', 'campaign', 'referral' => tenantAllows('advanced'),
        default => true
    };
}
