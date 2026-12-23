<?php
declare(strict_types=1);

require_once __DIR__ . '/views.php';
require_once __DIR__ . '/customer_registration.php';
require_once __DIR__ . '/integration_tokens.php';

const PAGES = ['dashboard','customers','customer','checkout','redeem','transactions','stays','program','rules',
    'rule','categories','notifications','notice','channels','outbox','surveys','draws','draw','campaigns','campaign',
    'reports','integrations','users','audit','account','portal','rewards','reward','reward_redeem','vouchers',
    'reservations','reservation','reviews','review','survey_settings','credit','customer_lookup','whatsapp_connect'];
const ADMIN_PAGES = ['program','rules','rule','categories','notifications','notice','channels','outbox','draws','draw',
    'campaigns','campaign','integrations','users','audit','reward','review','survey_settings','credit','whatsapp_connect'];

function sessionStart(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $sessionPath = multicashEnv('SESSION_PATH') ?: dirname(__DIR__) . '/storage/sessions';
    if (!is_dir($sessionPath) && !@mkdir($sessionPath, 0700, true) && !is_dir($sessionPath)) {
        throw new RuntimeException('Diret�rio de sess�es indispon�vel.');
    }
    session_save_path($sessionPath);
    session_name('cashplus_session');
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
    session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function go(string $page, ?int $id = null, array $extra = []): never
{
    $query = ['page' => $page];
    if ($id !== null) {
        $query['id'] = $id;
    }
    header('Location: ' . tenantQuery($query + $extra), true, 303);
    exit;
}

function flash(string $text, bool $error = false): void
{
    $_SESSION['flash'] = ['text' => $text, 'error' => $error];
}

function csrfCheck(): void
{
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(403);
        exit('Sess�o inv�lida. Recarregue a p�gina.');
    }
}

function optionalId(mixed $value): ?int
{
    return $value === null || $value === '' ? null : inputInt($value, 1, PHP_INT_MAX);
}

