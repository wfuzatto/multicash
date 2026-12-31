<?php
declare(strict_types=1);

function renderDashboard(PDO $db, array $settings, array $user): void
{
    $period = isset($_GET['period']) && in_array($_GET['period'], ['7','30','90','365'], true) ? (int) $_GET['period'] : 30;
    $from = (new DateTimeImmutable('today'))->modify('-' . ($period - 1) . ' days')->format('Y-m-d');
    $m = hotelMetrics($db, $from);
    titleBlock('Dashboard', 'Acompanhe o desempenho do programa ' . $settings['program_name'] . '.');
    $admin = ($user['role'] ?? '') === 'admin';
    echo '<section class="pillar-grid" aria-label="Áreas principais">';
    foreach ([
        ['Cashback', 'Regras, saldo e movimentações.', $admin ? 'program' : 'transactions'],
        ['Comunicação', 'Mensagens e avisos pré-chegada.', $admin ? 'notifications' : 'reservations'],
        ['Pesquisa de satisfação', 'Respostas dos hóspedes e NPS.', 'surveys'],
    ] as [$label,$description,$page]) {
        echo '<a class="pillar-link" href="' . e(linkTo($page)) . '"><strong>' . e($label) .
            '</strong><span>' . e($description) . '</span></a>';
    }
    echo '</section>';
    echo '<div class="toolbar"><div class="segmented">';
    foreach ([7,30,90,365] as $p) {
        echo '<a' . attrs(['href' => linkTo('dashboard', null, ['period' => $p]), 'class' => $p === $period ? 'selected' : null]) . '>' . $p . ' dias</a>';
    }
    echo '</div><div class="actions">';
    linkButton('checkout', 'Registrar checkout');
    linkButton('redeem', 'Usar cashback', null, [], 'secondary');
    if ($admin) linkButton('credit', 'Adicionar cashback', null, [], 'secondary');
    echo '</div></div><section class="dashboard-summary" aria-label="Resumo do período">';
    $percent = static fn(int $n): string => $m['surveys'] ? number_format($n * 100 / $m['surveys'], 1, ',', '.') . '%' : '—';
    $groups = [
        ['Clientes', [['Visitantes', $m['customers']], ['Usaram cashback', $m['redeemers']], ['Indicações', $m['referrals']], ['Estadias', $m['stays']]]],
        ['Vendas', [['Faturamento', brMoney($m['revenue'])],
            ['Ticket médio', $m['stays'] ? brMoney((int) round($m['revenue'] / $m['stays'])) : '—'],
            ['LTV médio histórico', $m['ltv'] === null ? '—' : brMoney($m['ltv'])]]],
        ['Cashback', [['Gerado', brMoney($m['generated'])], ['Utilizado', brMoney($m['used'])]]],
        ['Satisfação', [['Promotores', $percent($m['promoters'])], ['Neutros', $percent($m['neutrals'])],
            ['Detratores', $percent($m['detractors'])], ['NPS', $m['nps'] === null ? '—' : number_format($m['nps'], 1, ',', '.')]]],
    ];
    foreach ($groups as [$label, $items]) {
        echo '<article class="summary-card"><h2>' . e($label) . '</h2><dl>';
        foreach ($items as [$key,$value]) echo '<div><dt>' . e($key) . '</dt><dd>' . e($value) . '</dd></div>';
        echo '</dl></article>';
    }
    echo '</section><div class="panel"><div class="section-title"><h2>Movimentações recentes</h2>';
    linkButton('transactions', 'Ver extrato', null, [], 'secondary small');
    echo '</div>';
    $rows = queryRows($db, 'SELECT l.*,c.name FROM ledger l JOIN customers c ON c.id=l.customer_id ORDER BY l.id DESC LIMIT 8');
    ledgerTable($rows);
    echo '</div>';
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        $month = (new DateTimeImmutable('first day of this month'))->modify("-$i months")->format('Y-m');
        $value = (int) queryOne($db, 'SELECT COALESCE(SUM(s.total_cents),0) AS n FROM stays s
            WHERE s.cancelled=0 AND substr(s.checkout_date,1,7)=? AND (s.ledger_id IS NULL OR NOT EXISTS
            (SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id))', [$month])['n'];
        $months[$month] = $value;
    }
    echo '<div class="panel"><h2>Faturamento por mês</h2><p class="muted">Últimos seis meses de checkout.</p><div class="chart">';
    $max = max(1, ...array_values($months));
    foreach ($months as $month => $value) {
        echo '<div class="chart-row"><span>' . e(substr($month, 5, 2) . '/' . substr($month, 0, 4)) .
            '</span><progress max="' . $max . '" value="' . $value . '"></progress><strong>' . e(brMoney($value)) . '</strong></div>';
    }
    echo '</div></div>';
}

