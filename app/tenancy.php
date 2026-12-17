<?php
declare(strict_types=1);

require_once __DIR__ . '/admin.php';

function platformDatabase(): PDO
{
    $path = platformPath();
    if (!is_dir(dirname($path))) throw new RuntimeException('Diretório da plataforma indisponível.');
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('PRAGMA journal_mode=WAL');
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version > 1) throw new RuntimeException('Versão da plataforma incompatível.');
    if ($version === 0) {
        atomic($db, function () use ($db): void {
            if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
                $db->exec(file_get_contents(__DIR__ . '/platform.sql'));
            }
        });
    }
    // Preserve the original database and its encryption key in place.
    if (is_file(legacyDatabasePath()) && filesize(legacyDatabasePath()) > 0 &&
        !queryOne($db, "SELECT id FROM tenants WHERE id='legacy'")) {
        atomic($db, function () use ($db): void {
            if (queryOne($db, "SELECT id FROM tenants WHERE id='legacy'")) return;
            $legacy = connectDatabase(legacyDatabasePath());
            $settings = queryOne($legacy, 'SELECT program_name FROM settings WHERE id=1');
            executeSql($db, "INSERT INTO tenants(id,slug,name,status,created_at) VALUES ('legacy','principal',?,'active',?)",
                [$settings['program_name'] ?? 'Hotel principal', utcNow()]);
            foreach (queryRows($legacy, 'SELECT name,hotel,email,phone,status,created_at,contacted_at FROM commercial_requests') as $request) {
                executeSql($db, 'INSERT INTO commercial_requests(name,hotel,email,phone,status,created_at,contacted_at) VALUES (?,?,?,?,?,?,?)',
                    array_values($request));
            }
        });
    }
    return $db;
}

function platformTenant(PDO $db, string $slug): ?array
{
    if (!preg_match('/^[a-z0-9][a-z0-9-]{1,38}[a-z0-9]$/D', $slug)) return null;
    return queryOne($db, 'SELECT * FROM tenants WHERE slug=?', [$slug]);
}

function activateTenant(array $tenant): PDO
{
    if ($tenant['status'] !== 'active' || !is_file(tenantDatabasePath($tenant))) {
        throw new RuntimeException('Empresa indisponível.');
    }
    TenantContext::set($tenant);
    return connectDatabase(tenantDatabasePath($tenant));
}

function platformAudit(PDO $db, ?int $actor, string $action, string $target): void
{
    executeSql($db, 'INSERT INTO platform_audit(actor,action,target,created_at) VALUES (?,?,?,?)',
        [$actor,$action,$target,utcNow()]);
}

function platformRate(PDO $db, string $bucket, string $remote, int $limit): void
{
    $key = hash('sha256', $remote);
    atomic($db, function () use ($db,$bucket,$key,$limit): void {
        $now = time();
        executeSql($db, 'DELETE FROM platform_attempts WHERE since<=?', [$now - 900]);
        $row = queryOne($db, 'SELECT attempts FROM platform_attempts WHERE bucket=? AND key_hash=?', [$bucket,$key]);
        if ($row && (int) $row['attempts'] >= $limit) throw new ValidationException('Muitas tentativas. Aguarde 15 minutos.');
        if ($row) {
            executeSql($db, 'UPDATE platform_attempts SET attempts=attempts+1 WHERE bucket=? AND key_hash=?', [$bucket,$key]);
        } else {
            executeSql($db, 'INSERT INTO platform_attempts(bucket,key_hash,attempts,since) VALUES (?,?,1,?)', [$bucket,$key,$now]);
        }
    });
}

function tenantSlug(string $name): string
{
    $name = mb_strtolower($name, 'UTF-8');
    $name = strtr($name, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i',
        'ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ç'=>'c']);
    $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', $name), '-');
    $name = rtrim(substr($name, 0, 32), '-');
    return strlen($name) >= 3 ? $name : 'hotel';
}

