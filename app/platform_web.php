<?php
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/controller.php';
require_once __DIR__ . '/integration_docs.php';
require_once __DIR__ . '/public_auth.php';
require_once __DIR__ . '/mysql-archive.php';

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
    $tenant = queryOne($db, 'SELECT * FROM tenants WHERE id=?', [$_SESSION['tenant_id']]);
    if (!$tenant || !tenantDatabaseExists($tenant, $db)) return null;
    $hotelDb = tenantDatabase($tenant);
    return queryOne($hotelDb, 'SELECT id FROM users WHERE id=? AND active=1', [(int) $_SESSION['uid']]) ? $tenant : null;
}

function renderPlatformAuth(PDO $db, string $page, ?array $notice, bool $setupAvailable = false, bool $needsToken = false): void
{
    if ($page === 'login' || $page === 'register') {
        renderPublicAuth($db, $page === 'register' ? 'hotel' : 'login', $notice);
        return;
    }
    $setup = $page === 'platform_setup';
    publicHead('Administração da plataforma');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container m-auth-grid"><section class="m-auth-intro">' .
        '<p class="m-eyebrow">Plataforma</p><h2>Administração da plataforma.</h2><p>' .
        'Use as credenciais do seu ambiente para continuar.' .
        '</p><a href="?page=home">← Voltar à apresentação</a></section><section class="m-auth-card">';
    flashView($notice);
    if ($setup && !$setupAvailable) {
        echo '<h1>Configuração inicial</h1><p>Configure o administrador pelo comando no servidor.</p>';
    } else {
        echo '<h1>' . ($setup ? 'Configurar administrador' : 'Entrar na plataforma') . '</h1>';
        formStart($setup ? 'platform_setup' : 'platform_login', $page);
        if ($setup && $needsToken) field('setup_token', 'Token de configuração', '', 'password', ['required'=>true,'autocomplete'=>'off']);
        if ($setup) field('name', 'Nome do administrador', '', 'text', ['required'=>true,'maxlength'=>120,'autocomplete'=>'name']);
        field('email', 'E-mail', '', 'email', ['required'=>true,'autocomplete'=>'username','maxlength'=>254]);
        field('password', 'Senha', '', 'password', ['required'=>true,'autocomplete'=>$setup ? 'new-password' : 'current-password',
            'minlength'=>$setup ? 12 : null]);
        if ($setup) field('confirm', 'Confirme a senha', '', 'password', ['required'=>true,'autocomplete'=>'new-password','minlength'=>12]);
        button($setup ? 'Criar administrador' : 'Entrar');
        formEnd();
    }
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function beginTenantSession(PDO $platform, array $tenant, int $uid): never
{
    session_regenerate_id(true);
    unset($_SESSION['new_api_key'], $_SESSION['account_choices'], $_SESSION['choice_expires']);
    $_SESSION['uid'] = $uid;
    $_SESSION['tenant_id'] = $tenant['id'];
    $_SESSION['activity'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if (!tenantOperational($platform, $tenant)) platformGo('account_status');
    activateTenant($tenant, $platform);
    go('dashboard');
}

function renderAccountStatus(PDO $platform, array $tenant, ?array $notice): void
{
    $sub = tenantSubscription($platform, $tenant['id']);
    $labels = ['pending_activation'=>'Aguardando aprovação','active'=>'Ativo','suspended'=>'Suspenso','rejected'=>'Não aprovado'];
    publicHead('Status do cadastro');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container"><section class="m-auth-card"><p class="m-eyebrow">Seu cadastro</p>' .
        '<h1>' . e($tenant['name']) . '</h1>';
    flashView($notice);
    echo '<p>Plano escolhido <strong>' . e($sub['plan_title'] ?? 'Indisponível') . '</strong></p><p>Status <strong>' .
        e($labels[$sub['status'] ?? ''] ?? 'Indisponível') . '</strong></p>';
    if (($sub['status'] ?? '') === 'pending_activation') echo '<p>A equipe Multicash precisa aprovar seu cadastro para liberar o painel.</p>';
    if (tenantOperational($platform, $tenant)) {
        echo '<p><a class="m-button m-button-primary" href="?page=dashboard">Abrir painel</a></p>';
    } else {
        echo '<p><a class="m-button m-button-outline" href="?page=account_status">Atualizar status</a></p>';
    }
    formStart('tenant_logout', 'login', null, false, '?page=account_status');
    button('Sair', 'secondary');
    formEnd();
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function renderAccountChoices(): void
{
    publicHead('Escolher acesso');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container"><section class="m-auth-card"><h1>Escolha sua empresa</h1>' .
        '<p>Este acesso antigo está associado a mais de uma empresa.</p>';
    formStart('tenant_choose', 'login', null, false, '?page=account_choices');
    $options = [''=>'Selecione'];
    foreach ($_SESSION['account_choices'] ?? [] as $token => $choice) $options[$token] = $choice['name'];
    selectField('choice', 'Empresa', $options, '', ['required'=>true]);
    button('Continuar');
    formEnd();
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function renderPlatformPanel(PDO $db, array $user, ?array $notice): void
{
    publicHead('Administração da plataforma');
    echo '<body class="public-site">';
    publicHeader();
    $subscriptions = queryRows($db, 'SELECT t.id,t.name,s.status,s.price_cents_snapshot,p.title,a.email FROM tenants t
        JOIN platform_subscriptions s ON s.tenant_id=t.id JOIN platform_plans p ON p.slug=s.plan_slug
        LEFT JOIN platform_accounts a ON a.tenant_id=t.id AND a.user_id=(SELECT MIN(user_id) FROM platform_accounts WHERE tenant_id=t.id)
        ORDER BY (s.status=\'pending_activation\') DESC,t.created_at DESC');
    $counts = array_count_values(array_column($subscriptions, 'status'));
    echo '<main class="m-section m-platform"><div class="m-container"><div class="m-section-heading"><p class="m-eyebrow">Plataforma</p>' .
        '<h1>Administração</h1><p>Olá, ' . e($user['name']) . '.</p></div>';
    flashView($notice);
    actionButton('platform_logout', 'platform', 'Sair da plataforma');
    if ($db instanceof MulticashMysql) {
        $archives = mysqlArchiveTables($db);
        if ($archives) {
            echo '<section class="m-auth-card"><h2>Arquivos da migração</h2><p>' . count($archives) .
                ' tabelas antigas foram preservadas. A exclusão cria e verifica um backup cifrado em storage.</p>';
            formStart('platform_archive_remove', 'platform');
            field('confirmation', 'Digite EXCLUIR para confirmar', '', 'text', ['required'=>true,'autocomplete'=>'off']);
            button('Criar backup e excluir tabelas antigas', 'secondary');
            formEnd();
            echo '</section>';
        }
    }
    echo '<div class="m-platform-stats">';
    foreach (['pending_activation'=>'Aguardando aprovação','active'=>'Ativos','suspended'=>'Suspensos','rejected'=>'Não aprovados'] as $status => $label) {
        echo '<div><span>' . e($label) . '</span><strong>' . (int) ($counts[$status] ?? 0) . '</strong></div>';
    }
    echo '</div>';
    echo '<section class="m-auth-card"><h2>Cadastros e assinaturas</h2><div class="table-wrap"><table><thead><tr>' .
        '<th>Empresa</th><th>E-mail</th><th>Plano solicitado</th><th>Status</th><th>Ações</th></tr></thead><tbody>';
    $labels = ['pending_activation'=>'Aguardando aprovação','active'=>'Ativo','suspended'=>'Suspenso','rejected'=>'Não aprovado'];
    foreach ($subscriptions as $tenant) {
        echo '<tr><td>' . e($tenant['name']) . '</td><td>' . e($tenant['email'] ?? '—') . '</td><td>' . e($tenant['title']) .
            '<br><small>' . ($tenant['price_cents_snapshot'] === null ? 'Sob consulta' : e(brMoney((int) $tenant['price_cents_snapshot'])) . '/mês') .
            '</small></td><td><span class="m-status m-status-' . e($tenant['status']) . '">' . e($labels[$tenant['status']] ?? '') . '</span></td><td><div class="m-platform-actions">';
        $actions = match ($tenant['status']) {
            'pending_activation' => ['approve'=>'Aprovar plano','reject'=>'Recusar'],
            'active' => ['suspend'=>'Suspender'], 'suspended' => ['reactivate'=>'Reativar'],
            'rejected' => ['approve'=>'Aprovar plano'], default => []
        };
        foreach ($actions as $action => $label) {
            formStart('subscription_change', 'platform');
            hiddenField('tenant_id', $tenant['id']);
            hiddenField('decision', $action);
            button($label, $action === 'approve' ? 'primary small' : 'secondary small', ['data-confirm'=>'Confirma esta alteração?']);
            formEnd();
        }
        echo '</div></td></tr>';
    }
    if (!$subscriptions) echo '<tr><td colspan="5">Nenhum cadastro recebido.</td></tr>';
    echo '</tbody></table></div></section>';
    echo '<section class="m-auth-card"><h2>Endereço da plataforma</h2>';
    formStart('platform_settings', 'platform');
    field('public_url', 'URL pública para novos hotéis', queryOne($db, 'SELECT public_url FROM platform_settings WHERE id=1')['public_url'],
        'url', ['placeholder'=>'https://exemplo.com/multicash/']);
    button('Salvar endereço');
    formEnd();
    echo '</section>';
    echo '<section class="m-auth-card"><h2>Planos disponíveis</h2><div class="m-platform-plans">';
    foreach (queryRows($db, 'SELECT * FROM platform_plans WHERE is_public=1 ORDER BY sort_order') as $plan) {
        echo '<div class="m-platform-plan">';
        formStart('platform_plan_save', 'platform');
        hiddenField('plan_slug', $plan['slug']);
        field('title', 'Nome do plano', $plan['title'], 'text', ['required'=>true,'maxlength'=>80]);
        field('description', 'Descrição', $plan['description'], 'text', ['required'=>true,'maxlength'=>240]);
        field('price', 'Preço mensal em reais, vazio para sob consulta',
            $plan['price_cents'] === null ? '' : decimalInput((int) $plan['price_cents']), 'number', ['min'=>0,'step'=>'0.01']);
        checkField('active', 'Disponível para novos cadastros', (bool) $plan['active']);
        button('Salvar plano', 'secondary');
        formEnd();
        echo '</div>';
    }
    echo '</div></section><section class="m-auth-card"><h2>Solicitações comerciais</h2>';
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
            $hotel = tenantDatabase($tenant);
            $user = queryOne($hotel, 'SELECT id FROM users WHERE role=\'admin\' ORDER BY id LIMIT 1');
            flash('Cadastro recebido. A aprovação do plano está pendente.');
            beginTenantSession($db, $tenant, (int) $user['id']);
        }
        if ($action === 'tenant_login') {
            platformRate($db, 'login', $_SERVER['REMOTE_ADDR'] ?? '', 30);
            $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            $matches = matchingTenantAccounts($db, $email, $password, $_SERVER['REMOTE_ADDR'] ?? '');
            if (!$matches) throw new ValidationException('E-mail ou senha incorretos.');
            if (count($matches) === 1) beginTenantSession($db, $matches[0]['tenant'], $matches[0]['user_id']);
            session_regenerate_id(true);
            unset($_SESSION['uid'], $_SESSION['tenant_id'], $_SESSION['activity'], $_SESSION['new_api_key']);
            $_SESSION['account_choices'] = [];
            foreach ($matches as $match) {
                $_SESSION['account_choices'][bin2hex(random_bytes(16))] = ['tenant_id'=>$match['tenant']['id'],
                    'user_id'=>$match['user_id'],'name'=>$match['tenant']['name']];
            }
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $_SESSION['choice_expires'] = time() + 300;
            platformGo('account_choices');
        }
        if ($action === 'tenant_choose') {
            $token = is_string($_POST['choice'] ?? null) ? $_POST['choice'] : '';
            $choice = $_SESSION['account_choices'][$token] ?? null;
            if (!$choice || (int) ($_SESSION['choice_expires'] ?? 0) < time()) throw new ValidationException('Entre novamente.');
            $tenant = queryOne($db, 'SELECT * FROM tenants WHERE id=?', [$choice['tenant_id']]);
            if (!$tenant || !tenantDatabaseExists($tenant, $db)) throw new ValidationException('Acesso indisponível.');
            $hotel = tenantDatabase($tenant);
            if (!queryOne($hotel, 'SELECT id FROM users WHERE id=? AND active=1', [$choice['user_id']])) {
                throw new ValidationException('Acesso indisponível.');
            }
            beginTenantSession($db, $tenant, (int) $choice['user_id']);
        }
        if ($action === 'tenant_logout') {
            unset($_SESSION['uid'], $_SESSION['tenant_id'], $_SESSION['activity'], $_SESSION['new_api_key'],
                $_SESSION['account_choices'], $_SESSION['choice_expires']);
            session_regenerate_id(true);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            platformGo('login');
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
        if ($action === 'platform_archive_remove') {
            if (!$db instanceof MulticashMysql || ($_POST['confirmation'] ?? '') !== 'EXCLUIR') {
                throw new ValidationException('Confirmação inválida.');
            }
            if (function_exists('set_time_limit')) @set_time_limit(0);
            ignore_user_abort(true);
            $directory = multicashEnv('ARCHIVE_DIR') ?: dirname(__DIR__) . '/storage';
            $path = mysqlArchiveRemove($db, $directory, mysqlArchiveKey());
            platformAudit($db, (int) $admin['id'], 'platform_archive_remove', $path ? basename($path) : 'empty');
            flash($path ? 'Backup verificado e tabelas antigas excluídas. Arquivo ' . basename($path) : 'Nenhuma tabela antiga encontrada.');
            platformGo('platform');
        }
        if ($action === 'subscription_change') {
            $id = is_string($_POST['tenant_id'] ?? null) ? $_POST['tenant_id'] : '';
            $decision = is_string($_POST['decision'] ?? null) ? $_POST['decision'] : '';
            changeSubscription($db, $id, $decision, (int) $admin['id']);
            flash('Status da assinatura atualizado.');
        } elseif ($action === 'platform_plan_save') {
            savePlatformPlan($db, $_POST, (int) $admin['id']);
            flash('Plano atualizado.');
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
        error_log('Multicash platform: ' . get_class($e) . ' ' . $e->getMessage());
        flash('Não foi possível concluir a operação. Consulte o log do servidor.', true);
    }
    platformGo($action === 'tenant_choose' ? 'login' : $return);
}

function runPlatform(PDO $db): void
{
    if (($_GET['page'] ?? '') === 'hotel_search') handlePublicHotelSearch($db);
    sessionStart();
    $admin = platformSessionUser($db);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') platformPost($db, $admin);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit; }
    $notice = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
    if ($page === 'integration_docs') {
        renderIntegrationDocs($db);
        return;
    }
    if ($page === 'home') {
        $tenant = sessionTenant($db);
        $operational = $tenant && tenantOperational($db, $tenant);
        renderLanding($notice, (bool) $operational, $operational ? $tenant['slug'] : null, publicPlans($db), $tenant && !$operational);
        return;
    }
    if ($page === 'customer_register') {
        renderPublicAuth($db, 'customer', $notice);
        return;
    }
    if ($page === 'account_status') {
        $tenant = sessionTenant($db);
        if (!$tenant) platformGo('login');
        renderAccountStatus($db, $tenant, $notice);
        return;
    }
    if ($page === 'account_choices') {
        if (empty($_SESSION['account_choices']) || (int) ($_SESSION['choice_expires'] ?? 0) < time()) platformGo('login');
        renderAccountChoices();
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
        renderPlatformAuth($db, $page, $notice, $local || $remote, $remote);
        return;
    }
    if (in_array($page, ['register','login','platform_login'], true)) {
        renderPlatformAuth($db, $page, $notice);
        return;
    }
    $tenant = sessionTenant($db);
    if ($tenant && tenantOperational($db, $tenant)) {
        activateTenant($tenant, $db);
        go(in_array($page, PAGES, true) ? $page : 'dashboard');
    }
    if ($tenant) platformGo('account_status');
    platformGo('login');
}
