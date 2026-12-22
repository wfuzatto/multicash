<?php
declare(strict_types=1);

function customerSex(mixed $value, bool $required = true): ?string
{
    $sex = inputText($value, 20, $required);
    if ($sex === '' && !$required) return null;
    if (!in_array($sex, ['feminino','masculino','outro','nao_informar'], true)) {
        throw new ValidationException('Selecione uma opção de sexo válida.');
    }
    return $sex;
}

function customerIdentityFields(array $customer): void
{
    field('cpf', 'CPF', $customer['cpf'] ?? '', 'text',
        ['required'=>true,'maxlength'=>20,'inputmode'=>'numeric','autocomplete'=>'off']);
    selectField('sex', 'Sexo', [''=>'Selecione','feminino'=>'Feminino','masculino'=>'Masculino',
        'outro'=>'Outro','nao_informar'=>'Prefiro não informar'], $customer['sex'] ?? '', ['required'=>true]);
}

function customerLookupRows(PDO $db, string $term): array
{
    $term = inputText($term, 120, false);
    if (mb_strlen($term) < 3) return [];
    $digits = preg_replace('/\D/', '', $term);
    $like = '%' . strtr($term, ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
    $rows = queryRows($db, "SELECT id,name,cpf FROM customers WHERE LOWER(name) LIKE LOWER(?) ESCAPE '!'
        OR cpf=? ORDER BY name,id LIMIT 8", [$like, $digits !== '' ? $digits : '-']);
    return array_map(static fn($r) => ['id'=>(int) $r['id'],'name'=>$r['name'],
        'hint'=>$r['cpf'] ? 'CPF final ' . substr($r['cpf'], -4) : 'Sem CPF'], $rows);
}

function resolveCustomerLookup(PDO $db, mixed $value): int
{
    $term = inputText($value, 120);
    if (preg_match('/^[\d.\- ]+$/D', $term)) {
        $cpf = cpfNumber($term);
        $rows = queryRows($db, 'SELECT id FROM customers WHERE cpf=? LIMIT 2', [$cpf]);
    } else {
        $rows = queryRows($db, 'SELECT id FROM customers WHERE LOWER(name)=LOWER(?) LIMIT 2', [$term]);
    }
    if (count($rows) !== 1) throw new ValidationException('Cliente não encontrado ou nome duplicado. Informe o CPF.');
    return (int) $rows[0]['id'];
}

function customerLookupField(PDO $db, ?int $id = null): void
{
    $person = $id ? queryOne($db, 'SELECT name,cpf FROM customers WHERE id=?', [$id]) : null;
    $name = $person ? ($person['cpf'] ?: $person['name']) : '';
    echo '<label class="field"><span>Cliente por nome ou CPF</span><input name="customer_lookup" required maxlength="120" autocomplete="off" list="customer-matches" data-customer-lookup="' .
        e(linkTo('customer_lookup')) . '" value="' . e($name) . '" placeholder="Digite o nome ou CPF"></label>' .
        '<datalist id="customer-matches"></datalist><small class="muted">Digite pelo menos 3 caracteres. Para nomes iguais, informe o CPF.</small>';
}
