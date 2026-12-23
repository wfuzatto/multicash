<?php
declare(strict_types=1);

// MySQL text protocol over a TLS stream with a pinned SHA-256 certificate.
// Used only when a provider supplies an automatically generated certificate.
final class MulticashPinnedMysql
{
    private $socket;
    private int $sequence = 0;
    private string $insertId = '0';
    private bool $transaction = false;
    private bool $authenticated = false;

    private function read(int $size): string
    {
        $data = '';
        while (strlen($data) < $size) {
            $part = fread($this->socket, $size - strlen($data));
            if ($part === false || $part === '') throw new RuntimeException('Conexão MySQL interrompida.');
            $data .= $part;
        }
        return $data;
    }
    private function send(string $data): void
    {
        do {
            $part = substr($data, 0, 0xffffff);
            $data = substr($data, strlen($part));
            $packet = substr(pack('V', strlen($part)), 0, 3) . chr($this->sequence++ & 255) . $part;
            for ($offset = 0; $offset < strlen($packet);) {
                $written = fwrite($this->socket, substr($packet, $offset));
                if ($written === false || $written === 0) throw new RuntimeException('Falha ao enviar consulta MySQL.');
                $offset += $written;
            }
        } while (strlen($part) === 0xffffff);
    }
    private function packet(): string
    {
        $data = '';
        do {
            $h = $this->read(4);
            $n = ord($h[0]) | (ord($h[1]) << 8) | (ord($h[2]) << 16);
            $this->sequence = ord($h[3]) + 1;
            $data .= $this->read($n);
        } while ($n === 0xffffff);
        return $data;
    }
    private static function nul(string $data, int &$pos): string
    {
        $end = strpos($data, "\0", $pos);
        if ($end === false) throw new RuntimeException('Resposta MySQL inválida.');
        $part = substr($data, $pos, $end - $pos); $pos = $end + 1;
        return $part;
    }
    private static function number(string $data, int &$pos): ?int
    {
        if (!isset($data[$pos])) throw new RuntimeException('Resposta MySQL inválida.');
        $n = ord($data[$pos++]);
        if ($n < 251) return $n;
        if ($n === 251) return null;
        $len = match ($n) { 252=>2, 253=>3, 254=>8, default=>throw new RuntimeException('Número MySQL inválido.') };
        if (strlen($data) < $pos + $len) throw new RuntimeException('Resposta MySQL inválida.');
        $value = 0;
        for ($i = 0; $i < $len; $i++) $value |= ord($data[$pos++]) << (8 * $i);
        return $value;
    }
    private static function field(string $data, int &$pos): ?string
    {
        $n = self::number($data, $pos);
        if ($n === null) return null;
        if ($n < 0 || strlen($data) < $pos + $n) throw new RuntimeException('Campo MySQL inválido.');
        $value = substr($data, $pos, $n); $pos += $n;
        return $value;
    }
    private static function error(string $p): never
    {
        $code = strlen($p) >= 3 ? unpack('v', substr($p, 1, 2))[1] : 0;
        $state = ($p[3] ?? '') === '#' ? substr($p, 4, 5) : 'HY000';
        $e = new PDOException('Erro MySQL ' . $code);
        $e->errorInfo = [$state, $code, 'Erro MySQL'];
        throw $e;
    }
    private static function auth(string $plugin, string $password, string $seed): string
    {
        if ($password === '') return '';
        return match ($plugin) {
            'mysql_native_password' => sha1($password, true) ^ sha1($seed . sha1(sha1($password, true), true), true),
            'caching_sha2_password' => hash('sha256', $password, true) ^
                hash('sha256', hash('sha256', hash('sha256', $password, true), true) . $seed, true),
            default => throw new RuntimeException('Autenticação MySQL não suportada.')
        };
    }
    public function __construct(array $config)
    {
        $host = (string) $config['host']; $port = (int) ($config['port'] ?? 3306);
        $pin = strtolower((string) ($config['pin'] ?? ''));
        if (!preg_match('/^[a-f0-9]{64}$/D', $pin)) throw new RuntimeException('Impressão digital TLS inválida.');
        $ctx = stream_context_create(['ssl'=>['verify_peer'=>false,'verify_peer_name'=>false,
            'peer_fingerprint'=>['sha256'=>$pin],'capture_peer_cert'=>true]]);
        $this->socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $error, 8, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->socket) throw new RuntimeException('Conexão MySQL indisponível.');
        stream_set_timeout($this->socket, 15);
        $hello = $this->packet();
        if (($hello[0] ?? '') === "\xff") self::error($hello);
        if (ord($hello[0] ?? "\0") !== 10) throw new RuntimeException('Protocolo MySQL inválido.');
        $pos = 1; self::nul($hello, $pos); $pos += 4;
        $seed = substr($hello, $pos, 8); $pos += 9;
        $low = unpack('v', substr($hello, $pos, 2))[1] ?? 0; $pos += 2;
        $pos += 3;
        $high = unpack('v', substr($hello, $pos, 2))[1] ?? 0; $pos += 2;
        $caps = $low | ($high << 16);
        $authLen = ord($hello[$pos++] ?? "\0"); $pos += 10;
        $seed .= rtrim(substr($hello, $pos, max(13, $authLen - 8)), "\0");
        $pos += max(13, $authLen - 8);
        $plugin = ($caps & 0x80000) ? rtrim(substr($hello, $pos), "\0") : 'mysql_native_password';
        if ($plugin === '') $plugin = 'mysql_native_password';
        $required = 0x0200 | 0x0800 | 0x8000 | 0x0008;
        if (($caps & $required) !== $required) throw new RuntimeException('TLS MySQL indisponível.');
        $flags = $required | ($caps & (0x0001 | 0x0002 | 0x0004 | 0x2000 | 0x80000));
        $header = pack('VVC', $flags, 16777216, 45) . str_repeat("\0", 23);
        $this->send($header);
        if (@stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            throw new RuntimeException('Certificado MySQL diferente da impressão digital autorizada.');
        }
        $cert = stream_context_get_options($this->socket)['ssl']['peer_certificate'] ?? null;
        $info = $cert ? openssl_x509_parse($cert) : false; $now = time();
        if (!$info || $now < ($info['validFrom_time_t'] ?? PHP_INT_MAX) || $now > ($info['validTo_time_t'] ?? 0)) {
            throw new RuntimeException('Certificado MySQL fora da validade.');
        }
        $password = (string) $config['password'];
        $response = self::auth($plugin, $password, $seed);
        $auth = $header . $config['user'] . "\0" . chr(strlen($response)) . $response . $config['database'] . "\0";
        if ($flags & 0x80000) $auth .= $plugin . "\0";
        $this->send($auth);
        $p = $this->packet();
        if (($p[0] ?? '') === "\xfe") {
            $pos = 1; $plugin = self::nul($p, $pos); $seed = rtrim(substr($p, $pos), "\0");
            $this->send(self::auth($plugin, $password, $seed)); $p = $this->packet();
        }
        if (($p[0] ?? '') === "\x01" && $plugin === 'caching_sha2_password') {
            $mode = ord($p[1] ?? "\0");
            if ($mode === 4) { $this->send($password . "\0"); $p = $this->packet(); }
            elseif ($mode === 3) $p = $this->packet();
            else throw new RuntimeException('Autenticação MySQL inválida.');
        }
        if (($p[0] ?? '') === "\xff") self::error($p);
        if (($p[0] ?? '') !== "\0") throw new RuntimeException('Autenticação MySQL inválida.');
        $this->authenticated = true;
    }

    public function query(string $sql): array
    {
        $this->sequence = 0; $this->send("\x03" . $sql); $p = $this->packet();
        if (($p[0] ?? '') === "\xff") self::error($p);
        if (($p[0] ?? '') === "\0") {
            $pos = 1; $affected = self::number($p, $pos) ?? 0; $id = self::number($p, $pos) ?? 0;
            if ($id !== 0) $this->insertId = (string) $id;
            return [[], [], $affected];
        }
        $pos = 0; $count = self::number($p, $pos);
        if ($count === null || $count > 4096) throw new RuntimeException('Resultado MySQL inválido.');
        $columns = [];
        for ($i = 0; $i < $count; $i++) {
            $d = $this->packet(); if (($d[0] ?? '') === "\xff") self::error($d);
            $pos = 0;
            for ($j = 0; $j < 4; $j++) self::field($d, $pos);
            $columns[] = self::field($d, $pos) ?? '';
        }
        $eof = $this->packet();
        if (($eof[0] ?? '') !== "\xfe" || strlen($eof) >= 9) throw new RuntimeException('Metadados MySQL inválidos.');
        $rows = [];
        while (true) {
            $p = $this->packet();
            if (($p[0] ?? '') === "\xff") self::error($p);
            if (($p[0] ?? '') === "\xfe" && strlen($p) < 9) break;
            $pos = 0; $row = [];
            for ($i = 0; $i < $count; $i++) $row[] = self::field($p, $pos);
            $rows[] = $row;
        }
        return [$columns, $rows, count($rows)];
    }
    public function quote(string $value): string { return "_utf8mb4 X'" . bin2hex($value) . "'"; }
    public function insertId(): string { return $this->insertId; }
    public function inTransaction(): bool { return $this->transaction; }
    public function transaction(string $command): bool
    {
        $this->query($command); $this->transaction = $command === 'START TRANSACTION'; return true;
    }
    public function __destruct()
    {
        if (!is_resource($this->socket)) return;
        if ($this->authenticated) {
            try { $this->sequence = 0; $this->send("\x01"); } catch (Throwable $ignored) {}
        }
        fclose($this->socket);
    }
}

