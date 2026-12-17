<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/scripts/deploy.php';
const OP = 'ed42c4cf508cd6a36093b018f92e5f78';
$mode = trim((string) file_get_contents(__DIR__ . '/phase'));
$env = [];
foreach (['FTP_SERVER','FTP_PORT','FTP_USERNAME','FTP_PASSWORD','FTP_PATH','FTP_PROTOCOL'] as $key) {
    $v = getenv($key); if ($v !== false && $v !== '') $env[$key] = $v;
}
$name = 'cashplus-maint-' . OP . '.php';
try {
    $config = deploymentConfig($env);
    $url = deploymentRouteUrl(getenv('LOCAWEB_ROUTE_URL') ?: '');
    verifyFtpTarget($config);
    if ($mode === 'prepare') {
        verifyFtpWebRoute($config, $url);
        $file = __DIR__ . '/endpoint.php';
        $s = fopen($file, 'rb');
        try { uploadFtp($config, $name, $s, filesize($file)); } finally { fclose($s); }
        $h = curl_init($url . $name);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false]);
        $body = curl_exec($h); $status = curl_getinfo($h, CURLINFO_RESPONSE_CODE); curl_close($h);
        if ($status !== 200 || !is_string($body) || (json_decode($body,true)['status'] ?? '') !== 'ready') {
            throw new RuntimeException('Falha ao preparar a chave temporária.');
        }
        $h = ftpHandle($config, $config['base'] . 'storage/.maint-' . OP . '.pub');
        $public = curl_exec($h); curl_close($h);
        if (!is_string($public) || !openssl_pkey_get_public($public)) throw new RuntimeException('Chave pública indisponível.');
        echo 'PUBLIC_KEY=' . base64_encode($public) . PHP_EOL;
    } elseif ($mode === 'cleanup') {
        foreach ([$name, 'storage/.maint-' . OP . '.key', 'storage/.maint-' . OP . '.pub', 'storage/.maint-' . OP . '.done'] as $path) {
            $parts = explode('/', $path); $leaf = array_pop($parts);
            $dir = $parts ? implode('/', $parts) . '/' : '';
            $h = ftpHandle($config, $config['base'] . $dir);
            curl_setopt_array($h, [CURLOPT_DIRLISTONLY=>true]);
            $listing = curl_exec($h); curl_close($h);
            if (!is_string($listing)) throw new RuntimeException('Não foi possível listar a pasta de limpeza.');
            $names = array_map(static fn($x) => basename(trim($x)), preg_split('/\r?\n/', $listing) ?: []);
            if (!in_array($leaf, $names, true)) continue;
            $h = ftpHandle($config, $config['base'] . $dir . $leaf);
            curl_setopt_array($h, [CURLOPT_NOBODY=>true,CURLOPT_POSTQUOTE=>['DELE ' . $leaf]]);
            $ok = curl_exec($h); curl_close($h);
            if ($ok === false) throw new RuntimeException('Falha na limpeza do arquivo temporário.');
        }
        echo "Manutenção temporária removida.\n";
    } else throw new RuntimeException('Fase inválida.');
} catch (Throwable $e) {
    fwrite(STDERR, "Falha na manutenção temporária.\n"); exit(1);
}
