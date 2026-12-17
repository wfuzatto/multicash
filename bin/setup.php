<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/app/tenancy.php';
if (count($argv) !== 3) {
    fwrite(STDERR, "Uso: php bin/setup.php email \"Nome\" < senha.txt\nA senha deve ser fornecida pela entrada padrão.\n");
    exit(1);
}
try {
    $password = rtrim((string) fgets(STDIN), "\r\n");
    $db = connectDatabase();
    $platform = platformDatabase();
    $tenant = queryOne($platform, "SELECT * FROM tenants WHERE id='legacy'");
    if (!$tenant) throw new RuntimeException('Hotel legado indisponível.');
    createManagedUser($platform, $db, $tenant, ['email' => $argv[1], 'name' => $argv[2], 'password' => $password], null, true);
    echo "Administrador criado.\n";
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof ValidationException ? $e->getMessage() : 'Falha na configuração.') . PHP_EOL);
    exit(1);
}
