<?php
declare(strict_types=1);

function comparisonKey(string $value): string
{
    $value = strtr($value, array_combine(
        preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY),
        preg_split('//u', 'абвгдеежзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY),
    ));
    return trim(preg_replace('/[\s\p{Pd}_]+/u', ' ', strtolower(str_replace('ё', 'е', $value))));
}

function subjectKey(string $value): string
{
    return comparisonKey(cleanSubjectName($value));
}

function cleanSubjectName(string $title): string
{
    $title = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $title));
    $title = trim(preg_replace('/^название курса(?=\s|[:—–-]|$)[\s:—–-]*/iu', '', $title));
    $title = preg_replace('/\s*_\s*(?:экзамен|(?:дифференцированный\s+)?зач[её]т)(?=$|[\s_(\[]).*$/iu', '', $title);
    $title = preg_replace('/\s*\(\s*часть\s+(?:№\s*)?\d+(?:\s*\/\s*\d+)?\s*\).*$/iu', '', $title);
    $title = preg_replace('/\s*\[(?:[IVХX]+[.\s-]*)?\d{2,4}[-–]\d{2,4}\]\s*$/iu', '', $title);
    $title = trim(preg_replace('/(?:\s*[_–—-]\s*|\s+)часть\s+(?:№\s*)?\d+(?:\s*\/\s*\d+)?$/iu', '', $title));
    return $title === '1' ? '' : $title;
}

function courseGradeTotal(array $course): string
{
    $reported = trim((string) ($course['total'] ?? ''));
    if ($reported !== '' && !preg_match('/^[-—–]+$/u', $reported)) return $reported;
    foreach ($course['rows'] ?? [] as $row) {
        if (!preg_match('/^(?:итоговая оценка за курс|итого (?:за курс|курса)|итог курса|course total)$/iu', trim($row['title'] ?? ''))) continue;
        $value = trim((string) ($row['grade'] ?? ''));
        if ($value !== '' && !preg_match('/^[-—–]+$/u', $value)) return $value;
    }
    $totalRows = array_values(array_filter($course['rows'] ?? [], fn ($row) => !empty($row['total'])));
    if (count($totalRows) === 1 && preg_match('/^сумма баллов$/iu', trim($totalRows[0]['title'] ?? ''))) {
        $value = trim((string) ($totalRows[0]['grade'] ?? ''));
        if ($value !== '' && !preg_match('/^[-—–]+$/u', $value)) return $value;
    }
    return '—';
}

function currentControlTotal(array $course): string
{
    foreach ($course['rows'] ?? [] as $row) {
        if (empty($row['total']) || !preg_match('/\bтекущий контроль\b/ui', trim($row['title'] ?? ''))) continue;
        $value = trim((string) ($row['grade'] ?? ''));
        if ($value !== '' && !preg_match('/^[-—–]+$/u', $value)) return $value;
    }
    return '—';
}

function pointsFromGrade(string $grade): ?float
{
    if (!preg_match('/^(\d+(?:[.,]\d+)?)(?:\s*(?:\/|из)\s*\d+(?:[.,]\d+)?)?$/iu', trim($grade), $match)) return null;
    return (float) str_replace(',', '.', $match[1]);
}