function handlePost(PDO $db, ?array $user, bool $initialized): never
{
    csrfCheck();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'demo_request') {
        try {
            if ((int) ($_SESSION['commercial_sent'] ?? 0) > time() - 60) {
                throw new ValidationException('Aguarde um minuto antes de enviar outra solicita��o.');
            }
            saveCommercialRequest($db, $_POST);
            $_SESSION['commercial_sent'] = time();
            unset($_SESSION['commercial_old']);
            flash('Solicita��o recebida. A equipe comercial poder� entrar em contato.');
        } catch (ValidationException $e) {
            foreach (['name' => 120, 'hotel' => 160, 'email' => 254, 'phone' => 30] as $key => $max) {
                $_SESSION['commercial_old'][$key] = is_string($_POST[$key] ?? null) ? mb_substr($_POST[$key], 0, $max) : '';
            }
            flash($e->getMessage(), true);
        } catch (Throwable $e) {
            error_log('Multicash commercial: ' . get_class($e));
            flash('N�o foi poss�vel registrar a solicita��o. Tente novamente.', true);
        }
        header('Location: ?page=home#contato', true, 303);
        exit;
    }
    $return = is_string($_POST['_return'] ?? null) ? $_POST['_return'] : 'dashboard';
    $return = in_array($return, PAGES, true) ? $return : 'dashboard';
    $id = null;
    try {
        $id = optionalId($_POST['id'] ?? null);
        if ($action === 'setup' && !$initialized) {
            if (!localSetupAllowed($_SERVER) &&
                !validRemoteSetup($_SERVER, $_POST['setup_token'] ?? null)) {
                throw new ValidationException('Configura��o inicial indispon�vel ou token inv�lido.');
            }
            if (($_POST['password'] ?? '') !== ($_POST['confirm'] ?? '')) {
                throw new ValidationException('As senhas n�o coincidem.');
            }
            $uid = createManagedUser(platformDatabase(), $db, TenantContext::get(), $_POST, null, true);
            if (isset($_POST['setup_token'])) @unlink(dirname(__DIR__) . '/storage/setup-token.sha256');
            session_regenerate_id(true);
            unset($_SESSION['new_api_key']);
            $_SESSION['uid'] = $uid;
            $_SESSION['tenant_id'] = TenantContext::get()['id'] ?? null;
            $_SESSION['activity'] = time();
            flash('Administrador criado.');
            go('dashboard');
        }
        if ($action === 'login' && $initialized) {
            $email = inputText($_POST['email'] ?? '', 254);
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $account = authenticate($db, $email, $password, $_SERVER['REMOTE_ADDR'] ?? '');
            if (!$account) {
                throw new ValidationException('E-mail ou senha incorretos.');
            }
            session_regenerate_id(true);
            unset($_SESSION['new_api_key']);
            $_SESSION['uid'] = (int) $account['id'];
            $_SESSION['tenant_id'] = TenantContext::get()['id'] ?? null;
            $_SESSION['activity'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            go('dashboard');
        }
        if ($action === 'survey') {
            $token = inputText($_POST['portal_token'] ?? '', 64);
            $customer = queryOne($db, 'SELECT id FROM customers WHERE portal_token=?', [$token]);
            if (!$customer) {
                throw new ValidationException('Portal indispon�vel.');
            }
            (new Loyalty($db))->survey((int) $customer['id'], inputInt($_POST['stay_id'] ?? '', 1, PHP_INT_MAX),
                inputInt($_POST['score'] ?? '', 0, 10), inputText($_POST['comment'] ?? '', 1000, false));
            flash('Obrigado pela sua avalia��o.');
            header('Location: ' . tenantQuery(['portal' => $token]), true, 303);
            exit;
        }
        if (!$user) {
            throw new ValidationException('Entre para continuar.');
        }
        $uid = (int) $user['id'];
        if ($action === 'logout') {
            unset($_SESSION['uid'], $_SESSION['tenant_id'], $_SESSION['activity'], $_SESSION['new_api_key']);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            header('Location: ?page=login', true, 303);
            exit;
        }
        $adminActions = ['settings','category','rule','toggle','channels','notice','meta_submit','meta_sync',
        'api_rotate','api_revoke','integration_token_create','integration_token_revoke','integration_token_reveal','draw','campaign','user','reverse','retry','reward_save','voucher_cancel','stay_cancel',
            'review_save','review_import','survey_settings_save','manual_credit','meta_connect_settings','meta_connect_complete'];
        if (in_array($action, $adminActions, true) && $user['role'] !== 'admin') {
            http_response_code(403);
            exit('Acesso negado.');
        }
        $service = new Loyalty($db, $uid);
        switch ($action) {
            case 'reservation_save':
                saveReservation($db, $_POST, $uid);
                flash('Reserva sincronizada.');
                go('reservations');
            case 'review_save':
                saveReview($db, $_POST, $uid);
                flash('Avalia��o gravada e analisada.');
                go('reviews');
            case 'review_import':
                $file = $_FILES['csv'] ?? null;
                if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 1048576 || !is_uploaded_file($file['tmp_name'])) {
                    throw new ValidationException('Envie um CSV v�lido de at� 1 MB.');
                }
                $stream = fopen($file['tmp_name'], 'rb');
                if (!$stream) throw new ValidationException('N�o foi poss�vel ler o CSV.');
                try {
                    $count = importReviews($db, $stream, $uid);
                } finally {
                    fclose($stream);
                }
                flash($count . ' avalia��es importadas.');
                go('reviews');
            case 'customer':
                cpfNumber(inputText($_POST['cpf'] ?? '', 20));
                customerSex($_POST['sex'] ?? '');
                $saved = $service->saveCustomer($_POST, $id);
                flash('Cliente salvo.');
                go('customer', $saved);
            case 'portal_rotate':
                if ($user['role'] !== 'admin' || $id === null) {
                    http_response_code(403);
                    exit('Acesso negado.');
                }
                if (!executeSql($db, 'UPDATE customers SET portal_token=? WHERE id=?', [bin2hex(random_bytes(32)),$id])) {
                    throw new ValidationException('Cliente n�o encontrado.');
                }
                auditEvent($db, $uid, 'portal.rotate', ['id' => $id]);
                flash('Link do portal renovado.');
                go('customer', $id);
            case 'checkout':
                $stay = $service->checkout(inputInt($_POST['customer_id'] ?? '', 1, PHP_INT_MAX),
                    inputText($_POST['stay_id'] ?? '', 120), decimalScaled($_POST['total'] ?? '', 999999999, false),
                    inputText($_POST['stay_type'] ?? '', 80), validDay($_POST['checkout_date'] ?? ''),
                    optionalId($_POST['campaign_id'] ?? null));
                flash('Checkout registrado. Cashback de ' . brMoney((int) $stay['credit_cents']) . '.');
                go('stays');
            case 'manual_credit':
                $service->manualCredit(resolveCustomerLookup($db, $_POST['customer_lookup'] ?? ''),
                    decimalScaled($_POST['cashback'] ?? '', 999999999, false), inputText($_POST['reason'] ?? '', 120),
                    'manual:' . inputText($_POST['request_key'] ?? '', 64));
                flash('Cashback creditado.');
                go('transactions');
            case 'redeem':
                $service->redeem(resolveCustomerLookup($db, $_POST['customer_lookup'] ?? ''),
                    decimalScaled($_POST['cashback'] ?? '', 999999999, false), null,
                    'Balc�o', 'web:' . inputText($_POST['request_key'] ?? '', 64));
                flash('Resgate registrado.');
                go('transactions');
            case 'reverse':
                $service->reverse(inputInt($id ?? '', 1, PHP_INT_MAX));
                flash('Estorno registrado.');
                go('transactions');
            case 'stay_cancel':
                $service->cancelStay(inputInt($id ?? '', 1, PHP_INT_MAX));
                flash('Estadia cancelada e benef�cios estornados.');
                go('stays');
            case 'reward_save':
                savePointReward($db, $_POST, $uid, $id);
                flash('Pr�mio salvo.');
                go('rewards');
            case 'reward_redeem':
                $voucher = redeemPointReward($db, inputInt($_POST['customer_id'] ?? '', 1, PHP_INT_MAX),
                    inputInt($_POST['reward_id'] ?? '', 1, PHP_INT_MAX), inputText($_POST['request_key'] ?? '', 100), $uid);
                flash('Voucher emitido. C�digo ' . $voucher['code']);
                go('vouchers');
            case 'voucher_use':
            case 'voucher_cancel':
                changeVoucher($db, inputText($_POST['code'] ?? '', 48), $action === 'voucher_cancel', $uid);
                flash($action === 'voucher_cancel' ? 'Voucher cancelado.' : 'Voucher utilizado.');
                go('vouchers');
            case 'settings':
                saveSettings($db, $_POST, $uid);
                flash('Regras salvas.');
                go('program');
            case 'category':
                saveCategory($db, $_POST, $uid);
                flash('Categoria criada.');
                go('categories');
            case 'rule':
                saveRule($db, $_POST, $uid, $id);
                flash('Regra salva.');
                go('rules');
            case 'toggle':
                toggleRecord($db, inputText($_POST['table'] ?? '', 30), inputInt($id ?? '', 1, PHP_INT_MAX), $uid);
                flash('Status atualizado.');
                go($return);
            case 'meta_connect_settings':
                saveMetaConnectSettings($db, $_POST, $uid);
                flash('Configura��o de conex�o salva.');
                go('whatsapp_connect');
            case 'meta_connect_complete':
                completeMetaConnection($db, $_POST, $uid);
                flash('Conta WhatsApp conectada. Configure os modelos em Notifica��es.');
                go('whatsapp_connect');
            case 'survey_settings_save':
                saveSurveySettings($db, $_POST, $uid);
                flash('Pesquisa atualizada.');
                go('survey_settings');
            case 'channels':
                saveChannels($db, $_POST, $uid);
                flash('Canais configurados.');
                go('channels');
            case 'notice':
                saveNotice($db, $_POST, $uid);
                flash('Notifica��o salva.');
                go('notice', null, ['event' => inputText($_POST['event'] ?? '', 40), 'channel' => inputText($_POST['channel'] ?? '', 20)]);
            case 'meta_submit':
            case 'meta_sync':
                $event = inputText($_POST['event'] ?? '', 40);
                manageMetaTemplate($db, $event, $action === 'meta_submit', $uid);
                flash($action === 'meta_submit' ? 'Modelo enviado � Meta.' : 'Status sincronizado.');
                go('notice', null, ['event' => $event, 'channel' => 'whatsapp']);
            case 'draw':
                if (!isset($_POST['confirm_draw'])) {
                    throw new ValidationException('Confirme a execu��o do sorteio.');
                }
                $draw = $service->draw(inputText($_POST['title'] ?? '', 120), validDay($_POST['start'] ?? ''),
                    validDay($_POST['end'] ?? ''), inputInt($_POST['count'] ?? '', 1, 100), optionalId($_POST['category_id'] ?? null));
                flash('Sorteio realizado e notifica��es encaminhadas � fila.');
                go('draws', $draw);
            case 'campaign':
                saveCampaign($db, $_POST, $uid, $id);
                flash('Campanha salva.');
                go('campaigns');
            case 'api_rotate':
            case 'api_revoke':
                $key = rotateManagedApiKey(platformDatabase(), $db, TenantContext::get(), $uid, $action === 'api_revoke');
                if ($key !== null) {
                    $_SESSION['new_api_key'] = $key;
                }
                flash($key === null ? 'Chave revogada.' : 'Nova chave criada. Copie agora.');
                go('integrations');
            case 'integration_token_create':
                $tenant = TenantContext::get();
                $platform = platformDatabase();
                $token = createIntegrationToken($platform, $tenant['id'], $_POST['token_name'] ?? '', $_POST['scopes'] ?? [], $uid);
                $record = queryOne($platform, 'SELECT id FROM platform_integration_tokens WHERE token_hash=? AND tenant_id=?',
                    [hash('sha256', $token),$tenant['id']]);
                if ($record) queueIntegrationTokenReveal($tenant['id'], $uid, $record['id']);
                flash('Token criado.');
                go('integrations');
            case 'integration_token_reveal':
                $tenant = TenantContext::get();
                $platform = platformDatabase();
                $record = integrationTokenRecord($platform, $tenant['id'], $_POST['token_id'] ?? null);
                auditEvent($db, $uid, 'integration.token_reveal', ['token_id'=>$record['id']]);
                if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
                    $token = revealIntegrationToken($platform, $tenant['id'], $record['id']);
                    header('Content-Type: application/json; charset=utf-8');
                    header('Cache-Control: no-store');
                    echo json_encode(['id'=>$record['id'],'token'=>$token], JSON_THROW_ON_ERROR);
                    exit;
                }
                queueIntegrationTokenReveal($tenant['id'], $uid, $record['id']);
                go('integrations');
            case 'integration_token_revoke':
                revokeIntegrationToken(platformDatabase(), TenantContext::get()['id'], $_POST['token_id'] ?? '');
                flash('Token revogado.');
                go('integrations');
            case 'user':
                createManagedUser(platformDatabase(), $db, TenantContext::get(), $_POST, $uid);
                flash('Usu�rio criado.');
                go('users');
            case 'password':
                $current = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
                if (!password_verify($current, $user['password_hash']) || ($_POST['password'] ?? '') !== ($_POST['confirm'] ?? '')) {
                    throw new ValidationException('Senha atual incorreta ou confirma��o diferente.');
                }
                $hash = password_hash(passwordValue($_POST['password'] ?? ''), PASSWORD_DEFAULT);
                executeSql($db, 'UPDATE users SET password_hash=? WHERE id=?', [$hash,$uid]);
                auditEvent($db, $uid, 'user.password');
                session_regenerate_id(true);
                flash('Senha alterada.');
                go('account');
            case 'retry':
                if (!executeSql($db, "UPDATE outbox SET status='pending',attempts=0,available_at=?,last_error=NULL
                    WHERE id=? AND status='failed' AND recipient!=''", [utcNow(),inputInt($id ?? '', 1, PHP_INT_MAX)])) {
                    throw new ValidationException('Mensagem indispon�vel para nova tentativa.');
                }
                auditEvent($db, $uid, 'outbox.retry', ['id' => $id]);
                flash('Mensagem recolocada na fila.');
                go('outbox');
            default:
                throw new ValidationException('A��o inv�lida.');
        }
    } catch (ValidationException $e) {
        flash($e->getMessage(), true);
    } catch (Throwable $e) {
        error_log('Multicash action: ' . get_class($e) . ' ' . $e->getMessage());
        flash('N�o foi poss�vel concluir a opera��o. Consulte o log do servidor.', true);
    }
    if ($action === 'survey' && isset($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
        header('Location: ' . tenantQuery(['portal' => $token]), true, 303);
        exit;
    }
    if ($action === 'setup' || $action === 'login') {
        go('login');
    }
    $extra = [];
    if ($return === 'notice') {
        foreach (['event','channel'] as $field) {
            if (is_string($_POST[$field] ?? null)) {
                $extra[$field] = $_POST[$field];
            }
        }
    }
    go($return, $id, $extra);
}

