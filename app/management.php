<?php
declare(strict_types=1);

require_once __DIR__ . '/desk_settings.php';
require_once __DIR__ . '/meta_connect.php';

function renderManagement(PDO $db, array $settings, array $user, string $page, ?int $id): void
{
    switch ($page) {
        case 'program':
            titleBlock('Regras de cashback', 'Defina o saldo gerado e os limites de utilização.');
            echo '<section class="panel narrow">';
            formStart('settings', 'program');
            field('program_name', 'Nome do programa', $settings['program_name'], 'text', ['required' => true]);
            field('rate', 'Cashback padrão (%)', decimalInput((int) $settings['rate_bps']), 'number', ['required' => true, 'min' => 0, 'max' => 100, 'step' => '0.01']);
            field('min', 'Saldo mínimo para resgate (R$)', decimalInput((int) $settings['min_redeem_cents']), 'number', ['required' => true, 'min' => 0, 'step' => '0.01']);
            field('max', 'Máximo por resgate (R$, zero sem limite)', decimalInput((int) $settings['max_redeem_cents']), 'number', ['required' => true, 'min' => 0, 'step' => '0.01']);
            field('cap', 'Máximo da compra atual (%, zero sem limite)', decimalInput((int) $settings['purchase_limit_bps']), 'number', ['required' => true, 'min' => 0, 'max' => 100, 'step' => '0.01']);
            field('months', 'Validade do crédito em meses', $settings['validity_months'], 'number', ['required' => true, 'min' => 1, 'max' => 120]);
            if (tenantAllows('advanced')) {
                field('points_per_real', 'Pontos por R$ 1 de estadia (zero desativa)', $settings['points_per_real'], 'number', ['required' => true, 'min' => 0, 'max' => 1000]);
                field('referral', 'Bônus por indicação (R$, zero desativa)', decimalInput((int) $settings['referral_cents']), 'number', ['required' => true, 'min' => 0, 'step' => '0.01']);
            }
            field('public_url', 'URL pública do Multicash', $settings['public_url'], 'url', ['required' => true]);
            button('Salvar regras');
            formEnd();
            echo '</section><p class="muted">As regras de perfil têm prioridade sobre o percentual padrão. A validade do cashback conta a partir do checkout. Pontos são um saldo separado e não expiram.</p>';
            break;
        case 'rewards':
            titleBlock('Catálogo de prêmios', 'Prêmios opcionais resgatados com pontos.');
            echo '<div class="toolbar">';
            linkButton('reward_redeem', 'Resgatar prêmio');
            if ($user['role'] === 'admin') linkButton('reward', 'Novo prêmio', null, [], 'secondary');
            echo '</div>';
            $rows = queryRows($db, 'SELECT * FROM point_rewards ORDER BY id DESC');
            PublicIds::prime('reward', array_column($rows, 'id'));
            tableOpen(['Prêmio','Descrição','Pontos','Estoque','Status','Ações']);
            foreach ($rows as $r) {
                echo '<tr><td>' . e($r['name']) . '</td><td>' . e($r['description']) . '</td><td>' . e($r['cost']) .
                    '</td><td>' . e($r['stock'] ?? 'Sem limite') . '</td><td>' . statusPill((bool) $r['active']) . '</td><td><div class="actions">';
                if ($user['role'] === 'admin') {
                    linkButton('reward', 'Editar', (int) $r['id'], [], 'secondary small');
                    actionButton('toggle', 'rewards', $r['active'] ? 'Desativar' : 'Ativar', (int) $r['id'], ['table' => 'point_rewards']);
                }
                echo '</div></td></tr>';
            }
            if (!$rows) tableEmpty(6);
            tableClose();
            break;
        case 'reward':
            $r = $id ? queryOne($db, 'SELECT * FROM point_rewards WHERE id=?', [$id]) : [];
            if ($id && !$r) { titleBlock('Prêmio não encontrado', 'Volte ao catálogo.'); break; }
            titleBlock($id ? 'Editar prêmio' : 'Novo prêmio', 'Defina custo em pontos e estoque.');
            echo '<section class="panel narrow">';
            formStart('reward_save', 'reward', $id);
            field('name', 'Nome do prêmio', $r['name'] ?? '', 'text', ['required' => true]);
            area('description', 'Descrição', $r['description'] ?? '', ['maxlength' => 1000]);
            field('cost', 'Custo em pontos', $r['cost'] ?? '', 'number', ['required' => true, 'min' => 1]);
            field('stock', 'Estoque opcional', $r['stock'] ?? '', 'number', ['min' => 0]);
            button();
            formEnd();
            echo '</section>';
            break;
        case 'reward_redeem':
            titleBlock('Resgatar prêmio', 'O resgate reserva o estoque e emite um voucher.');
            $options = ['' => 'Selecione o prêmio'];
            foreach (queryRows($db, 'SELECT id,name,cost FROM point_rewards WHERE active=1 AND (stock IS NULL OR stock>0) ORDER BY name') as $r) {
                $options[$r['id']] = $r['name'] . ' · ' . $r['cost'] . ' pontos';
            }
            echo '<section class="panel narrow">';
            formStart('reward_redeem', 'reward_redeem');
            hiddenField('request_key', bin2hex(random_bytes(24)));
            selectField('customer_id', 'Cliente', customerOptions($db), '', ['required' => true]);
            selectField('reward_id', 'Prêmio', $options, '', ['required' => true]);
            button('Emitir voucher');
            formEnd();
            echo '</section>';
            break;
        case 'vouchers':
            titleBlock('Vouchers', 'Consulte e valide os prêmios resgatados.');
            echo '<section class="panel narrow">';
            formStart('voucher_use', 'vouchers');
            field('code', 'Código do voucher', '', 'text', ['required' => true, 'maxlength' => 48]);
            button('Validar e utilizar');
            formEnd();
            echo '</section>';
            $rows = queryRows($db, 'SELECT v.*,c.name FROM vouchers v JOIN customers c ON c.id=v.customer_id ORDER BY v.id DESC LIMIT 200');
            tableOpen(['Cliente','Prêmio','Código','Status','Ação']);
            foreach ($rows as $v) {
                echo '<tr><td>' . e($v['name']) . '</td><td>' . e($v['reward_name']) . '</td><td><code>' . e($v['code']) .
                    '</code></td><td>' . e($v['status']) . '</td><td>';
                if ($v['status'] === 'issued' && $user['role'] === 'admin') {
                    actionButton('voucher_cancel', 'vouchers', 'Cancelar', null, ['code' => $v['code']], true);
                }
                echo '</td></tr>';
            }
            if (!$rows) tableEmpty(5);
            tableClose();
            break;
        case 'categories':
            titleBlock('Categorias', 'Organize os clientes por perfil de fidelidade.');
            echo '<div class="toolbar">';
            linkButton('stay_history', 'Vincular estadias antigas', null, [], 'secondary');
            echo '</div>';
            echo '<section class="panel narrow">';
            formStart('category', 'categories');
            field('name', 'Nome da categoria', '', 'text', ['required' => true, 'maxlength' => 80]);
            field('min_nights', 'Mínimo de diárias únicas (opcional)', '', 'number', ['min'=>0,'max'=>100000]);
            echo '<p class="muted">Categorias com mínimo são calculadas pelas noites do titular, sem duplicar quartos no mesmo período.</p>';
            button('Criar categoria');
            formEnd();
            echo '</section>';
            $rows = queryRows($db, 'SELECT * FROM categories ORDER BY name');
            tableOpen(['Categoria','Status','Ação']);
            foreach ($rows as $row) {
                echo '<tr><td>' . e($row['name']) . '</td><td>' . statusPill((bool) $row['active']) . '</td><td>';
                formStart('category', 'categories', (int) $row['id']);
                field('name', 'Nome', $row['name'], 'text', ['required'=>true,'maxlength'=>80]);
                field('min_nights', 'Mínimo de diárias', $row['min_nights'] ?? '', 'number', ['min'=>0,'max'=>100000]);
                button('Salvar', 'secondary small');
                formEnd();
                actionButton('toggle', 'categories', $row['active'] ? 'Desativar' : 'Ativar', (int) $row['id'], ['table' => 'categories']);
                echo '</td></tr>';
            }
            if (!$rows) tableEmpty(3);
            tableClose();
            break;
        case 'stay_history':
            titleBlock('Vincular estadias antigas', 'Associe uma estadia sem data de entrada à reserva do mesmo titular. O crédito existente permanece inalterado.');
            $rows = queryRows($db, 'SELECT s.id,s.external_id,s.checkout_date,c.name FROM stays s JOIN customers c ON c.id=s.customer_id
                WHERE s.arrival_date IS NULL AND s.cancelled=0 ORDER BY s.id DESC LIMIT 100');
            foreach ($rows as $row) {
                echo '<section class="panel narrow"><h2>' . e($row['external_id']) . '</h2><p>' . e($row['name']) .
                    ' · ' . e(dayDisplay($row['checkout_date'])) . '</p>';
                formStart('stay_history_save', 'stay_history', (int) $row['id']);
                field('reservation_external_id', 'Identificador externo da reserva do titular', '', 'text', ['required'=>true,'maxlength'=>120]);
                button('Vincular');
                formEnd();
                echo '</section>';
            }
            if (!$rows) echo '<p class="muted">Nenhuma estadia pendente de vínculo.</p>';
            break;
        case 'accelerators':
            titleBlock('Acelerador de cashback', 'Defina o percentual promocional para checkouts dentro do período.');
            echo '<p class="muted">O acelerador substitui a taxa de perfil durante o período. Em sobreposição, prevalece o início mais recente.</p>';
            $rows = queryRows($db, 'SELECT * FROM cashback_rules WHERE starts_on IS NOT NULL ORDER BY starts_on DESC,id DESC');
            foreach ([...$rows, null] as $row) {
                echo '<section class="panel narrow"><h2>' . ($row ? 'Editar acelerador' : 'Novo acelerador') . '</h2>';
                formStart('accelerator_save', 'accelerators', $row ? (int) $row['id'] : null);
                field('name', 'Nome', $row['name'] ?? '', 'text', ['required'=>true,'maxlength'=>100]);
                field('starts_on', 'Início', $row['starts_on'] ?? '', 'date', ['required'=>true]);
                field('ends_on', 'Fim', $row['ends_on'] ?? '', 'date', ['required'=>true]);
                field('rate', 'Cashback no período (%)', decimalInput((int) ($row['rate_bps'] ?? $settings['rate_bps'])), 'number',
                    ['required'=>true,'min'=>0,'max'=>100,'step'=>'0.01']);
                button();
                formEnd();
                if ($row) actionButton('toggle', 'accelerators', $row['active'] ? 'Desativar' : 'Ativar', (int) $row['id'], ['table'=>'cashback_rules']);
                echo '</section>';
            }
            break;
        case 'rules':
            titleBlock('Regras por perfil', 'Configure percentuais por categoria de cliente, tipo de estadia ou ambos.');
            echo '<div class="toolbar">';
            linkButton('rule', 'Nova regra');
            echo '</div><p class="muted">A regra mais específica prevalece. Em empate, o tipo de estadia tem prioridade e depois a regra mais recente.</p>';
            $rows = queryRows($db, 'SELECT r.*,c.name AS category FROM cashback_rules r LEFT JOIN categories c ON c.id=r.category_id WHERE r.starts_on IS NULL ORDER BY r.id DESC');
            PublicIds::prime('rule', array_column($rows, 'id'));
            tableOpen(['Regra','Categoria','Estadia','Percentual','Status','Ações']);
            foreach ($rows as $row) {
                echo '<tr><td>' . e($row['name']) . '</td><td>' . e($row['category'] ?? 'Todas') . '</td><td>' .
                    e($row['stay_type'] ?? 'Todos') . '</td><td>' . e(decimalInput((int) $row['rate_bps'])) . '%</td><td>' .
                    statusPill((bool) $row['active']) . '</td><td><div class="actions">';
                linkButton('rule', 'Editar', (int) $row['id'], [], 'secondary small');
                actionButton('toggle', 'rules', $row['active'] ? 'Desativar' : 'Ativar', (int) $row['id'], ['table' => 'cashback_rules']);
                echo '</div></td></tr>';
            }
            if (!$rows) tableEmpty(6, 'Sem regras específicas. O percentual padrão está em Regras de cashback.');
            tableClose();
            break;
        case 'rule':
            $r = $id ? queryOne($db, 'SELECT * FROM cashback_rules WHERE id=?', [$id]) : [];
            if ($id && !$r) { titleBlock('Regra não encontrada', 'Volte à lista de regras.'); break; }
            titleBlock($id ? 'Editar regra' : 'Nova regra', 'Deixe um filtro vazio para aplicar a todas as opções.');
            echo '<section class="panel narrow">';
            formStart('rule', 'rule', $id);
            field('name', 'Nome da regra', $r['name'] ?? '', 'text', ['required' => true]);
            selectField('category_id', 'Categoria', categoryOptions($db), $r['category_id'] ?? '');
            field('stay_type', 'Tipo de estadia opcional', $r['stay_type'] ?? '');
            field('rate', 'Cashback (%)', decimalInput((int) ($r['rate_bps'] ?? $settings['rate_bps'])), 'number', ['required' => true, 'min' => 0, 'max' => 100, 'step' => '0.01']);
            button();
            formEnd();
            echo '</section>';
            break;
        case 'whatsapp_connect':
            renderWhatsAppConnect($settings);
            break;
        case 'channels':
            titleBlock('Canais de envio', 'Configure os canais e ative as mensagens em Notificações.');
            echo '<section class="panel"><h2>Configuração dos envios automáticos</h2><ol><li>Configure o SMTP ou conecte o WhatsApp Business.</li><li>Em Notificações, personalize e ative cada evento e canal.</li><li>O cliente precisa autorizar o canal. A tarefa agendada processa a fila.</li></ol>';
            echo '<div class="actions">'; linkButton('whatsapp_connect', 'Conectar WhatsApp'); linkButton('notifications', 'Configurar notificações', null, [], 'secondary'); linkButton('outbox', 'Ver fila', null, [], 'secondary'); echo '</div></section>';
            echo '<section class="panel narrow">';
            formStart('channels', 'channels');
            echo '<h2>E-mail</h2>';
            field('smtp_host', 'Servidor SMTP', $settings['smtp_host']);
            field('smtp_port', 'Porta', $settings['smtp_port'], 'number', ['required' => true, 'min' => 1, 'max' => 65535]);
            selectField('smtp_mode', 'Segurança', ['starttls' => 'STARTTLS','tls' => 'TLS implícito'], $settings['smtp_mode']);
            field('smtp_user', 'Usuário SMTP', $settings['smtp_user'], 'text', ['autocomplete' => 'off']);
            field('smtp_secret', 'Senha SMTP nova', '', 'password', ['autocomplete' => 'new-password']);
            checkField('clear_smtp', 'Apagar senha SMTP armazenada');
            field('mail_from', 'E-mail remetente', $settings['mail_from'], 'email');
            echo '<h2>WhatsApp Business</h2><p class="muted">Conecte pela página de login ou informe as credenciais da API Cloud abaixo.</p>';
            field('wa_phone_id', 'ID do número de telefone', $settings['wa_phone_id']);
            field('wa_waba_id', 'ID da conta WhatsApp Business', $settings['wa_waba_id']);
            field('wa_version', 'Versão Graph configurada na Meta', $settings['wa_version'], 'text', ['placeholder' => 'vXX.X']);
            field('wa_secret', 'Token de acesso novo', '', 'password', ['autocomplete' => 'new-password']);
            checkField('clear_wa', 'Apagar token armazenado');
            button('Salvar canais');
            formEnd();
            echo '<p class="muted">Segredos existentes são preservados quando os campos ficam vazios. O envio depende do serviço de fila.</p></section>';
            break;
        case 'notifications':
            titleBlock('Notificações', 'Escolha o canal e edite a mensagem de cada evento.');
            $templates = queryRows($db, 'SELECT * FROM notification_templates ORDER BY event,channel');
            $map = [];
            foreach ($templates as $t) $map[$t['event']][$t['channel']] = $t;
            tableOpen(['Evento','E-mail','WhatsApp']);
            foreach (NOTICE_EVENTS as $event => $label) {
                echo '<tr><td><strong>' . e($label) . '</strong></td>';
                foreach (['email','whatsapp'] as $channel) {
                    $t = $map[$event][$channel];
                    echo '<td><div class="actions">' . statusPill((bool) $t['enabled']) ;
                    linkButton('notice', 'Configurar', null, ['event' => $event,'channel' => $channel], 'secondary small');
                    echo '</div></td>';
                }
                echo '</tr>';
            }
            tableClose();
            echo '<p class="muted">Os envios são processados pela tarefa agendada. Configure as credenciais em <a href="' . e(linkTo('channels')) . '">Canais de envio</a>. WhatsApp exige um modelo aprovado pela Meta.</p>';
            break;
        case 'notice':
            $event = is_string($_GET['event'] ?? null) ? $_GET['event'] : '';
            $channel = is_string($_GET['channel'] ?? null) ? $_GET['channel'] : '';
            if (!isset(NOTICE_EVENTS[$event]) || !in_array($channel, ['email','whatsapp'], true)) {
                titleBlock('Notificação indisponível', 'Selecione um evento na lista de notificações.');
                break;
            }
            $t = queryOne($db, 'SELECT * FROM notification_templates WHERE event=? AND channel=?', [$event,$channel]);
            titleBlock(NOTICE_EVENTS[$event] . ' · ' . ($channel === 'email' ? 'E-mail' : 'WhatsApp'), 'Personalize esta mensagem e escolha quando ativá-la.');
            echo '<section class="panel narrow">';
            formStart('notice', 'notice');
            hiddenField('event', $event);
            hiddenField('channel', $channel);
            if ($channel === 'email') {
                field('subject', 'Assunto', $t['subject'], 'text', ['required' => true, 'maxlength' => 180]);
            } else {
                field('template_name', 'Nome do modelo aprovado na Meta', $t['template_name'], 'text', ['maxlength' => 512, 'placeholder' => 'cashback_creditado_v1']);
                field('language', 'Idioma do modelo', $t['language'], 'text', ['required' => true, 'maxlength' => 10]);
                echo '<p class="muted">Status do modelo ' . e($t['status']) . '. O texto deve corresponder ao modelo aprovado pela Meta.</p>';
            }
            area('body', 'Mensagem', $t['body'], ['required' => true, 'maxlength' => 3000, 'rows' => 6]);
            echo '<p class="hint">Variáveis disponíveis</p><div class="tokens">';
            foreach (NOTICE_TOKENS as $token) echo '<code>{' . e($token) . '}</code>';
            echo '</div>';
            checkField('enabled', 'Ativar envio por este canal', (bool) $t['enabled']);
            button('Salvar mensagem');
            formEnd();
            if ($channel === 'whatsapp') {
                echo '<hr><p class="muted">Salve a mensagem antes de enviar o modelo para aprovação ou sincronizar o status.</p><div class="actions">';
                actionButton('meta_submit', 'notice', 'Enviar modelo à Meta', null, ['event' => $event, 'channel' => $channel], true);
                actionButton('meta_sync', 'notice', 'Sincronizar status', null, ['event' => $event, 'channel' => $channel]);
                echo '</div>';
            }
            echo '</section>';
            break;
        case 'outbox':
            titleBlock('Fila de envios', 'Acompanhe o processamento e as falhas dos canais.');
            $rows = queryRows($db, 'SELECT id,event_key,channel,status,attempts,last_error,available_at,sent_at FROM outbox ORDER BY id DESC LIMIT 200');
            tableOpen(['Evento','Canal','Agendado','Status','Tentativas','Detalhes','Ação']);
            foreach ($rows as $r) {
                echo '<tr><td>' . e($r['event_key']) . '</td><td>' . e($r['channel']) . '</td><td>' . e(localDate($r['available_at'])) .
                    '</td><td><span class="pill">' . e($r['status']) . '</span></td><td>' . e($r['attempts']) .
                    '</td><td>' . e($r['last_error'] ?? '—') . '</td><td>';
                if ($r['status'] === 'failed') actionButton('retry', 'outbox', 'Tentar novamente', (int) $r['id']);
                echo '</td></tr>';
            }
            if (!$rows) tableEmpty(7);
            tableClose();
            break;
        case 'survey_settings':
            titleBlock('Editar pesquisa de satisfação', 'Personalize os textos exibidos no portal do cliente.');
            echo '<section class="panel narrow">';
            formStart('survey_settings_save', 'survey_settings');
            field('survey_intro', 'Título da pesquisa', $settings['survey_intro'], 'text', ['required'=>true,'maxlength'=>160]);
            field('survey_question', 'Pergunta de recomendação', $settings['survey_question'], 'text', ['required'=>true,'maxlength'=>160]);
            field('survey_comment_label', 'Rótulo do comentário', $settings['survey_comment_label'], 'text', ['required'=>true,'maxlength'=>160]);
            field('survey_delay_hours', 'Enviar convite após quantas horas do checkout', $settings['survey_delay_hours'], 'number', ['required'=>true,'min'=>0,'max'=>720]);
            echo '<p class="muted">A nota de recomendação permanece de 0 a 10 para o cálculo do NPS. O novo prazo vale para os próximos convites.</p>';
            renderSurveyQuestionEditor(surveyQuestions($settings['survey_questions'] ?? null));
            button('Salvar pesquisa');
            formEnd();
            echo '</section>';
            break;
        case 'surveys':
            titleBlock('Pesquisas de satisfação', 'Respostas recebidas pelo portal após a estadia.');
            if ($user['role'] === 'admin') { echo '<div class="toolbar">'; linkButton('survey_settings', 'Editar pesquisa'); echo '</div>'; }
            $rows = queryRows($db, 'SELECT v.*,c.name,s.external_id FROM surveys v JOIN stays s ON s.id=v.stay_id
                JOIN customers c ON c.id=s.customer_id ORDER BY v.id DESC LIMIT 200');
            tableOpen(['Data','Cliente','Estadia','Nota','Comentário','Respostas adicionais']);
            foreach ($rows as $r) {
                echo '<tr><td>' . e(localDate($r['created_at'])) . '</td><td>' . e($r['name']) . '</td><td>' .
                    e($r['external_id']) . '</td><td>' . e($r['score']) . '</td><td>' . e($r['comment']) . '</td><td>';
                foreach (surveyQuestions($r['answers_json'] ?? null) as $answer) {
                    $value = $answer['answer'] ?? '';
                    echo '<p><strong>' . e($answer['question'] ?? '') . '</strong><br>' .
                        e(is_array($value) ? implode(', ', $value) : $value) . '</p>';
                }
                echo '</td></tr>';
            }
            if (!$rows) tableEmpty(6);
            tableClose();
            break;
        case 'draws':
            titleBlock('Sorteios', 'Selecione participantes por período e categoria.');
            echo '<div class="toolbar">';
            linkButton('draw', 'Novo sorteio');
            echo '</div>';
            $rows = queryRows($db, 'SELECT d.*,COUNT(m.customer_id) AS participants FROM draws d
                LEFT JOIN draw_members m ON m.draw_id=d.id GROUP BY d.id ORDER BY d.id DESC');
            PublicIds::prime('draw', array_column($rows, 'id'));
            tableOpen(['Sorteio','Período','Participantes','Ganhadores']);
            foreach ($rows as $r) {
                echo '<tr><td><a href="' . e(linkTo('draws', (int) $r['id'])) . '">' . e($r['title']) . '</a></td><td>' .
                    e(dayDisplay($r['starts_on']) . ' até ' . dayDisplay($r['ends_on'])) . '</td><td>' . e($r['participants']) .
                    '</td><td>' . e($r['winner_count']) . '</td></tr>';
            }
            if (!$rows) tableEmpty(4);
            tableClose();
            if ($id) {
                echo '<section class="panel"><h2>Participantes do sorteio #' . $id . '</h2>';
                $members = queryRows($db, 'SELECT c.name,m.winner FROM draw_members m JOIN customers c ON c.id=m.customer_id
                    WHERE m.draw_id=? ORDER BY m.winner DESC,c.name', [$id]);
                tableOpen(['Cliente','Resultado']);
                foreach ($members as $m) echo '<tr><td>' . e($m['name']) . '</td><td>' . ($m['winner'] ? 'Contemplado' : 'Participante') . '</td></tr>';
                if (!$members) tableEmpty(2);
                tableClose();
                echo '</section>';
            }
            break;
        case 'draw':
            titleBlock('Novo sorteio', 'Cada cliente com checkout elegível participa uma vez.');
            echo '<section class="panel narrow">';
            formStart('draw', 'draw');
            field('title', 'Nome do sorteio ou prêmio', '', 'text', ['required' => true]);
            field('start', 'Início do período', date('Y-m-01'), 'date', ['required' => true]);
            field('end', 'Fim do período', date('Y-m-d'), 'date', ['required' => true, 'max' => date('Y-m-d')]);
            selectField('category_id', 'Categoria', categoryOptions($db));
            field('count', 'Quantidade de contemplados', 1, 'number', ['required' => true, 'min' => 1, 'max' => 100]);
            checkField('confirm_draw', 'Confirmo a execução e a divulgação aos participantes pelos canais ativos.');
            button('Executar sorteio', 'primary', ['data-confirm' => 'Executar o sorteio agora?']);
            formEnd();
            echo '</section>';
            break;
        case 'campaigns':
            titleBlock('Campanhas', 'Agende mensagens e acompanhe a receita atribuída.');
            echo '<div class="toolbar">';
            linkButton('campaign', 'Nova campanha');
            echo '</div>';
            $rows = queryRows($db, 'SELECT * FROM campaigns ORDER BY id DESC');
            PublicIds::prime('campaign', array_column($rows, 'id'));
            tableOpen(['Campanha','Agendamento','Status','Receita atribuída','Custo total','ROI estimado','Ação']);
            foreach ($rows as $r) {
                $m = campaignMetrics($db, (int) $r['id']);
                echo '<tr><td>' . e($r['title']) . '</td><td>' . e(localDate($r['scheduled_at'])) . '</td><td>' .
                    e($r['status']) . '</td><td>' . e(brMoney((int) $m['revenue'])) . '</td><td>' .
                    e(brMoney((int) $m['cost'])) . '</td><td>' . ($m['roi'] === null ? '—' : e($m['roi']) . '%') . '</td><td>';
                if ($r['status'] !== 'queued') linkButton('campaign', 'Editar', (int) $r['id'], [], 'secondary small');
                echo '</td></tr>';
            }
            if (!$rows) tableEmpty(7);
            tableClose();
            echo '<p class="muted">ROI estimado usa receita atribuída menos custo da campanha e cashback, dividido pelo custo total.</p>';
            break;
        case 'campaign':
            $c = $id ? queryOne($db, 'SELECT * FROM campaigns WHERE id=?', [$id]) : [];
            if ($id && (!$c || $c['status'] === 'queued')) { titleBlock('Campanha indisponível', 'A campanha não pode ser editada.'); break; }
            $when = $c ? (new DateTimeImmutable($c['scheduled_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('Y-m-d\TH:i') : date('Y-m-d\TH:i', time() + 86400);
            titleBlock($id ? 'Editar campanha' : 'Nova campanha', 'Os canais ativos de Campanha receberão o texto configurado.');
            echo '<section class="panel narrow">';
            formStart('campaign', 'campaign', $id);
            field('title', 'Nome', $c['title'] ?? '', 'text', ['required' => true]);
            area('message', 'Mensagem da campanha', $c['message'] ?? '', ['required' => true, 'maxlength' => 1000]);
            selectField('category_id', 'Público', categoryOptions($db), $c['category_id'] ?? '');
            field('cost', 'Custo previsto da campanha (R$)', decimalInput((int) ($c['cost_cents'] ?? 0)), 'number', ['required' => true, 'min' => 0, 'step' => '0.01']);
            field('scheduled_at', 'Agendar para', $when, 'datetime-local', ['required' => true]);
            echo '<div class="actions">';
            button('Salvar rascunho', 'secondary');
            button('Agendar', 'primary', ['name' => 'schedule', 'value' => '1']);
            echo '</div>';
            formEnd();
            echo '</section>';
            break;
        case 'reports':
            titleBlock('Relatórios', 'Indicadores acumulados e exportações do programa.');
            $m = hotelMetrics($db, '0001-01-01');
            echo '<section class="panel"><h2>Resumo acumulado</h2><div class="metrics">';
            foreach (['Faturamento' => brMoney($m['revenue']), 'Cashback gerado' => brMoney($m['generated']),
                'Cashback utilizado' => brMoney($m['used']), 'Taxa de retorno' => $m['return_rate'] . '%',
                'Frequência' => $m['frequency'], 'NPS' => $m['nps'] ?? '—'] as $label => $value) {
                echo '<article class="metric"><span>' . e($label) . '</span><strong>' . e($value) . '</strong></article>';
            }
            echo '</div></section>';
            if ($user['role'] === 'admin') {
                echo '<section class="panel"><h2>Exportar CSV</h2><div class="actions">';
                foreach (['customers' => 'Clientes','stays' => 'Estadias','ledger' => 'Extrato','surveys' => 'Pesquisas'] as $key => $label) {
                    echo '<a class="secondary" href="' . e(tenantQuery(['page'=>'reports','export'=>$key])) . '">' . e($label) . '</a>';
                }
                echo '</div></section>';
            }
            break;
        case 'integrations':
            titleBlock('Integração PMS', 'Receba reservas, checkouts e avaliações pela API.');
            renderIntegrationTokens();
            echo '<section class="panel narrow"><h2>Chave de acesso</h2><p class="muted">' .
                ($settings['api_key_hash'] ? 'Chave ativa.' : 'Nenhuma chave ativa.') . '</p>';
            if (isset($_SESSION['new_api_key'])) {
                field('new_key', 'Copie a chave agora', $_SESSION['new_api_key'], 'text', ['readonly' => true]);
                unset($_SESSION['new_api_key']);
            }
            echo '<div class="actions">';
            actionButton('api_rotate', 'integrations', 'Gerar nova chave', null, [], true);
            if ($settings['api_key_hash']) actionButton('api_revoke', 'integrations', 'Revogar', null, [], true);
            echo '</div></section><section class="panel"><h2>Endpoints</h2><p>Envie JSON por POST com o cabeçalho <code>Authorization: Bearer CHAVE</code>.</p><pre>' .
                e(implode("\n", array_map(static fn($endpoint) => '?api=' . $endpoint,
                    ['checkout','balance','redeem','reservation','review']))) .
                '</pre><p class="muted">Consulte README.md para os contratos e exemplos.</p></section>';
            break;
        case 'users':
            titleBlock('Usuários', 'Gerencie os acessos ao painel.');
            echo '<section class="panel narrow">';
            formStart('user', 'users');
            field('name', 'Nome', '', 'text', ['required' => true]);
            field('email', 'E-mail', '', 'email', ['required' => true]);
            field('password', 'Senha inicial', '', 'password', ['required' => true, 'minlength' => 12, 'autocomplete' => 'new-password']);
            selectField('role', 'Perfil', ['operator' => 'Operador','admin' => 'Administrador'], 'operator');
            button('Criar usuário');
            formEnd();
            echo '</section>';
            $rows = queryRows($db, 'SELECT id,name,email,role,active FROM users ORDER BY name');
            tableOpen(['Nome','E-mail','Perfil','Status','Ação']);
            foreach ($rows as $r) {
                echo '<tr><td>' . e($r['name']) . '</td><td>' . e($r['email']) . '</td><td>' . e($r['role']) .
                    '</td><td>' . statusPill((bool) $r['active']) . '</td><td>';
                if ((int) $r['id'] !== (int) $user['id']) actionButton('toggle', 'users', $r['active'] ? 'Desativar' : 'Ativar', (int) $r['id'], ['table' => 'users']);
                echo '</td></tr>';
            }
            tableClose();
            break;
        case 'account':
            titleBlock('Minha conta', 'Altere a senha do seu acesso.');
            echo '<section class="panel narrow"><p>' . e($user['email']) . '</p>';
            formStart('password', 'account');
            field('current', 'Senha atual', '', 'password', ['required' => true, 'autocomplete' => 'current-password']);
            field('password', 'Nova senha', '', 'password', ['required' => true, 'minlength' => 12, 'autocomplete' => 'new-password']);
            field('confirm', 'Confirme a nova senha', '', 'password', ['required' => true, 'minlength' => 12, 'autocomplete' => 'new-password']);
            button('Alterar senha');
            formEnd();
            echo '</section>';
            break;
        case 'audit':
            titleBlock('Auditoria', 'Histórico das alterações e operações do sistema.');
            $rows = queryRows($db, 'SELECT a.*,u.name FROM audit a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 300');
            tableOpen(['Data','Responsável','Ação','Detalhes']);
            foreach ($rows as $r) echo '<tr><td>' . e(localDate($r['created_at'])) . '</td><td>' . e($r['name'] ?? 'Sistema / API') .
                '</td><td>' . e($r['action']) . '</td><td><code>' . e($r['details']) . '</code></td></tr>';
            if (!$rows) tableEmpty(4);
            tableClose();
            break;
        default:
            titleBlock('Painel', 'Selecione uma opção do menu.');
    }
}

function statusPill(bool $active): string
{
    return '<span class="pill ' . ($active ? 'on' : 'off') . '">' . ($active ? 'Ativo' : 'Inativo') . '</span>';
}