function subjectScore(array $subject): array
{
    $course = $subject['course'] ?? [];
    $breakdown = $subject['pulse']['breakdown'] ?? [];
    $sdo = pointsFromGrade(courseGradeTotal($course));
    $currentGrade = currentControlTotal($course);
    $current = pointsFromGrade($currentGrade);
    $pulse = $breakdown['brsTotal']['value'] ?? null;
    $pulseCurrent = $breakdown['brsCurrent']['value'] ?? null;
    $attendance = $breakdown['attendance']['value'] ?? null;
    $achievements = $breakdown['achievements']['value'] ?? null;
    $practice = !empty($breakdown['attendanceIncludesPractice']) ? null : ($breakdown['practicePoints']['value'] ?? null);
    $value = null;
    $label = 'Нет данных';
    $note = '';
    $status = 'missing';
    $same = static fn ($a, $b) => abs($a - $b) < 0.05;

    $currentMax = preg_match('/(?:\/|из)\s*(\d+(?:[.,]\d+)?)$/iu', $currentGrade, $scale)
        ? pointsFromGrade($scale[1]) : null;
    $pulseCurrentMax = $breakdown['brsCurrent']['max'] ?? null;
    if ($pulse !== null && $current !== null && $pulseCurrent !== null && $pulseCurrentMax !== null
        && ($currentMax === null || $same($currentMax, $pulseCurrentMax))
        && $pulse >= $pulseCurrent && $current <= $pulseCurrentMax
        && $pulse - $pulseCurrent + $current <= ($breakdown['brsTotal']['max'] ?? INF)) {
        $value = round($pulse - $pulseCurrent + $current, 2);
        $matches = $same($current, $pulseCurrent);
        $label = $matches ? 'Итог «Пульса»' : 'Итог с поправкой по СДО';
        $note = $matches ? 'Текущий контроль совпадает' : 'Текущий контроль: СДО ' . formatScore($current) . ', «Пульс» ' . formatScore($pulseCurrent);
        $status = $matches ? 'matched' : 'different';
    } elseif ($current !== null && $attendance !== null && $pulse === null) {
        $value = round($current + $attendance + ($achievements ?? 0) + ($practice ?? 0), 2);
        $label = 'Сумма доступных баллов';
        $note = 'Текущий контроль ' . formatScore($current) . ' + посещение ' . formatScore($attendance)
            . ($practice !== null ? ' + практики ' . formatScore($practice) : '')
            . ($achievements !== null ? ' + достижения ' . formatScore($achievements) : '');
        $status = 'partial';
    } elseif ($sdo !== null && ($pulse === null || $current === null)) {
        $value = $sdo;
        $label = 'Итог СДО';
        if ($pulse !== null) {
            $status = $same($sdo, $pulse) ? 'matched' : 'different';
            $note = $status === 'matched' ? 'Итоги совпадают' : 'Итоги расходятся';
        }
    } elseif ($pulse !== null) {
        $value = $pulse;
        $label = 'Итог «Пульса»';
    } elseif ($current !== null || $attendance !== null || $achievements !== null) {
        $value = round(($current ?? 0) + ($attendance ?? 0) + ($practice ?? 0) + ($achievements ?? 0), 2);
        $label = 'Сумма доступных баллов';
        $status = 'partial';
    } else {
        $categories = [];
        foreach ($course['rows'] ?? [] as $row) {
            if (empty($row['total']) || !preg_match('/^итого в категории\s+[«"]?(.+?)[»"]?$/iu', $row['title'], $match)) continue;
            $points = pointsFromGrade($row['grade'] ?? '');
            if ($points !== null) $categories[] = $match[1] . ': ' . formatScore($points);
        }
        if ($categories) {
            $label = 'Нет общего итога';
            $note = implode(' · ', $categories);
        }
    }
    return compact('value', 'label', 'note', 'status', 'sdo', 'pulse');
}

function formatScore(int|float $value): string
{
    return str_replace('.', ',', (string) $value);
}

function activityId(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH) ?? '';
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
    return str_starts_with($path, '/mod/') && is_scalar($query['id'] ?? null) ? $path . ':' . $query['id'] : '';
}

