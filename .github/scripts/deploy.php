<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

function deploymentFiles(array $tracked): array
{
    $files = [];
    foreach ($tracked as $path) {
        if (in_array($path, ['.htaccess','app/.htaccess','bin/.htaccess','storage/.htaccess','index.php','api.php','mcp.php','openapi.php'], true) ||
            preg_match('~^app/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:php|sql)$~D', $path) ||
            preg_match('~^bin/[a-zA-Z0-9_-]+\.php$~D', $path) ||
            preg_match('~^assets/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:css|js|png|jpe?g|webp|svg|ico|woff2?)$~Di', $path)) {
            $files[] = $path;
        }
    }
    foreach (['.htaccess','app/.htaccess','bin/.htaccess','storage/.htaccess','index.php','app/schema.sql',
        'app/platform-migrate-2.sql','app/platform-migrate-3.sql','app/platform-migrate-6.sql','app/migrate-8.sql',
        'app/environment.php','app/public_ids.php','app/tenancy.php','app/platform_web.php',
        'app/desbravador.php','bin/desbravador-multicash.php','bin/desbravador-cashplus.php','app/mysql.php','app/mysql-schema.php',
        'app/mysql-migration.php','app/mysql-pinned.php','app/mysql-shared.php','app/mysql-archive.php',
        'bin/mysql-configure.php','bin/mysql-migrate.php','bin/mysql-archive.php'] as $required) {
        if (!in_array($required, $files, true)) throw new RuntimeException('Manifesto de publicação incompleto.');
    }
    usort($files, static function (string $a, string $b): int {
        $priority = static function (string $p): int {
            if ($p === '.htaccess') return 0;
            if (str_ends_with($p, '/.htaccess')) return 1;
            if (str_ends_with($p, '.sql')) return 2;
            if (in_array($p, ['app/environment.php','app/public_ids.php','app/mysql-pinned.php','app/mysql-shared.php'], true)) return 2;
            if (str_starts_with($p, 'app/integration_') || $p === 'app/mcp.php') return 3;
            if (in_array($p, ['api.php','mcp.php','openapi.php'], true)) return 8;
            if (in_array($p, ['app/mysql-schema.php','app/mysql.php'], true)) return 3;
            if (str_starts_with($p, 'assets/')) return 3;
            return match ($p) {
                'app/views.php' => 5,
                'app/database.php' => 6,
                'app/controller.php' => 7,
                'index.php' => 9,
                default => 4,
            };
        };
        return $priority($a) <=> $priority($b) ?: strcmp($a, $b);
    });
    return $files;
}

function deploymentConfig(array $env): array
{
    $missing = [];
    foreach (['FTP_SERVER','FTP_USERNAME','FTP_PASSWORD','FTP_PATH'] as $key) {
        if (!isset($env[$key]) || !is_string($env[$key]) || trim($env[$key]) === '') {
            $missing[] = $key;
        }
    }
    if ($missing) throw new RuntimeException('Configuração ausente ' . implode(', ', $missing));
    $host = trim($env['FTP_SERVER']);
    $port = $env['FTP_PORT'] ?? '21';
    $protocol = strtolower(trim($env['FTP_PROTOCOL'] ?? 'ftp'));
    if (!in_array($protocol, ['ftp','ftps','ftpes','ftps-explicit'], true)) {
        throw new RuntimeException('FTP_PROTOCOL deve ser ftp ou ftps explícito.');
    }
    if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?$/D', $host) ||
        !preg_match('/^\d{1,5}$/D', $port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('Host ou porta FTP inválidos.');
    }
    $configuredDir = trim($env['FTP_PATH']);
    $absolute = str_starts_with($configuredDir, '/');
    $dir = trim($configuredDir, '/');
    $segments = $dir === '' ? [] : explode('/', $dir);
    foreach ($segments as $part) {
        if ($part === '' || $part === '.' || $part === '..' || !preg_match('/^[a-zA-Z0-9_.-]+$/D', $part)) {
            throw new RuntimeException('Diretório FTP inválido.');
        }
    }
    $siteUrl = trim($env['LOCAWEB_SITE_URL'] ?? '');
    if ($siteUrl !== '') {
        $site = parse_url($siteUrl);
        if (!$site || ($site['scheme'] ?? '') !== 'https' || empty($site['host']) ||
            isset($site['user']) || isset($site['pass']) || isset($site['query']) || isset($site['fragment'])) {
            throw new RuntimeException('LOCAWEB_SITE_URL deve ser uma URL HTTPS sem credenciais ou parâmetros.');
        }
    }
    $token = $env['LOCAWEB_SETUP_TOKEN'] ?? '';
    if ($token !== '' && (strlen($token) < 32 || strlen($token) > 128)) {
        throw new RuntimeException('O token inicial deve ter de 32 a 128 bytes.');
    }
    return ['base' => 'ftp://' . $host . ':' . $port . ($absolute ? '//' : '/') . ($segments ? implode('/', $segments) . '/' : ''),
        'username' => $env['FTP_USERNAME'], 'password' => $env['FTP_PASSWORD'], 'tls' => $protocol !== 'ftp',
        'site' => $siteUrl === '' ? '' : rtrim($siteUrl, '/') . '/', 'setup_token' => $token];
}

