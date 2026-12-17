<?php
declare(strict_types=1);

final class TenantContext
{
    private static ?array $tenant = null;

    public static function set(?array $tenant): void { self::$tenant = $tenant; }
    public static function get(): ?array { return self::$tenant; }
}

function platformPath(): string
{
    return getenv('CASHPLUS_PLATFORM_DB_PATH') ?: dirname(__DIR__) . '/storage/platform.sqlite';
}

function legacyDatabasePath(): string
{
    return getenv('CASHPLUS_DB_PATH') ?: dirname(__DIR__) . '/storage/cashplus.sqlite';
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
    return '?' . http_build_query(($tenant ? ['tenant' => $tenant['slug']] : []) + $params, '', '&', PHP_QUERY_RFC3986);
}

function tenantPortalUrl(string $base, string $token): string
{
    return rtrim($base, '/') . '/' . tenantQuery(['portal' => $token]);
}