function runWeb(PDO $db): void
{
    sessionStart();
    if (($_GET['page'] ?? '') === 'customer_register' && ($tenant = TenantContext::get())) {
        runCustomerRegistration($db, $tenant);
        return;
    }
    $initialized = (bool) queryOne($db, 'SELECT id FROM users LIMIT 1');
    $user = null;
    if (isset($_SESSION['uid']) && ($_SESSION['tenant_id'] ?? null) === (TenantContext::get()['id'] ?? null) &&
        (int) ($_SESSION['activity'] ?? 0) > time() - 7200) {
        $user = queryOne($db, 'SELECT * FROM users WHERE id=? AND active=1', [(int) $_SESSION['uid']]);
        if ($user) {
            $_SESSION['activity'] = time();
        }
    }
    if (!$user) {
        unset($_SESSION['uid'], $_SESSION['tenant_id'], $_SESSION['activity'], $_SESSION['new_api_key']);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['action'] ?? '') === 'demo_request') {
            http_response_code(400);
            exit('Use a p�gina p�blica para solicitar uma demonstra��o.');
        }
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $feature = tenantFeatureFor($action);
        if ($feature && !tenantAllows($feature)) { http_response_code(403); exit('Recurso indispon�vel no plano.'); }
        if (!tenantAllows('advanced') && (($action === 'settings' &&
            ((float) ($_POST['points_per_real'] ?? 0) > 0 || (float) ($_POST['referral'] ?? 0) > 0)) ||
            ($action === 'checkout' && !empty($_POST['campaign_id'])) ||
            ($action === 'customer' && !empty($_POST['referred_by'])))) {
            http_response_code(403); exit('Recurso indispon�vel no plano.');
        }
        handlePost($db, $user, $initialized);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        exit;
    }
    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $settings = queryOne($db, 'SELECT * FROM settings WHERE id=1');
    if (isset($_GET['portal'])) {
        $token = is_string($_GET['portal']) ? $_GET['portal'] : '';
        $customer = preg_match('/^[a-f0-9]{64}$/D', $token) ? queryOne($db, 'SELECT * FROM customers WHERE portal_token=?', [$token]) : null;
        if (!$customer) {
            http_response_code(404);
            renderAuth($settings, $notice, false, false, 'Portal indispon�vel.');
            return;
        }
        renderPortal($db, $settings, $customer, $notice);
        return;
    }
    $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
    $feature = tenantFeatureFor($page);
    if ($feature && !tenantAllows($feature)) { http_response_code(403); exit('Recurso indispon�vel no plano.'); }
    if ($page === 'home') {
        renderLanding($notice, $user !== null, TenantContext::get()['slug'] ?? null);
        return;
    }
    if (!$user) {
        if ($page === 'customer_lookup') {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"error":"Autentica��o necess�ria."}';
            return;
        }
        if ($page !== 'login') go('login');
        $local = localSetupAllowed($_SERVER);
        $remoteSetup = !$local && remoteSetupAvailable($_SERVER);
        renderAuth($settings, $notice, !$initialized, $local || $remoteSetup, null, $remoteSetup);
        return;
    }
    if ($page === 'login') {
        go('dashboard');
    }
    if ($page === 'customer_lookup') {
        header('Content-Type: application/json; charset=utf-8');
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); echo '{}'; return; }
        try {
            $term = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
            echo json_encode(customerLookupRows($db, $term), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (ValidationException $e) {
            http_response_code(400);
            echo '{"error":"Busca inv�lida."}';
        }
        return;
    }
    if (!in_array($page, PAGES, true)) {
        http_response_code(404);
        $page = 'dashboard';
    }
    if (in_array($page, ADMIN_PAGES, true) && $user['role'] !== 'admin') {
        http_response_code(403);
        exit('Acesso negado.');
    }
    if (isset($_GET['export'])) {
        if ($user['role'] !== 'admin') {
            http_response_code(403);
            exit('Acesso negado.');
        }
        exportCsv($db, is_string($_GET['export']) ? $_GET['export'] : '');
    }
    if (array_key_exists('customer', $_GET)) {
        publicQueryId('customer', 'customer');
    }
    $idResource = PublicIds::resource($page);
    if ($idResource !== null && array_key_exists('id', $_GET)) {
        publicQueryId($idResource, 'id');
    }
    renderPage($db, $settings, $user, $page, $notice);
}

