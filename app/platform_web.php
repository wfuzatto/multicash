<?php
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/controller.php';

function platformGo(string $page): never
{
    header('Location: ?page=' . rawurlencode($page), true, 303);
    exit;
}

function platformSessionUser(PDO $db): ?array
{
    if (!isset($_SESSION['platform_uid']) || (int) ($_SESSION['platform_activity'] ?? 0) <= time() - 7200) {
        unset($_SESSION['platform_uid'], $_SESSION['platform_activity']);
        return null;
    }
    $user = queryOne($db, 'SELECT id,name,email FROM platform_users WHERE id=?', [(int) $_SESSION['platform_uid']]);
    if ($user) $_SESSION['platform_activity'] = time();
    else unset($_SESSION['platform_uid'], $_SESSION['platform_activity']);
    return $user;
}

function sessionTenant(PDO $db): ?array
{
    if (!isset($_SESSION['uid'], $_SESSION['tenant_id']) || (int) ($_SESSION['activity'] ?? 0) <= time() - 7200) return null;
    $tenant = queryOne($db, "SELECT * FROM tenants WHERE id=? AND status='active'", [$_SESSION['tenant_id']]);
    if (!$tenant || !is_file(tenantDatabasePath($tenant))) return null;
    $previous = TenantContext::get();
    try {
        $hotelDb = activateTenant($tenant);
        return queryOne($hotelDb, 'SELECT id FROM users WHERE id=? AND active=1', [(int) $_SESSION['uid']]) ? $tenant : null;
    } finally {
        TenantContext::set($previous);
    }
}

