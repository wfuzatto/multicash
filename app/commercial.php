<?php
declare(strict_types=1);

function saveCommercialRequest(PDO $db, array $data): void
{
    if (!empty($data['website'])) return;
    if (($data['consent'] ?? '') !== '1') {
        throw new ValidationException('Autorize o contato sobre a solicitação.');
    }
    $name = inputText($data['name'] ?? '', 120);
    $hotel = inputText($data['hotel'] ?? '', 160);
    $email = userEmail($data['email'] ?? '');
    $phone = phoneNumber(inputText($data['phone'] ?? '', 30, false));
    atomic($db, function () use ($db, $name, $hotel, $email, $phone): void {
        if (queryOne($db, "SELECT id FROM commercial_requests WHERE email=? AND created_at>datetime('now','-1 day')", [$email])) return;
        executeSql($db, 'INSERT INTO commercial_requests(name,hotel,email,phone,created_at) VALUES (?,?,?,?,?)',
            [$name, $hotel, $email, $phone, utcNow()]);
    });
}

function publicAssetUrl(string $file): string
{
    $path = dirname(__DIR__) . '/assets/' . $file;
    $version = is_file($path) ? filemtime($path) : false;
    return 'assets/' . $file . '?v=' . ($version === false ? '1' : $version);
}

function publicHead(string $title, bool $indexable = false): void
{
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' .
        '<title>' . e($title) . ' · Cashplus</title><meta name="description" content="Cashplus, plataforma de fidelidade e relacionamento para hotéis.">' .
        ($indexable ? '' : '<meta name="robots" content="noindex,nofollow">') .
        '<link rel="icon" type="image/svg+xml" href="' . e(publicAssetUrl('cashplus.svg')) . '">' .
        '<link rel="stylesheet" href="' . e(publicAssetUrl('app.css')) . '">' .
        '<link rel="stylesheet" href="' . e(publicAssetUrl('marketing.css')) . '">' .
        '<script src="' . e(publicAssetUrl('app.js')) . '" defer></script></head>';
}

function publicHeader(bool $loggedIn = false, ?string $slug = null, bool $pending = false): void
{
    $access = $pending ? '?page=account_status' : ($loggedIn ? '?page=dashboard' : '?page=login');
    echo '<header class="m-header"><div class="m-container m-nav"><a class="m-brand" href="?page=home" aria-label="Cashplus, página inicial">' .
        '<span class="m-mark" aria-hidden="true">C<span>+</span></span><strong>Cashplus</strong></a>' .
        '<nav class="m-nav-links" aria-label="Navegação pública"><a href="?page=home#recursos">Recursos</a>' .
        '<a href="?page=home#como-funciona">Como funciona</a><a href="?page=home#planos">Planos</a><a href="?page=home#contato">Contato</a></nav>' .
        '<a class="m-button m-button-nav" href="' . e($access) . '">' .
        ($pending ? 'Status do cadastro' : ($loggedIn ? 'Abrir painel' : 'Entrar')) . '<span aria-hidden="true"> →</span></a></div></header>';
}

function publicFooter(): void
{
    echo '<footer class="m-footer"><div class="m-container m-footer-inner"><strong>Cashplus</strong>' .
        '<span>Fidelidade e relacionamento para hotelaria</span><a href="?page=integration_docs">Documentação da API</a>' .
        '<a href="?page=platform_login">Administração da plataforma</a></div></footer>';
}

