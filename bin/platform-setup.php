<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/tenancy.php';
if (count($argv) !== 3) {
    fwrite(STDERR, "Uso: php bin/platform-setup.php email \"Nome\" < senha.txt\n");
    exit(1);
}
try {
    $password = rtrim((string) fgets(STDIN), "\r\n");
    createPlatformUser(platformDatabase(), ['email'=>$argv[1],'name'=>$argv[2],'password'=>$password]);
    echo "Administrador da plataforma criado.\n";
} catch (Throwable $e) {
    fwrite(STDERR, ($e instanceof ValidationException ? $e->getMessage() : 'Falha na configuração.') . PHP_EOL);
    exit(1);
}
