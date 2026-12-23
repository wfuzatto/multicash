<?php
declare(strict_types=1);

function reservationStatuses(): array
{
    return ['confirmed' => 'Confirmada','cancelled' => 'Cancelada','checked_in' => 'Check-in realizado','checked_out' => 'Checkout realizado'];
}

function renderEngagement(PDO $db, array $user, string $page, ?int $id): void
{
    if ($page === 'reservations') {
        titleBlock('Reservas', 'Acompanhe as chegadas sincronizadas e os avisos pré-chegada.');
        echo '<div class="toolbar">';
        linkButton('reservation', 'Nova reserva');
        echo '</div><p class="muted">O worker enfileira avisos para reservas confirmadas dentro da antecedência configurada em Regras de cashback.</p>';
        $rows = queryRows($db, 'SELECT r.*,c.name FROM reservations r JOIN customers c ON c.id=r.customer_id ORDER BY r.arrival_date DESC,r.id DESC LIMIT 200');
        PublicIds::prime('reservation', array_column($rows, 'id'));
        tableOpen(['Reserva','Cliente','Chegada','Status','Ação']);
        foreach ($rows as $r) {
            echo '<tr><td>' . e($r['external_id']) . '</td><td>' . e($r['name']) . '</td><td>' .
                e(dayDisplay($r['arrival_date'])) . '</td><td>' . e(reservationStatuses()[$r['status']]) . '</td><td>';
            linkButton('reservation', 'Editar', (int) $r['id'], [], 'secondary small');
            echo '</td></tr>';
        }
        if (!$rows) tableEmpty(5);
        tableClose();
        return;
    }
    if ($page === 'reservation') {
        $r = $id ? queryOne($db, 'SELECT * FROM reservations WHERE id=?', [$id]) : [];
        if ($id && !$r) { titleBlock('Reserva não encontrada', 'Volte à lista de reservas.'); return; }
        titleBlock($id ? 'Editar reserva' : 'Nova reserva', 'O identificador deve ser único e estável no PMS.');
        echo '<section class="panel narrow">';
        formStart('reservation_save', 'reservations');
        field('external_id', 'Identificador da reserva', $r['external_id'] ?? '', 'text', ['required' => true, 'readonly' => (bool) $id, 'maxlength' => 120]);
        selectField('customer_id', 'Cliente', customerOptions($db), $r['customer_id'] ?? '', ['required' => true]);
        field('arrival_date', 'Data de chegada', $r['arrival_date'] ?? date('Y-m-d'), 'date', ['required' => true]);
        selectField('status', 'Status', reservationStatuses(), $r['status'] ?? 'confirmed');
        button('Salvar reserva');
        formEnd();
        echo '</section>';
        return;
    }
    if ($page === 'review') {
        $r = $id ? queryOne($db, 'SELECT * FROM external_reviews WHERE id=?', [$id]) : [];
        if ($id && !$r) { titleBlock('Avaliação não encontrada', 'Volte à análise de avaliações.'); return; }
        titleBlock($id ? 'Editar avaliação externa' : 'Nova avaliação externa', 'A origem e o identificador distinguem avaliações repetidas.');
        echo '<section class="panel narrow">';
        formStart('review_save', 'review', $id);
        field('source', 'Origem', $r['source'] ?? '', 'text', ['required' => true, 'maxlength' => 80, 'readonly' => (bool) $id]);
        field('external_id', 'Identificador na origem', $r['external_id'] ?? '', 'text', ['required' => true, 'maxlength' => 120, 'readonly' => (bool) $id]);
        field('review_date', 'Data da avaliação', $r['review_date'] ?? date('Y-m-d'), 'date', ['required' => true]);
        field('rating', 'Nota', $id ? decimalInput((int) $r['rating_hundredths']) : '', 'number', ['required' => true, 'min' => '0.01', 'max' => 10, 'step' => '0.01']);
        selectField('rating_scale', 'Escala da nota', [5 => 'Até 5','10' => 'Até 10'], $r['rating_scale'] ?? 5);
        area('body', 'Comentário', $r['body'] ?? '', ['maxlength' => 5000]);
        button('Salvar avaliação');
        formEnd();
        echo '</section>';
        return;
    }
    titleBlock('Análise de avaliações', 'Respostas das pesquisas e avaliações externas recebidas pelo sistema.');
    $period = is_string($_GET['period'] ?? null) && in_array($_GET['period'], ['30','90','365','all'], true) ? $_GET['period'] : '90';
    $from = $period === 'all' ? '0001-01-01' : (new DateTimeImmutable('today'))->modify('-' . ((int) $period - 1) . ' days')->format('Y-m-d');
    echo '<div class="toolbar"><div class="segmented">';
    foreach (['30' => '30 dias','90' => '90 dias','365' => '365 dias','all' => 'Tudo'] as $key => $label) {
        echo '<a' . attrs(['href' => linkTo('reviews', null, ['period' => $key]), 'class' => $period === (string) $key ? 'selected' : null]) . '>' . e($label) . '</a>';
    }
    echo '</div><div class="actions">';
    if ($user['role'] === 'admin') linkButton('review', 'Nova avaliação');
    echo '</div></div>';
    $insights = reviewInsights($db, $from);
    if ($user['role'] === 'admin') {
        $reviewIds = array_column(array_filter($insights['recent'], static fn($r) => (int) $r['is_external'] === 1), 'record_id');
        PublicIds::prime('review', $reviewIds);
    }
    echo '<div class="metrics">';
    foreach (['positivo' => 'Positivo','negativo' => 'Negativo','misto' => 'Misto','indefinido' => 'Indefinido','sem_texto' => 'Sem texto'] as $key => $label) {
        echo '<article class="metric"><span>' . e($label) . '</span><strong>' . e($insights['counts'][$key]) . '</strong></article>';
    }
    echo '</div><section class="panel"><h2>Temas mencionados</h2><p class="muted">Uma avaliação pode mencionar vários temas. A classificação usa palavras e negações em português e pode exigir revisão humana.</p>';
    if (!$insights['topics']) echo '<p class="muted">Nenhum tema identificado.</p>';
    foreach ($insights['topics'] as $topic => $count) echo '<p>' . e($topic) . ' <strong>' . e($count) . '</strong></p>';
    echo '</section><section class="panel"><h2>Avaliações recentes</h2>';
    tableOpen(['Data','Origem','Nota','Sentimento','Temas','Comentário','Ação']);
    foreach ($insights['recent'] as $r) {
        echo '<tr><td>' . e(dayDisplay($r['review_date'])) . '</td><td>' . e($r['source']) . '</td><td>' .
            e($r['rating'] . '/' . $r['scale']) . '</td><td>' . e(str_replace('_', ' ', $r['sentiment'])) .
            '</td><td>' . e(implode(', ', $r['topics'])) . '</td><td>' . e($r['body']) . '</td><td>';
        if ((int) $r['is_external'] === 1 && $user['role'] === 'admin') linkButton('review', 'Editar', (int) $r['record_id'], [], 'secondary small');
        echo '</td></tr>';
    }
    if (!$insights['recent']) tableEmpty(7);
    tableClose();
    echo '<p class="muted">A tabela mostra até 200 registros. Os indicadores incluem todo o período.</p></section>';
    if ($user['role'] === 'admin') {
        echo '<section class="panel narrow"><h2>Importar avaliações</h2><p class="muted">CSV UTF-8 separado por ponto e vírgula, com até 1 MB e 1.000 linhas. Colunas source, external_id, review_date, rating e body.</p>';
        formStart('review_import', 'reviews', null, true);
        field('csv', 'Arquivo CSV', '', 'file', ['required' => true, 'accept' => '.csv,text/csv']);
        button('Importar CSV');
        formEnd();
        echo '</section>';
    }
}
