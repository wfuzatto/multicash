<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
const OP = '0ddea5a6b5bd42768578eef6008e844c';
const VERIFY_KEY = 'qqXMF9WGYe9VS/44CxfVg1nBmm8wJbKbMdaqY0wzrBk=';
$keyPath = __DIR__ . '/storage/.maint-' . OP . '.key';
$pubPath = __DIR__ . '/storage/.maint-' . OP . '.pub';
function respond(int $code, array $data): never {
    http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit;
}
function receiveBytes($s, int $n): string {
    $buf = '';
    while (strlen($buf) < $n && !feof($s)) {
        $part = fread($s, $n - strlen($buf));
        if ($part === false || $part === '') break;
        $buf .= $part;
    }
    return $buf;
}
// Inspect the public certificate without sending authentication data.
function publicMysqlCertificate(): array {
    $s = @stream_socket_client('tcp://multicash.mysql.dbaas.com.br:3306', $no, $err, 6, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl'=>['capture_peer_cert'=>true,'verify_peer'=>false,'verify_peer_name'=>false]]));
    if (!$s) return ['handshake'=>'network_failed'];
    try {
        stream_set_timeout($s, 6);
        $header = receiveBytes($s, 4);
        if (strlen($header) !== 4) return ['handshake'=>'greeting_failed'];
        $len = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
        if ($len < 15 || $len > 4096) return ['handshake'=>'invalid_greeting'];
        $greeting = receiveBytes($s, $len);
        $end = strpos($greeting, "\0");
        if ($end === false || strlen($greeting) < $end + 16) return ['handshake'=>'invalid_greeting'];
        $offset = $end + 1 + 4 + 8 + 1;
        $caps = unpack('v', substr($greeting, $offset, 2))[1] ?? 0;
        if (($caps & 0x0800) === 0) return ['handshake'=>'tls_unavailable'];
        $request = pack('VVC', 0x00000A00, 16777216, 45) . str_repeat("\0", 23);
        if (fwrite($s, "\x20\x00\x00\x01" . $request) !== 36) return ['handshake'=>'request_failed'];
        if (@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) return ['handshake'=>'tls_failed'];
        $cert = stream_context_get_options($s)['ssl']['peer_certificate'] ?? null;
        $info = $cert ? openssl_x509_parse($cert) : false;
        if (!$info) return ['handshake'=>'certificate_unavailable'];
        return ['handshake'=>'tls_available','subject'=>$info['subject']['CN'] ?? '',
            'issuer'=>$info['issuer']['CN'] ?? '', 'fingerprint'=>openssl_x509_fingerprint($cert, 'sha256'), 'san'=>$info['extensions']['subjectAltName'] ?? '',
            'expires'=>gmdate('Y-m-d', (int) ($info['validTo_time_t'] ?? 0))];
    } finally { fclose($s); }
}
function failureCategory(Throwable $e): string {
    $m = strtolower($e->getMessage());
    $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
    if ($code === 1045) return 'authentication_failed';
    if ($code === 1044 || $code === 1049) return 'database_unavailable';
    if (str_contains($m, 'certificate') || str_contains($m, 'ssl') || str_contains($m, 'tls') || str_contains($m, 'certificado')) return 'tls_failed';
    if ($code === 2002 || $code === 2003) return 'network_failed';
    return 'connection_failed';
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
        !is_string($sigBytes = base64_decode($sig, true)) || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES ||
        !sodium_crypto_sign_verify_detached($sigBytes, OP.'.'.$ts.'.'.$cipher, base64_decode(VERIFY_KEY))) {
        respond(403, ['status'=>'denied']);
    }
    $private = file_get_contents($keyPath); $encrypted = base64_decode($cipher, true);
    if (!$private || !$encrypted || !openssl_private_decrypt($encrypted, $plain, $private, OPENSSL_PKCS1_OAEP_PADDING)) {
        respond(403, ['status'=>'denied']);
    }
    $p = json_decode($plain, true);
    if (is_array($p) && ($p['action'] ?? '') === 'verify_master' &&
        is_string($p['email'] ?? null) && is_string($p['login'] ?? null) && is_string($p['nonce'] ?? null)) {
        require_once __DIR__ . '/app/database.php';
        require_once __DIR__ . '/app/tenancy.php';
        $db = platformDatabase();
        $user = queryOne($db, 'SELECT * FROM platform_users WHERE email=?', [strtolower(trim($p['email']))]);
        $result = ['nonce'=>$p['nonce'],'mysql'=>mysqlConfigured(),'account'=>(bool) $user,
            'password'=>$user ? password_verify($p['login'], $user['password_hash']) : false];
        $message = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!openssl_sign(OP . '.' . $message, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException();
        respond(200, ['status'=>'signed','message'=>base64_encode($message),'signature'=>base64_encode($signature)]);
    }
    if (!is_array($p) || !is_string($p['user'] ?? null) || !is_string($p['password'] ?? null) ||
        !is_string($p['database'] ?? null) || !is_string($p['nonce'] ?? null) ||
        !in_array($p['action'] ?? '', ['check','apply'], true)) respond(400, ['status'=>'invalid']);
    $result = ['nonce'=>$p['nonce'],'connection'=>'unavailable'];
    try {
        require_once __DIR__ . '/app/database.php';
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) throw new RuntimeException('driver mysql unavailable');
        $config = ['host'=>'multicash.mysql.dbaas.com.br','port'=>3306,'database'=>$p['database'],
            'user'=>$p['user'],'password'=>$p['password'],'tls'=>true,'enabled'=>false];
        if (isset($p['pin']) && is_string($p['pin']) && preg_match('/^[a-f0-9]{64}$/D', $p['pin'])) $config['pin'] = $p['pin'];
        if ($p['action'] === 'apply' && empty($config['pin'])) throw new RuntimeException('Impressão digital obrigatória.');
        $db = new CashplusMysql('platform', $config);
        $db->nativeQuery('SELECT 1')->fetchColumn();
        $result['connection'] = 'connected';
        $result['existing_cashplus_tables'] = count(array_filter(
            $db->nativeQuery('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
            static fn($t) => str_starts_with(strtolower($t), 'cp_')));
        $result['active'] = mysqlConfigured();
        if ($p['action'] === 'apply') {
            if (is_file(mysqlConfigPath()) || $result['active'] || $result['existing_cashplus_tables'] !== 0) {
                $result['migration'] = 'destination_not_empty';
            } else {
                $lock = @fopen(__DIR__ . '/storage/.maint-' . OP . '.done', 'x');
                if (!$lock) throw new RuntimeException('operation already started');
                fclose($lock);
                try {
                    mysqlWriteConfig($config);
                    require_once __DIR__ . '/app/mysql-migration.php';
                    $counts = migrateCashplusToMysql(true);
                    $result['migration'] = 'activated';
                    $result['scopes'] = count($counts);
                } catch (Throwable $e) {
                    if (!mysqlConfigured()) { @unlink(mysqlConfigPath()); @unlink(__DIR__ . '/storage/.maint-' . OP . '.done'); }
                    $result['migration'] = 'failed_' . failureCategory($e);
                    $result['detail'] = ['type'=>get_class($e),'code'=>$e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0,
                        'file'=>basename($e->getFile()),'line'=>$e->getLine(),
                        'trace'=>array_map(static fn($f)=>[basename($f['file'] ?? ''),$f['line'] ?? 0,$f['function'] ?? ''],
                            array_slice($e->getTrace(),0,12))];
                }
            }
        }
    } catch (Throwable $e) {
        $result['connection'] = failureCategory($e);
        try { $result['certificate'] = publicMysqlCertificate(); } catch (Throwable $ignored) {}
    }
    $message = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (!openssl_sign(OP . '.' . $message, $signature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException();
    respond(200, ['status'=>'signed','message'=>base64_encode($message),'signature'=>base64_encode($signature)]);
} catch (Throwable $e) { respond(500, ['status'=>'failed']); }
