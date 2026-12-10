<?php
declare(strict_types=1);

$organizer = $competitionUser['role'] === 'organizer';
$userId = (int) $competitionUser['id'];
$kinds = ['seek_team' => 'Ищу команду', 'seek_member' => 'Ищу участника'];
$events = $competitionDb->query('SELECT id, title, event_date, skills FROM hackathons ORDER BY event_date, id')->fetchAll();
$eventsById = array_column($events, null, 'id');
$selected = filter_var($_GET['event'] ?? ($events[0]['id'] ?? null), FILTER_VALIDATE_INT);
$event = $eventsById[$selected] ?? null;
$boardUrl = '/?hackathons=1' . ($event ? '&event=' . $event['id'] : '');
$error = '';
$status = $_SESSION['board_status'] ?? '';
unset($_SESSION['board_status']);

function boardValue(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    return is_string($value) && strlen($value) <= 4000 ? trim($value, " \t\r\n") : '';
}

function boardText(string $key, int $maxLength, string $label): string
{
    $value = boardValue($_POST, $key);
    if (!preg_match('/\A[\s\S]{1,' . $maxLength . '}\z/u', $value)) {
        throw new DomainException("Заполни поле «$label», до $maxLength символов.");
    }
    return $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    competitionCsrfCheck();
    $action = boardValue($_POST, 'action');
    $allowed = $organizer ? ['publish'] : ['post', 'respond'];
    if (!in_array($action, $allowed, true)) {
        http_response_code(403);
        exit('Это действие недоступно для твоей роли.');
    }

    try {
        if ($action === 'publish') {
            $title = boardText('title', 90, 'Название');
            $skills = boardText('skills', 120, 'Навыки');
            $date = boardValue($_POST, 'event_date');
            $parsedDate = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
                : false;
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
                throw new DomainException('Укажи существующую дату хакатона.');
            }
            $write = $competitionDb->prepare('INSERT INTO hackathons (author_id, title, event_date, skills) VALUES (?, ?, ?, ?)');
            $write->execute([$userId, $title, $date, $skills]);
            $boardUrl = '/?hackathons=1&event=' . $competitionDb->lastInsertId();
            $_SESSION['board_status'] = 'Хакатон опубликован.';
        } elseif (!$event) {
            throw new DomainException('Выбери опубликованный хакатон.');
        } elseif ($action === 'post') {
            $kind = boardValue($_POST, 'kind');
            if (!isset($kinds[$kind])) {
                throw new DomainException('Выбери тип объявления.');
            }
            $role = boardText('team_role', 60, 'Роль в команде');
            $skills = boardText('skills', 120, 'Навыки');
            $description = boardText('description', 500, 'Описание');
            $write = $competitionDb->prepare('INSERT INTO team_posts (hackathon_id, author_id, kind, team_role, skills, description)
                VALUES (?, ?, ?, ?, ?, ?)');
            $write->execute([$event['id'], $userId, $kind, $role, $skills, $description]);
            $_SESSION['board_status'] = 'Объявление опубликовано.';
        } else {
            $postId = filter_var($_POST['post_id'] ?? null, FILTER_VALIDATE_INT);
            $message = boardText('message', 400, 'Сообщение');
            $write = $competitionDb->prepare('INSERT INTO team_responses (post_id, student_id, message)
                SELECT id, ?, ? FROM team_posts WHERE id = ? AND hackathon_id = ? AND author_id <> ?
                ON CONFLICT(post_id, student_id) DO NOTHING');
            $write->execute([$userId, $message, $postId ?: 0, $event['id'], $userId]);
            if (!$write->rowCount()) {
                throw new DomainException('Отклик уже отправлен или объявление недоступно.');
            }
            $_SESSION['board_status'] = 'Отклик отправлен.';
        }
        competitionRedirect($boardUrl);
    } catch (DomainException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
        http_response_code(503);
        $error = 'Не удалось сохранить данные. Попробуй ещё раз.';
    }
}

$roleFilter = boardValue($_GET, 'role');
$skillFilter = boardValue($_GET, 'skill');
$posts = [];
$replies = [];
if ($event && !$organizer) {
    $query = $competitionDb->prepare('SELECT team_posts.*, demo_users.username FROM team_posts
        JOIN demo_users ON demo_users.id = team_posts.author_id WHERE hackathon_id = ? ORDER BY team_posts.id DESC');
    $query->execute([$event['id']]);
    $posts = array_filter($query->fetchAll(), static function (array $post) use ($roleFilter, $skillFilter): bool {
        return preg_match('/' . preg_quote($roleFilter, '/') . '/iu', $post['team_role'])
            && preg_match('/' . preg_quote($skillFilter, '/') . '/iu', $post['skills']);
    });
    $query = $competitionDb->prepare('SELECT team_responses.*, demo_users.username FROM team_responses
        JOIN team_posts ON team_posts.id = team_responses.post_id
        JOIN demo_users ON demo_users.id = team_responses.student_id
        WHERE team_posts.hackathon_id = ? AND (team_posts.author_id = ? OR team_responses.student_id = ?)
        ORDER BY team_responses.student_id');
    $query->execute([$event['id'], $userId, $userId]);
    foreach ($query as $reply) {
        $replies[$reply['post_id']][] = $reply;
    }
}

function boardInput(string $key, string $label, int $limit, string $value = ''): void
{
    ?><label><?= h($label) ?><input name="<?= h($key) ?>" maxlength="<?= h($limit) ?>" value="<?= h($value) ?>" required></label><?php
}
?>
<!doctype html>
<html lang="ru"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Хакатоны и команды · Учебный навигатор</title>
    <link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="/portal.css">
</head>
<body><main class="rating-page board-page">
    <header class="hero hero-subject">
        <div class="hero-copy">
            <p class="eyebrow"><?= h(COMPETITION_ROLES[$competitionUser['role']]) ?> · <?= h($competitionUser['username']) ?></p>
            <h1>Хакатоны и команды</h1>
            <p class="hero-description">Конкурсный режим на синтетических данных</p>
        </div>
        <div class="actions">
            <?php if (!$organizer): ?><a href="/" class="button ghost">Учебный навигатор</a><?php endif; ?>
            <?php competitionLogoutForm(); ?>
        </div>
    </header>
    <?php if ($error !== ''): ?><p class="notice rating-error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($status !== ''): ?><p class="notice" role="status"><?= h($status) ?></p><?php endif; ?>
    <div class="content-grid">
        <section class="panel board-events">
            <h2>Опубликованные хакатоны</h2>
            <?php if (!$events): ?><p>Опубликованных хакатонов пока нет.</p><?php endif; ?>
            <?php if ($events): ?><nav aria-label="Хакатоны">
                <?php foreach ($events as $item): ?>
                    <a href="/?hackathons=1&amp;event=<?= h($item['id']) ?>" <?= $event && $item['id'] === $event['id'] ? 'aria-current="page"' : '' ?>>
                        <strong><?= h($item['title']) ?></strong>
                        <time datetime="<?= h($item['event_date']) ?>"><?= h(date('d.m.Y', strtotime($item['event_date']))) ?></time>
                    </a>
                <?php endforeach; ?>
            </nav><?php endif; ?>
        </section>

        <?php if ($organizer): ?>
            <section class="panel">
                <h2>Опубликовать хакатон</h2>
                <form method="post" class="portal-form" action="<?= h($boardUrl) ?>">
                    <?php competitionCsrfInput(); ?>
                    <input type="hidden" name="action" value="publish">
                    <?php boardInput('title', 'Название хакатона', 90, boardValue($_POST, 'title')); ?>
                    <label>Дата<input type="date" name="event_date" value="<?= h(boardValue($_POST, 'event_date')) ?>" required></label>
                    <?php boardInput('skills', 'Навыки, например Python, дизайн', 120, boardValue($_POST, 'skills')); ?>
                    <button type="submit">Опубликовать хакатон</button>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <?php if ($event): ?>
        <section class="panel board-section">
            <h2><?= h($event['title']) ?></h2>
            <p>Навыки: <?= h($event['skills']) ?></p>
            <p>Учебные баллы: участие +<?= DEMO_HACKATHON_POINTS['participant'] ?>, призовое место +<?= DEMO_HACKATHON_POINTS['prize'] ?>, победа +<?= DEMO_HACKATHON_POINTS['winner'] ?>.</p>
        </section>
    <?php endif; ?>

    <?php if ($event && !$organizer): ?>
        <div class="content-grid board-section">
            <section class="panel">
                <h2>Объявления команд</h2>
                <form method="get" class="portal-form" action="/">
                    <input type="hidden" name="hackathons" value="1">
                    <input type="hidden" name="event" value="<?= h($event['id']) ?>">
                    <label>Фильтр по роли<input name="role" maxlength="60" value="<?= h($roleFilter) ?>"></label>
                    <label>Фильтр по навыку<input name="skill" maxlength="120" value="<?= h($skillFilter) ?>"></label>
                    <div class="actions"><button type="submit">Найти</button><a href="<?= h($boardUrl) ?>">Сбросить фильтры</a></div>
                </form>
                <?php if (!$posts): ?><p>Объявлений по этому запросу нет.</p><?php endif; ?>
                <?php foreach ($posts as $post): ?>
                    <article class="board-post">
                        <h3><?= h($kinds[$post['kind']]) ?> · <?= h($post['team_role']) ?></h3>
                        <p><?= h($post['skills']) ?> · <?= h($post['username']) ?></p>
                        <p><?= h($post['description']) ?></p>
                        <?php $postReplies = $replies[$post['id']] ?? []; ?>
                        <?php if ((int) $post['author_id'] === $userId): ?>
                            <?php foreach ($postReplies as $reply): ?>
                                <p class="notice"><strong>Отклик от <?= h($reply['username']) ?></strong><br><?= h($reply['message']) ?></p>
                            <?php endforeach; ?>
                        <?php elseif ($postReplies): ?>
                            <p class="notice">Твой отклик: <?= h($postReplies[0]['message']) ?></p>
                        <?php else: ?>
                            <form method="post" class="portal-form" action="<?= h($boardUrl) ?>">
                                <?php competitionCsrfInput(); ?>
                                <input type="hidden" name="action" value="respond">
                                <input type="hidden" name="post_id" value="<?= h($post['id']) ?>">
                                <label>Сообщение<textarea name="message" rows="2" maxlength="400" required></textarea></label>
                                <button type="submit">Откликнуться</button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </section>
            <section class="panel">
                <h2>Создать объявление</h2>
                <form method="post" class="portal-form" action="<?= h($boardUrl) ?>">
                    <?php competitionCsrfInput(); ?>
                    <input type="hidden" name="action" value="post">
                    <label>Тип объявления<select name="kind">
                        <?php foreach ($kinds as $id => $label): ?>
                            <option value="<?= h($id) ?>" <?= boardValue($_POST, 'kind') === $id ? 'selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <?php $postForm = boardValue($_POST, 'action') === 'post' ? $_POST : []; ?>
                    <?php boardInput('team_role', 'Роль в команде', 60, boardValue($postForm, 'team_role')); ?>
                    <?php boardInput('skills', 'Навыки', 120, boardValue($postForm, 'skills')); ?>
                    <label>Описание<textarea name="description" rows="3" maxlength="500" required><?= h(boardValue($postForm, 'description')) ?></textarea></label>
                    <button type="submit">Опубликовать объявление</button>
                </form>
            </section>
        </div>
    <?php endif; ?>
</main></body></html>
