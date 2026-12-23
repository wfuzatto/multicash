<?php
declare(strict_types=1);

require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/management.php';
require_once __DIR__ . '/engagement_pages.php';
require_once __DIR__ . '/commercial.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function linkTo(string $page, ?int $id = null, array $extra = []): string
{
    return tenantQuery(['page' => $page] + ($id === null ? [] : ['id' => $id]) + $extra);
}

function localDate(?string $utc, bool $time = true): string
{
    if (!$utc) {
        return '—';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format($time ? 'd/m/Y H:i' : 'd/m/Y');
    } catch (Throwable $e) {
        return '—';
    }
}

function dayDisplay(string $day): string
{
    return implode('/', array_reverse(explode('-', $day)));
}

function attrs(array $values): string
{
    $result = '';
    foreach ($values as $key => $value) {
        if ($value === false || $value === null) {
            continue;
        }
        $result .= ' ' . e($key) . ($value === true ? '' : '="' . e($value) . '"');
    }
    return $result;
}

function field(string $name, string $label, mixed $value = '', string $type = 'text', array $attributes = []): void
{
    echo '<label class="field"><span>' . e($label) . '</span><input' .
        attrs(['name' => $name, 'type' => $type, 'value' => $value] + $attributes) . '></label>';
}

function area(string $name, string $label, string $value = '', array $attributes = []): void
{
    echo '<label class="field"><span>' . e($label) . '</span><textarea' .
        attrs(['name' => $name, 'rows' => 4] + $attributes) . '>' . e($value) . '</textarea></label>';
}

function selectField(string $name, string $label, array $options, mixed $selected = '', array $attributes = []): void
{
    echo '<label class="field"><span>' . e($label) . '</span><select' . attrs(['name' => $name] + $attributes) . '>';
    foreach ($options as $value => $text) {
        echo '<option' . attrs(['value' => $value, 'selected' => (string) $value === (string) $selected]) . '>' . e($text) . '</option>';
    }
    echo '</select></label>';
}

function checkField(string $name, string $label, bool $checked = false): void
{
    echo '<label class="check"><input' . attrs(['type' => 'checkbox', 'name' => $name, 'checked' => $checked]) . '><span>' . e($label) . '</span></label>';
}

function formStart(string $action, string $return, ?int $id = null, bool $multipart = false, ?string $target = null): void
{
    echo '<form method="post" class="form"' . ($target === null ? '' : ' action="' . e($target) . '"') .
        ($multipart ? ' enctype="multipart/form-data"' : '') . '><input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) .
        '"><input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="_return" value="' . e($return) . '">';
    if ($id !== null) {
        echo '<input type="hidden" name="id" value="' . $id . '">';
    }
}

function hiddenField(string $name, mixed $value): void
{
    echo '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
}

function button(string $label = 'Salvar', string $class = 'primary', array $attributes = []): void
{
    echo '<button' . attrs(['type' => 'submit', 'class' => $class] + $attributes) . '>' . e($label) . '</button>';
}

function formEnd(): void
{
    echo '</form>';
}

function actionButton(string $action, string $return, string $label, ?int $id = null, array $hidden = [], bool $confirm = false): void
{
    formStart($action, $return, $id);
    foreach ($hidden as $key => $value) {
        hiddenField($key, $value);
    }
    button($label, 'secondary small', $confirm ? ['data-confirm' => 'Confirma esta operação?'] : []);
    formEnd();
}

function linkButton(string $page, string $label, ?int $id = null, array $extra = [], string $class = 'primary'): void
{
    echo '<a class="' . e($class) . '" href="' . e(linkTo($page, $id, $extra)) . '">' . e($label) . '</a>';
}

function titleBlock(string $title, string $description): void
{
    echo '<div class="page-title"><div><p class="eyebrow">MULTICASH · FIDELIDADE</p><h1>' . e($title) .
        '</h1><p class="muted">' . e($description) . '</p></div></div>';
}

function flashView(?array $notice): void
{
    if ($notice) {
        echo '<div role="status" class="alert ' . (!empty($notice['error']) ? 'error' : 'success') . '">' . e($notice['text']) . '</div>';
    }
}

function headHtml(string $title): void
{
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' .
        '<title>' . e($title) . ' · Multicash</title><link rel="icon" type="image/svg+xml" href="assets/multicash.svg"><link rel="stylesheet" href="assets/app.css">' .
        '<script src="assets/app.js" defer></script></head>';
}

function brand(string $name): void
{
    echo '<div class="brand"><span class="brand-mark" aria-hidden="true">M+</span><span><strong>Multicash</strong><small>' . e($name) . '</small></span></div>';
}

