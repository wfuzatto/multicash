<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/validation.php';

function customerRegistrationPath(string $slug): string
{
    return '?' . http_build_query(['tenant'=>$slug, 'page'=>'customer_register'], '', '&', PHP_QUERY_RFC3986);
}

function publicHotelSearchTerm(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) return '';
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    if (mb_strlen($value, 'UTF-8') > 60 || preg_match_all('/[\p{L}\p{N}]/u', $value) < 3) return '';
    return $value;
}

function searchPublicCustomerHotels(PDO $platform, string $term): array
{
    $term = publicHotelSearchTerm($term);
    if ($term === '') return ['hotels'=>[], 'has_more'=>false];
    // Escape LIKE metacharacters so a search cannot request the complete directory.
    $pattern = '%' . strtr($term, ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
    $rows = queryRows($platform, "SELECT t.slug,t.name FROM tenants t
        JOIN platform_subscriptions s ON s.tenant_id=t.id
        WHERE t.status='active' AND s.status='active' AND LOWER(t.name) LIKE LOWER(?) ESCAPE '!'
        ORDER BY t.name,t.slug LIMIT 9", [$pattern]);
    return ['hotels'=>array_slice($rows, 0, 8), 'has_more'=>count($rows) > 8];
}

function handlePublicHotelSearch(PDO $platform): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo '{"error":"Método não permitido."}';
        exit;
    }
    $term = publicHotelSearchTerm($_GET['q'] ?? '');
    if ($term === '') { echo '{"hotels":[],"has_more":false}'; exit; }
    try {
        platformRate($platform, 'hotel_search', $_SERVER['REMOTE_ADDR'] ?? '', 120);
    } catch (ValidationException $e) {
        http_response_code(429);
        header('Retry-After: 900');
        echo '{"error":"Muitas buscas. Tente novamente mais tarde."}';
        exit;
    }
    echo json_encode(searchPublicCustomerHotels($platform, $term), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function registerPublicCustomer(PDO $db, array $data): void
{
    if (($data['consent'] ?? '') !== '1') {
        throw new ValidationException('Confirme o cadastro dos seus dados no programa do hotel.');
    }
    $name = inputText($data['name'] ?? '', 120);
    $email = strtolower(inputText($data['email'] ?? '', 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ValidationException('E-mail inválido.');
    $phone = phoneNumber(inputText($data['phone'] ?? '', 30, false));
    $emailOpt = ($data['email_opt_in'] ?? '') === '1' ? 1 : 0;
    $waOpt = ($data['wa_opt_in'] ?? '') === '1' ? 1 : 0;
    if ($waOpt && $phone === '') throw new ValidationException('Informe o telefone para autorizar o WhatsApp.');

    atomic($db, function () use ($db,$name,$email,$phone,$emailOpt,$waOpt): void {
        // An anonymous request must never change or reveal an existing customer's account.
        if (queryOne($db, 'SELECT id FROM customers WHERE LOWER(email)=? LIMIT 1', [$email])) return;
        executeSql($db, 'INSERT INTO customers(name,email,phone,email_opt_in,wa_opt_in,portal_token,created_at)
            VALUES (?,?,?,?,?,?,?)', [$name,$email,$phone ?: null,$emailOpt,$waOpt,bin2hex(random_bytes(32)),utcNow()]);
        auditEvent($db, null, 'customer.self_register', ['id'=>(int) $db->lastInsertId()]);
    });
}

function renderCustomerHotelSelection(PDO $platform, ?array $notice): void
{
    publicHead('Cadastro de cliente');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container"><section class="m-auth-card">';
    registrationCards('customer');
    flashView($notice);
    echo '<h1>Cadastro de cliente</h1><p>Busque o hotel cujo programa você deseja participar.</p>';
    $term = publicHotelSearchTerm($_GET['q'] ?? '');
    $results = ['hotels'=>[], 'has_more'=>false];
    $limited = false;
    if ($term !== '') {
        try {
            platformRate($platform, 'hotel_search', $_SERVER['REMOTE_ADDR'] ?? '', 120);
            $results = searchPublicCustomerHotels($platform, $term);
        } catch (ValidationException $e) { $limited = true; }
    }
    echo '<form method="get" class="form" id="hotel-search-form"><input type="hidden" name="page" value="customer_register">' .
        '<div class="hotel-search"><label for="hotel-search-input">Hotel</label>' .
        '<input id="hotel-search-input" name="q" type="search" maxlength="60" autocomplete="off"' .
        ' placeholder="Digite o nome do hotel, por exemplo Mira" value="' . e($term) . '">' .
        '<small>Digite pelo menos 3 letras ou números para buscar.</small>' .
        '<ul id="hotel-search-results" class="hotel-search-results" aria-label="Hotéis encontrados"' .
        (!$results['hotels'] ? ' hidden' : '') . '>';
    foreach ($results['hotels'] as $hotel) {
        echo '<li><a href="' . e(customerRegistrationPath($hotel['slug'])) . '">' . e($hotel['name']) . '</a></li>';
    }
    echo '</ul><p id="hotel-search-status" role="status" aria-live="polite">' .
        ($limited ? 'Muitas buscas. Tente novamente mais tarde.' : ($term !== '' && !$results['hotels'] ? 'Nenhum hotel encontrado.' :
        ($results['has_more'] ? 'Há mais resultados. Refine a busca.' : ''))) . '</p></div>';
    button('Buscar hotel');
    formEnd();
    echo '<script src="' . e(publicAssetUrl('hotel-search.js')) . '" defer></script>';
    echo '<p><a href="?page=login">Acesso da equipe do hotel</a></p></section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function runCustomerRegistration(PDO $db, array $tenant): void
{
    $path = customerRegistrationPath($tenant['slug']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrfCheck();
        if (($_POST['action'] ?? '') !== 'customer_self_register') {
            http_response_code(400);
            exit('Ação inválida.');
        }
        try {
            platformRate(platformDatabase(), 'customer_register', $_SERVER['REMOTE_ADDR'] ?? '', 20);
            registerPublicCustomer($db, $_POST);
            flash('Cadastro recebido. Se você já tinha cadastro, solicite ao hotel seu link privado de acesso.');
        } catch (ValidationException $e) {
            flash($e->getMessage(), true);
        } catch (Throwable $e) {
            error_log('Cashplus customer registration: ' . get_class($e));
            flash('Não foi possível concluir o cadastro. Tente novamente.', true);
        }
        header('Location: ' . $path, true, 303);
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    publicHead('Cadastro de cliente');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container"><section class="m-auth-card">';
    registrationCards('customer');
    flashView($notice);
    echo '<h1>Cadastro de cliente</h1><p>Programa de fidelidade de <strong>' . e($tenant['name']) . '</strong>.</p>';
    formStart('customer_self_register', 'customer_register', null, false, $path);
    field('name', 'Nome completo', '', 'text', ['required'=>true,'maxlength'=>120,'autocomplete'=>'name']);
    field('email', 'E-mail', '', 'email', ['required'=>true,'maxlength'=>254,'autocomplete'=>'email']);
    field('phone', 'WhatsApp com DDD (opcional)', '', 'tel', ['maxlength'=>30,'autocomplete'=>'tel']);
    echo '<label class="check"><input type="checkbox" name="consent" value="1" required>' .
        '<span>Concordo com o cadastro dos meus dados no programa deste hotel.</span></label>';
    echo '<label class="check"><input type="checkbox" name="email_opt_in" value="1">' .
        '<span>Quero receber mensagens por e-mail.</span></label>';
    echo '<label class="check"><input type="checkbox" name="wa_opt_in" value="1">' .
        '<span>Quero receber mensagens pelo WhatsApp.</span></label>';
    button('Cadastrar cliente');
    formEnd();
    echo '<p>Já cadastrado? Solicite seu link privado ao hotel.</p><p><a href="?page=customer_register">Escolher outro hotel</a></p>';
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}
