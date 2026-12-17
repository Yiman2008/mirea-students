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

// Preserve the assessment type before stripping the suffix from the course name.
function assessmentType(string $title): string
{
    if (preg_match('/(?<![\p{L}])экзамен(?![\p{L}])/iu', $title)) return 'Экзамен';
    if (preg_match('/(?<![\p{L}])(?:дифференцированный\s+зач[её]т|зач[её]т\s+с\s+оценкой)(?![\p{L}])/iu', $title)) return 'Дифференцированный зачёт';
    if (preg_match('/(?<![\p{L}])зач[её]т(?![\p{L}])/iu', $title)) return 'Зачёт';
    return 'Форма контроля не указана';
}

function controlEvents(array $subject, array $settings): array
{
    $rules = $settings['currentControl'][$subject['id'] ?? ''] ?? $subject['course']['controlEvents'] ?? null;
    return is_array($rules) ? $rules : [];
}

function controlEventPassed(mixed $event, array $rows): ?bool
{
    if (!is_array($event)) return null;
    if (is_bool($event['passed'] ?? null)) return $event['passed'];
    $threshold = $event['passGrade'] ?? null;
    if (!is_numeric($threshold) || (float) $threshold <= 0 || !is_string($event['title'] ?? null)) return null;

    $matches = array_values(array_filter($rows, fn ($row) => empty($row['total']) && comparisonKey($row['title'] ?? '') === comparisonKey($event['title'])));
    if (count($matches) !== 1 || !isset($matches[0]['grade'])) return null;
    $grade = trim((string) $matches[0]['grade']);
    $value = pointsFromGrade($grade);
    if ($value !== null) return $value >= (float) $threshold;
    return $grade === '' || preg_match('/^(?:[-—–]+|нет оценки|не оценено|not graded)$/iu', $grade) ? false : null;
}