function coursework(array $data, array $pulse, array $settings, DateTimeImmutable $now, bool $demo): array
{
    $subjects = [];
    $source = $data['grades'] ?? [];
    if ($demo) {
        $source['courses'] = [
            ['id'=>'101','title'=>'Базы данных','total'=>'37','rows'=>[['title'=>'JOIN','grade'=>'8 / 10']]],
            ['id'=>'102','title'=>'Архитектура предприятия','total'=>'24,3','rows'=>[
                ['title'=>'Моделирование процессов','grade'=>'—'],
                ['title'=>'Модели предприятия','grade'=>'10'],
                ['title'=>'Описание архитектуры','grade'=>'—'],
                ['title'=>'Итого в категории «Текущий контроль»','grade'=>'10 / 40','total'=>true],
            ]],
            ['id'=>'103','title'=>'Прикладная математика','total'=>'','rows'=>[['title'=>'Задачи по вероятности','grade'=>'—']]],
            ['id'=>'104','title'=>'Иностранный язык (английский)','total'=>'8','rows'=>[
                ['title'=>'Итого в категории «Текущий контроль»','grade'=>'8','total'=>true],
            ]],
        ];
        $source['calendar'] = [
            ['course'=>'102','title'=>'Моделирование процессов','due'=>$now->modify('+5 hours')->format(DATE_ATOM)],
            ['course'=>'103','title'=>'Задачи по вероятности','due'=>$now->modify('+3 days')->format('Y-m-d')],
        ];
        $pulse[] = ['title'=>'Архитектура предприятия',
            'breakdown'=>['attendance'=>['value'=>14.3,'max'=>20], 'brsTotal'=>['value'=>24.3,'max'=>120], 'brsCurrent'=>['value'=>10,'max'=>40]],
        ];
        $pulse[] = ['title'=>'Иностранный язык (английский)',
            'breakdown'=>['attendance'=>['value'=>15,'max'=>20], 'achievements'=>['value'=>2,'max'=>10], 'english'=>true,
                'brsTotal'=>['value'=>17,'max'=>120], 'brsCurrent'=>['value'=>0,'max'=>40]],
        ];
    }
    $modules = [];
    foreach ($source['courses'] ?? [] as $course) {
        $course['title'] = cleanSubjectName($course['title']);
        if ($course['title'] === '') continue;
        $id = 'sdo-' . $course['id'];
        $subjects[$id] = ['title'=>$course['title'], 'course'=>$course];
        foreach ($course['rows'] ?? [] as $row) {
            $module = activityId($row['url'] ?? '');
            if ($module !== '') $modules[$module] = $id;
        }
    }

    $subjectFor = function (string $title) use (&$subjects, $settings): ?string {
        $title = $settings['subjectAliases'][$title] ?? $title;
        $key = subjectKey($title);
        $matches = array_keys(array_filter($subjects, fn ($subject) => subjectKey($subject['title']) === $key));
        if (!$matches && isEnglishCourse($title)) {
            $matches = array_keys(array_filter($subjects, fn ($subject) => isEnglishCourse($subject['title'])));
        }
        return $key !== '' && count($matches) === 1 ? $matches[0] : null;
    };

    $legacyName = $demo ? 'Базы данных' : cleanSubjectName((string) ($settings['subject'] ?? ''));
    if (!empty($data['pulse']) && $legacyName !== '') {
        $legacy = pulseScoreSnapshot(['title' => $legacyName] + $data['pulse']);
        $hasNew = array_filter($pulse, fn ($item) => subjectKey($item['title']) === subjectKey($legacyName));
        if ($legacy && !$hasNew) $pulse[] = $legacy;
    }
    foreach ($pulse as $entry) {
        $entry['title'] = cleanSubjectName($entry['title'] ?? '');
        $direct = 'sdo-' . ($entry['breakdown']['sdoCourseId'] ?? '');
        if ($entry['title'] === '' && !isset($subjects[$direct])) continue;
        if ($entry['title'] === '') $entry['title'] = $subjects[$direct]['title'];
        $id = isset($subjects[$direct]) ? $direct : ($subjectFor($entry['title']) ?? 'pulse-' . substr(hash('sha256', $entry['url'] ?? $entry['title']), 0, 16));
        $subjects[$id] ??= ['title'=>$entry['title']];
        if (isset($subjects[$id]['pulse']) && ($subjects[$id]['pulse']['url'] ?? null) !== ($entry['url'] ?? null)) {
            $id = 'pulse-' . substr(hash('sha256', $entry['url'] ?? $entry['title']), 0, 16);
            $subjects[$id] ??= ['title'=>$entry['title']];
        }
        $subjects[$id]['pulse'] = $entry;
    }
    if (!empty($data['sdo']['rows']) && $legacyName !== '') {
        $id = $subjectFor($legacyName) ?? 'local-' . substr(hash('sha256', $legacyName), 0, 16);
        $subjects[$id] ??= ['title'=>$legacyName];
        $subjects[$id]['manual'] = $data['sdo']['rows'];
    }
    foreach ($source['calendar'] ?? [] as $event) {
        $id = 'sdo-' . ($event['course'] ?? '');
        if (!isset($subjects[$id])) {
            $title = cleanSubjectName($event['courseTitle'] ?? '');
            $id = $modules[activityId($event['url'] ?? '')] ?? $subjectFor($title) ?? 'calendar-' . substr(hash('sha256', $title), 0, 16);
            $subjects[$id] ??= ['title'=>$title ?: 'Календарь СДО'];
        }
        $subjects[$id]['calendar'][] = $event;
    }

    foreach ($subjects as $id => &$subject) {
        $subject['id'] = $id;
        $subject['tasks'] = reconciledTasks($subject, $now, $settings);
        $subject['score'] = subjectScore($subject);
    }
    unset($subject);
    uasort($subjects, fn ($a, $b) => strnatcmp(subjectKey($a['title']), subjectKey($b['title'])));
    return $subjects;
}

