<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/.github/scripts/deploy.php';
require_once dirname(__DIR__) . '/app/admin.php';

function deployCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function deployReject(callable $callback): void
{
    try { $callback(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException('Configuração inválida aceita.');
}
$manifest = deploymentFiles(['index.php','.htaccess','app/.htaccess','app/schema.sql','app/loyalty.php',
    'bin/.htaccess','storage/.htaccess','storage/cashplus.sqlite','storage/secret.key',
    '.env','.github/workflows/publish.yml','docs/MEMORIA_TECNICA.md','assets/app.js','app/../secret.php']);
deployCheck($manifest[0] === '.htaccess' && in_array('app/loyalty.php', $manifest, true), 'Manifesto inválido.');
deployCheck(!in_array('storage/cashplus.sqlite', $manifest, true) && !in_array('.env', $manifest, true) &&
    !in_array('app/../secret.php', $manifest, true) && !in_array('storage/secret.key', $manifest, true), 'Arquivo privado incluído.');
$env = ['LOCAWEB_FTP_HOST' => 'ftp.example.invalid','LOCAWEB_FTP_USERNAME' => 'test',
    'LOCAWEB_FTP_PASSWORD' => 'test','LOCAWEB_FTP_DIR' => '/public_html/cashplus',
    'LOCAWEB_SITE_URL' => 'https://example.invalid/cashplus/'];
deployCheck(deploymentConfig($env)['base'] === 'ftp://ftp.example.invalid:21/public_html/cashplus/', 'Destino incorreto.');
deployReject(fn() => deploymentConfig(array_replace($env, ['LOCAWEB_FTP_DIR' => '/../public_html'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['LOCAWEB_FTP_DIR' => '/'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['LOCAWEB_SITE_URL' => 'http://example.invalid/'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['LOCAWEB_FTP_HOST' => 'ftp://example.invalid'])));
deployReject(fn() => deploymentConfig(array_diff_key($env, ['LOCAWEB_FTP_PASSWORD' => true])));
$local = ['REMOTE_ADDR' => '127.0.0.1','HTTP_HOST' => 'localhost:8080'];
deployCheck(localSetupAllowed($local), 'Setup local recusado.');
deployCheck(!localSetupAllowed($local + ['HTTP_X_FORWARDED_FOR' => '203.0.113.1']), 'Proxy aceito como local.');
$old = getenv('CASHPLUS_SETUP_TOKEN_HASH');
try {
    $token = str_repeat('a', 48);
    putenv('CASHPLUS_SETUP_TOKEN_HASH=' . hash('sha256', $token));
    deployCheck(validRemoteSetup(['HTTPS' => 'on'], $token), 'Token válido recusado.');
    deployCheck(!validRemoteSetup(['HTTPS' => 'off'], $token) && !validRemoteSetup(['HTTPS' => 'on'], 'errado'),
        'Setup remoto inseguro aceito.');
} finally {
    $old === false ? putenv('CASHPLUS_SETUP_TOKEN_HASH') : putenv('CASHPLUS_SETUP_TOKEN_HASH=' . $old);
}
echo "Publicação e configuração inicial validadas.\n";
