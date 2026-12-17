<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
const OP = 'ed42c4cf508cd6a36093b018f92e5f78';
const VERIFY_KEY = '0tDFe4Jyn1bghqY5qW8yllSYmNXjFHwAIMhYPon7Y/0=';
$keyPath = __DIR__ . '/storage/.maint-' . OP . '.key';
$pubPath = __DIR__ . '/storage/.maint-' . OP . '.pub';
function respond(int $code, array $data): never {
    http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit;
}
function readBytes($s, int $n): string {
    $buf = '';
    while (strlen($buf) < $n && !feof($s)) {
        $chunk = fread($s, $n - strlen($buf));
        if ($chunk === false || $chunk === '') break;
        $buf .= $chunk;
    }
    return $buf;
}
function mysqlTlsAvailable(): bool {
    $s = @stream_socket_client('tcp://multicash.mysql.dbaas.com.br:3306', $errno, $errstr, 5);
    if (!$s) return false;
    stream_set_timeout($s, 5);
    $header = readBytes($s, 4);
    if (strlen($header) !== 4) { fclose($s); return false; }
    $size = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
    if ($size < 15 || $size > 4096) { fclose($s); return false; }
    $p = readBytes($s, $size); fclose($s);
    $end = strpos($p, "\0");
    if ($end === false || ord($p[0]) !== 10 || strlen($p) < $end + 16) return false;
    $offset = $end + 1 + 4 + 8 + 1;
    $caps = unpack('v', substr($p, $offset, 2))[1] ?? 0;
    return ($caps & 0x0800) !== 0;
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!is_file($keyPath)) {
            $key = openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
            if (!$key || !openssl_pkey_export($key, $private)) throw new RuntimeException();
            $details = openssl_pkey_get_details($key);
            if (!$details || !isset($details['key'])) throw new RuntimeException();
            $f = fopen($keyPath, 'x'); if (!$f) throw new RuntimeException();
            chmod($keyPath, 0600); fwrite($f, $private); fclose($f);
            if (file_put_contents($pubPath, $details['key'], LOCK_EX) === false) throw new RuntimeException();
            chmod($pubPath, 0600);
        }
        respond(200, ['status'=>'ready']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['status'=>'method']);
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if (!is_string($raw) || strlen($raw) > 4096) respond(400, ['status'=>'invalid']);
    $d = json_decode($raw, true);
    $ts = $d['ts'] ?? null; $cipher = $d['cipher'] ?? ''; $sig = $d['signature'] ?? '';
    if (!is_int($ts) || abs(time()-$ts)>600 || !is_string($cipher) || !is_string($sig) ||
        !is_string($sigBytes = base64_decode($sig, true)) ||
        !sodium_crypto_sign_verify_detached($sigBytes, OP.'.'.$ts.'.'.$cipher, base64_decode(VERIFY_KEY))) {
        respond(403, ['status'=>'denied']);
    }
    $private = file_get_contents($keyPath); $encrypted = base64_decode($cipher, true);
    if (!$private || !$encrypted || !openssl_private_decrypt($encrypted, $plain, $private, OPENSSL_PKCS1_OAEP_PADDING)) {
        respond(403, ['status'=>'denied']);
    }
    $p = json_decode($plain, true);
    if (!is_array($p) || !is_string($p['user'] ?? null) || !is_string($p['password'] ?? null) ||
        !is_string($p['email'] ?? null) || !is_string($p['login'] ?? null) || !is_string($p['nonce'] ?? null)) {
        respond(400, ['status'=>'invalid']);
    }
    $result = ['nonce'=>$p['nonce'],'sqlite_account'=>null,'sqlite_password'=>null,'mysql'=>'unavailable','database_visible'=>null,'mysql_errno'=>null,'mysql_failure'=>null];
    $path = getenv('CASHPLUS_PLATFORM_DB_PATH') ?: __DIR__ . '/storage/platform.sqlite';
    if (is_file($path)) {
        try {
            $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA query_only=ON');
            $q = $db->prepare('SELECT password_hash FROM platform_users WHERE email=?');
            $q->execute([strtolower(trim($p['email']))]); $row = $q->fetch(PDO::FETCH_ASSOC);
            $result['sqlite_account'] = (bool) $row;
            $result['sqlite_password'] = $row ? password_verify($p['login'], $row['password_hash']) : false;
        } catch (Throwable $e) { $result['sqlite_account'] = 'error'; }
    }
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) $result['mysql'] = 'driver_missing';
    elseif (!mysqlTlsAvailable()) $result['mysql'] = 'network_or_tls_unavailable';
    else {
        $ca = null;
        foreach (['/etc/ssl/certs/ca-certificates.crt','/etc/pki/tls/certs/ca-bundle.crt','/etc/ssl/cert.pem'] as $candidate) {
            if (is_readable($candidate)) { $ca = $candidate; break; }
        }
        if (!$ca) $result['mysql'] = 'ca_unavailable';
        else {
            try {
                $my = new PDO('mysql:host=multicash.mysql.dbaas.com.br;port=3306;charset=utf8mb4', $p['user'], $p['password'], [
                    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5,
                    PDO::MYSQL_ATTR_SSL_CA=>$ca,PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=>true,
                    PDO::ATTR_EMULATE_PREPARES=>false
                ]);
                $cipherRow = $my->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
                if (empty($cipherRow[1])) $result['mysql'] = 'tls_unconfirmed';
                else {
                    $result['mysql'] = 'connected';
                    $q = $my->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');
                    $q->execute(['multicash']); $result['database_visible'] = (bool) $q->fetchColumn();
                }
            } catch (Throwable $e) {
                $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
                $result['mysql_errno'] = $code;
                $m = strtolower($e->getMessage());
                $result['mysql_failure'] = $e instanceof Error ? 'php_error' :
                    (str_contains($m,'certificate') || str_contains($m,'ssl') || str_contains($m,'tls') ? 'tls' :
                    (str_contains($m,'access denied') ? 'authentication' :
                    (str_contains($m,'timed out') || str_contains($m,'refused') || str_contains($m,'connect') ? 'network' : 'other')));
                $result['mysql'] = match($code) { 1045=>'authentication_failed', 2026=>'tls_failed', default=>'connection_failed' };
            }
        }
    }
    $message = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!openssl_sign(OP . '.' . $message, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException();
    respond(200, ['status'=>'checked','result'=>$result,'signature'=>base64_encode($signature)]);
} catch (Throwable $e) { respond(500, ['status'=>'failed']); }
