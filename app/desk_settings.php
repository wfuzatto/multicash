<?php
declare(strict_types=1);

function saveSurveySettings(PDO $db, array $data, int $actor): void
{
    $intro = inputText($data['survey_intro'] ?? '', 160);
    $question = inputText($data['survey_question'] ?? '', 160);
    $comment = inputText($data['survey_comment_label'] ?? '', 160);
    $delay = inputInt($data['survey_delay_hours'] ?? '', 0, 720);
    atomic($db, function () use ($db,$intro,$question,$comment,$delay,$actor): void {
        executeSql($db, 'UPDATE settings SET survey_intro=?,survey_question=?,survey_comment_label=?,survey_delay_hours=? WHERE id=1',
            [$intro,$question,$comment,$delay]);
        auditEvent($db, $actor, 'survey.settings');
    });
}