function controlProgress(array $subject, array $settings = []): array
{
    $rules = controlEvents($subject, $settings);
    if (!$rules) return ['total'=>null, 'passed'=>0, 'unknown'=>0, 'percent'=>null, 'admitted'=>null, 'needed'=>null];
    $total = count($rules);
    $passed = 0;
    $unknown = 0;
    foreach ($rules as $event) {
        $complete = controlEventPassed($event, $subject['course']['rows'] ?? []);
        $passed += (int) ($complete === true);
        $unknown += (int) ($complete === null);
    }
    $needed = (int) ceil($total * 0.75);
    $percent = $unknown === 0 ? $passed * 100 / $total : null;
    $admitted = $passed >= $needed ? true : ($passed + $unknown < $needed ? false : null);
    return compact('total', 'passed', 'unknown', 'percent', 'admitted', 'needed');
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

function categoryTotal(array $course, string $category): string
{
    foreach ($course['rows'] ?? [] as $row) {
        if (empty($row['total']) || !preg_match('/(?<![\p{L}])' . preg_quote($category, '/') . '(?![\p{L}])/iu', trim($row['title'] ?? ''))) continue;
        $value = trim((string) ($row['grade'] ?? ''));
        if ($value !== '' && !preg_match('/^[-—–]+$/u', $value)) return $value;
    }
    return '—';
}

function currentControlTotal(array $course): string
{
    return categoryTotal($course, 'текущий контроль');
}

// A known zero is shown as 0; a missing score stays unknown. Do not silently clamp a different source scale.
function disciplinePointBars(array $subject): array
{
    $course = $subject['course'] ?? [];
    $breakdown = $subject['pulse']['breakdown'] ?? [];
    $score = static function (mixed $entry, int $max): array {
        $value = $entry['value'] ?? null;
        $scale = $entry['max'] ?? $max;
        return ['value'=>is_numeric($value) && (float)$scale === (float)$max && $value >= 0 && $value <= $max ? (float)$value : null, 'max'=>$max];
    };
    $category = static function (string $grade, mixed $fallback, int $max) use ($score): array {
        $value = pointsFromGrade($grade);
        if ($value === null) return $score($fallback, $max);
        $scale = preg_match('/(?:\/|из)\s*(\d+(?:[.,]\d+)?)$/iu', $grade, $match) ? pointsFromGrade($match[1]) : $max;
        return $score(['value'=>$value,'max'=>$scale], $max);
    };
    return [
        'Баллы за посещаемость'=>$score($breakdown['attendance'] ?? null, 20),
        'Баллы за достижения'=>$score($breakdown['achievements'] ?? null, 10),
        'Баллы за контрольные работы'=>$category(currentControlTotal($course), $breakdown['brsCurrent'] ?? null, 40),
        'Баллы за доп. достижения'=>$score($breakdown['extraAchievements'] ?? null, 10),
        'Баллы за семестровый контроль'=>$category(categoryTotal($course, 'семестровый контроль'), $breakdown['semesterControl'] ?? null, 40),
    ];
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
        // Synthetic semester; this is not a student's actual timetable.
        // [id, title, assessment, attendance, achievements, extra achievements, semester control, reported Pulse TK, events]
        // Event: [title, maximum, passing threshold, grade (null = not graded), due date offset, optional schedule].
        // Schedule: [kind (kr/test), opening date YYYY-MM-DD, optional end of control week YYYY-MM-DD].
        // Fixed dates are synthetic, not a group timetable; existing submission deadlines remain independent.
        $fixtures = [
            ['101','Базы данных','Экзамен',15,2,0,0,20,[
                ['JOIN',10,5,8,null], ['Нормализация базы данных',10,5,6,null],
                ['Индексы и транзакции',10,5,6,null], ['Проект базы данных',10,5,null,'+4 days',['kr','2026-12-06','2026-12-12']],
            ]],
            ['102','Архитектура предприятия','Экзамен',14.3,0,0,0,10,[
                ['Моделирование процессов',10,5,null,'+5 hours',['kr','2026-12-06','2026-12-12']], ['Модели предприятия',10,5,10,null],
                ['Описание архитектуры',15,8,null,'+6 days',['kr','2026-12-13','2026-12-19']],
                ['Тест по архитектуре предприятия',5,3,null,'+8 days',['test','2026-12-15']],
            ]],
            ['103','Прикладная математика','Экзамен',12,3,1,0,17,[
                ['Задачи по вероятности',10,5,null,'+3 days',['test','2026-12-10']], ['Линейные модели',10,5,8,null],
                ['Оптимизация',10,5,9,null], ['Численные методы',10,5,null,'+7 days',['kr','2026-12-13','2026-12-19']],
            ]],
            ['104','Иностранный язык (английский)','Зачёт',15,2,0,0,0,[
                ['Лексический тест',10,5,8,null,['test','2026-12-01']], ['Устный опрос',30,15,null,'+5 days'],
            ]],
            ['105','Дискретная математика','Экзамен',18,4,2,0,34,[
                ['Множества и отношения',5,3,5,null], ['Графы',5,3,5,null], ['Комбинаторика',5,3,5,null],
                ['Логика высказываний',5,3,5,null], ['Булевы функции',5,3,5,null], ['Деревья',5,3,3,null],
                ['Рекуррентные соотношения',5,3,3,null], ['Итоговая контрольная',5,3,3,null,['kr','2026-12-06','2026-12-12']],
            ]],
            ['106','Алгоритмы и структуры данных','Экзамен',16,5,3,0,24,[
                ['Анализ сложности',10,5,8,null], ['Сортировки',10,5,9,null],
                ['Деревья поиска',10,5,7,null], ['Алгоритмы на графах',10,5,null,'+1 day',['test','2026-12-10']],
            ]],
            ['107','Веб-разработка','Зачёт',20,6,4,32,36,[
                ['HTML и CSS',10,5,10,null], ['JavaScript',10,5,9,null],
                ['Работа с API',10,5,8,null], ['Итоговый проект',10,5,9,null],
            ]],
        ];
        $source = ['courses'=>[], 'calendar'=>[]];
        $pulse = [];
        foreach ($fixtures as [$id,$title,$type,$attendance,$achievement,$extra,$semester,$pulseCurrent,$events]) {
            $rows = $rules = [];
            $current = 0;
            foreach ($events as $fixtureEvent) {
                [$event,$max,$threshold,$grade,$due] = $fixtureEvent;
                $schedule = $fixtureEvent[5] ?? null;
                $current += $grade ?? 0;
                $rows[] = ['title'=>$event, 'grade'=>$grade === null ? '—' : formatScore($grade) . ' / ' . $max];
                $rules[] = ['title'=>$event, 'passGrade'=>$threshold, 'maxGrade'=>$max] + (is_array($schedule) ? ['schedule'=>$schedule] : []);
                if ($due !== null) $source['calendar'][] = ['course'=>$id,'title'=>$event,'due'=>$now->modify($due)->format(DATE_ATOM)];
            }
            $rows[] = ['title'=>'Итого в категории «Текущий контроль»','grade'=>formatScore($current) . ' / 40','total'=>true];
            $rows[] = ['title'=>'Итого в категории «Семестровый контроль»','grade'=>formatScore($semester) . ' / 40','total'=>true];
            $total = $current + $attendance + $achievement + $extra + $semester;
            $source['courses'][] = ['id'=>$id,'title'=>$title,'assessmentType'=>$type,'controlEvents'=>$rules,'total'=>formatScore($total),'rows'=>$rows];
            $pulse[] = ['title'=>$title, 'breakdown'=>[
                'attendance'=>['value'=>$attendance,'max'=>20],
                'achievements'=>['value'=>$achievement,'max'=>10],
                'extraAchievements'=>['value'=>$extra,'max'=>10],
                'semesterControl'=>['value'=>$semester,'max'=>40],
                'brsTotal'=>['value'=>round($total-$current+$pulseCurrent,2),'max'=>120],
                'brsCurrent'=>['value'=>$pulseCurrent,'max'=>40],
                'attendanceIncludesPractice'=>true,
            ]];
        }
    }
    $modules = [];
    foreach ($source['courses'] ?? [] as $course) {
        $course['assessmentType'] ??= assessmentType($course['title']);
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
        $subject['assessmentType'] = $settings['assessmentTypes'][$id] ?? $subject['course']['assessmentType'] ?? 'Форма контроля не указана';
        $subject['controlProgress'] = controlProgress($subject, $settings);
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
        $estimateConfigured = $minutes > 0;
        if (!$estimateConfigured) $minutes = preg_match('/тест|опрос/iu', $title) ? 25 : (preg_match('/лаборатор|проект/iu', $title) ? 90 : 45);
        $marks = [$sdo['mark'] ?? '', ...($sdo['markLabels'] ?? [])];
        $status = 'unknown';
        foreach ($marks as $mark) {
            $status = match (comparisonKey($mark)) {
                'сдано', 'отправлено', 'отправлено на оценивание', 'ожидает проверки', 'submitted', 'submitted for grading' => 'submitted',
                'выполнено', 'зачтено', 'completed', 'done' => 'completed',
                'на доработке', 'требует доработки', 'возвращено на доработку', 'returned for revision' => 'revision',
                'в работе', 'черновик', 'отправлено как черновик', 'draft', 'in progress' => 'in-progress',
                'не выполнено', 'не сдано', 'не отправлено', 'not submitted', 'not completed' => 'pending',
                default => 'unknown',
            };
            if ($status !== 'unknown') break;
        }
        $result[] = compact('title', 'grade', 'hasGrade', 'due', 'priority', 'note', 'minutes', 'status', 'estimateConfigured')
            + ['subject' => $subject['title'], 'subjectId' => $subject['id'], 'url' => ($calendar['url'] ?? '') ?: ($sdo['url'] ?? '')];
    }
    usort($result, fn ($a, $b) => [$a['due']?->getTimestamp() ?? PHP_INT_MAX, $a['title']] <=> [$b['due']?->getTimestamp() ?? PHP_INT_MAX, $b['title']]);
    return $result;
}

