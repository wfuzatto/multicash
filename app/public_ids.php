<?php
declare(strict_types=1);

// Public UUIDs are independent of the numeric keys used by the database and APIs.
final class PublicIds
{
    private static ?PDO $db = null;
    private static array $cache = [];

    public static function useDatabase(PDO $db): void
    {
        self::$db = $db;
        self::$cache = [];
    }

    private static function db(): PDO
    {
        return self::$db ??= platformDatabase();
    }

    public static function resource(string $page): ?string
    {
        return match ($page) {
            'customer' => 'customer', 'rule' => 'rule', 'draw' => 'draw', 'draws' => 'draw',
            'reward' => 'reward', 'campaign' => 'campaign',
            'reservation' => 'reservation', 'review' => 'review',
            default => null
        };
    }

    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/Di', $value) === 1;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' .
            substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function prime(string $resource, array $ids): void
    {
        $tenant = TenantContext::get()['id'] ?? null;
        if ($tenant === null) throw new RuntimeException('Hotel indispon�vel.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
        $missing = array_values(array_filter($ids, static fn($id) => !isset(self::$cache[$tenant][$resource][$id])));
        foreach (array_chunk($missing, 400) as $chunk) {
            $db = self::db();
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT public_id,record_id FROM platform_public_ids WHERE tenant_id=? AND resource=? AND record_id IN (' . $marks . ')';
            $rows = queryRows($db, $sql, [$tenant,$resource,...$chunk]);
            foreach ($rows as $row) self::$cache[$tenant][$resource][(int) $row['record_id']] = $row['public_id'];
            $new = array_values(array_filter($chunk, static fn($id) => !isset(self::$cache[$tenant][$resource][$id])));
            if (!$new) continue;
            $values = []; $params = [];
            foreach ($new as $id) {
                $values[] = '(?,?,?,?)';
                array_push($params, self::uuid(), $tenant, $resource, $id);
            }
            executeSql($db, 'INSERT OR IGNORE INTO platform_public_ids(public_id,tenant_id,resource,record_id) VALUES ' .
                implode(',', $values), $params);
            // Another request may have created the same mapping first.
            foreach (queryRows($db, $sql, [$tenant,$resource,...$chunk]) as $row) {
                self::$cache[$tenant][$resource][(int) $row['record_id']] = $row['public_id'];
            }
        }
    }

    public static function forRecord(string $resource, int $id): string
    {
        if ($id < 1) throw new InvalidArgumentException('Registro inv�lido.');
        self::prime($resource, [$id]);
        $tenant = TenantContext::get()['id'];
        return self::$cache[$tenant][$resource][$id] ?? throw new RuntimeException('UUID indispon�vel.');
    }

    public static function resolve(string $resource, mixed $uuid): ?int
    {
        $tenant = TenantContext::get()['id'] ?? null;
        if ($tenant === null || !self::valid($uuid)) return null;
        $row = queryOne(self::db(), 'SELECT record_id FROM platform_public_ids WHERE tenant_id=? AND resource=? AND public_id=?',
            [$tenant,$resource,strtolower($uuid)]);
        return $row ? (int) $row['record_id'] : null;
    }
}

function publicQueryId(string $resource, string $parameter): ?int
{
    if (!array_key_exists($parameter, $_GET)) return null;
    $publicId = $_GET[$parameter];
    if (!PublicIds::valid($publicId)) {
        http_response_code(404);
        exit('Registro n�o encontrado.');
    }
    $id = PublicIds::resolve($resource, $publicId);
    if ($id === null) {
        http_response_code(404);
        exit('Registro n�o encontrado.');
    }
    return $id;
}