function deploymentRouteUrl(string $url): string
{
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !$parts || !in_array($parts['scheme'] ?? '', ['http','https'], true) ||
        empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
        isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('LOCAWEB_ROUTE_URL deve conter a URL pública, sem credenciais ou parâmetros.');
    }
    return rtrim($url, '/') . '/';
}

function verifyFtpWebRoute(array $config, string $url): void
{
    $url = deploymentRouteUrl($url);
    $name = 'cashplus-route-' . bin2hex(random_bytes(18)) . '.txt';
    $payload = bin2hex(random_bytes(32));
    $stream = fopen('php://temp', 'w+b');
    if (!$stream) throw new RuntimeException('Não foi possível preparar a verificação da rota.');
    fwrite($stream, $payload);
    rewind($stream);
    $attempted = false;
    try {
        $handle = ftpHandle($config, $config['base'] . $name);
        curl_setopt_array($handle, [CURLOPT_UPLOAD=>true, CURLOPT_INFILE=>$stream, CURLOPT_INFILESIZE=>strlen($payload)]);
        $attempted = true;
        $result = curl_exec($handle);
        curl_close($handle);
        if ($result === false) {
            throw new RuntimeException('Não foi possível gravar o arquivo temporário de verificação.');
        }
        $handle = curl_init($url . $name);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>30, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Cache-Control: no-cache']]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($status !== 200 || !is_string($body) || !hash_equals($payload, $body)) {
            throw new RuntimeException('A URL pública não corresponde à pasta FTP. Nenhum arquivo da aplicação foi enviado.');
        }
    } finally {
        fclose($stream);
        $removed = true;
        if ($attempted) {
            $handle = ftpHandle($config, $config['base'] . $name);
            curl_setopt_array($handle, [CURLOPT_NOBODY=>true, CURLOPT_POSTQUOTE=>['DELE ' . $name]]);
            $removed = curl_exec($handle) !== false;
            curl_close($handle);
        }
        if (!$removed) throw new RuntimeException('Falha ao remover o arquivo temporário ' . $name . '. Remova-o antes de publicar.');
    }
}

function ftpHandle(array $config, string $url): CurlHandle
{
    $handle = curl_init($url);
    if (!$handle) throw new RuntimeException('Não foi possível iniciar FTP.');
    curl_setopt_array($handle, [
        CURLOPT_USERNAME => $config['username'], CURLOPT_PASSWORD => $config['password'],
        CURLOPT_USE_SSL => $config['tls'] ? CURLUSESSL_ALL : CURLUSESSL_NONE, CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120
    ]);
    return $handle;
}

function ftpError(int $code): string
{
    return match ($code) {
        6 => 'FTP_SERVER não foi resolvido pelo DNS. Confira o host FTP no painel da Locaweb. (cURL 6)',
        7 => 'Não foi possível conectar ao host e porta FTP. (cURL 7)',
        9 => 'O servidor recusou o diretório. Confira FTP_PATH e as permissões do usuário FTP. (cURL 9)',
        28 => 'A conexão FTP excedeu o tempo limite. (cURL 28)',
        35 => 'Falha na negociação TLS do FTPS. (cURL 35)',
        60 => 'O certificado TLS não foi validado. Confira o host FTP e a cadeia do certificado. (cURL 60)',
        64 => 'O servidor não aceitou o nível de TLS exigido para FTPS. Confira o host, a porta e o suporte a FTPS explícito na hospedagem. (cURL 64)',
        67 => 'O servidor recusou a autenticação FTP. Confira os Secrets de usuário e senha. (cURL 67)',
        78 => 'O arquivo ou diretório remoto não foi encontrado. Confira FTP_PATH. (cURL 78)',
        default => 'Código cURL ' . $code,
    };
}