function ledgerTable(array $rows, bool $actions = false): void
{
    PublicIds::prime('customer', array_column($rows, 'customer_id'));
    tableOpen($actions ? ['Data','Cliente','Tipo','Valor','Descrição','Ações'] : ['Data','Cliente','Tipo','Valor','Descrição']);
    foreach ($rows as $row) {
        echo '<tr><td>' . e(localDate($row['created_at'])) . '</td><td>' .
            '<a href="' . e(linkTo('customer', (int) $row['customer_id'])) . '">' . e($row['name'] ?? '#' . $row['customer_id']) .
            '</a></td><td><span class="pill">' . e(kindLabel($row['kind'])) . '</span></td><td class="' .
            ((int) $row['cents'] >= 0 ? 'positive' : '') . '">' . e(brMoney((int) $row['cents'])) . '</td><td>' . e($row['description']) . '</td>';
        if ($actions) {
            echo '<td>';
            if (in_array($row['kind'], ['credit','redeem'], true) && empty($row['reversed'])) {
                actionButton('reverse', 'transactions', 'Estornar', (int) $row['id'], [], true);
            } else {
                echo '—';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    if (!$rows) {
        tableEmpty($actions ? 6 : 5);
    }
    tableClose();
}

function renderCustomers(PDO $db): void
{
    titleBlock('Clientes', 'Consulte e cadastre os dados essenciais dos clientes.');
    echo '<div class="toolbar">';
    linkButton('customer', 'Cadastrar cliente');
    echo '<form method="get" class="search"><input type="hidden" name="page" value="customers"><input name="q" aria-label="Pesquisar clientes" placeholder="Nome, CPF ou e-mail" value="' .
        e(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') . '"><button class="secondary">Pesquisar</button></form></div>';
    if ($tenant = TenantContext::get()) {
        $settings = queryOne($db, 'SELECT public_url FROM settings WHERE id=1');
        $url = rtrim($settings['public_url'], '/') . '/' . customerRegistrationPath($tenant['slug']);
        echo '<section class="panel"><h2>Cadastro pelo cliente</h2><p class="muted">Compartilhe este link para o cliente se cadastrar neste hotel.</p>';
        field('customer_registration_link', 'Link de cadastro', $url, 'text', ['readonly'=>true]);
        echo '<p><a href="' . e(customerRegistrationPath($tenant['slug'])) . '" target="_blank" rel="noopener noreferrer">Abrir cadastro</a></p></section>';
    }
    $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 120) : '';
    $p = max(1, min(100000, (int) (is_scalar($_GET['p'] ?? null) ? $_GET['p'] : 1)));
    $like = '%' . $q . '%';
    $where = 'WHERE c.name LIKE ? OR c.cpf LIKE ? OR c.email LIKE ? OR c.external_id LIKE ?';
    $params = [$like,$like,$like,$like];
    $total = (int) queryOne($db, "SELECT COUNT(*) AS n FROM customers c $where", $params)['n'];
    $offset = ($p - 1) * 25;
    $rows = queryRows($db, "SELECT c.*,g.name AS category,COALESCE((SELECT SUM(remaining) FROM lots WHERE customer_id=c.id),0) AS balance
        FROM customers c LEFT JOIN categories g ON g.id=c.category_id $where ORDER BY c.name,c.id LIMIT 25 OFFSET $offset", $params);
    PublicIds::prime('customer', array_column($rows, 'id'));
    tableOpen(['Cliente','CPF','Categoria','Saldo','Ação']);
    foreach ($rows as $c) {
        echo '<tr><td><strong>' . e($c['name']) . '</strong></td><td>' .
            ($c['cpf'] ? '••• ' . e(substr($c['cpf'], -4)) : '—') . '</td><td>' . e($c['category'] ?? '—') .
            '</td><td>' . e(brMoney((int) $c['balance'])) . '</td><td>';
        linkButton('customer', 'Abrir', (int) $c['id'], [], 'secondary small');
        echo '</td></tr>';
    }
    if (!$rows) {
        tableEmpty(5);
    }
    tableClose();
    echo '<div class="pagination"><span>' . $total . ' clientes · Página ' . $p . '</span><div class="actions">';
    if ($p > 1) linkButton('customers', 'Anterior', null, ['q' => $q, 'p' => $p - 1], 'secondary small');
    if ($offset + 25 < $total) linkButton('customers', 'Próxima', null, ['q' => $q, 'p' => $p + 1], 'secondary small');
    echo '</div></div>';
}

function renderCustomer(PDO $db, array $settings, ?int $id, array $user): void
{
    $c = $id ? queryOne($db, 'SELECT * FROM customers WHERE id=?', [$id]) : null;
    if ($id && !$c) {
        titleBlock('Cliente não encontrado', 'Volte à consulta de clientes.');
        return;
    }
    $c ??= [];
    titleBlock($id ? 'Ficha do cliente' : 'Cadastrar cliente', 'Dados essenciais e acesso ao saldo.');
    echo '<div class="columns"><section class="panel">';
    formStart('customer', 'customer', $id);
    field('name', 'Nome completo', $c['name'] ?? '', 'text', ['required' => true, 'maxlength' => 120]);
    customerIdentityFields($c);
    field('email', 'E-mail', $c['email'] ?? '', 'email', ['maxlength' => 254]);
    field('phone', 'WhatsApp com DDD', $c['phone'] ?? '', 'tel', ['maxlength' => 30]);
    echo '<details><summary>Dados adicionais</summary>';
    selectField('category_id', 'Categoria', categoryOptions($db, 'Sem categoria'), $c['category_id'] ?? '');
    field('external_id', 'Identificador no PMS opcional', $c['external_id'] ?? '', 'text', ['maxlength' => 120]);
    checkField('email_opt_in', 'Cliente autorizou mensagens por e-mail', (bool) ($c['email_opt_in'] ?? false));
    checkField('wa_opt_in', 'Cliente autorizou mensagens pelo WhatsApp', (bool) ($c['wa_opt_in'] ?? false));
    if (!$id && tenantAllows('advanced')) selectField('referred_by', 'Indicado por', customerOptions($db, 'Sem indicação'));
    echo '</details>';
    button('Salvar cliente');
    formEnd();
    echo '</section><section class="panel">';
    if ($id) {
        $balance = (new Loyalty($db))->balance($id);
        echo '<h2>Carteira</h2><div class="balance-card"><span>Saldo disponível</span><strong>' . e(brMoney($balance)) .
            '</strong><small>' . e(pointBalance($db, $id)) . ' pontos</small></div>';
        if ($user['role'] === 'admin') {
            echo '<p>'; linkButton('credit', 'Adicionar cashback', null, ['customer'=>$id], 'secondary'); echo '</p>';
        }
        $url = tenantPortalUrl($settings['public_url'], $c['portal_token']);
        field('portal_link', 'Link privado do portal', $url, 'text', ['readonly' => true]);
        echo '<div class="actions"><a class="secondary" href="' . e($url) . '" target="_blank" rel="noopener noreferrer">Abrir portal</a>';
        if ($user['role'] === 'admin') {
            actionButton('portal_rotate', 'customer', 'Renovar link', $id, [], true);
        }
        echo '</div><p class="muted">O link permite consultar o saldo. Compartilhe apenas com o cliente.</p>';
    } else {
        echo '<h2>Cadastro simples</h2><p class="muted">Nome, CPF e sexo são obrigatórios. E-mail e telefone permitem enviar notificações.</p>';
    }
    echo '</section></div>';
    if ($id) {
        echo '<section class="panel"><h2>Extrato do cliente</h2>';
        ledgerTable(queryRows($db, 'SELECT l.*,c.name FROM ledger l JOIN customers c ON c.id=l.customer_id
            WHERE c.id=? ORDER BY l.id DESC LIMIT 100', [$id]));
        echo '</section>';
    }
}

function renderOperation(PDO $db, string $page): void
{
    $checkout = $page === 'checkout';
    titleBlock($checkout ? 'Registrar checkout' : 'Usar cashback',
        $checkout ? 'O crédito é liberado automaticamente após registrar a saída.' : 'Informe o cliente e o valor de cashback a utilizar.');
    echo '<section class="panel narrow">';
    formStart($page, $page);
    if ($checkout) {
        selectField('customer_id', 'Cliente', customerOptions($db), publicQueryId('customer', 'customer'), ['required' => true]);
        field('stay_id', 'Identificador único da estadia', '', 'text', ['required' => true, 'maxlength' => 120]);
        field('stay_type', 'Tipo de estadia', 'Hospedagem', 'text', ['required' => true, 'maxlength' => 80, 'list' => 'stay-types']);
        echo '<datalist id="stay-types"><option value="Hospedagem"><option value="Day use"><option value="Pacote"></datalist>';
        field('total', 'Valor elegível da estadia (R$)', '', 'number', ['required' => true, 'min' => '0.01', 'step' => '0.01']);
        field('checkout_date', 'Data do checkout', date('Y-m-d'), 'date', ['required' => true, 'max' => date('Y-m-d')]);
        if (tenantAllows('advanced')) {
            $campaigns = ['' => 'Sem atribuição'];
            foreach (queryRows($db, "SELECT id,title FROM campaigns WHERE status='queued' ORDER BY id DESC") as $row) {
                $campaigns[$row['id']] = $row['title'];
            }
            selectField('campaign_id', 'Campanha de origem', $campaigns);
        }
    } else {
        hiddenField('request_key', bin2hex(random_bytes(24)));
        customerLookupField($db, publicQueryId('customer', 'customer'));
        field('cashback', 'Cashback a utilizar (R$)', '', 'number', ['required' => true, 'min' => '0.01', 'step' => '0.01']);
        echo '<p class="muted">O saldo e os limites por resgate são verificados. Regras percentuais inferiores a 100% exigem uma integração com o valor da compra.</p>';
    }
    button($checkout ? 'Registrar e creditar' : 'Confirmar uso');
    formEnd();
    echo '</section>';
}


function renderManualCredit(PDO $db): void
{
    titleBlock('Adicionar cashback', 'Credite um valor diretamente na carteira do cliente.');
    echo '<section class="panel narrow">';
    formStart('manual_credit', 'credit');
    hiddenField('request_key', bin2hex(random_bytes(24)));
    customerLookupField($db, publicQueryId('customer', 'customer'));
    field('cashback', 'Valor do crédito (R$)', '', 'number', ['required'=>true,'min'=>'0.01','step'=>'0.01']);
    field('reason', 'Motivo do crédito', '', 'text', ['required'=>true,'maxlength'=>120]);
    button('Confirmar crédito');
    formEnd();
    echo '<p class="muted">A validade segue as regras do programa. O crédito aparece no extrato e pode ser estornado.</p></section>';
}

function renderTransactions(PDO $db, array $user): void
{
    titleBlock('Extrato', 'Créditos, usos, vencimentos e estornos de cashback.');
    if ($user['role'] === 'admin') { echo '<div class="toolbar">'; linkButton('credit', 'Adicionar cashback'); linkButton('redeem', 'Usar cashback', null, [], 'secondary'); echo '</div>'; }
    $rows = queryRows($db, 'SELECT l.*,c.name,EXISTS(SELECT 1 FROM ledger r WHERE r.reversal_of=l.id) AS reversed
        FROM ledger l JOIN customers c ON c.id=l.customer_id ORDER BY l.id DESC LIMIT 200');
    echo '<div class="panel">';
    ledgerTable($rows, $user['role'] === 'admin');
    echo '<p class="muted">Exibindo até 200 movimentações recentes.</p></div>';
}

function renderStays(PDO $db, array $user): void
{
    titleBlock('Estadias', 'Checkouts recebidos pelo PMS ou registrados pela equipe.');
    echo '<div class="toolbar">';
    linkButton('checkout', 'Registrar checkout');
    echo '</div>';
    $rows = queryRows($db, 'SELECT s.*,c.name,EXISTS(SELECT 1 FROM ledger r WHERE r.reversal_of=s.ledger_id) AS reversed
        FROM stays s JOIN customers c ON c.id=s.customer_id ORDER BY s.id DESC LIMIT 200');
    PublicIds::prime('customer', array_column($rows, 'customer_id'));
    tableOpen(['Referência','Cliente','Checkout','Tipo','Valor','Taxa','Cashback','Status','Ação']);
    foreach ($rows as $s) {
        echo '<tr><td>' . e($s['external_id']) . '</td><td><a href="' . e(linkTo('customer', (int) $s['customer_id'])) . '">' .
            e($s['name']) . '</a></td><td>' . e(dayDisplay($s['checkout_date'])) . '</td><td>' . e($s['stay_type']) .
            '</td><td>' . e(brMoney((int) $s['total_cents'])) . '</td><td>' . e(decimalInput((int) $s['rate_bps'])) .
            '%</td><td>' . e(brMoney((int) $s['credit_cents'])) . '</td><td>' . ($s['cancelled'] ? 'Cancelado' : 'Registrado') . '</td><td>';
        if ($user['role'] === 'admin' && !$s['cancelled']) actionButton('stay_cancel', 'stays', 'Cancelar', (int) $s['id'], [], true);
        echo '</td></tr>';
    }
    if (!$rows) tableEmpty(9);
    tableClose();
}
