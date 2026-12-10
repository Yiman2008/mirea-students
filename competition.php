<?php
declare(strict_types=1);

const COMPETITION_ROLES = ['student' => 'Студент', 'organizer' => 'Организатор'];

function competitionDatabase(): PDO
{
    $db = sqliteDatabase(__DIR__ . '/data/competition.sqlite');
    $db->exec('PRAGMA foreign_keys = ON');
    return $db;
}

function competitionRedirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function competitionCsrfCheck(): void
{
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        http_response_code(403);
        exit('Обнови страницу и попробуй снова.');
    }
}

function competitionCsrfInput(): void
{
    ?><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><?php
}

function competitionLogoutForm(): void
{
    ?><form method="post" action="/?logout=1">
        <?php competitionCsrfInput(); ?>
        <button type="submit" class="ghost">Выйти</button>
    </form><?php
}

function competitionUser(PDO $db): ?array
{
    $id = $_SESSION['competition_user'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $query = $db->prepare('SELECT id, username, role FROM demo_users WHERE id = ?');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function competitionLogin(PDO $db): never
{
    $error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        competitionCsrfCheck();
        $username = $_POST['username'] ?? null;
        $password = $_POST['password'] ?? null;
        if (is_string($username) && is_string($password) && strlen($username) <= 32 && strlen($password) <= 128) {
            $query = $db->prepare('SELECT id, password_hash FROM demo_users WHERE username = ?');
            $query->execute([strtolower(trim($username))]);
            $account = $query->fetch();
            if ($account && password_verify($password, $account['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION = ['competition_user' => (int) $account['id'], 'csrf' => bin2hex(random_bytes(32))];
                competitionRedirect('/');
            }
        }
        http_response_code(401);
        $error = 'Проверь логин и пароль тестового аккаунта.';
    }
    ?>
    <!doctype html>
    <html lang="ru"><head>
        <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Вход · Учебный навигатор</title>
        <link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="/portal.css">
    </head>
    <body class="portal"><main class="panel">
        <h1>Учебный навигатор</h1>
        <p>Войди с тестовым аккаунтом. В этом режиме используются синтетические данные.</p>
        <?php if ($error !== ''): ?><p class="notice rating-error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <form class="portal-form" method="post" action="/?login=1">
            <?php competitionCsrfInput(); ?>
            <label>Логин<input name="username" required maxlength="32" autocomplete="username"></label>
            <label>Пароль<input type="password" name="password" required maxlength="128" autocomplete="current-password"></label>
            <button type="submit">Войти</button>
        </form>
    </main></body></html>
    <?php
    exit;
}
