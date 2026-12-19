<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/validation.php';

function customerRegistrationPath(string $slug): string
{
    return '?' . http_build_query(['tenant'=>$slug, 'page'=>'customer_register'], '', '&', PHP_QUERY_RFC3986);
}

function publicCustomerHotels(PDO $platform): array
{
    return queryRows($platform, "SELECT t.slug,t.name FROM tenants t
        JOIN platform_subscriptions s ON s.tenant_id=t.id
        WHERE t.status='active' AND s.status='active' ORDER BY t.name,t.slug");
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
    echo '<h1>Cadastro de cliente</h1><p>Selecione o hotel cujo programa você deseja participar.</p>';
    $hotels = publicCustomerHotels($platform);
    if ($hotels) {
        $options = [''=>'Selecione o hotel'];
        foreach ($hotels as $hotel) $options[$hotel['slug']] = $hotel['name'];
        echo '<form method="get" class="form"><input type="hidden" name="page" value="customer_register">';
        selectField('tenant', 'Hotel', $options, '', ['required'=>true]);
        button('Continuar');
        formEnd();
    } else {
        echo '<p>Nenhum hotel está disponível para cadastro no momento.</p>';
    }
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