final class MulticashPinnedStatement extends PDOStatement
{
    private array $columns = [], $rows = [];
    private int $affected = 0, $position = 0;
    public function __construct(private MulticashPinnedMysql $db, private string $sql, private int $mode = PDO::FETCH_ASSOC,
        private array $modeArgs = []) {}
    private function bind(string $sql, array $params): string
    {
        // Replace placeholders only outside quoted SQL tokens.
        $i = 0;
        $pattern = <<<'REGEX'
~'(?:''|\\.|[^'])*'|"(?:""|\\.|[^"])*"|\x60(?:\x60\x60|[^\x60])*\x60|\?~s
REGEX;
        $result = preg_replace_callback($pattern, function ($m) use ($params, &$i) {
            if ($m[0] !== '?') return $m[0];
            if (!array_key_exists($i, $params)) throw new RuntimeException('Parâmetro MySQL ausente.');
            $v = $params[$i++];
            if ($v === null) return 'NULL';
            if (is_bool($v)) return $v ? '1' : '0';
            if (is_int($v)) return (string) $v;
            if (is_float($v) && is_finite($v)) return json_encode($v, JSON_THROW_ON_ERROR);
            if (!is_string($v)) throw new RuntimeException('Parâmetro MySQL inválido.');
            return $this->db->quote($v);
        }, $sql);
        if ($result === null || $i !== count($params)) throw new RuntimeException('Parâmetros MySQL inválidos.');
        return $result;
    }
    public function execute(?array $params = null): bool
    {
        [$this->columns, $this->rows, $this->affected] = $this->db->query($this->bind($this->sql, array_values($params ?? [])));
        $this->position = 0; return true;
    }
    private function format(array $row, int $mode, array $args = []): mixed
    {
        if ($mode === PDO::FETCH_DEFAULT) $mode = $this->mode;
        return match ($mode) {
            PDO::FETCH_NUM => $row,
            PDO::FETCH_ASSOC => array_combine($this->columns, $row),
            PDO::FETCH_BOTH => array_combine($this->columns, $row) + $row,
            PDO::FETCH_COLUMN => $row[(int) ($args[0] ?? $this->modeArgs[0] ?? 0)] ?? null,
            default => throw new RuntimeException('Modo de leitura MySQL inválido.')
        };
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if ($cursorOrientation !== PDO::FETCH_ORI_NEXT) throw new RuntimeException('Cursor MySQL inválido.');
        if (!isset($this->rows[$this->position])) return false;
        return $this->format($this->rows[$this->position++], $mode);
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $out = [];
        while (isset($this->rows[$this->position])) $out[] = $this->format($this->rows[$this->position++], $mode, $args);
        return $out;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        if (!isset($this->rows[$this->position])) return false;
        return $this->rows[$this->position++][$column] ?? null;
    }
    public function rowCount(): int { return $this->affected; }
    public function getIterator(): Iterator { while (($row = $this->fetch()) !== false) yield $row; }
}


class_alias(MulticashPinnedMysql::class, 'CashplusPinnedMysql');
class_alias(MulticashPinnedStatement::class, 'CashplusPinnedStatement');
