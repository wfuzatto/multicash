<?php
declare(strict_types=1);

// Prefer the current brand while keeping existing installations configured.
function multicashEnv(string $name): string|false
{
    $value = getenv('MULTICASH_' . $name);
    return $value !== false ? $value : getenv('CASHPLUS_' . $name);
}
