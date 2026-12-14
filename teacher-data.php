<?php
declare(strict_types=1);

function teacherGroups(): array
{
    return [
        'ИКБО-01-24',
        'ИКБО-02-24',
        'ИКБО-03-24',
        'ИВБО-01-24',
        'ИВБО-02-24',
        'ИЭБО-01-24',
    ];
}

// Demo roster only. Each teacher can switch a synthetic group for the selected subject.
// Admission follows the same threshold-based controlProgress() rule as the student page.
function teacherRoster(array $subject, string $group): array
{
    $rules = $subject['course']['controlEvents'];
    $total = count($rules);
    $students = [
        ['Алексеева Анна', 'ИКБО-01-24', 0.25],
        ['Белов Максим', 'ИКБО-01-24', 0.50],
        ['Волкова Мария', 'ИКБО-01-24', 0.625],
        ['Громов Илья', 'ИКБО-01-24', 0.75],
        ['Дмитриева София', 'ИКБО-02-24', 0.375],
        ['Егоров Артём', 'ИКБО-02-24', 0.75],
        ['Жукова Елена', 'ИКБО-02-24', 0.875],
        ['Зайцева Полина', 'ИКБО-03-24', 1.0],
        ['Иванов Кирилл', 'ИКБО-03-24', 0.625],
        ['Козлова Виктория', 'ИВБО-01-24', 0.50],
        ['Лебедев Матвей', 'ИВБО-01-24', 0.875],
        ['Морозова Дарья', 'ИВБО-02-24', 0.75],
        ['Никитин Павел', 'ИВБО-02-24', 1.0],
        ['Осипова Марина', 'ИЭБО-01-24', 0.50],
        ['Петров Денис', 'ИЭБО-01-24', 0.75],
        ['student-demo', 'ИКБО-01-24', null],
        ['student-team', 'ИКБО-01-24', null],
    ];

    $result = [];
    foreach ($students as [$name, $studentGroup, $ratio]) {
        if ($studentGroup !== $group) {
            continue;
        }
        $record = $subject;
        if ($ratio !== null) {
            $passCount = (int) floor($total * $ratio);
            $record['course']['rows'] = [];
            $points = 0;
            foreach ($rules as $i => $rule) {
                $grade = $i < $passCount ? (float) $rule['passGrade'] : 0;
                $points += $grade;
                $record['course']['rows'][] = ['title' => $rule['title'], 'grade' => formatScore($grade)];
            }
        } else {
            $points = pointsFromGrade(currentControlTotal($subject['course'])) ?? 0;
        }
        $p = controlProgress($record);
        $result[] = [
            'name' => $name,
            'group' => $studentGroup,
            'passed' => $p['passed'],
            'total' => $p['total'],
            'percent' => $p['percent'],
            'points' => $points,
            'admitted' => $p['admitted'],
        ];
    }

    usort($result, static fn ($a, $b) => ($a['percent'] <=> $b['percent']) ?: ($a['points'] <=> $b['points']) ?: strcmp($a['name'], $b['name']));
    return $result;
}

function teacherStatus(array $row): string
{
    return $row['admitted'] === true ? 'Допуск на СК' : ($row['admitted'] === false ? 'Допуска нет' : 'Нет данных');
}

function teacherPercent(array $row): string
{
    return $row['percent'] === null ? 'Нет данных' : rtrim(rtrim(number_format($row['percent'], 1, ',', ''), '0'), ',') . '%';
}

function teacherCsv($stream, array $rows): void
{
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, ['Студент', 'Выполнено', 'Всего мероприятий', 'Выполнение, %', 'Баллы ТК (из 40)', 'Статус допуска'], ';', '"', '');
    foreach ($rows as $row) {
        fputcsv($stream, [$row['name'], $row['passed'], $row['total'], teacherPercent($row), formatScore($row['points']), teacherStatus($row)], ';', '"', '');
    }
}