function renderAuth(array $settings, ?array $notice, bool $setup, bool $local, ?string $message = null, bool $needsToken = false): void
{
    publicHead($setup ? 'Configuração inicial' : 'Entrar');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container m-auth-grid"><section class="m-auth-intro">' .
        '<p class="m-eyebrow">Acesso da equipe</p><h2>Gestão de fidelidade para hotelaria.</h2>' .
        '<p>Entre para acompanhar clientes, cashback, comunicações e avaliações do seu programa.</p>' .
        '<a href="?page=home">← Voltar à apresentação</a></section><section class="m-auth-card">';
    flashView($notice);
    if ($message) {
        echo '<p class="alert error">' . e($message) . '</p>';
    }
    if ($setup && !$local) {
        echo '<h1>Configuração inicial</h1><p>Crie o administrador no servidor usando o comando de instalação.</p>';
    } else {
        echo '<h1>' . ($setup ? 'Configure o administrador' : 'Entrar no painel') . '</h1><p class="muted">' .
            ($setup ? 'Crie o primeiro acesso à plataforma.' : 'Acesse a gestão do programa de cashback.') . '</p>';
        formStart($setup ? 'setup' : 'login', 'dashboard');
        if ($setup) {
            if ($needsToken) field('setup_token', 'Token de configuração', '', 'password', ['required' => true, 'autocomplete' => 'off']);
            field('name', 'Nome', '', 'text', ['required' => true, 'maxlength' => 120, 'autocomplete' => 'name']);
        }
        field('email', 'E-mail', '', 'email', ['required' => true, 'autocomplete' => 'username']);
        field('password', 'Senha', '', 'password', ['required' => true, 'autocomplete' => $setup ? 'new-password' : 'current-password',
            'minlength' => $setup ? 12 : null]);
        if ($setup) {
            field('confirm', 'Confirme a senha', '', 'password', ['required' => true, 'minlength' => 12, 'autocomplete' => 'new-password']);
        }
        button($setup ? 'Criar administrador' : 'Entrar');
        formEnd();
    }
    echo '</section></div></main>';
    publicFooter();
    echo '</body></html>';
}

