<?php
declare(strict_types=1);

if (!in_array($competitionUser['role'], ['student', 'organizer'], true)) {
    http_response_code(403); exit('Доступ запрещён.');
}
$organizer = $competitionUser['role'] === 'organizer';
$userId = (int) $competitionUser['id'];
$kinds = ['seek_team' => 'Ищу команду', 'seek_member' => 'Ищу участника'];
$events = $competitionDb->query('SELECT id, author_id, title, event_date, skills, participant_points, prize_points, winner_points FROM hackathons ORDER BY event_date, id')->fetchAll();
$eventsById = array_column($events, null, 'id');
$selected = filter_var($_GET['event'] ?? ($events[0]['id'] ?? null), FILTER_VALIDATE_INT);
$event = $eventsById[$selected] ?? null;
$boardUrl = '/?hackathons=1' . ($event ? '&event=' . $event['id'] : '');
$editable = $organizer && $event && (int) $event['author_id'] === $userId;
$editing = $editable && (($_GET['edit'] ?? '') === '1' || ($_POST['action'] ?? '') === 'edit');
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
    $allowed = $organizer ? ['publish', 'edit', 'delete'] : ['post', 'respond'];
    if (!in_array($action, $allowed, true)) {
        http_response_code(403);
        exit('Это действие недоступно для твоей роли.');
    }

    try {
        if ($action === 'delete') {
            if (!$editable || ($_POST['confirm_delete'] ?? '') !== '1') throw new DomainException('Подтверди удаление своего хакатона.');
            $competitionDb->beginTransaction();
            try {
                $query = $competitionDb->prepare('DELETE FROM team_responses WHERE post_id IN (SELECT id FROM team_posts WHERE hackathon_id = ?)');
                $query->execute([$event['id']]);
                $query = $competitionDb->prepare('DELETE FROM team_posts WHERE hackathon_id = ?');
                $query->execute([$event['id']]);
                $query = $competitionDb->prepare('DELETE FROM hackathons WHERE id = ? AND author_id = ?');
                $query->execute([$event['id'], $userId]);
                if (!$query->rowCount()) throw new DomainException('Хакатон уже удалён или недоступен.');
                $competitionDb->commit();
            } catch (Throwable $e) {
                $competitionDb->rollBack(); throw $e;
            }
            $boardUrl = '/?hackathons=1';
            $_SESSION['board_status'] = 'Хакатон удалён.';
        } elseif (in_array($action, ['publish', 'edit'], true)) {
            if ($action === 'edit' && !$editable) throw new DomainException('Можно редактировать только свой хакатон.');
            $title = boardText('title', 90, 'Название');
            $points = [];
            foreach (['participant_points', 'prize_points', 'winner_points'] as $field) {
                $value = filter_var($_POST[$field] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0, 'max_range'=>10]]);
                if ($value === false) throw new DomainException('Баллы должны быть целыми числами от 0 до 10.');
                $points[] = $value;
            }
            if ($points[0] > $points[1] || $points[1] > $points[2]) throw new DomainException('Баллы: участие ≤ призовое место ≤ победа.');
            $date = boardValue($_POST, 'event_date');
            $parsedDate = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $date)
                : false;
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
                throw new DomainException('Укажи существующую дату хакатона.');
            }
            if ($action === 'edit') {
                $write = $competitionDb->prepare('UPDATE hackathons SET title=?, event_date=?, participant_points=?, prize_points=?, winner_points=? WHERE id=? AND author_id=?');
                $write->execute([$title, $date, ...$points, $event['id'], $userId]);
                $_SESSION['board_status'] = 'Изменения сохранены.';
            } else {
                $write = $competitionDb->prepare('INSERT INTO hackathons (author_id, title, event_date, skills, participant_points, prize_points, winner_points) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $write->execute([$userId, $title, $date, '', ...$points]);
                $boardUrl = '/?hackathons=1&event=' . $competitionDb->lastInsertId();
                $_SESSION['board_status'] = 'Хакатон опубликован.';
            }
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

$posts = [];
$replies = [];
if ($event && !$organizer) {
    $query = $competitionDb->prepare('SELECT team_posts.*, demo_users.username FROM team_posts
        JOIN demo_users ON demo_users.id = team_posts.author_id WHERE hackathon_id = ? ORDER BY team_posts.id DESC');
    $query->execute([$event['id']]);
    $posts = $query->fetchAll();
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

function boardEventDateLabel(string $date): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed) {
        return $date;
    }
    $months = ['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
    return $parsed->format('j') . ' ' . $months[(int)$parsed->format('n') - 1] . ' ' . $parsed->format('Y');
}
?>
<!doctype html>
<html lang="ru"><head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Хакатоны и команды · Студент</title>
    <link rel="stylesheet" href="/student-ui-v10.css"><link rel="stylesheet" href="/portal.css"><link rel="stylesheet" href="/student-layout-v18.css"><script src="/ui.js" defer></script>
</head>
<body<?= !$organizer ? ' class="with-rail"' : '' ?>>
<?php if (!$organizer): renderRail(coursework([], [], [], new DateTimeImmutable(), true), 'teams', '', true); endif; ?>
<main class="board-page">
    <header class="hero hero-subject">
        <div class="hero-copy">
            <h1>Хакатоны и команды</h1>
        </div>
        <div class="actions">
            <?php if (!$organizer): ?><button class="ghost menu-toggle" type="button" aria-controls="subject-menu" aria-expanded="false">Меню</button><?php endif; ?>
            <?php competitionLogoutForm(); ?>
        </div>
    </header>
    <?php if ($error !== ''): ?><p class="notice form-error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($status !== ''): ?><p class="notice" role="status"><?= h($status) ?></p><?php endif; ?>
    <div class="content-grid">
        <section class="panel board-events">
            <h2>Опубликованные хакатоны</h2>
            <?php if (!$events): ?><p>Опубликованных хакатонов пока нет.</p><?php endif; ?>
            <?php if ($events): ?><nav aria-label="Хакатоны">
                <?php foreach ($events as $item): ?>
                    <a class="event-list-link" href="/?hackathons=1&amp;event=<?= h($item['id']) ?>" <?= $event && $item['id'] === $event['id'] ? 'aria-current="page"' : '' ?>>
                        <strong><?= h($item['title']) ?></strong>
                        <time datetime="<?= h($item['event_date']) ?>"><?= h(boardEventDateLabel($item['event_date'])) ?></time>
                    </a>
                <?php endforeach; ?>
            </nav><?php endif; ?>
        </section>

        <?php if ($organizer): ?>
            <section class="panel">
                <h2><?= $editing ? 'Редактировать хакатон' : 'Опубликовать хакатон' ?></h2>
                <?php $eventForm = $_SERVER['REQUEST_METHOD'] === 'POST' && in_array(boardValue($_POST, 'action'), ['publish','edit'], true) ? $_POST : ($editing ? $event : []); ?>
                <form method="post" class="portal-form" action="<?= h($boardUrl) ?>">
                    <?php competitionCsrfInput(); ?>
                    <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'publish' ?>">
                    <?php boardInput('title', 'Название хакатона', 90, boardValue($eventForm, 'title')); ?>
                    <label>Дата<input type="date" name="event_date" value="<?= h(boardValue($eventForm, 'event_date')) ?>" required></label>
                    <fieldset class="reward-form"><legend>Баллы за достижения</legend>
                    <?php foreach (['participant_points'=>['За участие',2], 'prize_points'=>['За призовое место',4], 'winner_points'=>['За победу',6]] as $key=>[$label,$default]): ?>
                        <label><?= h($label) ?><input type="number" name="<?= h($key) ?>" min="0" max="10" step="1" value="<?= h($eventForm[$key] ?? $default) ?>" required></label>
                    <?php endforeach; ?>
                    </fieldset>
                    <div class="actions"><button type="submit"><?= $editing ? 'Сохранить изменения' : 'Опубликовать хакатон' ?></button><?php if ($editing): ?><a href="<?= h($boardUrl) ?>">Отмена</a><?php endif; ?></div>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <?php if ($event): ?>
        <section class="panel board-section event-summary-panel">
            <div class="event-summary-main">
                <h2><?= h($event['title']) ?></h2>
                <p class="event-date-large"><?= h(boardEventDateLabel($event['event_date'])) ?></p>
                <div class="event-points-inline" aria-label="Баллы за достижения">
                    <?php foreach (['participant_points'=>'За участие', 'prize_points'=>'За призовое место', 'winner_points'=>'За победу'] as $key=>$label): ?>
                        <span class="event-point-pill"><strong><?= h($label) ?></strong><small>+<?= h($event[$key]) ?> баллов</small></span>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($editable): ?>
                <div class="actions event-actions"><a class="button event-edit" href="<?= h($boardUrl . '&edit=1') ?>">Редактировать</a>
                <details class="event-delete"><summary>Удалить хакатон</summary><form method="post" action="<?= h($boardUrl) ?>" class="portal-form">
                    <?php competitionCsrfInput(); ?><input type="hidden" name="action" value="delete">
                    <p>Объявления команд и отклики этого хакатона тоже будут удалены.</p>
                    <label class="confirm-check"><input type="checkbox" name="confirm_delete" value="1" required> Подтверждаю удаление</label>
                    <button class="danger-button" type="submit">Удалить окончательно</button>
                </form></details></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($event && !$organizer): ?>
        <div class="content-grid board-section">
            <section class="panel">
                <h2>Объявления команд</h2>
                <?php if (!$posts): ?><p>Объявлений пока нет.</p><?php endif; ?>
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
