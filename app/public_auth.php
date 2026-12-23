<?php
declare(strict_types=1);

function renderPublicHotelForm(array $plans): void
{
    echo '<h1>Cadastrar hotel</h1><p>Informe os dados do hotel e escolha um plano.</p>';
    formStart('tenant_register', 'register', null, false, '?page=register');
    field('hotel', 'Nome do hotel', '', 'text', ['required'=>true,'maxlength'=>100,'autocomplete'=>'organization']);
    field('name', 'Nome do administrador', '', 'text', ['required'=>true,'maxlength'=>120,'autocomplete'=>'name']);
    $options = [''=>'Selecione um plano'];
    foreach ($plans as $plan) $options[$plan['slug']] = $plan['title'] . ' · ' .
        ($plan['price_cents'] === null ? 'Sob consulta' : brMoney((int) $plan['price_cents']) . '/mês');
    selectField('plan', 'Plano desejado', $options, is_string($_GET['plan'] ?? null) ? $_GET['plan'] : '', ['required'=>true]);
    echo '<p class="muted">Seu acesso será liberado após a aprovação do plano pela equipe Multicash.</p>';
    field('email', 'E-mail', '', 'email', ['required'=>true,'autocomplete'=>'username','maxlength'=>254]);
    field('password', 'Senha', '', 'password', ['required'=>true,'autocomplete'=>'new-password','minlength'=>12]);
    field('confirm', 'Confirme a senha', '', 'password', ['required'=>true,'autocomplete'=>'new-password','minlength'=>12]);
    button('Enviar cadastro');
    formEnd();
}

function renderPublicAuth(PDO $platform, string $mode, ?array $notice, ?array $tenant = null): void
{
    $modes = [
        'login'=>['Entrar','login','Acesse o painel do seu hotel.','Use as credenciais do seu ambiente para continuar.'],
        'hotel'=>['Hotel','register','Crie o programa do seu hotel.','Cada hotel recebe um ambiente próprio para clientes, regras e integrações.'],
        'customer'=>['Cliente','customer_register','Cadastre-se no programa do hotel.','Busque seu hotel e informe seus dados para participar do programa de fidelidade.'],
    ];
    if (!isset($modes[$mode])) $mode = 'login';
    publicHead('Acesso e cadastro');
    echo '<body class="public-site">';
    publicHeader();
    echo '<main class="m-auth"><div class="m-container m-auth-grid" id="public-auth">';
    foreach ($modes as $key => [$label,$page,$heading,$description]) {
        echo '<section class="m-auth-intro" data-auth-intro="' . e($key) . '"' . ($mode !== $key ? ' hidden' : '') . '>' .
            '<p class="m-eyebrow">Multicash para hotéis</p><h2>' . e($heading) . '</h2><p>' . e($description) .
            '</p><a href="?page=home">← Voltar à apresentação</a></section>';
    }
    echo '<section class="m-auth-card"><nav class="m-register-cards m-auth-tabs" aria-label="Acesso e cadastro">';
    foreach ($modes as $key => [$label,$page]) {
        echo '<a id="auth-tab-' . e($key) . '" class="m-register-card' . ($mode === $key ? ' is-active' : '') .
            '" data-auth-tab="' . e($key) . '" href="?page=' . e($page) . '"' .
            ($mode === $key ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    echo '</nav>';
    flashView($notice);
    echo '<section class="m-auth-pane" id="auth-pane-login" data-auth-pane="login"' . ($mode !== 'login' ? ' hidden' : '') . '>' .
        '<h1>Entrar no painel</h1>';
    formStart('tenant_login', 'login', null, false, '?page=login');
    field('email', 'E-mail', '', 'email', ['required'=>true,'autocomplete'=>'username','maxlength'=>254]);
    field('password', 'Senha', '', 'password', ['required'=>true,'autocomplete'=>'current-password']);
    button('Entrar');
    formEnd();
    echo '</section><section class="m-auth-pane" id="auth-pane-hotel" data-auth-pane="hotel"' .
        ($mode !== 'hotel' ? ' hidden' : '') . '>';
    renderPublicHotelForm(publicPlans($platform));
    echo '</section><section class="m-auth-pane" id="auth-pane-customer" data-auth-pane="customer"' .
        ($mode !== 'customer' ? ' hidden' : '') . '><h1>Cadastro de cliente</h1>' .
        '<div data-hotel-picker' . ($tenant ? ' hidden' : '') . '><p>Busque o hotel cujo programa você deseja participar.</p>';
    renderPublicHotelSearch($platform, $mode === 'customer' && !$tenant);
    echo '</div><div data-hotel-selected data-hotel-slug="' . e($tenant['slug'] ?? '') . '"' .
        ($tenant ? '' : ' hidden') . '><p>Programa de fidelidade de <strong data-hotel-name>' . e($tenant['name'] ?? '') .
        '</strong>.</p><p><a href="?page=customer_register" data-change-hotel>Escolher outro hotel</a></p>';
    renderPublicCustomerFields($tenant);
    echo '<p>Já cadastrado? Solicite seu link privado ao hotel.</p></div></section></section></div></main>';
    echo '<script src="' . e(publicAssetUrl('hotel-search.js')) . '" defer></script>' .
        '<script src="' . e(publicAssetUrl('public-auth.js')) . '" defer></script>';
    publicFooter();
    echo '</body></html>';
}
