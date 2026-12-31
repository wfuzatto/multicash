<?php
declare(strict_types=1);

require_once __DIR__ . '/validation.php';

function surveyQuestions(mixed $json): array
{
    if (!is_string($json) || $json === '') return [];
    $questions = json_decode($json, true);
    return is_array($questions) ? array_values($questions) : [];
}

function validateSurveyQuestions(mixed $rows): array
{
    if ($rows === null) return [];
    if (!is_array($rows) || count($rows) > 20) throw new ValidationException('Limite de 20 perguntas adicionais.');
    $result = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new ValidationException('Pergunta inválida.');
        $text = inputText($row['text'] ?? '', 160, false);
        if ($text === '') continue;
        $type = inputText($row['type'] ?? 'text', 20);
        if (!in_array($type, ['text','single','multiple'], true)) throw new ValidationException('Tipo de pergunta inválido.');
        $options = [];
        if ($type !== 'text') {
            $raw = inputText($row['options'] ?? '', 1800);
            foreach (preg_split('/\R/u', $raw) as $option) {
                $option = inputText($option, 160, false);
                if ($option !== '' && !in_array($option, $options, true)) $options[] = $option;
            }
            if (count($options) < 2 || count($options) > 10) throw new ValidationException('Informe de 2 a 10 alternativas distintas por pergunta.');
        }
        $result[] = ['text'=>$text, 'type'=>$type, 'options'=>$options];
    }
    return $result;
}

function surveyQuestionVersion(array $questions): string
{
    return hash('sha256', json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function surveyAnswers(array $questions, mixed $answers): array
{
    if (!is_array($answers)) throw new ValidationException('Respostas inválidas.');
    $result = [];
    foreach ($questions as $i => $q) {
        $value = $answers[$i] ?? ($q['type'] === 'multiple' ? [] : '');
        if ($q['type'] === 'text') {
            $value = inputText($value, 1000, false);
        } elseif ($q['type'] === 'single') {
            $value = inputText($value, 160, false);
            if ($value !== '' && !in_array($value, $q['options'], true)) throw new ValidationException('Alternativa inválida.');
        } else {
            if (!is_array($value) || count($value) > 10) throw new ValidationException('Alternativas inválidas.');
            $value = array_values(array_unique(array_map(static fn($v) => inputText($v, 160), $value)));
            foreach ($value as $v) if (!in_array($v, $q['options'], true)) throw new ValidationException('Alternativa inválida.');
        }
        $result[] = ['question'=>$q['text'], 'type'=>$q['type'], 'answer'=>$value];
    }
    return $result;
}

function renderSurveyQuestionEditor(array $questions): void
{
    echo '<div data-survey-editor><h3>Perguntas adicionais</h3><p class="muted">Adicione perguntas de texto ou de escolha. As respostas adicionais são opcionais.</p><div data-question-list>';
    foreach ($questions as $i => $q) renderSurveyQuestionRow((string) $i, $q);
    echo '</div><template data-question-template>';
    renderSurveyQuestionRow('__INDEX__', []);
    echo '</template><button type="button" class="secondary" data-add-question>Adicionar pergunta</button></div>';
}

function renderSurveyQuestionRow(string $i, array $q): void
{
    $prefix = 'survey_questions[' . $i . ']';
    echo '<fieldset class="survey-question-row" data-question-row><legend>Pergunta adicional</legend>';
    echo '<label>Enunciado<input required maxlength="160" name="' . e($prefix . '[text]') . '" value="' . e($q['text'] ?? '') . '"></label>';
    echo '<label>Tipo<select name="' . e($prefix . '[type]') . '">';
    foreach (['text'=>'Texto livre','single'=>'Uma alternativa','multiple'=>'Várias alternativas'] as $value=>$label) {
        echo '<option value="' . $value . '"' . (($q['type'] ?? 'text') === $value ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    echo '</select></label><label>Alternativas (uma por linha, para perguntas de escolha)<textarea maxlength="1800" name="' .
        e($prefix . '[options]') . '">' . e(implode("\n", $q['options'] ?? [])) . '</textarea></label>';
    echo '<button type="button" class="secondary small" data-remove-question>Remover pergunta</button></fieldset>';
}

function renderSurveyAnswerFields(array $questions): void
{
    hiddenField('survey_version', surveyQuestionVersion($questions));
    foreach ($questions as $i=>$q) {
        echo '<fieldset class="survey-question-row"><legend>' . e($q['text']) . '</legend>';
        if ($q['type'] === 'text') {
            echo '<textarea aria-label="' . e($q['text']) . '" name="answers[' . $i . ']" maxlength="1000"></textarea>';
        } else {
            $multiple = $q['type'] === 'multiple';
            foreach ($q['options'] as $option) {
                echo '<label class="survey-option"><input type="' . ($multiple ? 'checkbox' : 'radio') . '" name="answers[' . $i .
                    ']' . ($multiple ? '[]' : '') . '" value="' . e($option) . '"> ' . e($option) . '</label>';
            }
        }
        echo '</fieldset>';
    }
}