function registrationCards(?string $active = null): void
{
    echo '<nav class="m-register-cards" aria-label="Tipo de cadastro">';
    foreach (['hotel'=>['?page=register','Hotel'], 'customer'=>['?page=customer_register','Cliente']] as $key => [$url,$label]) {
        echo '<a class="m-register-card' . ($active === $key ? ' is-active' : '') . '" href="' . e($url) . '"' .
            ($active === $key ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    echo '</nav>';
}

function publicIcon(string $name): string
{
    $paths = [
        'wallet' => '<rect x="3" y="6" width="18" height="15" rx="3"/><path d="M3 9V6a3 3 0 0 1 3-3h12v3m3 6h-5a2 2 0 0 0 0 4h5"/>',
        'message' => '<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5H5l-2 2v-10a9 9 0 1 1 18-.5Z"/><path d="M7 10h10M7 14h6"/>',
        'survey' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 3h6v3H9zM9 11h6m-6 4h6"/>',
        'reviews' => '<path d="M4 19V9m5 10V5m5 14v-7m5 7V3"/>',
        'check' => '<path d="m5 12 4 4L19 6"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' .
        ($paths[$name] ?? '') . '</svg>';
}

function renderLanding(?array $notice, bool $loggedIn, ?string $slug = null, array $plans = [], bool $pending = false): void
{
    publicHead('Fidelidade para hotéis', true);
    echo '<body class="public-site">';
    publicHeader($loggedIn, $slug, $pending);
    echo '<main><section class="m-hero"><div class="m-container m-hero-grid"><div class="m-hero-copy">' .
        '<p class="m-kicker"><span></span> Plataforma de fidelidade para hotéis</p>' .
        '<h1>Transforme cada estadia em uma <em>nova visita.</em></h1>' .
        '<p class="m-lead">Reúna cashback, comunicação e satisfação em uma plataforma para acompanhar o hóspede antes, durante e depois da estadia.</p>' .
        '<div class="m-actions"><a class="m-button m-button-primary" href="?page=register">Cadastrar hotel <span aria-hidden="true">→</span></a>' .
        '<a class="m-button m-button-outline" href="#contato">Solicitar demonstração</a></div>' .
        '<p class="m-hero-note">Gestão de fidelidade e relacionamento para a equipe do hotel.</p></div>' .
        '<div class="m-preview" aria-label="Exemplo ilustrativo do painel"><div class="m-preview-top"><span class="m-preview-dots"><i></i><i></i><i></i></span>' .
        '<span>Cashplus · Visão geral</span></div><div class="m-preview-body"><div class="m-preview-heading"><div><small>PAINEL DO HOTEL</small><strong>Resumo do programa</strong></div>' .
        '<span class="m-preview-badge">Exemplo</span></div><div class="m-preview-stats"><div><small>Cashback gerado</small><strong>R$ 1.250</strong></div>' .
        '<div><small>Visitas</small><strong>84</strong></div><div><small>Satisfação</small><strong>9,2</strong></div></div>' .
        '<div class="m-preview-chart"><div><strong>Visitas ao longo do mês</strong><small>Dados ilustrativos</small></div>' .
        '<div class="m-bars" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div></div>' .
        '<div class="m-preview-bottom"><span class="m-preview-check">' . publicIcon('check') . '</span><span>Pesquisa pós-estadia</span><small>Automação</small></div></div></div>' .
        '</div></section><section id="recursos" class="m-section"><div class="m-container"><div class="m-section-heading">' .
        '<p class="m-eyebrow">Recursos</p><h2>Quatro pilares em um só lugar</h2><p>Ferramentas para fidelizar hóspedes e acompanhar os resultados do programa.</p></div>' .
        '<div class="m-features">';
    foreach ([['wallet','Cashback','Defina percentuais, validade e limites. Acompanhe créditos, resgates e extratos.'],
        ['message','Comunicação','Edite mensagens por e-mail e WhatsApp para checkout, uso do saldo e pré-chegada.'],
        ['survey','Satisfação','Envie pesquisas após a estadia e acompanhe as respostas dos hóspedes.'],
        ['reviews','Análise de avaliações','Organize comentários por temas e sinais de sentimento para orientar a equipe.']] as [$icon,$title,$copy]) {
        echo '<article class="m-feature"><span class="m-feature-icon">' . publicIcon($icon) . '</span><h3>' . e($title) . '</h3><p>' . e($copy) . '</p></article>';
    }
    echo '</div></div></section>';
    if ($plans) {
        echo '<section id="planos" class="m-section m-steps-section"><div class="m-container"><div class="m-section-heading">' .
            '<p class="m-eyebrow">Planos</p><h2>Escolha seu plano</h2><p>O acesso é liberado após a aprovação do cadastro.</p></div><div class="m-steps">';
        foreach ($plans as $plan) {
            echo '<article><h3>' . e($plan['title']) . '</h3><p>' . e($plan['description']) . '</p><p><strong>' .
                ($plan['price_cents'] === null ? 'Sob consulta' : e(brMoney((int) $plan['price_cents'])) . ' / mês') .
                '</strong></p><a class="m-button m-button-outline" href="' .
                e('?page=register&plan=' . rawurlencode($plan['slug'])) . '">Escolher plano</a></article>';
        }
        echo '</div></div></section>';
    }
    echo '<section id="como-funciona" class="m-section m-steps-section"><div class="m-container">' .
        '<div class="m-section-heading"><p class="m-eyebrow">Como funciona</p><h2>Da estadia ao relacionamento</h2></div><div class="m-steps">' .
        '<article><span>01</span><h3>Registre a estadia</h3><p>Cadastre clientes e checkouts no painel ou integre o PMS pela API.</p></article>' .
        '<article><span>02</span><h3>Gere o cashback</h3><p>O crédito é calculado pelas regras do programa após o checkout.</p></article>' .
        '<article><span>03</span><h3>Acompanhe o retorno</h3><p>Consulte saldos, pesquisas, avaliações e indicadores em um painel.</p></article>' .
        '</div></div></section><section id="contato" class="m-section m-contact"><div class="m-container m-contact-grid">' .
        '<div><p class="m-eyebrow">Contato comercial</p><h2>Conheça o Cashplus para seu hotel</h2>' .
        '<p>Deixe seus dados para a equipe comercial entrar em contato sobre uma demonstração.</p></div><div class="m-contact-card">';
    flashView($notice);
    $old = $_SESSION['commercial_old'] ?? [];
    unset($_SESSION['commercial_old']);
    formStart('demo_request', 'home', null, false, '?page=home');
    field('name', 'Seu nome', $old['name'] ?? '', 'text', ['required' => true, 'maxlength' => 120, 'autocomplete' => 'name']);
    field('hotel', 'Hotel ou empresa', $old['hotel'] ?? '', 'text', ['required' => true, 'maxlength' => 160, 'autocomplete' => 'organization']);
    field('email', 'E-mail profissional', $old['email'] ?? '', 'email', ['required' => true, 'maxlength' => 254, 'autocomplete' => 'email']);
    field('phone', 'Telefone com DDD (opcional)', $old['phone'] ?? '', 'tel', ['maxlength' => 30, 'autocomplete' => 'tel']);
    echo '<div class="m-hp" aria-hidden="true"><label>Site <input name="website" tabindex="-1" autocomplete="off"></label></div>' .
        '<label class="check"><input type="checkbox" name="consent" value="1" required><span>Autorizo o contato sobre esta solicitação.</span></label>';
    button('Enviar solicitação', 'm-button m-button-primary');
    formEnd();
    echo '</div></div></section></main>';
    publicFooter();
    echo '</body></html>';
}