function isMulticashIndex(string $index): bool
{
    // The previous brand identifies the same installation during a rename.
    return (str_contains($index, 'Multicash') || str_contains($index, 'Cashplus')) &&
        str_contains($index, 'app/admin.php') && str_contains($index, 'app/tenancy.php');
}

function verifyFtpTarget(array $config): void
{
    $handle = ftpHandle($config, $config['base']);
    curl_setopt_array($handle, [CURLOPT_DIRLISTONLY => true]);
    $result = curl_exec($handle);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($result === false) throw new RuntimeException('Destino FTP indisponível. ' . ftpError($error));
    $entries = array_values(array_filter(array_map(static fn($line) => basename(trim($line)),
        preg_split('/\r?\n/', $result) ?: []), static fn($name) => !in_array($name, ['', '.', '..'], true)));
    if (!$entries) return;
    if (!in_array('index.php', $entries, true)) {
        throw new RuntimeException('A pasta FTP já contém arquivos. Use uma pasta exclusiva do Multicash.');
    }
    $handle = ftpHandle($config, $config['base'] . 'index.php');
    $index = curl_exec($handle);
    curl_close($handle);
    if ($index === false || !isMulticashIndex($index)) {
        throw new RuntimeException('O destino contém outro site. A publicação foi interrompida.');
    }
}

function uploadFtp(array $config, string $path, $stream, int $size): void
{
    $digest = hash_init('sha256');
    hash_update_stream($digest, $stream);
    $expected = hash_final($digest);
    if (!rewind($stream)) throw new RuntimeException('Não foi possível reler ' . $path);
    $parts = explode('/', $path);
    $name = array_pop($parts);
    $tmp = '.cashplus-upload-' . bin2hex(random_bytes(12));
    $url = $config['base'] . ($parts ? implode('/', $parts) . '/' : '') . $tmp;
    $handle = ftpHandle($config, $url);
    curl_setopt_array($handle, [
        CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size,
        CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        CURLOPT_POSTQUOTE => ['RNFR ' . $tmp, 'RNTO ' . $name]
    ]);
    $result = curl_exec($handle);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($result === false) throw new RuntimeException('Falha ao publicar ' . $path . '. ' . ftpError($error));
    $handle = ftpHandle($config, $config['base'] . $path);
    $download = curl_exec($handle);
    curl_close($handle);
    if ($download === false || !hash_equals($expected, hash('sha256', $download))) {
        throw new RuntimeException('A verificação FTP do arquivo falhou em ' . $path);
    }
}

// Check a specific file without treating connection or permission failures as absence.
function deploymentRemoteFile(array $config, string $path): ?string
{
    $handle = ftpHandle($config, $config['base'] . $path);
    $body = curl_exec($handle);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($body !== false) return $body;
    if ($error === 78) return null;
    throw new RuntimeException('Não foi possível verificar o arquivo remoto ' . $path . '. ' . ftpError($error));
}

function beginSharedDeployment(array $config): ?string
{
    $flag = deploymentRemoteFile($config, 'storage/maintenance.flag');
    if ($flag !== null) {
        // A failed upload can be resumed without reopening a partially updated site.
        if (preg_match('/^cashplus-shared-v1:[a-f0-9]{48}$/D', $flag)) return $flag;
        throw new RuntimeException('A manutenção já está ativa. Verifique o estado antes de publicar.');
    }
    if (deploymentRemoteFile($config, 'app/mysql-shared.php') !== null) return null;
    $token = 'cashplus-shared-v1:' . bin2hex(random_bytes(24));
    $stream = fopen('php://temp', 'w+b');
    if (!$stream) throw new RuntimeException('Não foi possível iniciar a manutenção.');
    try {
        fwrite($stream, $token);
        rewind($stream);
        uploadFtp($config, 'storage/maintenance.flag', $stream, strlen($token));
    } finally { fclose($stream); }
    return $token;
}

