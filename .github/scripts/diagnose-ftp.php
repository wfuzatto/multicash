<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

// A inspeção é somente leitura. Nenhum caminho remoto arbitrário é exibido.
function diagnosticPathDescription(string $path): string
{
    $known = ['public_html','www','htdocs','multicash1','multicash','cashplus'];
    $parts = array_values(array_filter(explode('/', trim($path, '/')), static fn($p) => $p !== ''));
    $labels = array_map(static fn($p) => in_array(strtolower($p), $known, true) ? strtolower($p) : '[oculto]', $parts);
    return (str_starts_with($path, '/') ? 'raiz FTP' : 'pasta do login')
        . ($labels ? ' > ' . implode(' > ', $labels) : '');
}

function diagnosticIndexMatches($ftp, string $local): bool
{
    if (@ftp_size($ftp, 'index.php') !== filesize($local)) return false;
    $stream = fopen('php://temp', 'w+b');
    if (!$stream) return false;
    try {
        if (!@ftp_fget($ftp, $stream, 'index.php', FTP_BINARY)) return false;
        rewind($stream);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        return hash_equals(hash_file('sha256', $local), hash_final($hash));
    } finally {
        fclose($stream);
    }
}

function diagnosticPublicProbe(string $host, int $port, string $user, string $pass, string $path, string $label, string $local): void
{
    $conn = @ftp_connect($host, $port, 15);
    if (!$conn) { echo 'Verificação ' . $label . ' indisponível.' . PHP_EOL; return; }
    try {
        if (!@ftp_login($conn, $user, $pass)) { echo 'Verificação ' . $label . ' indisponível.' . PHP_EOL; return; }
        @ftp_pasv($conn, true);
        if (!@ftp_chdir($conn, $path)) {
            echo 'Pasta pública ' . $label . ' inacessível ou inexistente.' . PHP_EOL;
            return;
        }
        $entries = @ftp_nlist($conn, '.');
        $names = is_array($entries) ? array_map('basename', $entries) : [];
        echo 'Pasta pública ' . $label . ' acessível | index.php ' .
            (in_array('index.php', $names, true) ? 'presente' : 'não encontrado') .
            ' | index.html ' . (in_array('index.html', $names, true) ? 'presente' : 'não encontrado') .
            ' | index.php idêntico ' . (diagnosticIndexMatches($conn, $local) ? 'sim' : 'não') . PHP_EOL;
    } finally {
        ftp_close($conn);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

$host = getenv('FTP_SERVER') ?: '';
$port = (int) (getenv('FTP_PORT') ?: '21');
$user = getenv('FTP_USERNAME') ?: '';
$pass = getenv('FTP_PASSWORD') ?: '';
$target = trim(getenv('FTP_PATH') ?: '');
if ($host === '' || $user === '' || $pass === '' || $target === '' || $port < 1 || $port > 65535 ||
    !preg_match('/^\/?[a-zA-Z0-9_.-]+(?:\/[a-zA-Z0-9_.-]+)*\/?$|^\/$/D', $target) ||
    in_array('.', explode('/', $target), true) || in_array('..', explode('/', $target), true)) {
    fwrite(STDERR, "Configuração FTP ausente ou inválida.\n");
    exit(1);
}
if (!extension_loaded('ftp')) {
    fwrite(STDERR, "A extensão FTP do PHP é necessária.\n");
    exit(1);
}
$ftp = @ftp_connect($host, $port, 15);
if (!$ftp || !@ftp_login($ftp, $user, $pass)) {
    fwrite(STDERR, "Não foi possível autenticar no FTP.\n");
    exit(1);
}
try {
    @ftp_pasv($ftp, true);
    $home = @ftp_pwd($ftp);
    if ($home === false) throw new RuntimeException('Não foi possível identificar a pasta do login.');
    $local = dirname(__DIR__, 2) . '/index.php';
    diagnosticPublicProbe($host, $port, $user, $pass, 'public_html', 'no login', $local);
    diagnosticPublicProbe($host, $port, $user, $pass, '/public_html', 'na raiz FTP', $local);
    echo 'Destino configurado ' . diagnosticPathDescription($target) . PHP_EOL;
    $normalized = rtrim($target, '/');
    echo 'Destino corresponde à pasta pessoal do login ' .
        (str_starts_with($normalized, '/') && $normalized === '/home/' . $user ? 'sim' : 'não confirmado') . PHP_EOL;
    $targetPwd = null;
    if (@ftp_chdir($ftp, $target)) {
        $targetPwd = @ftp_pwd($ftp);
        $entries = @ftp_nlist($ftp, '.');
        $names = is_array($entries) ? array_map('basename', $entries) : null;
        echo 'Destino acessível, index.php ' . ($names === null ? 'não confirmado' :
            (in_array('index.php', $names, true) ? 'presente' : 'ausente')) . PHP_EOL;
        echo 'index.php idêntico ao GitHub ' . (diagnosticIndexMatches($ftp, $local) ? 'sim' : 'não') . PHP_EOL;
    } else {
        echo "Destino configurado inacessível.\n";
    }
    foreach (['public_html','www','htdocs','multicash1','cashplus'] as $child) {
        if (!@ftp_chdir($ftp, $home) || !@ftp_chdir($ftp, $target) || !@ftp_chdir($ftp, $child)) continue;
        $entries = @ftp_nlist($ftp, '.');
        $names = is_array($entries) ? array_map('basename', $entries) : [];
        echo 'Subpasta ' . $child . ' no destino | index.php ' .
            (in_array('index.php', $names, true) ? 'presente' : 'não encontrado') .
            ' | index.html ' . (in_array('index.html', $names, true) ? 'presente' : 'não encontrado') .
            ' | index.php idêntico ' . (diagnosticIndexMatches($ftp, $local) ? 'sim' : 'não') . PHP_EOL;
    }
    if (str_starts_with($target, '/')) {
        $public = rtrim($target, '/') . '/public_html';
        if (@ftp_chdir($ftp, $public)) {
            $entries = @ftp_nlist($ftp, '.');
            $names = is_array($entries) ? array_map('basename', $entries) : [];
            echo 'Pasta public_html dentro do destino acessível | index.php ' .
                (in_array('index.php', $names, true) ? 'presente' : 'não encontrado') .
                ' | index.html ' . (in_array('index.html', $names, true) ? 'presente' : 'não encontrado') .
                ' | index.php idêntico ' . (diagnosticIndexMatches($ftp, $local) ? 'sim' : 'não') . PHP_EOL;
        } else {
            echo "Pasta public_html dentro do destino inacessível ou inexistente.\n";
        }
    }
    $candidates = ['.'=>'pasta do login','/'=>'raiz FTP',
        'public_html'=>'pasta pública do login','/public_html'=>'pasta pública da raiz FTP',
        'multicash1'=>'multicash1 no login','/multicash1'=>'multicash1 na raiz FTP',
        'public_html/multicash1'=>'multicash1 na pasta pública do login',
        '/public_html/multicash1'=>'multicash1 na pasta pública da raiz FTP',
        'public_html/cashplus'=>'cashplus na pasta pública do login',
        '/public_html/cashplus'=>'cashplus na pasta pública da raiz FTP',
        'public_html/multicash'=>'multicash na pasta pública do login',
        '/public_html/multicash'=>'multicash na pasta pública da raiz FTP',
        'cashplus'=>'cashplus no login','/cashplus'=>'cashplus na raiz FTP'];
    foreach ($candidates as $path => $label) {
        if (!@ftp_chdir($ftp, $home) || !@ftp_chdir($ftp, $path)) continue;
        $pwd = @ftp_pwd($ftp);
        $same = $targetPwd !== null && $pwd === $targetPwd;
        if ($same || diagnosticIndexMatches($ftp, $local)) {
            echo 'Pasta reconhecida ' . $label . ' | destino configurado ' . ($same ? 'sim' : 'não') . PHP_EOL;
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Falha na inspeção FTP.\n");
    exit(1);
} finally {
    ftp_close($ftp);
}