function renderPage(PDO $db, array $settings, array $user, string $page, ?array $notice): void
{
    $groups = [
        'Visão geral' => ['dashboard' => 'Dashboard'],
        'Operação' => ['customers' => 'Clientes', 'reservations' => 'Reservas', 'stays' => 'Estadias', 'transactions' => 'Extrato', 'checkout' => 'Registrar checkout',
            'redeem' => 'Usar cashback', 'credit' => 'Adicionar cashback', 'rewards' => 'Catálogo de prêmios', 'vouchers' => 'Vouchers'],
        'Programa' => ['program' => 'Regras de cashback', 'rules' => 'Regras por perfil', 'categories' => 'Categorias', 'surveys' => 'Pesquisas', 'reviews' => 'Análise de avaliações', 'draws' => 'Sorteios'],
        'Relacionamento' => ['notifications' => 'Notificações', 'campaigns' => 'Campanhas', 'outbox' => 'Fila de envios'],
        'Gestão' => ['reports' => 'Relatórios', 'integrations' => 'Integrações PMS', 'channels' => 'Canais de envio', 'users' => 'Usuários',
            'audit' => 'Auditoria'],
    ];
    $parent = ['customer' => 'customers','rule' => 'rules','notice' => 'notifications','draw' => 'draws',
        'survey_settings' => 'surveys','whatsapp_connect' => 'channels','credit' => 'transactions',
        'campaign' => 'campaigns','reward' => 'rewards','reward_redeem' => 'rewards','reservation' => 'reservations','review' => 'reviews'];
    $active = $parent[$page] ?? $page;
    $screenTitle = 'Painel';
    foreach ($groups as $items) {
        if (isset($items[$active])) {
            $screenTitle = $items[$active];
            break;
        }
    }
    if (in_array($page, ['customer','rule','notice','draw','campaign','reservation','review','reward'], true)) {
        $screenTitle = match ($page) {
            'customer' => 'Cliente', 'rule' => 'Regra de cashback', 'notice' => 'Mensagem',
            'draw' => 'Sorteio', 'campaign' => 'Campanha', 'reservation' => 'Reserva',
            'review' => 'Avaliação', 'reward' => 'Prêmio', default => $screenTitle,
        };
    }
    $panelRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' &&
        ($_SERVER['HTTP_X_MULTICASH_PANEL'] ?? '') === '1';
    if ($panelRequest) {
        ob_start();
        flashView($notice);
        renderContent($db, $settings, $user, $page);
        $html = (string) ob_get_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['html'=>$html,'page'=>$page,'title'=>$screenTitle . ' · Multicash'],
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        return;
    }
    headHtml($screenTitle);
    echo '<body><div class="shell"><aside class="sidebar" id="sidebar">';
    brand($settings['program_name']);
    echo '<nav aria-label="Menu principal">';
    $groupIcons = ['Visão geral'=>'◉','Operação'=>'⌂','Programa'=>'✦','Relacionamento'=>'♡','Gestão'=>'⚙'];
    foreach ($groups as $label => $items) {
        $links = '';
        $containsActive = false;
        foreach ($items as $key => $name) {
            $feature = tenantFeatureFor($key);
            if ($feature && !tenantAllows($feature)) continue;
            if ($user['role'] !== 'admin' && in_array($key, ADMIN_PAGES, true)) continue;
            $isActive = $key === $active;
            $containsActive = $containsActive || $isActive;
            $links .= '<a' . attrs(['href' => linkTo($key), 'class' => $isActive ? 'active' : null,
                'aria-current' => $isActive ? 'page' : null, 'title' => $name]) . '><span class="nav-dot"></span><span class="nav-link-text">' . e($name) . '</span></a>';
        }
        if ($links !== '') {
            echo '<details class="nav-group"' . ($containsActive ? ' open' : '') . '><summary class="nav-label" title="' . e($label) . '"><span class="nav-icon" aria-hidden="true">' . e($groupIcons[$label] ?? '•') . '</span><span class="nav-group-title">' . e($label) . '</span><span class="nav-chevron" aria-hidden="true">⌄</span></summary><div class="nav-links">' . $links . '</div></details>';
        }
    }
    echo '</nav></aside><div class="workspace"><header class="topbar"><button class="menu-toggle secondary" type="button" aria-controls="sidebar" aria-expanded="false" aria-label="Expandir menu"><span aria-hidden="true">☰</span><span class="menu-toggle-label">Menu</span></button>' .
        '<span class="top-context">Painel do hotel</span><div class="user-menu"><a href="' . e(linkTo('account')) . '">' . e($user['name']) .
        '</a><span class="badge">' . ($user['role'] === 'admin' ? 'Administrador' : 'Operador') . '</span>';
    formStart('logout', 'dashboard');
    button('Sair', 'secondary small');
    formEnd();
    echo '</div></header><main class="content">';
    flashView($notice);
    renderContent($db, $settings, $user, $page);
    echo '</main><footer class="footer">Multicash · Programa de cashback</footer></div></div></body></html>';
}