function renderPlatformAuth(string $page, ?array $notice, bool $setupAvailable = false, bool $needsToken = false, bool $offerSetup = false): void
{
    $register = $page === 'register';
    $platform = in_array($page, ['platform_login','platform_setup'], true);
    $setup = $page === 'platform_setup';
    publicHead($register ? 'Cadastrar hotel' : ($platform ? 'Administração da plataforma' : 'Entrar'));
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container m-auth-grid"><section class="m-auth-intro">' .
        '<p class="m-eyebrow">' . ($platform ? 'Plataforma' : 'Cashplus para hotéis') . '</p><h2>' .
        ($register ? 'Crie o programa do seu hotel.' : ($platform ? 'Administração da plataforma.' : 'Acesse o painel do seu hotel.')) .
        '</h2><p>' . ($register ? 'Cada hotel recebe um ambiente próprio para clientes, regras e integrações.' :
        'Use as credenciais do seu ambiente para continuar.') .
        '</p><a href="?page=home">← Voltar à apresentação</a></section><section class="m-auth-card">';
    flashView($notice);
    if ($setup && !$setupAvailable) {
        echo '<h1>Configuração inicial</h1><p>Configure o administrador pelo comando no servidor.</p>';
    } else {
        echo '<h1>' . ($register ? 'Cadastrar hotel' : ($setup ? 'Configurar administrador' :
            ($platform ? 'Entrar na plataforma' : 'Entrar no painel'))) . '</h1>';
        formStart($register ? 'tenant_register' : ($setup ? 'platform_setup' : ($platform ? 'platform_login' : 'tenant_login')), $page);
        if ($setup && $needsToken) field('setup_token', 'Token de configuração', '', 'password', ['required'=>true,'autocomplete'=>'off']);
        if ($register) field('hotel', 'Nome do hotel', '', 'text', ['required'=>true,'maxlength'=>100,'autocomplete'=>'organization']);
        if ($register || $setup) field('name', 'Nome do administrador', '', 'text', ['required'=>true,'maxlength'=>120,'autocomplete'=>'name']);
        if (!$register && !$platform) field('slug', 'Código do hotel', '', 'text',
            ['required'=>true,'maxlength'=>40,'autocomplete'=>'organization','placeholder'=>'Ex. hotel-mantiqueira']);
        field('email', 'E-mail', '', 'email', ['required'=>true,'autocomplete'=>'username','maxlength'=>254]);
        field('password', 'Senha', '', 'password', ['required'=>true,'autocomplete'=>($register || $setup) ? 'new-password' : 'current-password',
            'minlength'=>($register || $setup) ? 12 : null]);
        if ($register || $setup) field('confirm', 'Confirme a senha', '', 'password', ['required'=>true,'autocomplete'=>'new-password','minlength'=>12]);
        button($register ? 'Criar ambiente' : ($setup ? 'Criar administrador' : 'Entrar'));
        formEnd();
        if ($register) echo '<p>Já tem acesso? <a href="?page=login">Entrar</a></p>';
        elseif (!$platform) echo '<p>Seu hotel ainda não tem acesso? <a href="?page=register">Cadastrar hotel</a></p>';
        elseif ($offerSetup) echo '<p><a href="?page=platform_setup">Configuração inicial da plataforma</a></p>';
    }
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function renderPlatformPanel(PDO $db, array $user, ?array $notice): void
{
    publicHead('Administração da plataforma');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-section"><div class="m-container"><div class="m-section-heading"><p class="m-eyebrow">Plataforma</p>' .
        '<h1>Administração</h1><p>Olá, ' . e($user['name']) . '.</p></div>';
    flashView($notice);
    actionButton('platform_logout', 'platform', 'Sair da plataforma');
    echo '<section class="m-auth-card"><h2>Endereço da plataforma</h2>';
    formStart('platform_settings', 'platform');
    field('public_url', 'URL pública para novos hotéis', queryOne($db, 'SELECT public_url FROM platform_settings WHERE id=1')['public_url'],
        'url', ['placeholder'=>'https://exemplo.com/cashplus/']);
    button('Salvar endereço');
    formEnd();
    echo '</section>';
    echo '<section class="m-auth-card"><h2>Hotéis</h2><div class="table-wrap"><table><thead><tr><th>Hotel</th><th>Código</th><th>Status</th><th>Ação</th></tr></thead><tbody>';
    foreach (queryRows($db, 'SELECT * FROM tenants ORDER BY created_at DESC') as $tenant) {
        echo '<tr><td>' . e($tenant['name']) . '</td><td>' . e($tenant['slug']) . '</td><td>' .
            ($tenant['status'] === 'active' ? 'Ativo' : 'Suspenso') . '</td><td>';
        formStart('tenant_status', 'platform');
        hiddenField('tenant_id', $tenant['id']);
        button($tenant['status'] === 'active' ? 'Suspender' : 'Reativar', 'secondary small', ['data-confirm'=>'Confirma a alteração?']);
        formEnd();
        echo '</td></tr>';
    }
    echo '</tbody></table></div></section><section class="m-auth-card"><h2>Solicitações comerciais</h2>';
    foreach (queryRows($db, 'SELECT * FROM commercial_requests ORDER BY created_at DESC') as $request) {
        echo '<p><strong>' . e($request['hotel']) . '</strong> · ' . e($request['name']) . ' · ' . e($request['email']) .
            ' · ' . e($request['phone']) . ' · ' . ($request['status'] === 'new' ? 'Novo' : 'Contatado') . '</p>';
        if ($request['status'] === 'new') actionButton('platform_contacted', 'platform', 'Marcar como contatado', (int) $request['id']);
        actionButton('platform_delete', 'platform', 'Excluir', (int) $request['id'], [], true);
    }
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function platformPost(PDO $db, ?array $admin): never
{
    csrfCheck();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($action === 'demo_request') {
        try {
            platformRate($db, 'demo', $_SERVER['REMOTE_ADDR'] ?? '', 20);
        } catch (ValidationException $e) {
            flash($e->getMessage(), true);
            header('Location: ?page=home#contato', true, 303);
            exit;
        }
        handlePost($db, null, true);
    }
    $return = match ($action) {
        'tenant_register' => 'register', 'tenant_login' => 'login',
        'platform_setup' => 'platform_setup', 'platform_login' => 'platform_login',
        default => 'platform'
    };
    try {
        if ($action === 'tenant_register') {
            platformRate($db, 'register', $_SERVER['REMOTE_ADDR'] ?? '', 5);
            $tenant = provisionTenant($db, $_POST);
            $hotel = activateTenant($tenant);
            $user = queryOne($hotel, 'SELECT id FROM users WHERE role=\'admin\' ORDER BY id LIMIT 1');
            session_regenerate_id(true);
            unset($_SESSION['new_api_key']);
            $_SESSION['uid'] = (int) $user['id'];
            $_SESSION['tenant_id'] = $tenant['id'];
            $_SESSION['activity'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            flash('Hotel criado. Seu código de acesso é ' . $tenant['slug'] . '.');
            go('dashboard');
        }
        if ($action === 'tenant_login') {
            platformRate($db, 'login', $_SERVER['REMOTE_ADDR'] ?? '', 30);
            $slug = is_string($_POST['slug'] ?? null) ? strtolower(trim($_POST['slug'])) : '';
            $tenant = platformTenant($db, $slug);
            if (!$tenant || $tenant['status'] !== 'active' || !is_file(tenantDatabasePath($tenant))) {
                throw new ValidationException('Código, e-mail ou senha incorretos.');
            }
            $hotel = activateTenant($tenant);
            $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $user = authenticate($hotel, $email, $password, $_SERVER['REMOTE_ADDR'] ?? '');
            if (!$user) throw new ValidationException('Código, e-mail ou senha incorretos.');
            session_regenerate_id(true);
            unset($_SESSION['new_api_key']);
            $_SESSION['uid'] = (int) $user['id'];
            $_SESSION['tenant_id'] = $tenant['id'];
            $_SESSION['activity'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            go('dashboard');
        }
        if ($action === 'platform_setup') {
            if (!localSetupAllowed($_SERVER) && !validRemoteSetup($_SERVER, $_POST['setup_token'] ?? null)) {
                throw new ValidationException('Configuração inicial indisponível ou token inválido.');
            }
            if (($_POST['password'] ?? null) !== ($_POST['confirm'] ?? null)) throw new ValidationException('As senhas não coincidem.');
            $id = createPlatformUser($db, $_POST);
            if (isset($_POST['setup_token'])) @unlink(dirname(__DIR__) . '/storage/setup-token.sha256');
            session_regenerate_id(true);
            $_SESSION['platform_uid'] = $id;
            $_SESSION['platform_activity'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            platformGo('platform');
        }
        if ($action === 'platform_login') {
            platformRate($db, 'platform_login', $_SERVER['REMOTE_ADDR'] ?? '', 10);
            $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $user = queryOne($db, 'SELECT * FROM platform_users WHERE email=?', [$email]);
            if (!$user || !password_verify($password, $user['password_hash'])) throw new ValidationException('E-mail ou senha incorretos.');
            session_regenerate_id(true);
            $_SESSION['platform_uid'] = (int) $user['id'];
            $_SESSION['platform_activity'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            platformGo('platform');
        }
        if (!$admin) {
            http_response_code(403);
            exit('Acesso negado.');
        }
        if ($action === 'platform_logout') {
            unset($_SESSION['platform_uid'], $_SESSION['platform_activity']);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            platformGo('platform_login');
        }
        if ($action === 'tenant_status') {
            $id = is_string($_POST['tenant_id'] ?? null) ? $_POST['tenant_id'] : '';
            atomic($db, function () use ($db,$id,$admin): void {
                $tenant = queryOne($db, 'SELECT * FROM tenants WHERE id=?', [$id]);
                if (!$tenant) throw new ValidationException('Hotel não encontrado.');
                executeSql($db, 'UPDATE tenants SET status=? WHERE id=?', [$tenant['status'] === 'active' ? 'suspended' : 'active',$id]);
                platformAudit($db, (int) $admin['id'], 'tenant.status', $tenant['slug']);
            });
            flash('Status do hotel atualizado.');
        } elseif ($action === 'platform_settings') {
            $url = validatedPublicUrl(inputText($_POST['public_url'] ?? '', 500));
            atomic($db, function () use ($db,$url,$admin): void {
                executeSql($db, 'UPDATE platform_settings SET public_url=? WHERE id=1', [$url]);
                platformAudit($db, (int) $admin['id'], 'platform.url', 'public_url');
            });
            flash('Endereço atualizado para novos hotéis.');
        } elseif ($action === 'platform_contacted' || $action === 'platform_delete') {
            $id = inputInt($_POST['id'] ?? '', 1, PHP_INT_MAX);
            atomic($db, function () use ($db,$id,$action,$admin): void {
                $count = $action === 'platform_delete' ? executeSql($db, 'DELETE FROM commercial_requests WHERE id=?', [$id]) :
                    executeSql($db, "UPDATE commercial_requests SET status='contacted',contacted_at=? WHERE id=? AND status='new'", [utcNow(),$id]);
                if (!$count) throw new ValidationException('Solicitação indisponível.');
                platformAudit($db, (int) $admin['id'], $action, (string) $id);
            });
            flash('Solicitação atualizada.');
        } else {
            throw new ValidationException('Ação inválida.');
        }
    } catch (ValidationException $e) {
        flash($e->getMessage(), true);
    } catch (Throwable $e) {
        error_log('Cashplus platform: ' . get_class($e) . ' ' . $e->getMessage());
        flash('Não foi possível concluir a operação. Consulte o log do servidor.', true);
    }
    platformGo($return);
}

function runPlatform(PDO $db): void
{
    sessionStart();
    $admin = platformSessionUser($db);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') platformPost($db, $admin);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
    if ($page === 'home') {
        $tenant = sessionTenant($db);
        renderLanding($notice, $tenant !== null, $tenant['slug'] ?? null);
        return;
    }
    if ($page === 'platform') {
        if (!$admin) platformGo('platform_login');
        renderPlatformPanel($db, $admin, $notice);
        return;
    }
    if ($page === 'platform_setup') {
        if (queryOne($db, 'SELECT id FROM platform_users LIMIT 1')) platformGo('platform_login');
        $local = localSetupAllowed($_SERVER);
        $remote = !$local && remoteSetupAvailable($_SERVER);
        renderPlatformAuth($page, $notice, $local || $remote, $remote);
        return;
    }
    if (in_array($page, ['register','login','platform_login'], true)) {
        $offerSetup = $page === 'platform_login' && !queryOne($db, 'SELECT id FROM platform_users LIMIT 1');
        renderPlatformAuth($page, $notice, false, false, $offerSetup);
        return;
    }
    $tenant = sessionTenant($db);
    if ($tenant) {
        TenantContext::set($tenant);
        go(in_array($page, PAGES, true) ? $page : 'dashboard');
    }
    platformGo('login');
}
