<?php
declare(strict_types=1);

require_once __DIR__ . '/survey_questions.php';

function saveSurveySettings(PDO $db, array $data, int $actor): void
{
    $intro = inputText($data['survey_intro'] ?? '', 160);
    $question = inputText($data['survey_question'] ?? '', 160);
    $comment = inputText($data['survey_comment_label'] ?? '', 160);
    $delay = inputInt($data['survey_delay_hours'] ?? '', 0, 720);
    $questions = validateSurveyQuestions($data['survey_questions'] ?? []);
    $json = json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    atomic($db, function () use ($db,$intro,$question,$comment,$delay,$actor,$json): void {
        executeSql($db, 'UPDATE settings SET survey_intro=?,survey_question=?,survey_comment_label=?,survey_delay_hours=?,survey_questions=? WHERE id=1',
            [$intro,$question,$comment,$delay,$json]);
        auditEvent($db, $actor, 'survey.settings');
    });
}
