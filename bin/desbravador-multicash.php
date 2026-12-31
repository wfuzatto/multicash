<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/environment.php';
require_once dirname(__DIR__) . '/app/desbravador.php';

$send = in_array('--send', $argv, true);
$inspect = in_array('--inspect', $argv, true);
$limit = 1000;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        try { $limit = inputInt(substr($arg, 8), 1, 100000); } catch (Throwable $e) {
            fwrite(STDERR, "Limite inválido.\n"); exit(1);
        }
    } elseif (!in_array($arg, ['--send','--inspect','--dry-run'], true)) {
        fwrite(STDERR, "Uso: php bin/desbravador-multicash.php [--inspect|--dry-run|--send] [--limit=N]\n"); exit(1);
    }
}
if (($send && $inspect) || ($send && in_array('--dry-run', $argv, true))) {
    fwrite(STDERR, "Escolha apenas um modo.\n"); exit(1);
}
$lock = null;
try {
    $dsn = multicashEnv('DESBRAVADOR_DSN') ?: '';
    if (!str_starts_with($dsn, 'pgsql:')) throw new RuntimeException('Configure o DSN PostgreSQL do Desbravador.');
    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) throw new RuntimeException('O PHP precisa do driver PDO PostgreSQL.');
    $source = new PDO($dsn, multicashEnv('DESBRAVADOR_USER') ?: '', multicashEnv('DESBRAVADOR_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false]);
    $source->beginTransaction();
    $source->exec('SET TRANSACTION READ ONLY');
    if ($inspect) {
        $q = $source->query("SELECT table_schema,table_name,column_name,data_type FROM information_schema.columns
            WHERE lower(table_name) IN ('hospedagens','hospedes','reserva','detreserva','lancamentos')
            ORDER BY table_schema,table_name,ordinal_position");
        foreach ($q as $col) echo implode('.', [$col['table_schema'],$col['table_name'],$col['column_name']]) . ' ' . $col['data_type'] . PHP_EOL;
        $source->rollBack();
        exit;
    }
    $path = multicashEnv('DESBRAVADOR_SQL') ?: '';
    if ($path === '' || !is_file($path) || filesize($path) > 262144) throw new RuntimeException('Configure o arquivo SQL revisado.');
    $sql = trim((string) file_get_contents($path));
    if (!preg_match('/^(SELECT|WITH)\b/i', $sql)) throw new RuntimeException('O arquivo deve conter uma consulta SELECT.');
    $url = $key = '';
    if ($send) {
        $url = desbravadorApiUrl(multicashEnv('API_URL') ?: '');
        $key = multicashEnv('API_KEY') ?: '';
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) throw new RuntimeException('Configure a chave de API.');
        $lock = fopen(sys_get_temp_dir() . '/cashplus-desbravador-' . hash('sha256', $url . $key) . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Uma sincronização já está em execução.');
    }
    $rows = $source->query($sql);
    $counts = ['lidos'=>0,'validos'=>0,'ignorados'=>0,'enviados'=>0,'falhas'=>0];
    foreach ($rows as $row) {
        if ($counts['lidos'] >= $limit) break;
        $counts['lidos']++;
        try {
            $payload = desbravadorCheckout($row);
            if ($payload === null) { $counts['ignorados']++; continue; }
            $counts['validos']++;
            if ($send) {
                $holder = $payload['_holder'];
                $arrival = $payload['_arrival_date'];
                unset($payload['_holder'], $payload['_arrival_date']);
                $base = substr($url, 0, -strlen('checkout'));
                $status = desbravadorSend($base . 'customer', $key, $holder);
                if ($status !== 200) { $counts['falhas']++; continue; }
                $status = desbravadorSend($base . 'reservation', $key, ['external_id'=>$payload['reservation_external_id'],
                    'arrival_date'=>$arrival,'status'=>'checked_out','customer'=>$holder]);
                if ($status !== 200) { $counts['falhas']++; continue; }
                $status = desbravadorSend($url, $key, $payload);
                if ($status !== 200) { $counts['falhas']++; continue; }
                $counts['enviados']++;
            }
        } catch (Throwable $e) {
            $counts['falhas']++;
        }
    }
    $source->rollBack();
    echo json_encode(['modo'=>$send ? 'envio' : 'simulacao'] + $counts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($counts['falhas'] ? 1 : 0);
} catch (PDOException $e) {
    fwrite(STDERR, "Falha na conexão ou consulta PostgreSQL. Confira a configuração local.\n"); exit(1);
} catch (ValidationException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL); exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof RuntimeException ? $e->getMessage() : 'Falha na conexão ou consulta. Confira a configuração local.') . PHP_EOL);
    exit(1);
} finally {
    if (isset($source) && $source->inTransaction()) $source->rollBack();
    if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
}
