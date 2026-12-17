<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/dashboard.php';
require dirname(__DIR__) . '/assignment-assistant.php';

$private = getenv('MIREA_PRIVATE_ACCESS') === '1';
$student = getenv('MIREA_STUDENT_INSTANCE') === '1';
$competition = !$private && !$student && getenv('MIREA_COMPETITION') === '1';
$host = $_SERVER['HTTP_HOST'] ?? '';
$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
$lanAddress = $competition ? (getenv('MIREA_COMPETITION_LAN') ?: '') : '';
$lanRequest = privateLanIpv4($lanAddress)
    && privateLanIpv4($remoteAddress)
    && preg_match('/^' . preg_quote($lanAddress, '/') . '(?::[0-9]{1,5})?$/D', $host);
$competitionDb = null;
$competitionUser = null;
if ($student) {
    $key = getenv('MIREA_INSTANCE_SECRET');
    if (!$key || !hash_equals($key, $_SERVER['HTTP_X_NAVIGATOR_KEY'] ?? '')) {
        header('Cache-Control: no-store');
        http_response_code(403);
        exit;
    }
    session_name('MIREASTUDENT');
} elseif ($private) {
    $owner = getenv('MIREA_TAILSCALE_OWNER');
    $login = $_SERVER['HTTP_TAILSCALE_USER_LOGIN'] ?? '';
    if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)
        || !$owner || !hash_equals(strtolower($owner), strtolower($login))) {
        header('Cache-Control: no-store');
        http_response_code(403);
        exit('Для доступа войди в Tailscale под аккаунтом владельца навигатора.');
    }
} elseif (!$lanRequest && !preg_match('/^(localhost|127\.0\.0\.1)(?::\d+)?$/iD', $host)) {
    http_response_code(400);
    exit('Открой сайт через 127.0.0.1.');
}
if ($private) session_name('MIREAPRIVATE');
if ($competition) {
    if (!$lanRequest && !in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Открой конкурсную версию на этом компьютере через 127.0.0.1.');
    }
    session_name('MIREACOMPETITION');
}
session_start(['cookie_httponly'=>true, 'cookie_secure'=>$private || $student, 'cookie_samesite'=>'Strict', 'use_strict_mode'=>true]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
if ($competition) {
    require dirname(__DIR__) . '/competition.php';
    try {
        $competitionDb = competitionDatabase();
        $competitionUser = competitionUser($competitionDb);
        if (!$competitionDb->query('SELECT 1 FROM demo_users LIMIT 1')->fetchColumn()) {
            http_response_code(503);
            exit('Сначала подготовь тестовые аккаунты через setup-competition.php.');
        }
    } catch (RuntimeException $exception) {
        error_log($exception->getMessage());
        http_response_code(503);
        exit('Конкурсная база недоступна. Проверь запуск setup-competition.php и расширение pdo_sqlite.');
    }
    if (!$competitionUser) {
        competitionLogin($competitionDb);
    }
    if (($_GET['logout'] ?? '') === '1' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        competitionCsrfCheck();
        $_SESSION = [];
        session_regenerate_id(true);
        competitionRedirect('/');
    }
    if ($competitionUser['role'] === 'teacher') {
        require dirname(__DIR__) . '/teacher.php';
        exit;
    }
    if (($_GET['hackathons'] ?? '') === '1') {
        require dirname(__DIR__) . '/hackathons.php';
        exit;
    }
    if ($competitionUser['role'] === 'organizer') {
        competitionRedirect('/?hackathons=1');
    }
}
$demo = $competition || ($_GET['demo'] ?? '') === '1';
$settings = $competition ? [] : config();
$now = new DateTimeImmutable();
$route = is_string($_GET['subject'] ?? null) ? $_GET['subject'] : '';
$messages = $_SESSION['messages'] ?? [];
unset($_SESSION['messages']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($demo || !hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Обнови страницу и попробуй снова.');
    }
    try {
        set_time_limit(600);
        $_SESSION['messages'] = refreshData();
    } catch (Throwable $error) {
        $_SESSION['messages'] = [$error instanceof RuntimeException ? $error->getMessage() : 'Ошибка обновления. Последние сохранённые данные доступны.'];
    }
    header('Location: ' . ($route !== '' ? '/?subject=' . rawurlencode($route) : '/'), true, 303);
    exit;
}

$data = [];
$pulse = [];
if (!$demo) {
    try {
        $db = database();
        $data = snapshots($db, (string) ($settings['subject'] ?? ''));
        $pulse = importedPulse($db);
    } catch (Throwable $error) {
        $messages[] = 'Не удалось открыть локальную базу.';
    }
}
$subjects = coursework($data, $pulse, $settings, $now, $demo);
$isCalendar = ($_GET['calendar'] ?? '') === '1';
$active = $isCalendar ? null : ($subjects[$route] ?? null);
if (!$isCalendar && !$active) {
    $assistant = assignmentAssistant(assignmentPlan($subjects, $settings, $now), $_SESSION);
    $plan = $assistant['groups'];
}
$verified = count(array_filter($subjects, fn ($subject) => $subject['score']['status'] === 'matched'));
$weekdays = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
$months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$todayLabel = $weekdays[(int)$now->format('N') - 1] . ', ' . $now->format('j') . ' ' . $months[(int)$now->format('n') - 1];

function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function renderPointBar(string $label, array $score): void {
    ?>
    <div class="bar point-bar"><div><span><?= h($label) ?></span><strong><?= $score['value'] === null ? 'Нет данных' : h(formatScore($score['value']) . ' из ' . $score['max']) ?></strong></div>
        <?php if ($score['value'] === null): ?><div class="point-track-missing" aria-label="<?= h($label . ': нет данных, максимум ' . $score['max']) ?>"></div>
        <?php else: ?><progress max="<?= h($score['max']) ?>" value="<?= h($score['value']) ?>" aria-label="<?= h($label) ?>"></progress><?php endif; ?>
    </div>
    <?php
}
function privateLanIpv4(string $address): bool
{
    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        && preg_match('/^(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $address) === 1;
}

function routeTo(string $id = ''): string {
    global $demo, $competition;
    $demo = $demo ?? $competition;
    return '/' . ($demo || $id ? '?' . http_build_query(($demo ? ['demo'=>1] : []) + ($id ? ['subject'=>$id] : [])) : '');
}
function renderRail(array $subjects, string $page, string $route, bool $competition): void {
    global $demo;
    ?>
<aside class="rail" id="subject-menu" aria-label="Навигация">
    <a class="brand" href="<?= h(routeTo()) ?>"><span class="brandmark">С</span><span class="railname">Студент</span></a>
    <nav>
        <a class="railitem <?= $page === 'home' ? 'selected' : '' ?>" href="<?= h(routeTo()) ?>" <?= $page === 'home' ? 'aria-current="page"' : '' ?>><span class="nav-icon" aria-hidden="true">⌂</span><span class="railname">Главная</span><span class="tip" aria-hidden="true">Главная</span></a>
        <a class="railitem <?= $page === 'calendar' ? 'selected' : '' ?>" href="<?= h('/?' . http_build_query(($demo ?? false) ? ['calendar'=>1, 'demo'=>1] : ['calendar'=>1])) ?>" aria-label="Календарь" <?= $page === 'calendar' ? 'aria-current="page"' : '' ?>><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4M17 3v4M3 10h18M8 14h2M14 14h2M8 17h2"/></svg></span><span class="railname">Календарь</span><span class="tip" aria-hidden="true">Календарь</span></a>
        <?php if ($competition): ?>
            <a class="railitem <?= $page === 'teams' ? 'selected' : '' ?>" href="/?hackathons=1" aria-label="Подбор команд" <?= $page === 'teams' ? 'aria-current="page"' : '' ?>><span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M21 20v-2a6 6 0 0 0-4-5.7"/></svg></span><span class="railname">Подбор команд</span></a>
        <?php endif; ?>
        <div class="railcaption"><span class="railname">Предметы</span></div>
        <?php foreach ($subjects as $id => $item): ?>
            <a class="railitem <?= $page === 'subject' && $id === $route ? 'selected' : '' ?>" href="<?= h(routeTo($id)) ?>" aria-label="<?= h($item['title']) ?>" <?= $id === $route ? 'aria-current="page"' : '' ?>>
                <span class="nav-icon course-icon" aria-hidden="true"><?= h(preg_match('/^[\p{L}\p{N}]/u', $item['title'], $initial) ? $initial[0] : '•') ?></span>
                <span class="railname"><?= h($item['title']) ?></span><span class="tip" aria-hidden="true"><?= h($item['title']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>
    <?php
}

function taskLink(string $url): bool {
    $parts = parse_url($url);
    return ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') === 'online-edu.mirea.ru'
        && empty($parts['user']) && empty($parts['pass']) && str_starts_with($parts['path'] ?? '', '/mod/');
}
function tasksList(array $tasks, string $empty): void {
    if (!$tasks) { ?><p class="empty"><?= h($empty) ?></p><?php return; }
    foreach ($tasks as $task) { ?>
        <article class="task">
            <span class="taskdot <?= h($task['priority']) ?>" aria-hidden="true"></span>
            <div class="tasktext">
                <a class="topic" href="<?= h(routeTo($task['subjectId'])) ?>"><?= h($task['subject']) ?></a>
                <h3><?php if (taskLink($task['url'])): ?><a href="<?= h($task['url']) ?>" target="_blank" rel="noopener"><?= h($task['title']) ?></a><?php else: ?><?= h($task['title']) ?><?php endif; ?></h3>
                <?php if ($task['note']): ?><p><?= h($task['note']) ?></p><?php endif; ?>
                <?php if (isset($task['assistantNote'])): ?><p><?= h($task['assistantNote']) ?></p><?php endif; ?>
            </div>
            <div class="taskmeta">
                <strong class="taskdate <?= h($task['priority']) ?>"><?= h($task['due']?->format('d.m, H:i') ?? 'Без даты') ?></strong>
                <span><?= $task['minutes'] > 0 ? '≈ ' : '' ?><?= h($task['minutes']) ?> мин</span>
            </div>
        </article>
    <?php }
}

function assessmentIsPassFail(string $assessmentType): bool
{
    return preg_match('/зач[её]т/iu', $assessmentType) === 1 && preg_match('/экзамен/iu', $assessmentType) !== 1;
}

function forecastResult(?float $points, string $assessmentType, ?bool $admitted = null): array
{
    if ($points === null) {
        return ['label' => '—', 'kind' => 'unknown', 'note' => 'Недостаточно данных'];
    }
    if (assessmentIsPassFail($assessmentType)) {
        $passed = $points >= 40 && $admitted === true;
        return [
            'label' => $passed ? 'Зачёт' : 'Незачёт',
            'kind' => $passed ? 'good' : 'bad',
            'note' => $passed ? 'По сумме баллов и допуску' : ($points < 40 ? 'Пока меньше 40 баллов' : 'Необходим допуск к СК'),
        ];
    }
    $grade = $points >= 80 ? 5 : ($points >= 60 ? 4 : ($points >= 40 ? 3 : 2));
    return [
        'label' => (string) $grade,
        'kind' => $grade >= 4 ? 'good' : ($grade === 3 ? 'mid' : 'bad'),
        'note' => $admitted === false && $grade > 2 ? 'По баллам хватает, но пока нет допуска' : match ($grade) {
            5 => 'Отлично',
            4 => 'Хорошо',
            3 => 'Удовлетворительно',
            default => 'Пока ниже порога оценки',
        },
    ];
}

function whatIfEvents(array $subject): array
{
    $result = [];
    foreach ($subject['course']['controlEvents'] ?? [] as $event) {
        $title = trim((string) ($event['title'] ?? ''));
        $max = $event['maxGrade'] ?? null;
        $pass = $event['passGrade'] ?? null;
        if ($title === '' || !is_numeric($max) || !is_numeric($pass) || $pass <= 0 || $pass > $max) return [];
        $rows = array_values(array_filter($subject['course']['rows'] ?? [], fn ($row) => empty($row['total']) && comparisonKey($row['title'] ?? '') === comparisonKey($title)));
        if (count($rows) !== 1 || !isset($rows[0]['grade'])) return [];
        $grade = trim((string) $rows[0]['grade']);
        $value = pointsFromGrade($grade);
        if ($value === null && !preg_match('/^(?:[-—–]+|нет оценки|не оценено|not graded)?$/iu', $grade)) return [];
        $initial = $value ?? 0;
        if ($initial < 0 || $initial > $max) return [];
        $result[] = ['title'=>$title, 'max'=>(float)$max, 'pass'=>(float)$pass, 'initial'=>$initial, 'graded'=>$value !== null];
    }
    return $result;
}

?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($isCalendar ? 'Календарь' : ($active['title'] ?? 'Главная')) ?></title>
<link rel="stylesheet" href="/student-ui-v10.css"><link rel="stylesheet" href="/student-whatif-v13.css"><?php if (!$isCalendar && !$active): ?><link rel="stylesheet" href="/student-home-v17.css?v=home20"><?php endif; ?><script src="/student-whatif-v13.js" defer></script><?php if ($isCalendar): ?><link rel="stylesheet" href="/student-calendar-v15.css"><?php endif; ?><link rel="stylesheet" href="/student-layout-v18.css?v=21">
</head>
<body>
<div class="shell">
<?php renderRail($subjects, $isCalendar ? 'calendar' : ($active ? 'subject' : 'home'), $route, $competition); ?>
<main>
    <header class="hero <?= $active ? 'hero-subject' : '' ?>">
        <div class="hero-copy">
            <p class="eyebrow"><time datetime="<?= h($now->format('Y-m-d')) ?>"><?= h($todayLabel) ?></time></p>
            <h1><?= h($isCalendar ? 'Календарь' : ($active['title'] ?? 'Главная')) ?></h1>
            <p class="hero-description"><?= $isCalendar ? 'Контрольные мероприятия, тесты и сроки сдачи' : ($active ? h($active['assessmentType']) : 'Баллы по предметам и план выполнения заданий') ?></p>
        </div>
        <div class="actions">
            <button class="ghost menu-toggle" type="button" aria-controls="subject-menu" aria-expanded="false">Предметы</button>
            <?php if ($competition): ?>
                <?php competitionLogoutForm(); ?>
            <?php else: ?>
                <a class="button ghost" href="<?= $demo ? '/' : '/?demo=1' ?>"><?= $demo ? 'Мои данные' : 'Пример' ?></a>
            <?php endif; ?>
            <?php if ($student): ?><a class="button ghost" href="/connect">Подключить источники</a><?php endif; ?>
            <?php if (!$demo): ?>
                <form method="post" data-refresh><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button type="submit"><span class="button-icon" aria-hidden="true">↻</span>Обновить данные</button></form>
            <?php endif; ?>
            <?php if ($student): ?><form method="post" action="/logout"><button type="submit" class="ghost">Выйти</button></form><?php endif; ?>
        </div>
    </header>
    <?php foreach ($messages as $message): ?><p class="notice" role="status"><?= h($message) ?></p><?php endforeach; ?>
    <?php if (!$subjects && $student): ?>
        <p class="notice"><a href="/connect">Подключи СДО и «Пульс»</a>, чтобы загрузить свои предметы.</p>
    <?php elseif (!$subjects): ?>
        <p class="notice">Для первого импорта войди в СДО через <code>node import.mjs login</code> и в «Пульс» через <code>node import.mjs setup</code>.</p>
    <?php endif; ?>
    <?php if ($isCalendar): ?>
        <?php require dirname(__DIR__) . '/calendar.php'; ?>
    <?php elseif (!$active): ?>
        <div class="metrics home-metrics">
            <a class="metric urgent-metric" href="#urgent-tasks"><span>Сделать сейчас</span><strong><?= count($plan['urgent']) ?></strong></a>
            <a class="metric" href="#next-tasks"><span>Запланировать на ближайшие дни</span><strong><?= count($plan['next']) ?></strong></a>
        </div>
        <section class="panel scoreboard">
            <header class="panelhead"><div><h2 id="scores-heading">Баллы по предметам</h2><p>Сводка по предметам текущего семестра</p></div>

            </header>
            <?php if (!$subjects): ?><p class="empty">После импорта здесь появятся баллы по предметам.</p><?php else: ?>
                <div class="tablewrap" role="region" aria-labelledby="scores-heading" tabindex="0"><table>
                    <thead><tr><th scope="col">Предмет</th><th scope="col">Баллы всего</th><th scope="col">Итог СДО</th><th scope="col">Итог «Пульса»</th><th scope="col">Сверка</th></tr></thead>
                    <tbody><?php foreach ($subjects as $id => $item): $score = $item['score']; ?>
                        <tr>
                            <th scope="row"><a href="<?= h(routeTo($id)) ?>"><?= h($item['title']) ?></a></th>
                            <td data-label="Баллы всего"><strong class="scorevalue"><?= h($score['value'] === null ? '—' : formatScore($score['value'])) ?></strong></td>
                            <td class="source-score" data-label="СДО"><?= h($score['sdo'] === null ? '—' : formatScore($score['sdo'])) ?></td>
                            <td class="source-score" data-label="«Пульс»"><?= h($score['pulse'] === null ? '—' : formatScore($score['pulse'])) ?></td>
                            <td class="score-check"><?php if ($score['note'] !== ''): ?><span class="badge <?= h($score['status']) ?>"><?= h($score['note']) ?></span>
                                <?php elseif ($score['status'] === 'partial'): ?>Часть баллов
                                <?php else: ?>Нет второго итога для сверки<?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </section>
        <section aria-labelledby="plan-heading">
            <h2 id="plan-heading">ИИ-помощник</h2>
            <p class="empty"><?= match ($assistant['status']) {
                'active' => 'Модель уточнила план.',
                'partial' => 'Модель уточнила часть плана.',
                'unavailable' => 'Модель недоступна. План рассчитан по правилам.',
                'empty' => 'Активных заданий для анализа нет.',
                default => 'План рассчитан по правилам. Модель не настроена.',
            } ?></p>
            <div class="content-grid home-task-grid">
                <?php foreach ([
                    'urgent' => ['Сделать сейчас', 'Срочных работ нет.'],
                    'next' => ['Запланировать на ближайшие дни', 'Работ для ближайших дней нет.'],
                    'later' => ['Можно отложить', 'Нет работ, которые можно отложить.'],
                ] as $group => [$label, $empty]): ?>
                    <section class="panel<?= $group === 'urgent' ? ' primary' : '' ?>" id="<?= h($group) ?>-tasks">
                        <header class="panelhead"><h3><?= h($label) ?></h3><span class="count"><?= count($plan[$group]) ?></span></header>
                        <?php tasksList($plan[$group], $empty); ?>
                    </section>
                <?php endforeach; ?>
            </div>
        </section>
    <?php else:
        $breakdown = $active['pulse']['breakdown'] ?? [];
        $attendance = $breakdown['attendance'] ?? null;
        $attendanceLabel = 'Баллы за посещаемость';
        $pointBars = disciplinePointBars($active);
        $current = currentControlTotal($active['course'] ?? []);
        $currentValue = pointsFromGrade($current);
        $currentMax = 40.0;
        $total = count($active['tasks']);
        $control = $active['controlProgress'];
        $percentLabel = $control['percent'] === null ? '—' : formatScore(round($control['percent'], 1)) . '%';
        $overallForecast = forecastResult($active['score']['value'], $active['assessmentType'], $control['admitted']);
        $whatIf = whatIfEvents($active);
        $canSimulate = $control['percent'] !== null && $currentValue !== null && $active['score']['value'] !== null
            && $whatIf && count($whatIf) === $control['total']
            && abs(array_sum(array_column($whatIf, 'initial')) - $currentValue) < 0.00001
            && abs(array_sum(array_column($whatIf, 'max')) - $currentMax) < 0.00001;
    ?>
        <div class="metrics">
            <div class="metric"><span>Текущий контроль</span><strong><?= h($current) ?></strong><small><?= $current === '—' ? 'В СДО нет отдельного итога' : 'По журналу СДО' ?></small></div>
            <div class="metric"><span><?= h($attendanceLabel) ?></span><strong><?= $attendance ? h(formatScore($attendance['value'])) : '—' ?></strong></div>
            <div class="metric total-forecast-metric"><span>Общее кол-во баллов</span><strong><?= h($active['score']['value'] === null ? '—' : formatScore($active['score']['value'])) ?></strong>
                <div class="total-forecast"><span><?= assessmentIsPassFail($active['assessmentType']) ? 'Прогноз зачёта' : 'Прогноз оценки' ?></span><b><?= h($overallForecast['label']) ?></b></div>
                <small class="total-forecast-note"><?= h($overallForecast['note']) ?></small>
            </div>
        </div>
        <div class="content-grid">
            <section class="panel">
                <header class="panelhead"><div><h2>Выполнение текущего контроля</h2><p>Порог допуска к экзамену или зачёту — 75%</p></div></header>
                <?php if ($control['total'] !== null): ?>
                    <div class="progress-label control-progress-label"><strong><?= h($percentLabel) ?></strong><span>Сдано <?= $control['passed'] ?> из <?= $control['total'] ?></span></div>
                    <?php if ($control['percent'] !== null): ?>
                        <div class="control-progress"><progress max="100" value="<?= h($control['percent']) ?>" aria-label="Процент сданных мероприятий текущего контроля"></progress><span class="control-threshold" aria-hidden="true"></span></div>
                        <p class="control-scale"><span>0%</span><span>75%</span><span>100%</span></p>
                    <?php else: ?><p class="empty">Неизвестен статус <?= $control['unknown'] ?> мероприятий. Точный процент пока недоступен.</p><?php endif; ?>
                    <p class="control-status"><span class="badge <?= $control['admitted'] === true ? 'matched' : ($control['admitted'] === false ? 'not-admitted' : '') ?>"><?= $control['admitted'] === true ? 'Допуск получен' : ($control['admitted'] === false ? 'Допуска нет' : 'Допуск не определён') ?></span>
                    <?php if ($control['admitted'] === false && $control['unknown'] === 0): ?><span>До допуска: <?= $control['needed'] - $control['passed'] ?> меропр.</span><?php endif; ?></p>

                <?php else: ?><p class="empty">Нет данных о контрольных мероприятиях и порогах их сдачи. Допуск пока не определён.</p><?php endif; ?>
            </section>
            <section class="panel point-panel">
                <header class="panelhead"><div><h2>Баллы по дисциплине</h2><p><?= $demo ? 'Демонстрационные баллы' : 'По данным СДО и «Пульса»' ?></p></div></header>
                <?php foreach (array_slice($pointBars, 0, 3, true) as $label => $score): ?>
                    <?php renderPointBar($label, $score); ?>
                <?php endforeach; ?>
                <details class="extra-points">
                    <summary class="extra-points-toggle"><span class="when-closed">Показать дополнительные баллы</span><span class="when-open">Скрыть дополнительные баллы</span><span class="extra-chevron" aria-hidden="true"></span></summary>
                    <?php foreach (array_slice($pointBars, 3, null, true) as $label => $score): ?>
                        <?php renderPointBar($label, $score); ?>
                    <?php endforeach; ?>
                </details>
            </section>
        </div>
        <section class="panel whatif-panel" aria-labelledby="whatif-heading"<?php if ($canSimulate): ?> data-whatif data-assessment="<?= h($active['assessmentType']) ?>" data-current-control="<?= h($currentValue) ?>" data-current-total="<?= h($active['score']['value']) ?>"<?php endif; ?>>
            <header class="panelhead"><div><h2 id="whatif-heading">Что, если?</h2></div><?php if ($canSimulate): ?><button type="button" class="whatif-reset" data-whatif-reset>Сбросить</button><?php endif; ?></header>
            <?php if ($canSimulate): ?>
                <div class="whatif-events">
                    <?php foreach ($whatIf as $i => $event): ?>
                        <div class="whatif-event" data-event data-initial="<?= h($event['initial']) ?>" data-pass="<?= h($event['pass']) ?>">
                            <label class="whatif-event-title" for="whatif-<?= $i ?>">Контрольное мероприятие <?= $i + 1 ?></label>
                            <div class="whatif-range-head"><span>Предполагаемые баллы</span><strong data-score><?= h(formatScore($event['initial'])) ?> из <?= h(formatScore($event['max'])) ?></strong></div>
                            <input id="whatif-<?= $i ?>" class="whatif-range" type="range" min="0" max="<?= h($event['max']) ?>" step="<?= h(floor($event['max']) === $event['max'] && floor($event['initial']) === $event['initial'] && floor($event['pass']) === $event['pass'] ? 1 : 0.1) ?>" value="<?= h($event['initial']) ?>" aria-describedby="whatif-hint-<?= $i ?>" data-whatif-range>
                            <div class="whatif-hint" id="whatif-hint-<?= $i ?>"><span>Порог: <?= h(formatScore($event['pass'])) ?></span><span><?= $event['graded'] ? 'Сейчас: ' . h(formatScore($event['initial'])) : 'Без оценки' ?></span></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="whatif-stats" aria-live="polite" aria-atomic="true">
                    <article class="whatif-stat"><span>Баллы текущего контроля</span><strong data-whatif-control><?= h(formatScore($currentValue)) ?> / 40</strong><small>Было: <?= h(formatScore($currentValue)) ?> / 40</small></article>
                    <article class="whatif-stat"><span>Выполнение ТК</span><strong data-whatif-percent><?= h($percentLabel) ?></strong><small data-whatif-admission><?= $control['admitted'] ? 'Допуск получен' : 'Допуска нет' ?></small></article>
                    <article class="whatif-stat"><span>Общее кол-во баллов</span><strong data-whatif-total><?= h(formatScore($active['score']['value'])) ?></strong><small>Было: <?= h(formatScore($active['score']['value'])) ?></small></article>
                    <article class="whatif-stat whatif-result"><span><?= assessmentIsPassFail($active['assessmentType']) ? 'Прогноз зачёта' : 'Прогноз оценки' ?></span><strong data-whatif-forecast><?= h($overallForecast['label']) ?></strong><small data-whatif-forecast-note><?= h($overallForecast['note']) ?></small></article>
                </div>
            <?php else: ?><p class="empty">Недостаточно данных о баллах и порогах контрольных мероприятий.</p><?php endif; ?>
        </section>
        <section class="panel report">
            <header class="panelhead"><div><h2>Работы в СДО</h2><p>Оценки и сроки выполнения</p></div><span class="count"><?= $total ?></span></header>
            <?php if ($active['tasks']): ?>
                <div class="tablewrap"><table>
                    <thead><tr><th>Задание</th><th>Срок</th><th>Оценка</th><th>Статус</th></tr></thead>
                    <tbody><?php
                    $eventNumbers = array_flip(array_column($active['course']['controlEvents'] ?? [], 'title'));
                    $reportTasks = $active['tasks'];
                    usort($reportTasks, static fn($a, $b) =>
                        ($eventNumbers[$a['title']] ?? PHP_INT_MAX) <=> ($eventNumbers[$b['title']] ?? PHP_INT_MAX));
                    foreach ($reportTasks as $task):
                        $number = $eventNumbers[$task['title']] ?? null;
                        $reportName = $number === null ? $task['title'] : 'Контрольное мероприятие ' . ($number + 1);
                    ?>
                        <tr><th scope="row"><?= h($reportName) ?></th><td><?= h($task['due']?->format('d.m, H:i') ?? '—') ?></td><td><?= h($task['grade'] === '' ? '—' : $task['grade']) ?></td>
                        <td><span class="badge <?= $task['priority'] === 'overdue' && $task['status'] === 'unknown' ? 'warn' : '' ?>"><?= match ($task['status']) {
                            'submitted' => 'Отправлено на проверку',
                            'completed' => 'Выполнено',
                            'revision' => 'На доработке',
                            'in-progress' => 'В работе',
                            default => $task['hasGrade'] ? 'Есть оценка' : ($task['priority'] === 'overdue' ? 'Срок прошёл' : 'Без оценки'),
                        } ?></span></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php else: ?><p class="empty">Работы по этому предмету пока не загружены.</p><?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</div>
</body>
</html>
