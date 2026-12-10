<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Moscow');

const DEMO_HACKATHON_POINTS = ['participant' => 2, 'prize' => 4, 'winner' => 6];

function config(): array
{
    $file = getenv('MIREA_CONFIG_PATH') ?: __DIR__ . '/config.json';
    if (!is_file($file)) {
        return [];
    }

    try {
        $raw = file_get_contents($file);
        return json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true, 512, JSON_THROW_ON_ERROR) ?? [];
    } catch (JsonException) {
        return [];
    }
}

function database(): PDO
{
    $db = sqliteDatabase(__DIR__ . '/data/progress.sqlite');
    $db->exec('CREATE TABLE IF NOT EXISTS snapshots (
        source TEXT PRIMARY KEY,
        subject TEXT NOT NULL,
        payload TEXT NOT NULL,
        updated TEXT NOT NULL
    )');
    return $db;
}

function sqliteDatabase(string $path): PDO
{
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('В PHP нужно включить расширение pdo_sqlite.');
    }

    $db = new PDO('sqlite:' . $path, options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    return $db;
}

function browserImport(array $savedPulse): array
{
    $errors = tmpfile();
    if ($errors === false) {
        throw new RuntimeException('Не удалось создать временный файл для импорта.');
    }
    $knownCourses = array_map(fn ($course) => ['title' => $course['title'], 'url' => $course['url']], $savedPulse);
    $command = [getenv('MIREA_NODE') ?: 'node', __DIR__ . '/import.mjs', 'sync', json_encode($knownCourses, JSON_THROW_ON_ERROR)];
    if (getenv('MIREA_STUDENT_INSTANCE') === '1') {
        $command = ['flock', '-n', '-E', '75', __DIR__ . '/data/browser.lock', 'timeout', '-k', '5', '480', ...$command];
    }
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes, __DIR__, options: ['bypass_shell' => true]);
    if (!is_resource($process)) {
        fclose($errors);
        throw new RuntimeException('Не удалось запустить Node.js.');
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    fclose($errors);

    $results = json_decode($output, true);
    if ($exit !== 0 || !is_array($results)) {
        if ($exit === 75) throw new RuntimeException('Сначала завершите подключение учебного источника.');
        if ($exit === 124 || $exit === 137) throw new RuntimeException('Импорт занял слишком много времени. Последние данные сохранены.');
        if (isset($results['error']) && is_string($results['error'])) {
            throw new RuntimeException($results['error']);
        }
        throw new RuntimeException('Не удалось запустить импорт. Проверь Node.js и команду входа.');
    }

    return $results;
}

