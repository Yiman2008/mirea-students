<?php
declare(strict_types=1);

require __DIR__ . '/app.php';

try {
    $results = null;
    if (($argv[1] ?? '') === '--grades-stdin') {
        $grades = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (empty($grades['ok']) || empty($grades['courses'])) {
            throw new RuntimeException('Импорт не вернул список предметов.');
        }
        $results = ['grades' => $grades];
    } elseif (($argv[1] ?? '') === '--pulse-courses-stdin') {
        $batch = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (empty($batch['courses'])) throw new RuntimeException('Список предметов «Пульса» пуст.');
        $results = ['pulseBatch' => $batch['courses']];
    }
    echo implode(PHP_EOL, refreshData($results)) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
