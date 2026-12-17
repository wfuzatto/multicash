<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
const OP = 'd3df6c3868a91430957e553991c12472';
const VERIFY_KEY = '+JlDYgvHXFO3JD8J8ziIB1brzrvkEvDlwcQ/8kg96zo=';
$keyPath = __DIR__ . '/storage/.maint-' . OP . '.key';
$pubPath = __DIR__ . '/storage/.maint-' . OP . '.pub';
$donePath = __DIR__ . '/storage/.maint-' . OP . '.done';
function finishMaintenance(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (is_file($donePath)) finishMaintenance(409, ['status'=>'used']);
        if (!is_file($keyPath)) {
            $key = openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
            if (!$key || !openssl_pkey_export($key, $private)) throw new RuntimeException();
            $details = openssl_pkey_get_details($key);
            if (!$details || !isset($details['key'])) throw new RuntimeException();
            $f = fopen($keyPath, 'x');
            if (!$f) throw new RuntimeException();
            chmod($keyPath, 0600);
            fwrite($f, $private);
            fclose($f);
            if (file_put_contents($pubPath, $details['key'], LOCK_EX) === false) throw new RuntimeException();
            chmod($pubPath, 0600);
        }
        finishMaintenance(200, ['status'=>'ready']);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') finishMaintenance(405, ['status'=>'method']);
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if (!is_string($raw) || strlen($raw) > 4096) finishMaintenance(400, ['status'=>'invalid']);
    $data = json_decode($raw, true);
    $ts = $data['ts'] ?? null;
    $cipher = $data['cipher'] ?? '';
    $sig = $data['signature'] ?? '';
    if (!is_int($ts) || abs(time() - $ts) > 600 || !is_string($cipher) || !is_string($sig) ||
        !is_string($decodedSig = base64_decode($sig, true)) ||
        !sodium_crypto_sign_verify_detached($decodedSig, OP . '.' . $ts . '.' . $cipher, base64_decode(VERIFY_KEY))) {
        finishMaintenance(403, ['status'=>'denied']);
    }
    $f = @fopen($keyPath, 'r+b');
    if (!$f || !flock($f, LOCK_EX)) finishMaintenance(409, ['status'=>'unavailable']);
    $private = stream_get_contents($f);
    $encrypted = base64_decode($cipher, true);
    if (!$private || !$encrypted || !openssl_private_decrypt($encrypted, $plain, $private, OPENSSL_PKCS1_OAEP_PADDING)) {
        flock($f, LOCK_UN); fclose($f);
        finishMaintenance(403, ['status'=>'denied']);
    }
    $payload = json_decode($plain, true);
    $email = strtolower(trim($payload['email'] ?? ''));
    $hash = $payload['hash'] ?? '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($hash) ||
        !preg_match('/^\$2y\$\d{2}\$[.\/A-Za-z0-9]{53}$/D', $hash)) {
        flock($f, LOCK_UN); fclose($f);
        finishMaintenance(400, ['status'=>'invalid']);
    }
    require_once __DIR__ . '/app/tenancy.php';
    if (!is_file(platformPath())) throw new RuntimeException();
    $db = platformDatabase();
    $receipt = OP . '.updated.' . $email;
    if (!openssl_sign($receipt, $receiptSignature, $private, OPENSSL_ALGO_SHA256)) throw new RuntimeException();
    atomic($db, function () use ($db,$email,$hash): void {
        $user = queryOne($db, 'SELECT id FROM platform_users WHERE email=?', [$email]);
        if ($user) {
            executeSql($db, 'UPDATE platform_users SET password_hash=? WHERE id=?', [$hash,$user['id']]);
            $uid = (int) $user['id'];
        } else {
            executeSql($db, 'INSERT INTO platform_users(name,email,password_hash,created_at) VALUES (?,?,?,?)',
                ['Administrador master',$email,$hash,utcNow()]);
            $uid = (int) $db->lastInsertId();
        }
        platformAudit($db, $uid, 'platform.password_reset', $email);
    });
    ftruncate($f, 0);
    fflush($f);
    file_put_contents($donePath, 'used', LOCK_EX);
    flock($f, LOCK_UN); fclose($f);
    @unlink($keyPath); @unlink($pubPath);
    finishMaintenance(200, ['status'=>'updated','receipt'=>base64_encode($receiptSignature)]);
} catch (Throwable $e) {
    finishMaintenance(500, ['status'=>'failed']);
}
