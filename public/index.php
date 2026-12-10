<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app.php';
require dirname(__DIR__) . '/dashboard.php';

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
    if (($_GET['hackathons'] ?? '') === '1') {
        require dirname(__DIR__) . '/hackathons.php';
        exit;
    }
    if ($competitionUser['role'] === 'organizer') {
        if (($_GET['rating'] ?? '') === '1') {
            http_response_code(403);
            exit('Калькулятор доступен студентам.');
        }
        competitionRedirect('/?hackathons=1');
    }
}
if (($_GET['rating'] ?? '') === '1') {
    require dirname(__DIR__) . '/rating.php';
    exit;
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
$active = $subjects[$route] ?? null;
$all = array_merge([], ...array_column($subjects, 'tasks'));
$urgent = array_values(array_filter($all, fn ($task) => $task['priority'] === 'urgent'));
$next = array_values(array_filter($all, fn ($task) => $task['priority'] === 'next'));
$review = array_values(array_filter($all, fn ($task) => $task['priority'] === 'overdue'));
foreach ([&$urgent, &$next, &$review] as &$queue) {
    usort($queue, fn ($a, $b) => ($a['due']?->getTimestamp() ?? PHP_INT_MAX) <=> ($b['due']?->getTimestamp() ?? PHP_INT_MAX));
}
unset($queue);
$linked = count(array_filter($subjects, fn ($subject) => isset($subject['course'], $subject['pulse'])));
$verified = count(array_filter($subjects, fn ($subject) => $subject['score']['status'] === 'matched'));
$latest = $data['grades']['updated'] ?? null;
$weekdays = ['Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье'];
$months = ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
$todayLabel = $weekdays[(int)$now->format('N') - 1] . ', ' . $now->format('j') . ' ' . $months[(int)$now->format('n') - 1];

function h(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function privateLanIpv4(string $address): bool
{
    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        && preg_match('/^(?:10\.|172\.(?:1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $address) === 1;
}

function routeTo(string $id = ''): string {
    global $demo;
    return '/' . ($demo || $id ? '?' . http_build_query(($demo ? ['demo'=>1] : []) + ($id ? ['subject'=>$id] : [])) : '');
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
            </div>
            <div class="taskmeta">
                <strong class="taskdate <?= h($task['priority']) ?>"><?= h($task['due']?->format('d.m, H:i') ?? 'Без даты') ?></strong>
                <span>≈ <?= h($task['minutes']) ?> мин</span>
            </div>
        </article>
    <?php }
}

?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($active ? $active['title'] . ' · ' : '') ?>Учебный навигатор</title>
<link rel="stylesheet" href="style.css"><script src="ui.js" defer></script>
</head>
<body>
<div class="shell">
<aside class="rail" id="subject-menu" aria-label="Предметы">
    <a class="brand" href="<?= h(routeTo()) ?>"><span class="brandmark">У</span><span class="railname">Учебный навигатор</span></a>
    <nav>
        <a class="railitem <?= !$active ? 'selected' : '' ?>" href="<?= h(routeTo()) ?>" <?= !$active ? 'aria-current="page"' : '' ?>><span class="nav-icon" aria-hidden="true">⌂</span><span class="railname">Сегодня</span><span class="tip" aria-hidden="true">Сегодня</span></a>
        <div class="railcaption"><span class="railname">Предметы</span></div>
        <?php foreach ($subjects as $id => $item): ?>
            <a class="railitem <?= $active && $id === $route ? 'selected' : '' ?>" href="<?= h(routeTo($id)) ?>" aria-label="<?= h($item['title']) ?>" <?= $id === $route ? 'aria-current="page"' : '' ?>>
                <span class="nav-icon course-icon" aria-hidden="true"><?= h(preg_match('/^[\p{L}\p{N}]/u', $item['title'], $initial) ? $initial[0] : '•') ?></span>
                <span class="railname"><?= h($item['title']) ?></span><span class="tip" aria-hidden="true"><?= h($item['title']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
</aside>
<main>
    <header class="hero <?= $active ? 'hero-subject' : '' ?>">
        <div class="hero-copy">
            <p class="eyebrow"><?php if ($active): ?><a href="<?= h(routeTo()) ?>">Сегодня</a> <span aria-hidden="true">/</span> Успеваемость<?php else: ?><time datetime="<?= h($now->format('Y-m-d')) ?>"><?= h($todayLabel) ?></time><?php endif; ?></p>
            <h1><?= h($active['title'] ?? 'Сегодня') ?></h1>
            <p class="hero-description"><?= $active ? 'Оценки, текущий контроль и сроки' : 'Баллы по предметам и ближайшие дедлайны' ?></p>
        </div>
        <div class="actions">
            <button class="ghost menu-toggle" type="button" aria-controls="subject-menu" aria-expanded="false">Предметы</button>
            <a class="button ghost" href="/?rating=1">Калькулятор рейтинга</a>
            <?php if ($competition): ?>
                <a class="button ghost" href="/?hackathons=1">Хакатоны и команды</a>
                <?php competitionLogoutForm(); ?>
            <?php else: ?>
                <a class="button ghost" href="<?= $demo ? '/' : '/?demo=1' ?>"><?= $demo ? 'Мои данные' : 'Пример' ?></a>
            <?php endif; ?>
            <?php if ($student): ?><a class="button ghost" href="/connect">Подключить источники</a><?php endif; ?>
            <?php if (!$demo): ?>
                <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><button type="submit"><span class="button-icon" aria-hidden="true">↻</span>Обновить данные</button></form>
            <?php endif; ?>
            <?php if ($student): ?><form method="post" action="/logout"><button type="submit" class="ghost">Выйти</button></form><?php endif; ?>
        </div>
    </header>
    <?php if ($demo): ?><p class="notice">Демонстрационные данные</p><?php endif; ?>
    <?php foreach ($messages as $message): ?><p class="notice" role="status"><?= h($message) ?></p><?php endforeach; ?>
    <?php if (!$subjects && $student): ?>
        <p class="notice"><a href="/connect">Подключи СДО и «Пульс»</a>, чтобы загрузить свои предметы.</p>
    <?php elseif (!$subjects): ?>
        <p class="notice">Для первого импорта войди в СДО через <code>connect-account.cmd</code> и в «Пульс» через <code>connect-pulse.cmd</code>.</p>
    <?php endif; ?>
    <?php if (!$active): ?>
        <div class="metrics home-metrics">
            <a class="metric urgent-metric" href="#urgent-tasks"><span>Сегодня и завтра</span><strong><?= count($urgent) ?></strong><small>Задачи с ближайшим сроком</small></a>
            <div class="metric"><span>Проверить</span><strong><?= count($review) ?></strong><small>Работы с истёкшим сроком без оценки</small></div>
            <div class="metric coverage-metric"><span>Подключены оба источника</span><strong><?= $linked ?> <i>/</i> <?= count($subjects) ?></strong><small>Предметы с данными СДО и «Пульса»</small></div>
        </div>
        <section class="panel scoreboard">
            <header class="panelhead"><div><h2 id="scores-heading">Баллы по предметам</h2><p>Итоги СДО и «Пульса» с проверкой текущего контроля</p></div>
                <?php if ($subjects): ?><span class="score-coverage"><?= $verified ?> из <?= count($subjects) ?> сверено</span><?php endif; ?>
            </header>
            <?php if (!$subjects): ?><p class="empty">После импорта здесь появятся баллы по предметам.</p><?php else: ?>
                <div class="tablewrap" role="region" aria-labelledby="scores-heading" tabindex="0"><table>
                    <thead><tr><th scope="col">Предмет</th><th scope="col">Баллы всего</th><th scope="col">Итог СДО</th><th scope="col">Итог «Пульса»</th><th scope="col">Сверка</th></tr></thead>
                    <tbody><?php foreach ($subjects as $id => $item): $score = $item['score']; ?>
                        <tr>
                            <th scope="row"><a href="<?= h(routeTo($id)) ?>"><?= h($item['title']) ?></a></th>
                            <td data-label="Баллы всего"><strong class="scorevalue"><?= h($score['value'] === null ? '—' : formatScore($score['value'])) ?></strong><small><?= h($score['label']) ?></small></td>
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
        <div class="content-grid">
            <section class="panel primary" id="urgent-tasks">
                <header class="panelhead"><div><h2>Срочные задачи</h2><p>Сначала работы с ближайшим сроком</p></div><span class="count"><?= count($urgent) ?></span></header>
                <?php tasksList($urgent, 'Задач на сегодня и завтра среди загруженных сроков нет.'); ?>
            </section>
            <section class="panel">
                <header class="panelhead"><div><h2>Источники</h2><p>Оценки и сроки из СДО, посещаемость из «Пульса»</p></div></header>
                <dl class="sources"><div><dt>СДО</dt><dd><?= $latest ? h((new DateTimeImmutable($latest))->format('d.m, H:i')) : ($demo ? 'Пример' : 'Нет данных') ?></dd></div>
                <div><dt>«Пульс»</dt><dd><?= count(array_filter($subjects, fn ($item) => isset($item['pulse']))) ?> предметов</dd></div>
                </dl>
                <?php if (!$demo && !isset($data['grades']['calendar'])): ?><p class="empty">Календарь СДО ещё не загружен.</p><?php endif; ?>
            </section>
            <section class="panel"><header class="panelhead"><div><h2>Дальше по плану</h2><p>Задания со сроком позже завтрашнего дня</p></div></header><?php tasksList($next, 'Следующих задач с известным сроком пока нет.'); ?></section>
            <section class="panel"><header class="panelhead"><div><h2>Нужно проверить</h2><p>Просроченные задачи без оценки в СДО</p></div></header><?php tasksList($review, 'В загруженных данных нет таких просрочек.'); ?></section>
        </div>
    <?php else:
        $breakdown = $active['pulse']['breakdown'] ?? [];
        $attendance = $breakdown['attendance'] ?? null;
        $english = isEnglishCourse($active['title']) || ($breakdown['english'] ?? false) === true;
        $includesPractice = $english && ($breakdown['attendanceIncludesPractice'] ?? true);
        $attendanceLabel = $includesPractice ? 'Баллы за посещение' : 'Баллы за лекции';
        $achievement = $english ? $breakdown['achievements'] ?? null : null;
        $practice = $english ? $breakdown['practicePoints'] ?? null : null;
        $current = currentControlTotal($active['course'] ?? []);
        $total = count($active['tasks']);
        $graded = count(array_filter($active['tasks'], fn ($task) => $task['hasGrade']));
    ?>
        <div class="metrics">
            <div class="metric"><span>Текущий контроль</span><strong><?= h($current) ?></strong><small><?= $current === '—' ? 'В СДО нет отдельного итога' : 'По журналу СДО' ?></small></div>
            <div class="metric"><span><?= h($attendanceLabel) ?></span><strong><?= $attendance ? h(formatScore($attendance['value'])) : '—' ?></strong><small><?= $attendance ? 'Из ' . h(formatScore($attendance['max'])) . ' · «Пульс»' : 'Нет данных из «Пульса»' ?></small></div>
            <div class="metric"><span>Итог в СДО</span><strong><?= h(courseGradeTotal($active['course'] ?? [])) ?></strong><small><?= isset($active['course']['error']) ? 'Последние сохранённые данные' : 'По журналу дисциплины' ?></small></div>
        </div>
        <div class="content-grid">
            <section class="panel">
                <header class="panelhead"><div><h2>Работы с оценками</h2><p>По журналу и календарю СДО</p></div></header>
                <?php if ($total): ?>
                    <div class="progress-label"><strong><?= $graded ?> из <?= $total ?></strong></div>
                    <progress max="<?= $total ?>" value="<?= $graded ?>" aria-label="Работы с оценками в СДО"></progress>
                    <p class="empty">Для расчёта допуска нужны официальные отметки о выполнении текущего контроля.</p>
                <?php else: ?><p class="empty">Работы по этому предмету пока не загружены.</p><?php endif; ?>
            </section>
            <section class="panel">
                <header class="panelhead"><div><h2><?= $english ? 'Посещаемость и достижения' : 'Посещение лекций' ?></h2><p>По данным «Пульса»</p></div></header>
                <?php if ($attendance && $attendance['max'] > 0): ?>
                    <div class="bar"><div><span><?= h($attendanceLabel) ?></span><strong><?= h(formatScore($attendance['value'])) ?> из <?= h(formatScore($attendance['max'])) ?></strong></div><progress max="<?= h($attendance['max']) ?>" value="<?= h($attendance['value']) ?>" aria-label="<?= h($attendanceLabel) ?>"></progress></div>
                    <?php if ($includesPractice): ?><p class="empty">Баллы за практики входят в общую посещаемость.</p><?php endif; ?>
                <?php else: ?><p class="empty">Баллы за посещение пока не загружены.</p><?php endif; ?>
                <?php if ($english): ?>
                    <?php foreach (['Баллы за практики' => $practice, 'Баллы за достижения' => $achievement] as $label => $score): ?>
                        <?php if ($score && $score['max'] > 0): ?>
                            <div class="bar"><div><span><?= h($label) ?></span><strong><?= h(formatScore($score['value'])) ?> из <?= h(formatScore($score['max'])) ?></strong></div><progress max="<?= h($score['max']) ?>" value="<?= h($score['value']) ?>" aria-label="<?= h($label) ?>"></progress></div>
                        <?php elseif ($label === 'Баллы за достижения'): ?><p class="empty">Баллы за достижения пока не загружены.</p><?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        </div>
        <section class="panel report">
            <header class="panelhead"><div><h2>Работы в СДО</h2><p>Оценки и сроки выполнения</p></div><span class="count"><?= $total ?></span></header>
            <?php if ($active['tasks']): ?>
                <div class="tablewrap"><table>
                    <thead><tr><th>Задание</th><th>Срок</th><th>Оценка</th><th>Статус</th></tr></thead>
                    <tbody><?php foreach ($active['tasks'] as $task): ?>
                        <tr><th scope="row"><?= h($task['title']) ?></th><td><?= h($task['due']?->format('d.m, H:i') ?? '—') ?></td><td><?= h($task['grade'] === '' ? '—' : $task['grade']) ?></td>
                        <td><span class="badge <?= $task['priority'] === 'overdue' ? 'warn' : '' ?>"><?= $task['hasGrade'] ? 'Есть оценка' : ($task['priority'] === 'overdue' ? 'Срок прошёл' : 'Без оценки') ?></span></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php else: ?><p class="empty">Работы по этому предмету пока не загружены.</p><?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</div>
</body>
</html>