function validatedPublicUrl(string $url): string
{
    $url = rtrim(trim($url), '/') . '/';
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || !isset($parts['host'], $parts['scheme']) ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) ||
        ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost','127.0.0.1'], true)))) {
        throw new ValidationException('Use uma URL HTTPS pública ou HTTP em localhost.');
    }
    return $url;
}

function platformPublicUrl(PDO $db): string
{
    $url = getenv('CASHPLUS_PUBLIC_URL') ?: (queryOne($db, 'SELECT public_url FROM platform_settings WHERE id=1')['public_url'] ?? '');
    if ($url !== '') return validatedPublicUrl($url);
    if (PHP_SAPI === 'cli') return 'http://localhost/cashplus/';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!is_string($host) || !preg_match('/^[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$/D', $host)) {
        throw new ValidationException('Configure a URL pública na administração da plataforma.');
    }
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return validatedPublicUrl(($secure ? 'https' : 'http') . '://' . $host . $path . '/');
}

function provisionTenant(PDO $platform, array $data): array
{
    $name = inputText($data['hotel'] ?? '', 100);
    inputText($data['name'] ?? '', 120);
    userEmail($data['email'] ?? '');
    passwordValue($data['password'] ?? '');
    if (($data['password'] ?? null) !== ($data['confirm'] ?? null)) throw new ValidationException('As senhas não coincidem.');
    $id = bin2hex(random_bytes(16));
    $tenant = null;
    $db = null;
    try {
        return atomic($platform, function () use ($platform,$data,$name,$id,&$db,&$tenant): array {
            $slug = tenantSlug($name);
            if ($slug === 'principal' || platformTenant($platform, $slug)) $slug .= '-' . bin2hex(random_bytes(3));
            while (platformTenant($platform, $slug)) $slug = tenantSlug($name) . '-' . bin2hex(random_bytes(3));
            $tenant = ['id'=>$id,'slug'=>$slug,'name'=>$name,'status'=>'active','created_at'=>utcNow()];
            $dir = tenantStoragePath();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new RuntimeException('Armazenamento de empresas indisponível.');
            }
            $db = connectDatabase(tenantDatabasePath($tenant));
            @chmod(tenantDatabasePath($tenant), 0600);
            createUser($db, $data, null, true);
            $url = platformPublicUrl($platform);
            executeSql($db, 'UPDATE settings SET program_name=?,public_url=? WHERE id=1', [$name,rtrim($url, '/') . '/']);
            executeSql($platform, 'INSERT INTO tenants(id,slug,name,status,created_at) VALUES (?,?,?,?,?)', array_values($tenant));
            platformAudit($platform, null, 'tenant.create', $slug);
            return $tenant;
        });
    } catch (Throwable $e) {
        $db = null;
        if ($tenant) {
            $path = tenantDatabasePath($tenant);
            foreach ([$path,$path . '-wal',$path . '-shm',tenantStoragePath() . '/' . $id . '.key'] as $file) {
                if (is_file($file)) @unlink($file);
            }
        }
        throw $e;
    }
}

function createPlatformUser(PDO $db, array $data): int
{
    $name = inputText($data['name'] ?? '', 120);
    $email = userEmail($data['email'] ?? '');
    $hash = password_hash(passwordValue($data['password'] ?? ''), PASSWORD_DEFAULT);
    return atomic($db, function () use ($db,$name,$email,$hash): int {
        if (queryOne($db, 'SELECT id FROM platform_users LIMIT 1')) throw new ValidationException('Administrador da plataforma já configurado.');
        executeSql($db, 'INSERT INTO platform_users(name,email,password_hash,created_at) VALUES (?,?,?,?)', [$name,$email,$hash,utcNow()]);
        $id = (int) $db->lastInsertId();
        platformAudit($db, $id, 'platform.setup', (string) $id);
        return $id;
    });
}
