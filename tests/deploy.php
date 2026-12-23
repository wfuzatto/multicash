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
deployCheck(isMulticashIndex('Cashplus app/admin.php app/tenancy.php') &&
    isMulticashIndex('Multicash app/admin.php app/tenancy.php') &&
    !isMulticashIndex('Outro site app/admin.php') &&
    !isMulticashIndex('Multicash app/admin.php'), 'Identificação do destino FTP inválida.');
$manifest = deploymentFiles(['index.php','.htaccess','app/.htaccess','app/schema.sql','app/loyalty.php',
    'app/platform-migrate-2.sql','app/platform-migrate-3.sql','app/platform-migrate-6.sql','app/migrate-8.sql',
    'app/environment.php','app/public_ids.php','app/tenancy.php','app/platform_web.php',
    'app/desbravador.php','bin/desbravador-multicash.php','bin/desbravador-cashplus.php','app/mysql.php','app/mysql-schema.php',
    'app/mysql-migration.php','app/mysql-pinned.php','app/mysql-shared.php','app/mysql-archive.php','bin/mysql-archive.php',
    'bin/mysql-configure.php','bin/mysql-migrate.php',
    'bin/.htaccess','storage/.htaccess','storage/cashplus.sqlite','storage/secret.key',
    '.env','.github/workflows/publish.yml','docs/MEMORIA_TECNICA.md','assets/app.js','app/../secret.php']);
deployCheck($manifest[0] === '.htaccess' && in_array('app/loyalty.php', $manifest, true), 'Manifesto inválido.');
$ordered = deploymentFiles(['index.php','.htaccess','app/.htaccess','bin/.htaccess','storage/.htaccess','app/schema.sql',
    'app/platform-migrate-2.sql','app/platform-migrate-3.sql','app/platform-migrate-6.sql','app/migrate-8.sql',
    'app/environment.php','app/public_ids.php','app/tenancy.php','app/platform_web.php',
    'app/desbravador.php','bin/desbravador-multicash.php','bin/desbravador-cashplus.php','app/mysql.php','app/mysql-schema.php',
    'app/mysql-migration.php','app/mysql-pinned.php','app/mysql-shared.php','app/mysql-archive.php','bin/mysql-archive.php',
    'bin/mysql-configure.php','bin/mysql-migrate.php',
    'app/migrate-6.sql','app/database.php','app/controller.php','app/views.php','app/commercial.php','assets/marketing.css']);
$position = static fn(string $path): int => (int) array_search($path, $ordered, true);
deployCheck($position('app/migrate-6.sql') < $position('app/database.php') &&
    $position('app/mysql-shared.php') < $position('app/mysql.php') &&
    $position('app/commercial.php') < $position('app/views.php') && $position('app/views.php') < $position('app/controller.php'),
    'Ordem de publicação das dependências inválida.');
deployCheck(!in_array('storage/cashplus.sqlite', $manifest, true) && !in_array('.env', $manifest, true) &&
    !in_array('app/../secret.php', $manifest, true) && !in_array('storage/secret.key', $manifest, true), 'Arquivo privado incluído.');
$env = ['FTP_SERVER' => 'ftp.example.invalid','FTP_USERNAME' => 'test',
    'FTP_PASSWORD' => 'test','FTP_PATH' => '/public_html/cashplus','FTP_PROTOCOL' => 'ftp',
    'LOCAWEB_SITE_URL' => 'https://example.invalid/cashplus/'];
deployCheck(deploymentConfig($env)['base'] === 'ftp://ftp.example.invalid:21//public_html/cashplus/', 'Destino absoluto incorreto.');
deployCheck(deploymentConfig(array_replace($env, ['FTP_PATH' => 'public_html/cashplus']))['base'] === 'ftp://ftp.example.invalid:21/public_html/cashplus/', 'Destino relativo incorreto.');
deployCheck(deploymentConfig(array_replace($env, ['FTP_PATH' => '/']))['base'] === 'ftp://ftp.example.invalid:21//', 'Raiz explícita inválida.');
deployCheck(deploymentConfig(array_diff_key($env, ['LOCAWEB_SITE_URL' => true]))['site'] === '', 'URL opcional inválida.');
deployReject(fn() => deploymentConfig(array_replace($env, ['FTP_PATH' => '/../public_html'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['FTP_PROTOCOL' => 'sftp'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['LOCAWEB_SITE_URL' => 'http://example.invalid/'])));
deployReject(fn() => deploymentConfig(array_replace($env, ['FTP_SERVER' => 'ftp://example.invalid'])));
deployCheck(deploymentRouteUrl('http://multicash1.hospedagemdesites.ws/') === 'http://multicash1.hospedagemdesites.ws/', 'Rota HTTP inválida.');
deployReject(fn() => deploymentRouteUrl('https://user:secret@example.invalid/'));
deployReject(fn() => deploymentRouteUrl('https://example.invalid/?token=x'));
deployReject(fn() => deploymentRouteUrl(''));
deployReject(fn() => deploymentConfig(array_diff_key($env, ['FTP_PASSWORD' => true])));
deployCheck(!deploymentConfig($env)['tls'], 'FTP simples deve usar transporte sem TLS.');
deployCheck(!deploymentConfig(array_diff_key($env, ['FTP_PROTOCOL' => true]))['tls'], 'FTP padrão incorreto.');
deployCheck(deploymentConfig(array_replace($env, ['FTP_PROTOCOL' => 'ftps']))['tls'], 'FTPS explícito deve exigir TLS.');
$handle = ftpHandle(deploymentConfig($env), 'ftp://ftp.example.invalid:21/');
deployCheck($handle instanceof CurlHandle, 'Falha ao preparar FTP.');
curl_close($handle);
deployCheck(str_contains(ftpError(6), 'FTP_SERVER') && str_contains(ftpError(6), 'DNS'), 'Diagnóstico DNS ausente.');
deployCheck(str_contains(ftpError(67), 'autenticação') && str_contains(ftpError(78), 'FTP_PATH'), 'Diagnóstico FTP incorreto.');
deployCheck(str_contains(ftpError(9), 'FTP_PATH'), 'Diagnóstico de diretório ausente.');
deployCheck(str_contains(ftpError(64), 'FTPS explícito'), 'Diagnóstico de TLS ausente.');
deployCheck(str_contains(ftpError(999), '999'), 'Código cURL desconhecido omitido.');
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
