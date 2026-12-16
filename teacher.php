<?php
declare(strict_types=1);
if (($competitionUser['role'] ?? '') !== 'teacher') { http_response_code(403); exit('Доступ запрещён.'); }
require __DIR__ . '/teacher-data.php';
$subjects = coursework([], [], [], new DateTimeImmutable(), true);
$route = is_string($_GET['subject'] ?? null) ? $_GET['subject'] : '';
if ($route === '') $route = (string) array_key_first($subjects);
if (!isset($subjects[$route])) { http_response_code(404); exit('Дисциплина не найдена.'); }
$groups = teacherGroups();
$group = is_string($_GET['group'] ?? null) ? $_GET['group'] : $groups[0];
if (!in_array($group, $groups, true)) {
    $group = $groups[0];
}
$subject = $subjects[$route];
$rows = teacherRoster($subject, $group);
$risk = count(array_filter($rows, static fn ($row) => $row['admitted'] === false));
$admitted = count(array_filter($rows, static fn ($row) => $row['admitted'] === true));
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $route . '-' . $group . '-students.csv"');
    $stream = fopen('php://output', 'wb');
    teacherCsv($stream, $rows);
    fclose($stream);
    exit;
}
$now = new DateTimeImmutable();
$weekdays = ['Понедельник','Вторник','Среда','Четверг','Пятница','Суббота','Воскресенье'];
$months = ['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
$date = $weekdays[(int)$now->format('N')-1] . ', ' . $now->format('j') . ' ' . $months[(int)$now->format('n')-1];
?>
<!doctype html>
<html lang="ru"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($subject['title']) ?> — <?= h($group) ?></title>
<link rel="stylesheet" href="/student-ui-v10.css"><link rel="stylesheet" href="/portal.css"><link rel="stylesheet" href="/student-layout-v18.css?v=21"><script src="/ui.js" defer></script>
</head><body class="with-rail teacher-body">
<aside class="rail" id="subject-menu" aria-label="Навигация преподавателя">
    <a class="brand" href="/"><span class="brandmark">П</span><span class="railname">Преподаватель</span></a>
    <nav><div class="railcaption"><span class="railname">Мои группы</span></div>
    <?php foreach ($groups as $item): ?>
        <a class="railitem <?= $item === $group ? 'selected' : '' ?>" href="/?subject=<?= h(rawurlencode($route)) ?>&amp;group=<?= h(rawurlencode($item)) ?>" <?= $item === $group ? 'aria-current="page"' : '' ?> aria-label="<?= h($item) ?>">
            <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h16v12H4z"/><path d="M8 10h8"/><path d="M8 14h5"/></svg></span><span class="railname"><?= h($item) ?></span><span class="tip" aria-hidden="true"><?= h($item) ?></span>
        </a>
    <?php endforeach; ?></nav>
</aside>
<main class="teacher-page">
    <header class="hero hero-subject"><div class="hero-copy"><p class="eyebrow"><?= h($date) ?></p><h1><?= h($subject['title']) ?></h1><p class="hero-description">Группа <?= h($group) ?></p></div>
        <div class="actions"><button class="ghost menu-toggle" type="button" aria-controls="subject-menu" aria-expanded="false">Меню</button><?php competitionLogoutForm(); ?></div>
    </header>
    <form class="course-picker" method="get" action="/">
        <input type="hidden" name="group" value="<?= h($group) ?>">
        <label for="course">Дисциплина</label>
        <select id="course" name="subject">
            <?php foreach ($subjects as $key => $course): ?>
                <option value="<?= h($key) ?>" <?= (string)$key === $route ? 'selected' : '' ?>><?= h($course['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="button event-edit">Показать</button>
    </form>
    <div class="metrics teacher-metrics">
        <div class="metric"><span>Студентов в группе</span><strong><?= count($rows) ?></strong><small><?= h($group) ?></small></div>
        <div class="metric teacher-risk-metric"><span>Менее 75% мероприятий</span><strong><?= $risk ?></strong><small>Студенты без допуска</small></div>
        <div class="metric"><span>Допущены к СК</span><strong><?= $admitted ?></strong><small>75% и более</small></div>
    </div>
    <section class="panel teacher-table"><div class="panelhead"><div><h2>Успеваемость студентов</h2><p class="muted">Текущий контроль</p></div>
        <a class="button event-edit" href="/?subject=<?= h(rawurlencode($route)) ?>&amp;group=<?= h(rawurlencode($group)) ?>&amp;export=csv">Экспорт CSV</a></div>
        <div class="tablewrap"><table><thead><tr><th scope="col">Студент</th><th scope="col">Выполнено</th><th scope="col" aria-sort="ascending">Выполнение, %</th><th scope="col">Баллы ТК</th><th scope="col">Статус допуска</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
            <tr class="<?= $row['admitted'] === false ? 'teacher-risk-row' : '' ?>"><th scope="row"><?= h($row['name']) ?></th><td><?= h($row['passed'] . ' из ' . $row['total']) ?></td><td class="teacher-percent"><strong><?= h(teacherPercent($row)) ?></strong><div class="control-progress"><progress max="100" value="<?= h($row['percent']) ?>" aria-label="<?= h('Выполнено ' . teacherPercent($row)) ?>"></progress><span class="control-threshold" aria-hidden="true"></span></div></td><td><?= h(formatScore($row['points'])) ?> / 40</td><td><span class="badge <?= $row['admitted'] ? 'matched' : 'not-admitted' ?>"><?= h(teacherStatus($row)) ?></span></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </section>
</main></body></html>
