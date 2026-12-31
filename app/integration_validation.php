<?php
declare(strict_types=1);

require_once __DIR__ . '/validation.php';

// Checks the documented JSON structure without consulting or changing hotel records.
function integrationSchemaErrors(array $schema, mixed $value, string $path = 'payload'): array
{
    $type = $schema['type'] ?? null;
    $matches = match ($type) {
        'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        'string' => is_string($value),
        'integer' => is_int($value),
        'number' => is_int($value) || (is_float($value) && is_finite($value)),
        default => false,
    };
    if (!$matches) return [$path . ': tipo inválido.'];
    $errors = [];
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) $errors[] = $path . ': valor não permitido.';
    if ($type === 'string') {
        if (isset($schema['maxLength']) && mb_strlen($value, 'UTF-8') > $schema['maxLength']) $errors[] = $path . ': texto muito longo.';
        if (($schema['format'] ?? '') === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) $errors[] = $path . ': e-mail inválido.';
        if (($schema['format'] ?? '') === 'date') {
            try { validDay($value); } catch (ValidationException $e) { $errors[] = $path . ': data inválida.'; }
        }
    }
    if ($type === 'integer' || $type === 'number') {
        if (isset($schema['minimum']) && $value < $schema['minimum']) $errors[] = $path . ': valor abaixo do mínimo.';
        if (isset($schema['maximum']) && $value > $schema['maximum']) $errors[] = $path . ': valor acima do máximo.';
    }
    if ($type === 'object') {
        $properties = $schema['properties'] ?? [];
        foreach ($schema['required'] ?? [] as $key) {
            if (!array_key_exists($key, $value) || (is_string($value[$key]) && trim($value[$key]) === '')) {
                $errors[] = $path . '.' . $key . ': obrigatório.';
            }
        }
        if (isset($schema['anyOf'])) {
            $found = false;
            foreach ($schema['anyOf'] as $option) {
                if (!array_diff($option['required'] ?? [], array_keys($value))) { $found = true; break; }
            }
            if (!$found) $errors[] = $path . ': informe a referência da reserva ou o cliente exigido pela operação.';
        }
        foreach ($value as $key => $item) {
            if (isset($properties[$key])) {
                $errors = array_merge($errors, integrationSchemaErrors($properties[$key], $item, $path . '.' . $key));
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $errors[] = $path . ': campo não documentado.';
            }
            if (count($errors) >= 20) break;
        }
    }
    return array_slice($errors, 0, 20);
}

function validateIntegrationPayload(array $data, ?array $token): array
{
    $action = $data['action'] ?? null;
    $contracts = integrationContracts();
    if (!is_string($action) || $action === 'validate' || !isset($contracts[$action]) || !is_array($data['payload'] ?? null)) {
        throw new ValidationException('Informe uma operação válida e seu payload.');
    }
    if ($token === null || !integrationAllows($token, $contracts[$action]['scope'])) {
        throw new IntegrationForbidden('Permissão insuficiente para validar esta operação.');
    }
    $errors = integrationSchemaErrors($contracts[$action]['schema'], $data['payload']);
    if (isset($data['payload']['customer']) && !isset($data['payload']['customer_id']) && !integrationAllows($token, 'customer:write')) {
        throw new IntegrationForbidden('Permissão customer:write necessária.');
    }
    return ['valid'=>!$errors,'check'=>'schema_only','errors'=>$errors];
}
