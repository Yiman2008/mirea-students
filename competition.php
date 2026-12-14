<?php
declare(strict_types=1);

const COMPETITION_ROLES = ['student' => 'Студент', 'organizer' => 'Организатор', 'teacher' => 'Преподаватель'];

function competitionDatabase(): PDO
{
    $db = sqliteDatabase(__DIR__ . '/data/competition.sqlite');
    $db->exec('PRAGMA foreign_keys = ON');
    return $db;
}

// Upgrade existing competition databases without losing IDs, accounts or posts.
// Called by setup-competition.php, before creating any new accounts.
function competitionUpgrade(PDO $db): void
{
    $schema = (string) $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='demo_users'")->fetchColumn();
    $columns = array_column($db->query('PRAGMA table_info(hackathons)')->fetchAll(), 'name');
    $db->exec('PRAGMA foreign_keys = OFF');
    $db->beginTransaction();
    try {
        if (!str_contains($schema, "'teacher'")) {
            $db->exec("CREATE TABLE demo_users_upgrade (
                id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL, role TEXT NOT NULL CHECK (role IN ('student', 'organizer', 'teacher'))
            );
            INSERT INTO demo_users_upgrade SELECT id, username, password_hash, role FROM demo_users;
            DROP TABLE demo_users;
            ALTER TABLE demo_users_upgrade RENAME TO demo_users;");
        }
        foreach (['participant_points'=>2, 'prize_points'=>4, 'winner_points'=>6] as $column => $default) {
            if (!in_array($column, $columns, true)) {
                $db->exec("ALTER TABLE hackathons ADD COLUMN $column INTEGER NOT NULL DEFAULT $default CHECK ($column BETWEEN 0 AND 10)");
            }
        }
        if ($db->query('PRAGMA foreign_key_check')->fetch()) {
            throw new RuntimeException('Обновление нарушает связи базы данных. Изменения отменены.');
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    } finally {
        $db->exec('PRAGMA foreign_keys = ON');
    }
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
        <title>Вход · Студент</title>
        <link rel="stylesheet" href="/student-ui-v10.css"><link rel="stylesheet" href="/portal.css"><link rel="stylesheet" href="/student-layout-v19.css">
    </head>
    <body class="portal login-portal"><main class="login-layout" aria-labelledby="login-title">
        <section class="login-card-wrap">
            <section class="login-card login-brand-card" aria-label="Брендинг">
                <p class="login-brand-subtitle">Учебная аналитика, календарь контрольных мероприятий и текущий контроль в одном интерфейсе</p>
            </section>
            <section class="login-card login-form-card" aria-labelledby="login-title">
                <h1 id="login-title">Вход</h1>
                <?php if ($error !== ''): ?><p class="notice form-error" role="alert"><?= h($error) ?></p><?php endif; ?>
                <form class="portal-form" method="post" action="/?login=1">
                    <?php competitionCsrfInput(); ?>
                    <label>Логин<input name="username" placeholder="student-demo" required maxlength="32" autocomplete="username"></label>
                    <label>Пароль<input type="password" name="password" required maxlength="128" autocomplete="current-password"></label>
                    <button type="submit">Войти</button>
                </form>
            </section>
        </section>
    </main></body></html>
    <?php
    exit;
}
