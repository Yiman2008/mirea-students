<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/dashboard.php';
require dirname(__DIR__) . '/assignment-assistant.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$now = new DateTimeImmutable('2026-12-17 13:00');
$settings = ['minutes' => ['Срочная работа' => 80], 'currentControl' => [
    'sdo-1' => [['title' => 'Срочная работа', 'passGrade' => 5]],
]];
$data = ['grades' => [
    'courses' => [['id' => 1, 'title' => 'Дисциплина', 'rows' => [
        ['title' => 'Срочная работа', 'grade' => '—'],
        ['title' => 'Будущий проект', 'grade' => '—'],
        ['title' => 'Оценённая работа', 'grade' => '8 / 10'],
    ]]],
    'calendar' => [
        ['course' => 1, 'title' => 'Срочная работа', 'due' => '2026-12-18'],
        ['course' => 1, 'title' => 'Будущий проект', 'due' => '2026-12-28'],
    ],
]];
$plan = assignmentPlan(coursework($data, [], $settings, $now, false), $settings, $now);
$session = [];

putenv('MIREA_OLLAMA_MODEL');
check(assignmentAssistant($plan, $session)['status'] === 'disabled', 'No model configured');
putenv('MIREA_OLLAMA_MODEL=test-model');
putenv('MIREA_OLLAMA_HOST=http://127.0.0.1:11434');

$calls = 0;
$ask = function (string $host, array $request) use (&$calls): array {
    $calls++;
    check($host === 'http://127.0.0.1:11434' && $request['model'] === 'test-model', 'Ollama configuration');
    $items = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);
    check(count($items) === 2 && $items[0]['admission'] === true && $items[0]['status'] === 'unknown', 'Model receives the active assignments and admission data');
    return ['assignments' => [
        ['id' => $items[0]['id'], 'priority' => 'later', 'minutes' => 15, 'reason' => 'Начни с первого задания.'],
        ['id' => $items[1]['id'], 'priority' => 'urgent', 'minutes' => 110, 'reason' => 'Выдели время на проектирование.'],
        ['id' => 999, 'priority' => 'urgent', 'minutes' => 30, 'reason' => 'Неизвестная работа.'],
    ]];
};

$result = assignmentAssistant($plan, $session, $ask);
check($result['status'] === 'active', 'Validated model response');
check($result['groups']['urgent'][0]['minutes'] === 80, 'Deadline and configured estimate are preserved');
check($result['groups']['next'][0]['minutes'] === 110, 'Model estimate and one-level promotion are applied');
check(isset($result['groups']['next'][0]['assistantNote']), 'Model explanation is displayed');
check($result['groups']['later'][0]['minutes'] === 0, 'Completed work is preserved');
$expires = $session['assignmentAssistant']['expires'];
check(assignmentAssistant($plan, $session, $ask) === $result && $calls === 1
    && $session['assignmentAssistant']['expires'] === $expires, 'Cache reuses the result and preserves expiration');

$session = [];
$fallback = assignmentAssistant($plan, $session, static fn () => null);
check($fallback === ['groups' => $plan, 'status' => 'unavailable'], 'Ollama offline fallback');
echo "Assignment assistant integration checks passed.\n";