function reconciledTasks(array $subject, DateTimeImmutable $now, array $settings): array
{
    $taskRows = [];
    $moduleIndex = [];
    $titleIndex = [];
    foreach (['grade' => $subject['course']['rows'] ?? [], 'manual' => $subject['manual'] ?? [], 'calendar' => $subject['calendar'] ?? []] as $from => $rows) {
        foreach ($rows as $row) {
            if (!empty($row['total']) || empty($row['title'])) continue;
            $name = comparisonKey($settings['aliases'][$row['title']] ?? $row['title']);
            $module = activityId($row['url'] ?? '');
            $known = $titleIndex[$name] ?? [];
            $at = ($module !== '' ? $moduleIndex[$module] ?? null : null) ?? (count($known) === 1 ? $known[0] : null);
            $sameSource = $at !== null && isset($taskRows[$at][$from]);
            $differentModule = $at !== null && $module !== '' && !empty($taskRows[$at]['module']) && $taskRows[$at]['module'] !== $module;
            if ($at === null || $sameSource || $differentModule) {
                $at = count($taskRows);
                $titleIndex[$name][] = $at;
            }
            if ($module !== '') {
                $moduleIndex[$module] = $at;
                $taskRows[$at]['module'] = $module;
            }
            $taskRows[$at][$from] = $row;
        }
    }

    $result = [];
    foreach ($taskRows as $sources) {
        $sdo = ($sources['grade'] ?? []) + ($sources['manual'] ?? []);
        $calendar = $sources['calendar'] ?? [];
        $title = $sdo['title'] ?? $calendar['title'];
        $grade = trim((string) ($sdo['grade'] ?? ''));
        $hasGrade = $grade !== '' && !preg_match('/^(?:[-—–]+|нет оценки|не оценено|not graded)$/iu', $grade);
        $dateText = $calendar['due'] ?? $sources['manual']['due'] ?? null;
        $due = taskDate($dateText);
        $priority = match (true) {
            $hasGrade => 'graded',
            $due && $due < $now => 'overdue',
            $due && $due <= $now->modify('tomorrow')->setTime(23, 59, 59) => 'urgent',
            $due !== null => 'next',
            default => 'unknown',
        };
        $note = $priority === 'overdue' ? 'Срок прошёл. Проверь возможность сдачи.' : '';
        $minutes = (int) ($settings['minutes'][$title] ?? 0);
        if ($minutes < 1) $minutes = preg_match('/тест|опрос/iu', $title) ? 25 : (preg_match('/лаборатор|проект/iu', $title) ? 90 : 45);
        $result[] = compact('title', 'grade', 'hasGrade', 'due', 'priority', 'note', 'minutes')
            + ['subject' => $subject['title'], 'subjectId' => $subject['id'], 'url' => ($calendar['url'] ?? '') ?: ($sdo['url'] ?? '')];
    }
    usort($result, fn ($a, $b) => [$a['due']?->getTimestamp() ?? PHP_INT_MAX, $a['title']] <=> [$b['due']?->getTimestamp() ?? PHP_INT_MAX, $b['title']]);
    return $result;
}

function taskDate(?string $date): ?DateTimeImmutable
{
    if (!$date) return null;
    try {
        return (new DateTimeImmutable(strlen($date) === 10 ? $date . ' 23:59:59' : $date))->setTimezone(new DateTimeZone('Europe/Moscow'));
    } catch (Exception) {
        return null;
    }
}

