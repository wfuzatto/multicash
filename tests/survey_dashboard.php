<?php
declare(strict_types=1);

testCase('Perguntas personalizadas e respostas validadas', function (): void {
    [$db,$service,$customer] = fixture();
    $config = ['survey_intro'=>'Sua experiência','survey_question'=>'Recomendaria?',
        'survey_comment_label'=>'Comentário','survey_delay_hours'=>'12','survey_questions'=>[
            ['text'=>'Como foi o atendimento?','type'=>'single','options'=>"Bom\nRegular"],
            ['text'=>'Quais serviços usou?','type'=>'multiple','options'=>"Piscina\nRestaurante"],
            ['text'=>'Sugestões','type'=>'text','options'=>'']
        ]];
    saveSurveySettings($db, $config, 1);
    $questions = surveyQuestions(queryOne($db, 'SELECT survey_questions FROM settings')['survey_questions']);
    same(3, count($questions));
    invalid(fn() => validateSurveyQuestions([['text'=>'Teste','type'=>'single','options'=>'Única']]));
    $stay = $service->checkout($customer, 'PESQ1', 100000, 'A', date('Y-m-d'));
    $answers = [0=>'Bom',1=>['Piscina','Restaurante'],2=>'Obrigado'];
    invalid(fn() => $service->survey($customer, (int) $stay['id'], 9, '', $answers, 'versao-antiga'));
    invalid(fn() => $service->survey($customer, (int) $stay['id'], 9, '', [0=>'Inválida'], surveyQuestionVersion($questions)));
    $service->survey($customer, (int) $stay['id'], 9, '', $answers, surveyQuestionVersion($questions));
    $stored = surveyQuestions(queryOne($db, 'SELECT answers_json FROM surveys')['answers_json']);
    same(['Piscina','Restaurante'], $stored[1]['answer']);
    $config['survey_questions'] = [];
    saveSurveySettings($db, $config, 1);
    same('Como foi o atendimento?', surveyQuestions(queryOne($db, 'SELECT answers_json FROM surveys')['answers_json'])[0]['question']);
});

testCase('Resumo conta clientes únicos com resgate não estornado', function (): void {
    [$db,$service,$customer] = fixture();
    $service->checkout($customer, 'DASH1', 100000, 'A', date('Y-m-d'));
    $service->redeem($customer, 1000, 10000, 'Compra', 'dash1');
    $service->redeem($customer, 1000, 10000, 'Compra', 'dash2');
    $m = hotelMetrics($db, date('Y-m-d'));
    same(1, $m['redeemers']);
    same(1, $m['customers']);
    same(100000, $m['ltv']);
    same(0, $m['surveys']);
});
