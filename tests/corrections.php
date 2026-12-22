<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/app/desk_settings.php';
require_once dirname(__DIR__) . '/app/meta_connect.php';

testCase('cadastro, busca e crédito manual', function () {
    [$db,$service,$id] = fixture();
    same('feminino', customerSex('feminino'));
    invalid(fn() => customerSex('invalido'));
    $service->saveCustomer(['name'=>'Cliente Teste','cpf'=>'52998224725','sex'=>'feminino'], $id);
    same('feminino', queryOne($db, 'SELECT sex FROM customers WHERE id=?', [$id])['sex']);
    same($id, resolveCustomerLookup($db, '529.982.247-25'));
    same($id, customerLookupRows($db, 'Teste')[0]['id']);
    same([], customerLookupRows($db, 'Te'));
    $other = $service->saveCustomer(['name'=>'Cliente Teste']);
    invalid(fn() => resolveCustomerLookup($db, 'Cliente Teste'));
    $credit = $service->manualCredit($id, 5000, 'Ajuste', 'manual:1');
    same($credit, $service->manualCredit($id, 5000, 'Ajuste', 'manual:1'));
    invalid(fn() => $service->manualCredit($id, 5001, 'Ajuste', 'manual:1'));
    same(5000, $service->balance($id));
    $debit = $service->redeem($id, 1000, null, 'Balcão 1', 'web:1');
    same($debit, $service->redeem($id, 1000, null, 'Balcão 1', 'web:1'));
    same(4000, $service->balance($id));
    invalid(fn() => $service->reverse($credit));
    $service->reverse($debit);
    $service->reverse($credit);
    same(0, $service->balance($id));
    $db->exec('UPDATE settings SET purchase_limit_bps=5000 WHERE id=1');
    $service->manualCredit($id, 5000, 'Outro ajuste', 'manual:2');
    invalid(fn() => $service->redeem($id, 1000, null, 'Balcão 2', 'web:2'));
    $service->redeem($id, 1000, 2000, 'Compra', 'api:2');
});

testCase('edição da pesquisa e configuração Meta protegida', function () {
    [$db] = fixture();
    saveSurveySettings($db, ['survey_intro'=>'Sua estadia','survey_question'=>'Recomenda?',
        'survey_comment_label'=>'Comentário','survey_delay_hours'=>'12'], 1);
    same('Recomenda?', queryOne($db, 'SELECT survey_question FROM settings')['survey_question']);
    invalid(fn() => saveSurveySettings($db, ['survey_intro'=>'','survey_question'=>'Recomenda?',
        'survey_comment_label'=>'Comentário','survey_delay_hours'=>'12'], 1));
    saveMetaConnectSettings($db, ['wa_app_id'=>'123','wa_config_id'=>'456','wa_version'=>'v27.0','wa_app_secret'=>'segredo-teste'], 1);
    $settings = queryOne($db, 'SELECT * FROM settings');
    same('segredo-teste', openSecret($settings['wa_app_secret']));
    same(false, $settings['wa_app_secret'] === 'segredo-teste');
    $request = static function (string $url, ?string $bearer = null): array {
        if (str_contains($url, 'oauth/access_token')) return ['access_token'=>'token-teste'];
        if (str_contains($url, 'debug_token')) return ['data'=>['is_valid'=>true,'app_id'=>'123',
            'scopes'=>['whatsapp_business_management','whatsapp_business_messaging']]];
        return ['data'=>[['id'=>'789']]];
    };
    same(['4567','789','token-teste'], metaExchangeConnection($settings,
        ['code'=>'codigo','waba_id'=>'4567','phone_id'=>'789'], $request));
    invalid(fn() => metaExchangeConnection($settings, ['code'=>'codigo','waba_id'=>'4567','phone_id'=>'999'], $request));
});

testCase('migração da versão 6 preserva dados e mensagens personalizadas', function () {
    [$db,$service,$id] = fixture();
    $db->exec("ALTER TABLE customers DROP COLUMN sex;
        ALTER TABLE settings DROP COLUMN survey_intro; ALTER TABLE settings DROP COLUMN survey_question;
        ALTER TABLE settings DROP COLUMN survey_comment_label; ALTER TABLE settings DROP COLUMN wa_app_id;
        ALTER TABLE settings DROP COLUMN wa_config_id; ALTER TABLE settings DROP COLUMN wa_app_secret;
        UPDATE notification_templates SET body='Mensagem personalizada' WHERE event='credit' AND channel='email';
        PRAGMA user_version=6;");
    atomic($db, fn() => $db->exec(file_get_contents(dirname(__DIR__) . '/app/migrate-7.sql')));
    same(7, (int) $db->query('PRAGMA user_version')->fetchColumn());
    same($id, (int) queryOne($db, 'SELECT id FROM customers')['id']);
    same('Mensagem personalizada', queryOne($db, "SELECT body FROM notification_templates WHERE event='credit' AND channel='email'")['body']);
});