function renderPortal(PDO $db, array $settings, array $customer, ?array $notice): void
{
    $id = (int) $customer['id'];
    $balance = (new Loyalty($db))->balance($id);
    $lots = queryRows($db, 'SELECT remaining,expires_at FROM lots WHERE customer_id=? AND remaining>0 ORDER BY expires_at', [$id]);
    $stays = queryRows($db, 'SELECT s.*,v.id AS survey_id FROM stays s LEFT JOIN surveys v ON v.stay_id=s.id
        WHERE s.customer_id=? AND s.cancelled=0 ORDER BY s.checkout_date DESC,s.id DESC LIMIT 30', [$id]);
    headHtml('Portal do cliente');
    echo '<body class="portal"><main class="portal-card">';
    brand($settings['program_name']);
    flashView($notice);
    echo '<p class="eyebrow">PORTAL DO CLIENTE</p><h1>Olá, ' . e(explode(' ', $customer['name'])[0]) . '</h1>' .
        '<div class="balance-card"><span>Saldo disponível</span><strong>' . e(brMoney($balance)) . '</strong>';
    if ($lots) {
        echo '<small>Próximo vencimento em ' . e(localDate($lots[0]['expires_at'], false)) . '</small>';
    }
    echo '</div><h2>Extrato de cashback</h2>';
    $entries = queryRows($db, 'SELECT kind,cents,created_at FROM ledger WHERE customer_id=? ORDER BY id DESC LIMIT 50', [$id]);
    if (!$entries) {
        echo '<p class="muted">Ainda não há movimentações.</p>';
    } else {
        echo '<div class="table-wrap"><table><thead><tr><th>Data</th><th>Tipo</th><th>Valor</th></tr></thead><tbody>';
        foreach ($entries as $entry) {
            echo '<tr><td>' . e(localDate($entry['created_at'])) . '</td><td>' . e(kindLabel($entry['kind'])) .
                '</td><td>' . e(brMoney((int) $entry['cents'])) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    if (tenantAllows('engagement')) {
    echo '<h2>' . e($settings['survey_intro']) . '</h2>';
    $pending = array_filter($stays, fn($stay) => $stay['survey_id'] === null);
    if (!$pending) {
        echo '<p class="muted">Nenhuma pesquisa pendente.</p>';
    }
    foreach ($pending as $stay) {
        echo '<section class="panel"><h3>Checkout em ' . e(dayDisplay($stay['checkout_date'])) . '</h3>';
        formStart('survey', 'dashboard');
        hiddenField('portal_token', $customer['portal_token']);
        hiddenField('stay_id', $stay['id']);
        selectField('score', $settings['survey_question'], ['' => 'Selecione'] + array_combine(range(0, 10), range(0, 10)), '', ['required' => true]);
        area('comment', $settings['survey_comment_label'], '', ['maxlength' => 1000]);
        button('Enviar avaliação');
        formEnd();
        echo '</section>';
    }
    }
    if (tenantAllows('advanced')) {
    echo '<h2>Pontos e prêmios</h2><p>Saldo de pontos <strong>' . e(pointBalance($db, $id)) . '</strong></p>';
    foreach (queryRows($db, "SELECT reward_name,code FROM vouchers WHERE customer_id=? AND status='issued' ORDER BY id DESC", [$id]) as $voucher) {
        echo '<p>' . e($voucher['reward_name']) . ' · <code>' . e($voucher['code']) . '</code></p>';
    }
    $points = queryRows($db, 'SELECT description,points,created_at FROM point_ledger WHERE customer_id=? ORDER BY id DESC LIMIT 50', [$id]);
    if ($points) {
        tableOpen(['Data','Descrição','Pontos']);
        foreach ($points as $p) echo '<tr><td>' . e(localDate($p['created_at'])) . '</td><td>' . e($p['description']) .
            '</td><td>' . e($p['points']) . '</td></tr>';
        tableClose();
    }
    }
    echo '</main></body></html>';
}

function kindLabel(string $kind): string
{
    return ['credit' => 'Crédito', 'redeem' => 'Uso', 'expire' => 'Expiração', 'reversal' => 'Estorno'][$kind] ?? $kind;
}

function categoryOptions(PDO $db, string $empty = 'Todas as categorias'): array
{
    $options = ['' => $empty];
    foreach (queryRows($db, 'SELECT id,name FROM categories WHERE active=1 ORDER BY name') as $row) {
        $options[$row['id']] = $row['name'];
    }
    return $options;
}

function customerOptions(PDO $db): array
{
    $options = ['' => 'Selecione o cliente'];
    foreach (queryRows($db, 'SELECT id,name FROM customers ORDER BY name,id') as $row) {
        $options[$row['id']] = '#' . $row['id'] . ' · ' . $row['name'];
    }
    return $options;
}

function pageId(): ?int
{
    if (!array_key_exists('id', $_GET)) return null;
    $resource = PublicIds::resource(is_string($_GET['page'] ?? null) ? $_GET['page'] : '');
    if ($resource === null) {
        http_response_code(404);
        exit('Registro não encontrado.');
    }
    return publicQueryId($resource, 'id');
}

function tableEmpty(int $columns, string $text = 'Nenhum registro encontrado.'): void
{
    echo '<tr><td class="empty" colspan="' . $columns . '">' . e($text) . '</td></tr>';
}

function tableOpen(array $headers): void
{
    echo '<div class="table-wrap"><table><thead><tr>';
    foreach ($headers as $header) {
        echo '<th scope="col">' . e($header) . '</th>';
    }
    echo '</tr></thead><tbody>';
}

function tableClose(): void
{
    echo '</tbody></table></div>';
}

function renderContent(PDO $db, array $settings, array $user, string $page): void
{
    (new Loyalty($db))->expire();
    $id = pageId();
    switch ($page) {
        case 'dashboard': renderDashboard($db, $settings, $user); break;
        case 'customers': renderCustomers($db); break;
        case 'customer': renderCustomer($db, $settings, $id, $user); break;
        case 'checkout':
        case 'redeem': renderOperation($db, $page); break;
        case 'credit': renderManualCredit($db); break;
        case 'transactions': renderTransactions($db, $user); break;
        case 'stays': renderStays($db, $user); break;
        case 'reservations':
        case 'reservation':
        case 'reviews':
        case 'review': renderEngagement($db, $user, $page, $id); break;
        default: renderManagement($db, $settings, $user, $page, $id);
    }
}
