<?php
declare(strict_types=1);

$subjects = [
    'math' => ['title' => 'Дискретная математика', 'weight' => 8, 'example' => '4'],
    'algorithms' => ['title' => 'Алгоритмы и структуры данных', 'weight' => 7, 'example' => '4'],
    'web' => ['title' => 'Веб-разработка', 'weight' => 5, 'example' => '5'],
];
$activities = [
    'none' => ['title' => 'Без активности', 'points' => 0],
    'participant' => ['title' => 'Участие в хакатоне', 'points' => DEMO_HACKATHON_POINTS['participant']],
    'prize' => ['title' => 'Призовое место', 'points' => DEMO_HACKATHON_POINTS['prize']],
    'winner' => ['title' => 'Победа в хакатоне', 'points' => DEMO_HACKATHON_POINTS['winner']],
];
$levels = [
    90 => 'Повышенная стипендия',
    75 => 'Обычная стипендия',
    0 => 'Порог стипендии не достигнут',
];
$allowedGrades = ['2', '3', '4', '5'];
$baselineGrades = array_map(fn (array $subject) => $subject['example'], $subjects);
$baselineActivity = 'none';
$grades = $baselineGrades;
$activity = 'none';
$error = '';
$saved = false;
$submitting = $_SERVER['REQUEST_METHOD'] === 'POST';
$preview = $submitting && ($_POST['intent'] ?? '') === 'preview';

function ratingContributions(array $subjects, array $grades): array
{
    $points = [];
    foreach ($subjects as $id => $subject) {
        $points[$id] = (int) $grades[$id] * $subject['weight'];
    }
    return $points;
}

function ratingTotal(array $contributions, int $activityPoints): int
{
    return min(100, array_sum($contributions) + $activityPoints);
}

if ($submitting) {
    $csrf = $_POST['csrf'] ?? null;
    if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
        http_response_code(403);
        exit('Обнови страницу и попробуй снова.');
    }

    $input = $_POST['grades'] ?? [];
    foreach ($subjects as $id => $subject) {
        $grade = is_array($input) ? ($input[$id] ?? null) : null;
        $grades[$id] = in_array($grade, $allowedGrades, true) ? $grade : '';
    }
    $selection = $_POST['activity'] ?? null;
    $activity = is_string($selection) && isset($activities[$selection]) ? $selection : '';
    if (in_array('', $grades, true) || $activity === '') {
        http_response_code(422);
        $error = 'Для каждого предмета выбери оценку от 2 до 5 и укажи активность.';
    }
}