function assignmentPlan(array $subjects, array $settings, DateTimeImmutable $now): array
{
    $groups = ['urgent' => [], 'next' => [], 'later' => []];
    $tomorrow = $now->modify('tomorrow')->setTime(23, 59, 59);
    $week = $now->modify('+7 days')->setTime(23, 59, 59);
    foreach ($subjects as $subject) {
        $control = $subject['controlProgress'];
        $events = [];
        foreach (controlEvents($subject, $settings) as $event) {
            if (!is_array($event) || !is_string($event['title'] ?? null)) continue;
            $name = comparisonKey($settings['aliases'][$event['title']] ?? $event['title']);
            $events[$name][] = controlEventPassed($event, $subject['course']['rows'] ?? []);
        }
        $taskNames = array_map(fn ($task) => comparisonKey($settings['aliases'][$task['title']] ?? $task['title']), $subject['tasks']);
        $nameCounts = array_count_values($taskNames);
        foreach ($subject['tasks'] as $index => $task) {
            $name = $taskNames[$index];
            $matches = $events[$name] ?? [];
            $isControl = $nameCounts[$name] === 1 && count($matches) === 1;
            $passed = $isControl ? $matches[0] : null;
            $due = $task['due'];
            $status = $task['status'];
            $redo = $status === 'revision' || ($passed === false && $task['hasGrade'] && $status !== 'submitted');
            $completed = $passed === true || (!$redo && ($status === 'completed' || ($task['hasGrade'] && $status === 'unknown')));
            $waiting = !$completed && $status === 'submitted';
            $affectsAdmission = $isControl && $control['admitted'] !== true && !$completed;

            $group = match (true) {
                $completed, $waiting => 'later',
                $due !== null && $due <= $tomorrow => 'urgent',
                $affectsAdmission && $control['admitted'] === false && ($due === null || $due <= $week) => 'urgent',
                $redo, $affectsAdmission, $due !== null && $due <= $week => 'next',
                default => 'later',
            };
            $reason = match (true) {
                $passed === true => 'Мероприятие текущего контроля зачтено.',
                $completed && $status === 'completed' => 'Работа отмечена как выполненная.',
                $completed => 'Работа оценена.',
                $waiting => 'Работа отправлена и ожидает проверки.',
                $due !== null && $due < $now => 'Срок прошёл. Проверь возможность сдачи.',
                $due !== null && $due <= $tomorrow => 'Срок сдачи сегодня или завтра.',
                $due !== null && $due <= $week => 'Срок сдачи в ближайшие семь дней.',
                $due !== null => 'До срока сдачи больше недели.',
                default => 'Срок сдачи не указан.',
            };
            if ($redo && !$completed) {
                $reason = ($status === 'revision' ? 'Работа возвращена на доработку. ' : 'Работа пока не зачтена. ') . $reason;
            } elseif ($status === 'in-progress' && !$completed) {
                $reason = 'Работа уже начата. ' . $reason;
            }
            if ($affectsAdmission) {
                $reason .= ' Учитывается для допуска.';
            }
            $task['note'] = $reason;
            $task['affectsAdmission'] = $affectsAdmission;
            $task['minutes'] = $completed || $waiting ? 0 : $task['minutes'];
            $task['priority'] = !$completed && !$waiting && $due !== null && $due < $now ? 'overdue' : $group;
            $task['planOrder'] = [$completed || $waiting, !$affectsAdmission, $due?->getTimestamp() ?? PHP_INT_MAX, $task['subject'], $task['title']];
            $groups[$group][] = $task;
        }
    }
    foreach ($groups as &$tasks) {
        usort($tasks, fn ($a, $b) => $a['planOrder'] <=> $b['planOrder']);
    }
    unset($tasks);
    return $groups;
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

