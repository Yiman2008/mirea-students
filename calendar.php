<?php
declare(strict_types=1);

// Dates of openings are explicit source data, not inferred from submission deadlines.
$calendarTz = new DateTimeZone('Europe/Moscow');
$calendarToday = $now->setTimezone($calendarTz)->format('Y-m-d');
function calendarDate(string $value, DateTimeZone $tz): ?DateTimeImmutable {
    if (!preg_match('/^(?:19|20)\d{2}-\d{2}-\d{2}$/D', $value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
    return $date && $date->format('Y-m-d') === $value ? $date : null;
}
function calendarUrl(string $month, string $day = ''): string {
    global $demo;
    return '/?' . http_build_query(($demo ? ['demo'=>1] : []) + ['calendar'=>1, 'month'=>$month] + ($day !== '' ? ['day'=>$day] : []));
}
$monthParam = is_string($_GET['month'] ?? null) ? $_GET['month'] : '';
$monthStart = calendarDate($monthParam . '-01', $calendarTz) ?? new DateTimeImmutable(substr($calendarToday,0,7) . '-01', $calendarTz);
$monthKey = $monthStart->format('Y-m');
$selected = is_string($_GET['day'] ?? null) ? $_GET['day'] : '';
if (!calendarDate($selected, $calendarTz) || substr($selected,0,7) !== $monthKey) $selected = '';
$eventsByDay = [];
foreach ($subjects as $id=>$subject) {
    foreach ($subject['course']['controlEvents'] ?? [] as $i=>$event) {
        $schedule = $event['schedule'] ?? null;
        if (!is_array($schedule) || !in_array($schedule[0] ?? '', ['kr','test'], true)) continue;
        $start = calendarDate((string)($schedule[1] ?? ''), $calendarTz);
        if (!$start) continue;
        $end = calendarDate((string)($schedule[2] ?? ''), $calendarTz);
        $isKr = $schedule[0] === 'kr';
        $note = $isKr && $end && $end >= $start ? 'Контрольная неделя: ' . $start->format('d.m') . ' – ' . $end->format('d.m') : ($isKr ? 'Начало контрольного мероприятия' : '');
        $eventsByDay[$start->format('Y-m-d')][] = ['kind'=>$schedule[0], 'label'=>$isKr ? 'Открывается КР' : 'Открывается тест', 'subject'=>$subject['title'], 'subjectId'=>$id, 'title'=>$event['title'] ?? ('Контрольное мероприятие ' . ($i+1)), 'note'=>$note, 'time'=>''];
    }
    foreach ($subject['tasks'] ?? [] as $task) {
        if (!$task['due']) continue;
        $due = $task['due']->setTimezone($calendarTz);
        $eventsByDay[$due->format('Y-m-d')][] = ['kind'=>'due','label'=>'Срок сдачи','subject'=>$subject['title'],'subjectId'=>$id,'title'=>$task['title'],'note'=>'','time'=>$due->format('H:i')];
    }
}
ksort($eventsByDay);
$monthEvents = array_filter($eventsByDay, fn($d)=>substr($d,0,7)===$monthKey, ARRAY_FILTER_USE_KEY);
$displayEvents = $selected !== '' ? array_intersect_key($monthEvents, [$selected=>true]) : $monthEvents;
$monthNames = ['Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'];
$weekdayNames = ['Пн','Вт','Ср','Чт','Пт','Сб','Вс'];
$gridStart = $monthStart->modify('-' . ((int)$monthStart->format('N')-1) . ' days');
$gridCount = (int)ceil(((int)$monthStart->format('N')-1+(int)$monthStart->format('t'))/7)*7;
?>
<section class="panel calendar-panel" aria-labelledby="calendar-heading">
    <header class="calendar-header"><div><h2 id="calendar-heading"><?= h($monthNames[(int)$monthStart->format('n')-1] . ' ' . $monthStart->format('Y')) ?></h2></div>
        <nav class="calendar-nav" aria-label="Выбор месяца"><a class="button calendar-arrow" aria-label="Предыдущий месяц" href="<?= h(calendarUrl($monthStart->modify('-1 month')->format('Y-m'))) ?>">‹</a><a class="button" href="<?= h(calendarUrl(substr($calendarToday,0,7),$calendarToday)) ?>">Следующий месяц</a><a class="button calendar-arrow" aria-label="Следующий месяц" href="<?= h(calendarUrl($monthStart->modify('+1 month')->format('Y-m'))) ?>">›</a></nav>
    </header>
    <div class="calendar-legend"><span><i class="cal-dot cal-kr"></i>Начало недели КР</span><span><i class="cal-dot cal-test"></i>Открытие теста</span><span><i class="cal-dot cal-due"></i>Срок сдачи</span></div>
    <div class="calendar-grid">
        <?php foreach ($weekdayNames as $weekday): ?><div class="cal-weekday"><?= h($weekday) ?></div><?php endforeach; ?>
        <?php for ($i=0;$i<$gridCount;$i++): $date=$gridStart->modify('+' . $i . ' days'); $key=$date->format('Y-m-d'); $inMonth=$date->format('Y-m')===$monthKey; $dayEvents=$eventsByDay[$key] ?? []; ?>
            <?php if (!$inMonth): ?><div class="cal-day cal-outside"><span class="cal-number"><?= h($date->format('j')) ?></span></div><?php else: ?>
            <a class="cal-day<?= $key===$calendarToday ? ' cal-today' : '' ?><?= $key===$selected ? ' cal-selected' : '' ?>" href="<?= h(calendarUrl($monthKey,$key)) ?>#calendar-events" aria-label="<?= h($date->format('d.m.Y') . ', событий: ' . count($dayEvents)) ?>" <?= $key===$selected ? 'aria-current="date"' : '' ?>>
                <span class="cal-number"><?= h($date->format('j')) ?></span>
                <span class="cal-mobile-count"><?php foreach (array_unique(array_column($dayEvents,'kind')) as $kind): ?><i class="cal-dot cal-<?= h($kind) ?>"></i><?php endforeach; ?></span>
                <span class="cal-previews"><?php foreach (array_slice($dayEvents,0,2) as $ev): ?><span class="cal-preview cal-<?= h($ev['kind']) ?>"><b><?= h($ev['label']) ?></b><span><?= h($ev['subject']) ?></span></span><?php endforeach; ?><?php if(count($dayEvents)>2): ?><span class="cal-more">+ ещё <?= count($dayEvents)-2 ?></span><?php endif; ?></span>
            </a><?php endif; ?>
        <?php endfor; ?>
    </div>
</section>
<section class="panel calendar-events" id="calendar-events" aria-labelledby="calendar-events-heading">
    <header class="panelhead"><div><h2 id="calendar-events-heading"><?= h($selected !== '' ? 'События на ' . calendarDate($selected,$calendarTz)->format('d.m.Y') : 'События месяца') ?></h2></div><?php if ($selected !== ''): ?><a class="button" href="<?= h(calendarUrl($monthKey)) ?>#calendar-events">Весь месяц</a><?php endif; ?></header>
    <?php if (!$displayEvents): ?><p class="empty">На выбранный период событий нет.</p><?php endif; ?>
    <?php foreach ($displayEvents as $key=>$dayEvents): ?>
        <div class="cal-agenda-day"><h3><?= h(calendarDate($key,$calendarTz)->format('d.m')) ?></h3><div class="cal-agenda-items">
            <?php foreach ($dayEvents as $ev): ?><article class="cal-agenda-item"><div><span class="cal-agenda-label cal-<?= h($ev['kind']) ?>"><?= h($ev['label']) ?></span><h4><a href="<?= h(routeTo($ev['subjectId'])) ?>"><?= h($ev['subject']) ?></a></h4><p><?= h($ev['title']) ?></p><?php if ($ev['note']): ?><p class="cal-agenda-note"><?= h($ev['note']) ?></p><?php endif; ?></div><?php if ($ev['time']): ?><time><?= h($ev['time']) ?></time><?php endif; ?></article><?php endforeach; ?>
        </div></div>
    <?php endforeach; ?>
</section>