function endSharedDeployment(array $config, ?string $token): void
{
    if ($token === null) return;
    $flag = deploymentRemoteFile($config, 'storage/maintenance.flag');
    if ($flag === null || !hash_equals($token, $flag)) {
        throw new RuntimeException('O marcador de manutenção mudou. Verifique o servidor.');
    }
    $handle = ftpHandle($config, $config['base']);
    curl_setopt_array($handle, [CURLOPT_NOBODY=>true, CURLOPT_POSTQUOTE=>['DELE storage/maintenance.flag']]);
    $ok = curl_exec($handle) !== false;
    curl_close($handle);
    if (!$ok) throw new RuntimeException('Não foi possível encerrar a manutenção.');
}

function verifySite(string $base): void
{
    foreach (['' => [200], 'storage/cashplus.sqlite' => [403,404], 'storage/mysql-config.php' => [403,404], 'app/schema.sql' => [403,404],
        'storage/setup-token.sha256' => [403,404]] as $path => $allowed) {
        $handle = curl_init($base . $path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 45]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($body === false || !in_array($status, $allowed, true) ||
            ($path === '' && (!str_contains($body, 'Multicash') || !str_contains(strtolower($body), '<!doctype html>') ||
                str_contains($body, '<?php')))) {
            throw new RuntimeException('Verificação web falhou em ' . ($path ?: 'página inicial') . ' com HTTP ' . $status);
        }
    }
}

function trackedDeploymentFiles(string $root): array
{
    $process = proc_open(['git','ls-files','-z'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes, $root);
    if (!is_resource($process)) throw new RuntimeException('Git indisponível.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) throw new RuntimeException('Não foi possível listar arquivos versionados.');
    return deploymentFiles(array_values(array_filter(explode("\0", $output), fn($p) => $p !== '')));
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $root = dirname(__DIR__, 2);
        $files = trackedDeploymentFiles($root);
        if (in_array('--check', $argv, true)) {
            echo count($files) . " arquivos de publicação validados.\n";
            exit(0);
        }
        $env = [];
        foreach (['FTP_SERVER','FTP_PORT','FTP_USERNAME','FTP_PASSWORD','FTP_PATH','FTP_PROTOCOL',
            'LOCAWEB_SITE_URL','LOCAWEB_ROUTE_URL','LOCAWEB_SETUP_TOKEN'] as $key) {
            $value = getenv($key);
            if ($value !== false && $value !== '') $env[$key] = $value;
        }
        $config = deploymentConfig($env);
        $route = deploymentRouteUrl($env['LOCAWEB_ROUTE_URL'] ?? '');
        verifyFtpTarget($config);
        verifyFtpWebRoute($config, $route);
        echo "Correspondência entre pasta FTP e URL pública confirmada.\n";
        // The first shared-schema deployment must not serve a mixed application.
        // On failure, leave maintenance active until the partial upload is repaired.
        $maintenance = beginSharedDeployment($config);
        foreach ($files as $path) {
            $local = $root . '/' . $path;
            if (!is_file($local) || is_link($local)) throw new RuntimeException('Arquivo inválido ' . $path);
            $stream = fopen($local, 'rb');
            if (!$stream) throw new RuntimeException('Não foi possível abrir ' . $path);
            try {
                uploadFtp($config, $path, $stream, (int) filesize($local));
            } finally {
                fclose($stream);
            }
        }
        if ($config['setup_token'] !== '') {
            $hash = hash('sha256', $config['setup_token']);
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $hash);
            rewind($stream);
            try {
                uploadFtp($config, 'storage/setup-token.sha256', $stream, strlen($hash));
            } finally {
                fclose($stream);
            }
        }
        endSharedDeployment($config, $maintenance);
        verifySite($route);
        if ($config['site'] !== '') {
            verifySite($config['site']);
            echo "Publicação e verificação HTTPS concluídas.\n";
        } else {
            echo "Publicação FTP e URL de roteamento conferidas. Configure LOCAWEB_SITE_URL para verificar HTTPS.\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Publicação interrompida. ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
