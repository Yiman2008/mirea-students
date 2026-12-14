<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/app.php';
require __DIR__ . '/competition.php';

$db = competitionDatabase();
$db->exec("CREATE TABLE IF NOT EXISTS demo_users (
        id INTEGER PRIMARY KEY,
        username TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL CHECK (role IN ('student', 'organizer', 'teacher'))
    );
    CREATE TABLE IF NOT EXISTS hackathons (
        id INTEGER PRIMARY KEY,
        author_id INTEGER NOT NULL REFERENCES demo_users(id),
        title TEXT NOT NULL,
        event_date TEXT NOT NULL,
        skills TEXT NOT NULL,
        participant_points INTEGER NOT NULL DEFAULT 2 CHECK (participant_points BETWEEN 0 AND 10),
        prize_points INTEGER NOT NULL DEFAULT 4 CHECK (prize_points BETWEEN 0 AND 10),
        winner_points INTEGER NOT NULL DEFAULT 6 CHECK (winner_points BETWEEN 0 AND 10)
    );
    CREATE TABLE IF NOT EXISTS team_posts (
        id INTEGER PRIMARY KEY,
        hackathon_id INTEGER NOT NULL REFERENCES hackathons(id),
        author_id INTEGER NOT NULL REFERENCES demo_users(id),
        kind TEXT NOT NULL CHECK (kind IN ('seek_team', 'seek_member')),
        team_role TEXT NOT NULL,
        skills TEXT NOT NULL,
        description TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS team_responses (
        post_id INTEGER NOT NULL REFERENCES team_posts(id),
        student_id INTEGER NOT NULL REFERENCES demo_users(id),
        message TEXT NOT NULL,
        PRIMARY KEY (post_id, student_id)
    );");

competitionUpgrade($db);

$accounts = [
    'student-demo' => 'student',
    'student-team' => 'student',
    'organizer-demo' => 'organizer',
    'teacher-demo' => 'teacher',
];
$insert = $db->prepare('INSERT INTO demo_users (username, password_hash, role) VALUES (?, ?, ?)
    ON CONFLICT(username) DO NOTHING');
$exists = $db->prepare('SELECT 1 FROM demo_users WHERE username = ?');
$resetPassword = $db->prepare('UPDATE demo_users SET password_hash = ? WHERE username = ?');
$reset = in_array('--reset-passwords', $argv, true);
$created = [];
$db->beginTransaction();
foreach ($accounts as $username => $role) {
    $exists->execute([$username]);
    $present = (bool) $exists->fetchColumn();
    $exists->closeCursor();
    if ($present && !$reset) {
        continue;
    }
    $password = bin2hex(random_bytes(12));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($present) {
        $resetPassword->execute([$hash, $username]);
    } else {
        $insert->execute([$username, $hash, $role]);
    }
    $created[$username] = $password;
}
$db->commit();

foreach ($created as $username => $password) {
    echo COMPETITION_ROLES[$accounts[$username]] . " | $username | $password\n";
}
if (!$created) {
    echo "Тестовые аккаунты готовы. Для выдачи новых паролей запусти скрипт с --reset-passwords.\n";
}