if ($error === '') {
    try {
        $db = $competitionDb ?? database();
        $ratingUser = $competitionUser['id'] ?? 1;
        if ($competitionDb === null) {
            $db->exec('CREATE TABLE IF NOT EXISTS demo_rating (
                id INTEGER PRIMARY KEY CHECK (id = 1),
                grades TEXT NOT NULL,
                activity TEXT NOT NULL
            )');
        }
        if ($submitting && !$preview) {
            $write = $db->prepare('INSERT INTO demo_rating (id, grades, activity) VALUES (?, ?, ?)
                ON CONFLICT(id) DO UPDATE SET grades = excluded.grades, activity = excluded.activity');
            $write->execute([$ratingUser, json_encode($grades, JSON_THROW_ON_ERROR), $activity]);
            $_SESSION['rating_saved'] = true;
            header('Location: /?rating=1', true, 303);
            exit;
        }

        $read = $db->prepare('SELECT grades, activity FROM demo_rating WHERE id = ?');
        $read->execute([$ratingUser]);
        $previous = $read->fetch();
        if ($previous) {
            $storedGrades = json_decode($previous['grades'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($subjects as $id => $subject) {
                $grade = $storedGrades[$id] ?? null;
                if (in_array($grade, $allowedGrades, true)) {
                    $baselineGrades[$id] = $grade;
                }
            }
            if (isset($activities[$previous['activity']])) {
                $baselineActivity = $previous['activity'];
            }
        }
        if (!$preview) {
            $grades = $baselineGrades;
            $activity = $baselineActivity;
            $saved = isset($_SESSION['rating_saved']);
            unset($_SESSION['rating_saved']);
        }
    } catch (RuntimeException | JsonException $exception) {
        error_log($exception->getMessage());
        http_response_code(503);
        $error = 'Не удалось открыть хранилище рейтинга. Попробуй обновить страницу.';
    }
}

$contributions = [];
$rating = null;
$previewFrom = null;
if (!in_array('', $grades, true) && isset($activities[$activity])) {
    $contributions = ratingContributions($subjects, $grades);
    $rating = ratingTotal($contributions, $activities[$activity]['points']);
    if ($preview && $error === '') {
        $previewFrom = ratingTotal(ratingContributions($subjects, $baselineGrades), $activities[$baselineActivity]['points']);
    }
    foreach ($levels as $threshold => $label) {
        if ($rating >= $threshold) {
            $forecast = $label;
            break;
        }
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Калькулятор рейтинга · Учебный навигатор</title>
    <link rel="stylesheet" href="/style.css">
</head>
<body>
<main class="rating-page">
    <header class="hero hero-subject">
        <div class="hero-copy">
            <p class="eyebrow"><a href="/">Учебный навигатор</a></p>
            <h1>Калькулятор рейтинга</h1>
            <p class="hero-description">Прогноз стипендии по демонстрационной модели на синтетических данных</p>
        </div>
        <?php if ($competition): ?>
            <div class="actions">
                <a class="button ghost" href="/?hackathons=1">Хакатоны и команды</a>
                <?php competitionLogoutForm(); ?>
            </div>
        <?php elseif ($student): ?>
            <form method="post" action="/logout"><button type="submit" class="ghost">Выйти</button></form>
        <?php endif; ?>
    </header>
    <?php if ($error !== ''): ?><p class="notice rating-error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($saved): ?><p class="notice" role="status">Расчёт сохранён.</p><?php endif; ?>
    <div class="content-grid">
        <section class="panel" aria-labelledby="rating-form-title">
            <header class="panelhead"><h2 id="rating-form-title">Оценки и активность</h2></header>
            <form class="rating-form" method="post" action="/?rating=1">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <?php foreach ($subjects as $id => $subject): ?>
                    <label class="rating-field">
                        <span><?= h($subject['title']) ?></span>
                        <input type="number" name="grades[<?= h($id) ?>]" min="2" max="5"
                            value="<?= h($grades[$id]) ?>" inputmode="numeric" required>
                    </label>
                <?php endforeach; ?>
                <label class="rating-field">
                    <span>Активность</span>
                    <select name="activity" required>
                        <option value="" <?= $activity === '' ? 'selected' : '' ?>>Выбрать</option>
                        <?php foreach ($activities as $id => $option): ?>
                            <option value="<?= h($id) ?>" <?= $activity === $id ? 'selected' : '' ?>><?= h($option['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="actions">
                    <button type="submit" name="intent" value="save">Рассчитать и сохранить</button>
                    <button type="submit" name="intent" value="preview" class="rating-preview">Что, если</button>
                </div>
            </form>
        </section>
        <section class="panel" aria-labelledby="rating-result-title">
            <header class="panelhead"><h2 id="rating-result-title">Рейтинг и прогноз</h2></header>
            <?php if ($rating === null): ?>
                <p>Заполни форму, чтобы получить результат.</p>
            <?php else: ?>
                <div class="progress-label"><strong><?= h($rating) ?> из 100</strong></div>
                <progress aria-label="Рейтинг" max="100" value="<?= h($rating) ?>"></progress>
                <?php if ($previewFrom !== null): ?>
                    <p class="notice rating-preview-result" role="status">Было <?= h($previewFrom) ?>, станет <?= h($rating) ?>
                        (<?= h(sprintf('%+d', $rating - $previewFrom)) ?>). Это предварительный расчёт.</p>
                <?php endif; ?>
                <p class="rating-forecast"><?= h($forecast) ?></p>
                <dl class="rating-breakdown">
                    <?php foreach ($subjects as $id => $subject): ?>
                        <div>
                            <dt><?= h($subject['title']) ?></dt>
                            <dd><?= h($grades[$id]) ?> × <?= h($subject['weight']) ?> = <?= h($contributions[$id]) ?></dd>
                        </div>
                    <?php endforeach; ?>
                    <div><dt><?= h($activities[$activity]['title']) ?></dt><dd>+<?= h($activities[$activity]['points']) ?></dd></div>
                </dl>
                <p class="rating-note">Пороги в учебной модели: 75 баллов для обычной стипендии, 90 для повышенной.</p>
            <?php endif; ?>
        </section>
    </div>
</main>
</body>
</html>
