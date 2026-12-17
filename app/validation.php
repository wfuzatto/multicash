<?php
declare(strict_types=1);

class ValidationException extends RuntimeException {}

function inputText(mixed $value, int $max, bool $required = true): string
{
    if (!is_string($value) && !is_int($value)) {
        throw new ValidationException('Campo inválido.');
    }
    $value = trim((string) $value);
    if (($required && $value === '') || mb_strlen($value) > $max) {
        throw new ValidationException('Preencha os campos obrigatórios dentro do limite informado.');
    }
    return $value;
}

function inputInt(mixed $value, int $min, int $max): int
{
    if ((!is_string($value) && !is_int($value)) || !preg_match('/^\d+$/D', (string) $value)) {
        throw new ValidationException('Informe um número inteiro válido.');
    }
    $number = (int) $value;
    if ($number < $min || $number > $max) {
        throw new ValidationException("O número deve estar entre $min e $max.");
    }
    return $number;
}

function decimalScaled(mixed $value, int $max, bool $allowZero = true): int
{
    $value = str_replace(',', '.', inputText($value, 16));
    if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $value, $parts)) {
        throw new ValidationException('Informe um valor com até duas casas decimais.');
    }
    $result = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    if ($result > $max || (!$allowZero && $result === 0)) {
        throw new ValidationException('Valor fora do limite permitido.');
    }
    return $result;
}

function validDay(mixed $value): string
{
    $value = inputText($value, 10);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new ValidationException('Data inválida.');
    }
    return $value;
}

function cpfNumber(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (!preg_match('/^[\d.\- ]+$/D', $value)) {
        throw new ValidationException('CPF inválido.');
    }
    $digits = preg_replace('/\D/', '', $value);
    if (strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/D', $digits)) {
        throw new ValidationException('CPF inválido.');
    }
    for ($length = 9; $length <= 10; $length++) {
        $sum = 0;
        for ($i = 0; $i < $length; $i++) {
            $sum += (int) $digits[$i] * ($length + 1 - $i);
        }
        $check = (10 * $sum) % 11;
        if ($check === 10) {
            $check = 0;
        }
        if ($check !== (int) $digits[$length]) {
            throw new ValidationException('CPF inválido.');
        }
    }
    return $digits;
}

function phoneNumber(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (!preg_match('/^[\d+() .-]+$/D', $value)) {
        throw new ValidationException('Telefone inválido.');
    }
    $digits = preg_replace('/\D/', '', $value);
    if (strlen($digits) === 10 || strlen($digits) === 11) {
        $digits = '55' . $digits;
    }
    if (!preg_match('/^55\d{10,11}$/D', $digits)) {
        throw new ValidationException('Informe um telefone brasileiro com DDD.');
    }
    return $digits;
}

function brMoney(int $cents): string
{
    return 'R$ ' . number_format($cents / 100, 2, ',', '.');
}

function decimalInput(int $scaled): string
{
    return intdiv($scaled, 100) . '.' . str_pad((string) ($scaled % 100), 2, '0', STR_PAD_LEFT);
}