function updateSnapshots(PDO $db, string $subject, array $results): array
{
    $messages = [];
    $save = $db->prepare('INSERT INTO snapshots (source, subject, payload, updated)
        VALUES (?, ?, ?, ?) ON CONFLICT(source) DO UPDATE SET
        subject = excluded.subject, payload = excluded.payload, updated = excluded.updated');
    $db->beginTransaction();
    try {
        if (isset($results['sdo'])) {
            $result = $results['sdo'];
            $rows = $result['rows'] ?? [];
            if (empty($result['ok']) || !$rows) {
                $messages[] = 'СДО · ' . ($result['message'] ?? 'Данные не получены.');
            } else {
                $save->execute(['sdo', $subject, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), date(DATE_ATOM)]);
                $messages[] = 'СДО · Обновлено заданий: ' . count($rows) . '.';
            }
        }
        $grades = $results['grades'] ?? null;
        if (!empty($grades['ok']) && !empty($grades['courses'])) {
            $last = $db->query("SELECT payload FROM snapshots WHERE source = 'grades'")->fetchColumn();
            $previous = $last ? json_decode($last, true) : [];
            $old = array_column($previous['courses'] ?? [], null, 'id');
            if (($grades['calendar'] ?? null) === null) {
                $grades['calendar'] = $previous['calendar'] ?? null;
                $messages[] = 'Календарь СДО не обновился.';
            }
            $failed = 0;
            foreach ($grades['courses'] as &$course) {
                if (isset($course['error'])) {
                    $failed++;
                    $course['rows'] = $old[$course['id']]['rows'] ?? [];
                }
            }
            unset($course);
            $save->execute(['grades', '', json_encode($grades, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), date(DATE_ATOM)]);
            $count = count($grades['courses']);
            $messages[] = 'СДО · Обновлено журналов: ' . ($count - $failed) . ' из ' . $count . '.';
        } elseif ($grades) {
            $messages[] = 'Оценки СДО · ' . ($grades['message'] ?? 'Оценки не получены.');
        }
        $pulseCount = 0;
        $previousPulse = $db->prepare('SELECT payload FROM snapshots WHERE source = ?');
        foreach ($results['pulseBatch'] ?? [] as $course) {
            if (isset($course['error'])) {
                $messages[] = '«Пульс» · ' . ($course['title'] ?? '') . ' ' . $course['error'];
                continue;
            }
            if (empty($course['url']) || empty($course['title'])) continue;
            $course = pulseScoreSnapshot($course);
            if (!$course) continue;
            $key = 'pulse:' . hash('sha256', $course['url']);
            $previousPulse->execute([$key]);
            $prior = $previousPulse->fetchColumn();
            if ($prior) {
                $prior = pulseScoreSnapshot(json_decode($prior, true, 512, JSON_THROW_ON_ERROR));
                $course['breakdown'] += $prior['breakdown'] ?? [];
            }
            $save->execute([$key, $course['title'], json_encode($course, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), date(DATE_ATOM)]);
            $pulseCount++;
        }
        if ($pulseCount) $messages[] = '«Пульс» · Обновлены баллы по предметам: ' . $pulseCount . '.';
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    return $messages;
}

function refreshData(?array $results = null): array
{
    $settings = config();
    $db = database();
    $lock = fopen(__DIR__ . '/data/sync.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('Не удалось открыть файл блокировки обновления.');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Обновление уже выполняется.');
        }
        return updateSnapshots($db, trim((string) ($settings['subject'] ?? '')), $results ?? browserImport(importedPulse($db)));
    } finally {
        fclose($lock);
    }
}

function snapshots(PDO $db, string $subject): array
{
    $query = $db->prepare("SELECT source, payload, updated FROM snapshots WHERE subject = ? OR source = 'grades'");
    $query->execute([$subject]);
    $data = [];
    foreach ($query as $snapshot) {
        $data[$snapshot['source']] = json_decode($snapshot['payload'], true, 512, JSON_THROW_ON_ERROR);
        $data[$snapshot['source']]['updated'] = $snapshot['updated'];
    }
    return $data;
}

function importedPulse(PDO $db): array
{
    $data = [];
    foreach ($db->query("SELECT payload, updated FROM snapshots WHERE source LIKE 'pulse:%'") as $row) {
        $course = pulseScoreSnapshot(json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR));
        if ($course) $data[] = $course + ['updated' => $row['updated']];
    }
    return $data;
}

function pulseScoreSnapshot(array $course): array
{
    $source = $course['breakdown'] ?? [];
    $keys = ['attendance', 'sdoCourseId'];
    if (isEnglishCourse($course['title'] ?? '') || ($source['english'] ?? false) === true) {
        $keys = [...$keys, 'english', 'attendanceIncludesPractice', 'achievements', 'practicePoints'];
    }
    $breakdown = array_intersect_key($source, array_flip($keys));
    $breakdown += array_intersect_key($source, array_flip(['brsTotal', 'brsCurrent']));
    if (!isset($breakdown['attendance']) && !isset($breakdown['achievements']) && !isset($breakdown['practicePoints']) && !isset($breakdown['brsTotal'])) return [];
    return ['title' => $course['title'], 'url' => $course['url'] ?? '', 'breakdown' => $breakdown];
}

function isEnglishCourse(string $title): bool
{
    $name = preg_replace('/^название курса\s*[:—–-]?\s*/iu', '', trim($title));
    return preg_match('/^(?:английский(?: язык)?|иностранный язык\s*\(\s*английский(?: язык)?\s*\))(?=$|[_\s:[(—–-])/iu', $name) === 1
        || preg_match('/^иностранный язык(?:$|\s*[_:[—–-]|\s*\(\s*часть\s)/iu', $name) === 1;
}

