<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

function deploymentFiles(array $tracked): array
{
    $files = [];
    foreach ($tracked as $path) {
        if (in_array($path, ['.htaccess','app/.htaccess','bin/.htaccess','storage/.htaccess','index.php'], true) ||
            preg_match('~^app/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:php|sql)$~D', $path) ||
            preg_match('~^bin/[a-zA-Z0-9_-]+\.php$~D', $path) ||
            preg_match('~^assets/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:css|js|png|jpe?g|webp|svg|ico|woff2?)$~Di', $path)) {
            $files[] = $path;
        }
    }
    foreach (['.htaccess','app/.htaccess','bin/.htaccess','storage/.htaccess','index.php','app/schema.sql'] as $required) {
        if (!in_array($required, $files, true)) throw new RuntimeException('Manifesto de publicação incompleto.');
    }
    usort($files, static function (string $a, string $b): int {
        $priority = static fn(string $p): int => $p === '.htaccess' ? 0 :
            (str_ends_with($p, '/.htaccess') ? 1 : ($p === 'index.php' ? 3 : 2));
        return $priority($a) <=> $priority($b) ?: strcmp($a, $b);
    });
    return $files;
}

function deploymentConfig(array $env): array
{
    $missing = [];
    foreach (['LOCAWEB_FTP_HOST','LOCAWEB_FTP_USERNAME','LOCAWEB_FTP_PASSWORD','LOCAWEB_FTP_DIR','LOCAWEB_SITE_URL'] as $key) {
        if (!isset($env[$key]) || !is_string($env[$key]) || trim($env[$key]) === '') {
            $missing[] = $key;
        }
    }
    if ($missing) throw new RuntimeException('Configuração ausente ' . implode(', ', $missing));
    $host = $env['LOCAWEB_FTP_HOST'];
    $port = $env['LOCAWEB_FTP_PORT'] ?? '21';
    if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?$/D', $host) ||
        !preg_match('/^\d{1,5}$/D', $port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('Host ou porta FTPS inválidos.');
    }
    $dir = trim($env['LOCAWEB_FTP_DIR'], '/');
    $segments = $dir === '' ? [] : explode('/', $dir);
    if (!$segments && ($env['LOCAWEB_ALLOW_FTP_ROOT'] ?? '') !== 'true') {
        throw new RuntimeException('Destino raiz exige LOCAWEB_ALLOW_FTP_ROOT=true.');
    }
    foreach ($segments as $part) {
        if ($part === '' || $part === '.' || $part === '..' || !preg_match('/^[a-zA-Z0-9_.-]+$/D', $part)) {
            throw new RuntimeException('Diretório FTPS inválido.');
        }
    }
    $site = parse_url($env['LOCAWEB_SITE_URL']);
    if (!$site || ($site['scheme'] ?? '') !== 'https' || empty($site['host']) ||
        isset($site['user']) || isset($site['pass']) || isset($site['query']) || isset($site['fragment'])) {
        throw new RuntimeException('LOCAWEB_SITE_URL deve ser uma URL HTTPS sem credenciais ou parâmetros.');
    }
    $token = $env['LOCAWEB_SETUP_TOKEN'] ?? '';
    if ($token !== '' && (strlen($token) < 32 || strlen($token) > 128)) {
        throw new RuntimeException('O token inicial deve ter de 32 a 128 bytes.');
    }
    return ['base' => 'ftp://' . $host . ':' . $port . '/' . ($segments ? implode('/', $segments) . '/' : ''),
        'username' => $env['LOCAWEB_FTP_USERNAME'], 'password' => $env['LOCAWEB_FTP_PASSWORD'],
        'site' => rtrim($env['LOCAWEB_SITE_URL'], '/') . '/', 'setup_token' => $token];
}

function ftpsHandle(array $config, string $url): CurlHandle
{
    $handle = curl_init($url);
    if (!$handle) throw new RuntimeException('Não foi possível iniciar FTPS.');
    curl_setopt_array($handle, [
        CURLOPT_USERNAME => $config['username'], CURLOPT_PASSWORD => $config['password'],
        CURLOPT_USE_SSL => CURLUSESSL_ALL, CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIME => 15, CURLOPT_TIMEOUT => 120
    ]);
    return $handle;
}

function verifyFtpsTarget(array $config): void
{
    $handle = ftpsHandle($config, $config['base']);
    curl_setopt($handle, CURLOPT_DIRLISTONLY, true);
    $result = curl_exec($handle);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($result === false) throw new RuntimeException('Destino FTPS indisponível. Código cURL ' . $error);
}

function uploadFtps(array $config, string $path, $stream, int $size): void
{
    $parts = explode('/', $path);
    $name = array_pop($parts);
    $tmp = '.cashplus-upload-' . bin2hex(random_bytes(12));
    $url = $config['base'] . ($parts ? implode('/', $parts) . '/' : '') . $tmp;
    $handle = ftpsHandle($config, $url);
    curl_setopt_array($handle, [
        CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size,
        CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        CURLOPT_POSTQUOTE => ['RNFR ' . $tmp, 'RNTO ' . $name]
    ]);
    $result = curl_exec($handle);
    $error = curl_errno($handle);
    curl_close($handle);
    if ($result === false) throw new RuntimeException('Falha ao publicar ' . $path . '. Código cURL ' . $error);
}

function verifySite(string $base): void
{
    foreach (['' => [200], 'storage/cashplus.sqlite' => [403,404], 'app/schema.sql' => [403,404],
        'storage/setup-token.sha256' => [403,404]] as $path => $allowed) {
        $handle = curl_init($base . $path);
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 45]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($body === false || !in_array($status, $allowed, true) ||
            ($path === '' && (!str_contains($body, 'Cashplus') || !str_contains(strtolower($body), '<!doctype html>') ||
                str_contains($body, '<?php')))) {
            throw new RuntimeException('Verificação HTTPS falhou em ' . ($path ?: 'página inicial') . ' com HTTP ' . $status);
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
        foreach (['LOCAWEB_FTP_HOST','LOCAWEB_FTP_PORT','LOCAWEB_FTP_USERNAME','LOCAWEB_FTP_PASSWORD',
            'LOCAWEB_FTP_DIR','LOCAWEB_ALLOW_FTP_ROOT','LOCAWEB_SITE_URL','LOCAWEB_SETUP_TOKEN'] as $key) {
            $value = getenv($key);
            if ($value !== false && $value !== '') $env[$key] = $value;
        }
        $config = deploymentConfig($env);
        verifyFtpsTarget($config);
        foreach ($files as $path) {
            $local = $root . '/' . $path;
            if (!is_file($local) || is_link($local)) throw new RuntimeException('Arquivo inválido ' . $path);
            $stream = fopen($local, 'rb');
            if (!$stream) throw new RuntimeException('Não foi possível abrir ' . $path);
            try {
                uploadFtps($config, $path, $stream, (int) filesize($local));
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
                uploadFtps($config, 'storage/setup-token.sha256', $stream, strlen($hash));
            } finally {
                fclose($stream);
            }
        }
        verifySite($config['site']);
        echo "Publicação e verificação HTTPS concluídas.\n";
    } catch (Throwable $e) {
        fwrite(STDERR, 'Publicação interrompida. ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
