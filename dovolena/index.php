<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
register_shutdown_function(static function (): void {
    $error = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if ($error === null || !in_array($error['type'], $fatalTypes, true)) {
        return;
    }

    error_log(sprintf('Fatal PHP error: %s in %s:%d', $error['message'], $error['file'], $error['line']));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo sprintf('Fatal PHP error: %s in %s:%d', $error['message'], $error['file'], $error['line']);
});

session_name('dovolena_session');
session_set_cookie_params([
    'httponly' => true,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

$dataDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'data';
if (!is_dir($dataDirectory) && !mkdir($dataDirectory, 0770, true) && !is_dir($dataDirectory)) {
    http_response_code(500);
    exit('Nelze vytvořit adresář data. Zkontrolujte oprávnění webového serveru.');
}

try {
    $db = new PDO('sqlite:' . $dataDirectory . DIRECTORY_SEPARATOR . 'dovolena.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            login TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            first_name TEXT NOT NULL DEFAULT '',
            last_name TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '',
            role TEXT NOT NULL DEFAULT 'employee' CHECK (role IN ('admin', 'manager', 'employee')),
            manager_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS leave_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users(id),
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'pending', 'approved', 'rejected')),
            approver_id INTEGER REFERENCES users(id) ON DELETE SET NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CHECK (start_date <= end_date)
        );
        CREATE TABLE IF NOT EXISTS approvals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            request_id INTEGER NOT NULL REFERENCES leave_requests(id) ON DELETE CASCADE,
            approver_id INTEGER NOT NULL REFERENCES users(id),
            decision TEXT NOT NULL CHECK (decision IN ('approved', 'rejected')),
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_requests_user_dates ON leave_requests(user_id, start_date, end_date);
        CREATE INDEX IF NOT EXISTS idx_requests_approver_status ON leave_requests(approver_id, status);
        SQL);

    $adminCheck = $db->prepare('SELECT id FROM users WHERE login = ?');
    $adminCheck->execute(['admin']);
    if (!$adminCheck->fetch()) {
        $insertAdmin = $db->prepare('INSERT INTO users (login, password_hash, first_name, role) VALUES (?, ?, ?, ?)');
        $insertAdmin->execute(['admin', password_hash('admin', PASSWORD_DEFAULT), 'Administrátor', 'admin']);
    }
} catch (Throwable $exception) {
    http_response_code(500);
    exit('Databázi nelze inicializovat. Ověřte, že PHP má zapnuté PDO SQLite a že adresář data je zapisovatelný.');
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">';
}

function redirect(string $location = 'index.php'): never
{
    header('Location: ' . $location);
    exit;
}

function flash(string $message, string $type = 'success'): void
{
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function displayName(array $user): string
{
    $name = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    return $name !== '' ? $name : (string) $user['login'];
}

function approverDisplayName(array $request): string
{
    if (empty($request['approver_login'])) {
        return 'Nepřiřazen';
    }
    return displayName([
        'first_name' => $request['approver_first_name'] ?? '',
        'last_name' => $request['approver_last_name'] ?? '',
        'login' => $request['approver_login'],
    ]);
}

function initial(string $name): string
{
    $first = function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1);
    return function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);
}

function validDate(string $date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

function isAdmin(array $user): bool
{
    return $user['role'] === 'admin';
}

function loadUserTree(PDO $db): array
{
    $users = $db->query('SELECT * FROM users ORDER BY last_name, first_name, login')->fetchAll();
    $children = [];
    foreach ($users as $person) {
        if ($person['manager_id'] !== null) {
            $children[(int) $person['manager_id']][] = $person;
        }
    }
    return [$users, $children];
}

function flattenUserBranches(array $children, array $starts, int $startDepth, array &$visited): array
{
    $stack = [];
    for ($index = count($starts) - 1; $index >= 0; $index--) {
        $stack[] = ['user' => $starts[$index], 'depth' => $startDepth];
    }

    $result = [];
    while ($stack) {
        $entry = array_pop($stack);
        $person = $entry['user'];
        $personId = (int) $person['id'];
        if (isset($visited[$personId])) {
            continue;
        }

        $visited[$personId] = true;
        $person['depth'] = $entry['depth'];
        $result[] = $person;

        $personChildren = $children[$personId] ?? [];
        for ($index = count($personChildren) - 1; $index >= 0; $index--) {
            $stack[] = ['user' => $personChildren[$index], 'depth' => $entry['depth'] + 1];
        }
    }
    return $result;
}

function descendants(PDO $db, int $userId): array
{
    [, $children] = loadUserTree($db);
    $visited = [$userId => true];
    return flattenUserBranches($children, $children[$userId] ?? [], 1, $visited);
}

function hierarchy(PDO $db): array
{
    [$users, $children] = loadUserTree($db);
    $roots = array_values(array_filter($users, static fn(array $person): bool => $person['manager_id'] === null));
    $visited = [];
    $result = flattenUserBranches($children, $roots, 0, $visited);

    foreach ($users as $person) {
        if (!isset($visited[(int) $person['id']])) {
            $result = array_merge($result, flattenUserBranches($children, [$person], 0, $visited));
        }
    }
    return $result;
}

$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    if (!hash_equals(csrfToken(), (string) ($_POST['csrf'] ?? ''))) {
        $loginError = 'Formulář vypršel. Obnovte stránku a zkuste to znovu.';
    } else {
        $statement = $db->prepare('SELECT * FROM users WHERE login = ? AND active = 1');
        $statement->execute([trim((string) ($_POST['login'] ?? ''))]);
        $candidate = $statement->fetch();
        if ($candidate && password_verify((string) ($_POST['password'] ?? ''), $candidate['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $candidate['id'];
            redirect();
        }
        $loginError = 'Nesprávné přihlašovací údaje.';
    }
}

$user = null;
if (isset($_SESSION['user_id'])) {
    $statement = $db->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
    $statement->execute([(int) $_SESSION['user_id']]);
    $user = $statement->fetch() ?: null;
    if (!$user) {
        unset($_SESSION['user_id']);
    }
}

if ($user && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!hash_equals(csrfToken(), (string) ($_POST['csrf'] ?? ''))) {
        flash('Formulář vypršel. Obnovte stránku a zkuste to znovu.', 'error');
        redirect();
    }

    $action = (string) $_POST['action'];
    try {
        if ($action === 'logout') {
            $_SESSION = [];
            session_destroy();
            redirect();
        }

        if ($action === 'profile') {
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $newPassword = (string) ($_POST['new_password'] ?? '');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Zadejte platnou e-mailovou adresu.');
            }
            if ($newPassword !== '' && strlen($newPassword) < 8) {
                throw new RuntimeException('Nové heslo musí mít alespoň 8 znaků.');
            }
            if ($newPassword !== '') {
                $statement = $db->prepare('UPDATE users SET first_name = ?, last_name = ?, email = ?, password_hash = ? WHERE id = ?');
                $statement->execute([$firstName, $lastName, $email, password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);
            } else {
                $statement = $db->prepare('UPDATE users SET first_name = ?, last_name = ?, email = ? WHERE id = ?');
                $statement->execute([$firstName, $lastName, $email, $user['id']]);
            }
            flash('Profil byl uložen.');
            redirect('?view=profile');
        }

        if ($action === 'request_create') {
            $start = (string) ($_POST['start_date'] ?? '');
            $end = (string) ($_POST['end_date'] ?? '');
            $note = trim((string) ($_POST['note'] ?? ''));
            if (!validDate($start) || !validDate($end) || $start > $end) {
                throw new RuntimeException('Zadejte platný rozsah data od-do.');
            }
            $overlap = $db->prepare("SELECT id FROM leave_requests WHERE user_id = ? AND status IN ('draft', 'pending', 'approved') AND start_date <= ? AND end_date >= ?");
            $overlap->execute([$user['id'], $end, $start]);
            if ($overlap->fetch()) {
                throw new RuntimeException('V tomto období už máte žádost nebo schválenou dovolenou.');
            }
            $statement = $db->prepare("INSERT INTO leave_requests (user_id, start_date, end_date, note, status) VALUES (?, ?, ?, ?, 'draft')");
            $statement->execute([$user['id'], $start, $end, $note]);
            flash('Žádost byla uložena jako koncept.');
            redirect();
        }

        if ($action === 'request_delete') {
            $statement = $db->prepare("DELETE FROM leave_requests WHERE id = ? AND user_id = ? AND status = 'draft'");
            $statement->execute([(int) ($_POST['request_id'] ?? 0), $user['id']]);
            flash($statement->rowCount() ? 'Koncept byl smazán.' : 'Koncept se nepodařilo najít.');
            redirect();
        }

        if ($action === 'request_submit') {
            $requestId = (int) ($_POST['request_id'] ?? 0);
            $statement = $db->prepare("SELECT * FROM leave_requests WHERE id = ? AND user_id = ? AND status = 'draft'");
            $statement->execute([$requestId, $user['id']]);
            if (!$statement->fetch()) {
                throw new RuntimeException('Koncept žádosti už není dostupný.');
            }
            $approverId = $user['manager_id'] === null ? null : (int) $user['manager_id'];
            if ($approverId === null) {
                $fallback = $db->prepare("SELECT id FROM users WHERE role = 'admin' AND active = 1 AND id <> ? ORDER BY id LIMIT 1");
                $fallback->execute([$user['id']]);
                $approverId = $fallback->fetchColumn();
            }
            if (!$approverId) {
                throw new RuntimeException('Nemáte nastaveného nadřízeného ani dostupného administrátora.');
            }
            $statement = $db->prepare("UPDATE leave_requests SET status = 'pending', approver_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $statement->execute([(int) $approverId, $requestId]);
            flash('Žádost byla odeslána ke schválení.');
            redirect();
        }

        if ($action === 'decide_request') {
            $requestId = (int) ($_POST['request_id'] ?? 0);
            $decision = (string) ($_POST['decision'] ?? '');
            $decisionNote = trim((string) ($_POST['decision_note'] ?? ''));
            if (!in_array($decision, ['approved', 'rejected'], true)) {
                throw new RuntimeException('Neplatné rozhodnutí.');
            }
            $statement = $db->prepare("SELECT r.* FROM leave_requests r WHERE r.id = ? AND r.status = 'pending'");
            $statement->execute([$requestId]);
            $request = $statement->fetch();
            if (!$request || (!isAdmin($user) && (int) $request['approver_id'] !== (int) $user['id'])) {
                throw new RuntimeException('Žádost není ve vaší frontě ke schválení.');
            }
            $finalStatus = $decision === 'approved' ? 'approved' : 'rejected';
            $db->beginTransaction();
            $log = $db->prepare('INSERT INTO approvals (request_id, approver_id, decision, note) VALUES (?, ?, ?, ?)');
            $log->execute([$requestId, $user['id'], $decision, $decisionNote]);
            $update = $db->prepare('UPDATE leave_requests SET status = ?, approver_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $update->execute([$finalStatus, null, $requestId]);
            $db->commit();
            flash($decision === 'rejected' ? 'Žádost byla zamítnuta.' : 'Dovolená byla schválena.');
            redirect('?view=team');
        }

        if ($action === 'user_create' && isAdmin($user)) {
            $login = trim((string) ($_POST['login'] ?? ''));
            $firstName = trim((string) ($_POST['first_name'] ?? ''));
            $lastName = trim((string) ($_POST['last_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $role = (string) ($_POST['role'] ?? 'employee');
            $managerId = ($_POST['manager_id'] ?? '') === '' ? null : (int) $_POST['manager_id'];
            $password = (string) ($_POST['password'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $login)) {
                throw new RuntimeException('Login musí mít 3 až 32 znaků (písmena, čísla, tečka, pomlčka nebo podtržítko).');
            }
            if (strlen($password) < 8 || !in_array($role, ['admin', 'manager', 'employee'], true)) {
                throw new RuntimeException('Heslo musí mít alespoň 8 znaků a role musí být platná.');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Zadejte platnou e-mailovou adresu.');
            }
            if ($managerId !== null) {
                $managerCheck = $db->prepare('SELECT id FROM users WHERE id = ? AND active = 1');
                $managerCheck->execute([$managerId]);
                if (!$managerCheck->fetch()) {
                    throw new RuntimeException('Vybraný nadřízený neexistuje nebo není aktivní.');
                }
            }
            $statement = $db->prepare('INSERT INTO users (login, password_hash, first_name, last_name, email, role, manager_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([$login, password_hash($password, PASSWORD_DEFAULT), $firstName, $lastName, $email, $role, $managerId]);
            flash('Uživatel byl vytvořen.');
            redirect('?view=users');
        }

        if ($action === 'user_update' && isAdmin($user)) {
            $targetId = (int) ($_POST['user_id'] ?? 0);
            $role = (string) ($_POST['role'] ?? 'employee');
            $managerId = ($_POST['manager_id'] ?? '') === '' ? null : (int) $_POST['manager_id'];
            $active = isset($_POST['active']) ? 1 : 0;
            if (!in_array($role, ['admin', 'manager', 'employee'], true) || ($targetId === (int) $user['id'] && !$active)) {
                throw new RuntimeException('Změna role není platná nebo nelze deaktivovat vlastní účet.');
            }
            $currentRoleQuery = $db->prepare('SELECT role FROM users WHERE id = ?');
            $currentRoleQuery->execute([$targetId]);
            if ($currentRoleQuery->fetchColumn() === 'admin' && ($role !== 'admin' || !$active)) {
                $otherAdmins = $db->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> ?");
                $otherAdmins->execute([$targetId]);
                if ((int) $otherAdmins->fetchColumn() === 0) {
                    throw new RuntimeException('V systému musí zůstat alespoň jeden aktivní administrátor.');
                }
            }
            if ($managerId === $targetId) {
                throw new RuntimeException('Uživatel nemůže být svým vlastním nadřízeným.');
            }
            if ($managerId !== null) {
                $managerCheck = $db->prepare('SELECT id FROM users WHERE id = ? AND active = 1');
                $managerCheck->execute([$managerId]);
                if (!$managerCheck->fetch()) {
                    throw new RuntimeException('Vybraný nadřízený neexistuje nebo není aktivní.');
                }
            }
            $teamIds = array_map(static fn(array $person): int => (int) $person['id'], descendants($db, $targetId));
            if ($managerId !== null && in_array($managerId, $teamIds, true)) {
                throw new RuntimeException('Nadřízeným nemůže být podřízený uživatele.');
            }
            $statement = $db->prepare('UPDATE users SET role = ?, manager_id = ?, active = ? WHERE id = ?');
            $statement->execute([$role, $managerId, $active, $targetId]);
            flash('Uživatel a jeho hierarchie byly aktualizovány.');
            redirect('?view=users');
        }

        throw new RuntimeException('Požadovanou akci nelze provést.');
    } catch (PDOException $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        flash($action === 'user_create' ? 'Tento login už existuje.' : 'Změnu se nepodařilo uložit.', 'error');
        redirect();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        flash($exception->getMessage(), 'error');
        redirect();
    }
}

$view = (string) ($_GET['view'] ?? 'home');
$flashMessage = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$roleLabels = ['admin' => 'Administrátor', 'manager' => 'Vedoucí', 'employee' => 'Zaměstnanec'];
$statusLabels = ['draft' => 'Koncept', 'pending' => 'Čeká na schválení', 'approved' => 'Schváleno', 'rejected' => 'Zamítnuto'];
$monthNames = [1 => 'leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];

?><!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= $user ? 'Dovolená | ' . h(displayName($user)) : 'Dovolená | Přihlášení' ?></title>
    <link rel="stylesheet" href="style.css?v=<?= (int) filemtime(__DIR__ . '/style.css') ?>">
    <script src="app.js?v=<?= (int) filemtime(__DIR__ . '/app.js') ?>" defer></script>
</head>
<body>
<?php if (!$user): ?>
    <main class="login-layout">
        <section class="login-aside" aria-label="Aplikace Dovolená">
            <div class="brand brand-light"><span class="brand-mark">D</span><span>Dovolená</span></div>
            <div class="aside-copy"><p class="eyebrow">PLÁNOVÁNÍ A SCHVALOVÁNÍ</p><h1>Volno s jasným plánem.</h1><p>Jedno místo pro žádosti, schvalování i přehled týmu.</p></div>
            <div class="aside-footer">Přehledně. Včas. Společně.</div>
        </section>
        <section class="login-panel"><div class="login-box"><p class="eyebrow">VÍTEJTE ZPĚT</p><h2>Přihlášení</h2><p class="muted">Přihlaste se ke svému účtu a pokračujte do svého přehledu.</p>
            <?php if ($loginError !== ''): ?><div class="notice error"><?= h($loginError) ?></div><?php endif; ?>
            <form method="post" class="form-stack"><?= csrfField() ?><input type="hidden" name="action" value="login"><label>Login<input name="login" autocomplete="username" required autofocus></label><label>Heslo<input type="password" name="password" autocomplete="current-password" required></label><button class="button primary wide" type="submit">Přihlásit se <span aria-hidden="true">→</span></button></form>
            <p class="login-hint">První přihlášení: <strong>admin</strong> / <strong>admin</strong>. Po přihlášení si změňte heslo v profilu.</p>
        </div></section>
    </main>
<?php else: ?>
    <?php
    $monthInput = (string) ($_GET['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $monthInput) || !validDate($monthInput . '-01')) {
        $monthInput = date('Y-m');
    }
    $monthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $monthInput . '-01');
    $monthStart = $monthDate->format('Y-m-01');
    $monthEnd = $monthDate->format('Y-m-t');
    $calendarQuery = $db->prepare('SELECT r.*, approver.login AS approver_login, approver.first_name AS approver_first_name, approver.last_name AS approver_last_name FROM leave_requests r LEFT JOIN users approver ON approver.id = r.approver_id WHERE r.user_id = ? AND r.start_date <= ? AND r.end_date >= ? ORDER BY r.start_date');
    $calendarQuery->execute([$user['id'], $monthEnd, $monthStart]);
    $calendarRequests = $calendarQuery->fetchAll();
    $colleagueQuery = $db->prepare("SELECT r.start_date, r.end_date, u.login AS colleague_login, u.first_name AS colleague_first_name, u.last_name AS colleague_last_name FROM leave_requests r JOIN users u ON u.id = r.user_id WHERE u.id <> ? AND ((u.manager_id = ?) OR (u.manager_id IS NULL AND ? IS NULL)) AND u.active = 1 AND r.status = 'approved' AND r.start_date <= ? AND r.end_date >= ? ORDER BY u.last_name, u.first_name, u.login, r.start_date");
    $colleagueQuery->execute([$user['id'], $user['manager_id'], $user['manager_id'], $monthEnd, $monthStart]);
    $calendarColleaguesByDate = [];
    foreach ($colleagueQuery->fetchAll() as $colleagueRequest) {
        $colleagueFirstDay = new DateTimeImmutable(max($colleagueRequest['start_date'], $monthStart));
        $colleagueLastDay = new DateTimeImmutable(min($colleagueRequest['end_date'], $monthEnd));
        for ($colleagueDay = $colleagueFirstDay; $colleagueDay <= $colleagueLastDay; $colleagueDay = $colleagueDay->modify('+1 day')) {
            $calendarColleaguesByDate[$colleagueDay->format('Y-m-d')][] = $colleagueRequest;
        }
    }
    $myRequestsQuery = $db->prepare('SELECT r.*, approver.login AS approver_login, approver.first_name AS approver_first_name, approver.last_name AS approver_last_name FROM leave_requests r LEFT JOIN users approver ON approver.id = r.approver_id WHERE r.user_id = ? ORDER BY r.start_date DESC, r.id DESC LIMIT 20');
    $myRequestsQuery->execute([$user['id']]);
    $myRequests = $myRequestsQuery->fetchAll();
    $pendingQuery = $db->prepare("SELECT r.*, u.login, u.first_name, u.last_name, approver.login AS approver_login, approver.first_name AS approver_first_name, approver.last_name AS approver_last_name FROM leave_requests r JOIN users u ON u.id = r.user_id LEFT JOIN users approver ON approver.id = r.approver_id WHERE r.status = 'pending' AND r.approver_id = ? ORDER BY r.start_date, r.id");
    $pendingQuery->execute([$user['id']]);
    $pendingRequests = $pendingQuery->fetchAll();
    $teamUsers = isAdmin($user) ? hierarchy($db) : descendants($db, (int) $user['id']);
    $teamRequests = [];
    if (isAdmin($user)) {
        $teamStatement = $db->query('SELECT r.*, u.login, u.first_name, u.last_name, approver.login AS approver_login, approver.first_name AS approver_first_name, approver.last_name AS approver_last_name FROM leave_requests r JOIN users u ON u.id = r.user_id LEFT JOIN users approver ON approver.id = r.approver_id ORDER BY u.last_name, u.first_name, u.login, r.start_date DESC');
        $teamRequests = $teamStatement->fetchAll();
    } elseif ($teamUsers) {
        $teamIds = array_map(static fn(array $person): int => (int) $person['id'], $teamUsers);
        $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
        $teamStatement = $db->prepare("SELECT r.*, u.login, u.first_name, u.last_name, approver.login AS approver_login, approver.first_name AS approver_first_name, approver.last_name AS approver_last_name FROM leave_requests r JOIN users u ON u.id = r.user_id LEFT JOIN users approver ON approver.id = r.approver_id WHERE r.user_id IN ($placeholders) ORDER BY u.last_name, u.first_name, u.login, r.start_date DESC");
        $teamStatement->execute($teamIds);
        $teamRequests = $teamStatement->fetchAll();
    }
    $teamByUser = [];
    foreach ($teamRequests as $teamRequest) {
        $teamByUser[(int) $teamRequest['user_id']][] = $teamRequest;
    }
    ?>
    <header class="topbar">
        <a class="brand" href="index.php"><span class="brand-mark">D</span><span>Dovolená</span></a>
        <nav class="main-nav" aria-label="Hlavní navigace"><a class="<?= $view === 'home' ? 'active' : '' ?>" href="index.php">Můj kalendář</a><?php if (isAdmin($user) || $user['role'] === 'manager'): ?><a class="<?= $view === 'team' ? 'active' : '' ?>" href="?view=team">Žádosti<?php if ($pendingRequests): ?><span class="nav-count"><?= count($pendingRequests) ?></span><?php endif; ?></a><?php endif; ?><?php if (isAdmin($user)): ?><a class="<?= $view === 'users' ? 'active' : '' ?>" href="?view=users">Uživatelé</a><?php endif; ?><a class="<?= $view === 'profile' ? 'active' : '' ?>" href="?view=profile">Nastavení</a></nav>
        <div class="account-area"><a class="account-link" href="?view=profile"><span class="avatar"><?= h(initial(displayName($user))) ?></span><span class="account-name"><?= h(displayName($user)) ?><small><?= h($roleLabels[$user['role']]) ?></small></span></a><form method="post" class="logout-form"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button class="logout-button" type="submit">Odhlásit se</button></form></div>
    </header>
    <main class="page-shell">
        <?php if ($flashMessage): ?><div class="notice <?= h($flashMessage['type']) ?>" role="status"><?= h($flashMessage['message']) ?></div><?php endif; ?>

        <?php if ($view === 'home'): ?>
            <div class="page-heading"><div><p class="eyebrow"><?= isAdmin($user) ? 'ADMINISTRACE' : 'OSOBNÍ PŘEHLED' ?></p><h1><?= isAdmin($user) ? 'Správa dovolených' : 'Dobrý den, ' . h($user['first_name'] !== '' ? $user['first_name'] : $user['login']) ?></h1><p class="muted"><?= isAdmin($user) ? 'Spravujte uživatele, hierarchii a schvalování na jednom místě.' : 'Naplánujte si volno a sledujte stav svých žádostí.' ?></p></div><div class="heading-date"><?= h((new DateTimeImmutable())->format('d. m. Y')) ?></div></div>
            <?php if (isAdmin($user)): $adminUserCount = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn(); $adminPendingCount = (int) $db->query("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'")->fetchColumn(); $adminRequestCount = (int) $db->query('SELECT COUNT(*) FROM leave_requests')->fetchColumn(); ?>
                <section class="admin-quick-access" aria-label="Administrátorské nástroje">
                    <a class="admin-action" href="?view=users#new-user"><span class="admin-action-icon">+</span><span><strong>Přidat uživatele</strong><small><?= $adminUserCount ?> účtů · role a hierarchie</small></span><span class="admin-action-arrow">→</span></a>
                    <a class="admin-action" href="?view=team"><span class="admin-action-icon requests-icon">✓</span><span><strong>Spravovat žádosti</strong><small><?= $adminPendingCount ?> čeká · <?= $adminRequestCount ?> celkem</small></span><span class="admin-action-arrow">→</span></a>
                    <a class="admin-action" href="?view=profile#profile-settings"><span class="admin-action-icon settings-icon">⚙</span><span><strong>Nastavení profilu</strong><small>Jméno, příjmení a e-mail</small></span><span class="admin-action-arrow">→</span></a>
                    <a class="admin-action" href="?view=profile#password"><span class="admin-action-icon password-icon">⌑</span><span><strong>Změnit heslo</strong><small>Zabezpečení vašeho účtu</small></span><span class="admin-action-arrow">→</span></a>
                </section>
            <?php endif; ?>
            <section class="content-grid"><div class="main-column">
                <section class="panel calendar-panel"><div class="section-heading"><div><p class="eyebrow">MOJE VOLNO</p><h2><?= h($monthNames[(int) $monthDate->format('n')]) ?> <?= h($monthDate->format('Y')) ?></h2></div><div class="month-nav"><a class="icon-button" href="?month=<?= h($monthDate->modify('-1 month')->format('Y-m')) ?>" aria-label="Předchozí měsíc">←</a><a class="icon-button" href="?month=<?= h($monthDate->modify('+1 month')->format('Y-m')) ?>" aria-label="Další měsíc">→</a></div></div>
                    <div class="calendar-grid calendar-weekdays"><?php foreach (['Po', 'Út', 'St', 'Čt', 'Pá', 'So', 'Ne'] as $day): ?><div><?= $day ?></div><?php endforeach; ?></div>
                    <?php $offset = (int) $monthDate->format('N') - 1; $daysInMonth = (int) $monthDate->format('t'); $cellCount = (int) (ceil(($offset + $daysInMonth) / 7) * 7); ?>
                    <div class="calendar-grid calendar-days"><?php for ($cell = 0; $cell < $cellCount; $cell++): $day = $cell - $offset + 1; $inMonth = $day >= 1 && $day <= $daysInMonth; $date = $inMonth ? $monthDate->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT) : ''; $dayRequests = $inMonth ? array_values(array_filter($calendarRequests, static fn(array $item): bool => $item['start_date'] <= $date && $item['end_date'] >= $date)) : []; ?><div class="calendar-day <?= $inMonth ? '' : 'outside' ?> <?= $date === date('Y-m-d') ? 'today' : '' ?>"><span class="day-number"><?= $inMonth ? $day : '' ?></span><?php foreach (array_slice($dayRequests, 0, 2) as $dayRequest): ?><?php if ($dayRequest['status'] === 'draft'): ?><button type="button" class="calendar-event draft draft-request-button" data-draft-request data-request-id="<?= (int) $dayRequest['id'] ?>" data-range="<?= h(date('j. n. Y', strtotime($dayRequest['start_date'])) . ' – ' . date('j. n. Y', strtotime($dayRequest['end_date']))) ?>" data-note="<?= h($dayRequest['note'] ?: 'Bez poznámky') ?>" title="Odeslat koncept ke schválení"><?= h($statusLabels['draft']) ?></button><?php else: ?><span class="calendar-event <?= h($dayRequest['status']) ?>" title="<?= h($statusLabels[$dayRequest['status']] . ($dayRequest['status'] === 'pending' ? ' · Schvaluje: ' . approverDisplayName($dayRequest) : '')) ?>"><?= h($statusLabels[$dayRequest['status']]) ?></span><?php endif; ?><?php endforeach; ?><?php foreach ($calendarColleaguesByDate[$date] ?? [] as $colleague): $colleagueName = displayName(['first_name' => $colleague['colleague_first_name'], 'last_name' => $colleague['colleague_last_name'], 'login' => $colleague['colleague_login']]); ?><span class="calendar-event coworker" title="Schválená dovolená: <?= h($colleagueName) ?>"><?= h($colleagueName) ?></span><?php endforeach; ?></div><?php endfor; ?></div>
                    <div class="legend"><span><i class="legend-dot approved"></i> Schváleno</span><span><i class="legend-dot pending"></i> Čeká na schválení</span><span><i class="legend-dot draft"></i> Koncept</span><span><i class="legend-dot rejected"></i> Zamítnuto</span></div>
                </section>
                <section class="panel requests-panel"><div class="section-heading"><div><p class="eyebrow">HISTORIE</p><h2>Moje žádosti</h2></div><span class="subtle-count"><?= count($myRequests) ?></span></div>
                    <?php if (!$myRequests): ?><div class="empty-state">Zatím tu nejsou žádné žádosti. Vytvořte si první plán dovolené.</div><?php else: ?><div class="request-list"><?php foreach ($myRequests as $request): ?><article class="request-row"><div class="date-block"><strong><?= h(date('j', strtotime($request['start_date']))) ?></strong><span><?= h(date('M', strtotime($request['start_date']))) ?></span></div><div class="request-details"><strong><?= h(date('j. n. Y', strtotime($request['start_date']))) ?> – <?= h(date('j. n. Y', strtotime($request['end_date']))) ?></strong><span><?= h($request['note'] ?: 'Bez poznámky') ?></span><?php if ($request['status'] === 'pending'): ?><span class="approver-detail">Schvaluje: <?= h(approverDisplayName($request)) ?></span><?php endif; ?></div><span class="status-pill <?= h($request['status']) ?>"><?= h($statusLabels[$request['status']]) ?></span><div class="row-actions"><?php if ($request['status'] === 'draft'): ?><form method="post" data-confirm="Odeslat žádost nadřízenému?"><?= csrfField() ?><input type="hidden" name="action" value="request_submit"><input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>"><button class="button small primary" type="submit">Odeslat</button></form><form method="post" data-confirm="Smazat koncept žádosti?"><?= csrfField() ?><input type="hidden" name="action" value="request_delete"><input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>"><button class="icon-button danger-text" type="submit" title="Smazat koncept" aria-label="Smazat koncept">×</button></form><?php endif; ?></div></article><?php endforeach; ?></div><?php endif; ?>
                </section>
            </div><aside class="side-column">
                <section class="panel new-request-panel"><p class="eyebrow">NOVÝ PLÁN</p><h2>Naplánovat dovolenou</h2><p class="muted small-copy">Nejdřív uložíte koncept. Ke schválení jej odešlete z přehledu žádostí.</p><form method="post" class="form-stack"><?= csrfField() ?><input type="hidden" name="action" value="request_create"><div class="date-fields"><label>Od<input type="date" name="start_date" required></label><label>Do<input type="date" name="end_date" required></label></div><label>Poznámka <span class="optional">volitelné</span><textarea name="note" rows="3" maxlength="500" placeholder="Například plánované volno"></textarea></label><button class="button primary wide" type="submit">Uložit koncept <span aria-hidden="true">+</span></button></form></section>
                <section class="panel compact-panel"><div class="section-heading"><div><p class="eyebrow">STAV</p><h2>Rychlý přehled</h2></div></div><div class="stat-list"><div><span>Čeká na schválení</span><strong><?= count(array_filter($myRequests, static fn(array $item): bool => $item['status'] === 'pending')) ?></strong></div><div><span>Schváleno</span><strong><?= count(array_filter($myRequests, static fn(array $item): bool => $item['status'] === 'approved')) ?></strong></div><div><span>Koncepty</span><strong><?= count(array_filter($myRequests, static fn(array $item): bool => $item['status'] === 'draft')) ?></strong></div></div></section>
            </aside></section>
            <dialog class="draft-dialog" id="draft-request-dialog" aria-labelledby="draft-dialog-title">
                <form method="post" class="draft-dialog-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="request_submit">
                    <input type="hidden" name="request_id" id="draft-dialog-request-id">
                    <p class="eyebrow">ŽÁDOST O DOVOLENOU</p>
                    <h2 id="draft-dialog-title">Odeslat koncept ke schválení?</h2>
                    <p class="draft-dialog-range" id="draft-dialog-range"></p>
                    <p class="draft-dialog-note" id="draft-dialog-note"></p>
                    <div class="draft-dialog-actions"><button class="button outline" type="button" data-close-draft-dialog>Zrušit</button><button class="button primary" type="submit">Odeslat ke schválení</button></div>
                </form>
            </dialog>

        <?php elseif ($view === 'team' && (isAdmin($user) || $user['role'] === 'manager')): ?>
            <div class="page-heading"><div><p class="eyebrow">TÝMOVÝ PŘEHLED</p><h1>Schvalování a tým</h1><p class="muted">Žádosti čekající na vaše rozhodnutí a přehled podřízených podle hierarchie.</p></div></div>
            <section class="panel month-overview-panel">
                <div class="section-heading"><div><p class="eyebrow">KAPACITY TÝMU</p><h2>Dovolené v měsíci: <?= h($monthNames[(int) $monthDate->format('n')]) ?> <?= h($monthDate->format('Y')) ?></h2></div><div class="month-nav"><a class="icon-button" href="?view=team&amp;month=<?= h($monthDate->modify('-1 month')->format('Y-m')) ?>" aria-label="Předchozí měsíc">←</a><a class="icon-button" href="?view=team&amp;month=<?= h($monthDate->modify('+1 month')->format('Y-m')) ?>" aria-label="Další měsíc">→</a></div></div>
                <?php if (!$teamUsers): ?><div class="empty-state">Pro tento přehled zatím nejsou žádní podřízení.</div><?php else: ?>
                    <div class="month-overview-scroll"><table class="month-overview-table"><caption class="visually-hidden">Dny dovolené členů týmu v měsíci <?= h($monthNames[(int) $monthDate->format('n')]) ?> <?= h($monthDate->format('Y')) ?></caption><thead><tr><th class="month-user-column" scope="col">Uživatel</th><?php for ($day = 1; $day <= (int) $monthDate->format('t'); $day++): $dayDate = $monthDate->setDate((int) $monthDate->format('Y'), (int) $monthDate->format('n'), $day); ?><th class="<?= (int) $dayDate->format('N') >= 6 ? 'weekend' : '' ?>" scope="col"><?= $day ?></th><?php endfor; ?></tr></thead><tbody>
                        <?php foreach ($teamUsers as $person): ?><tr><th class="month-user-column" scope="row"><span class="month-user" style="--depth: <?= min((int) $person['depth'], 8) ?>"><span class="avatar small-avatar"><?= h(initial(displayName($person))) ?></span><span><strong><?= h(displayName($person)) ?></strong><small>@<?= h($person['login']) ?></small></span></span></th><?php for ($day = 1; $day <= (int) $monthDate->format('t'); $day++): $dayDateString = $monthDate->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT); $cellStatus = ''; foreach ($teamByUser[(int) $person['id']] ?? [] as $request): if (in_array($request['status'], ['pending', 'approved'], true) && $request['start_date'] <= $dayDateString && $request['end_date'] >= $dayDateString): $cellStatus = $request['status']; if ($cellStatus === 'approved') break; endif; endforeach; ?><td class="month-day-cell <?= $cellStatus ?> <?= (int) $monthDate->setDate((int) $monthDate->format('Y'), (int) $monthDate->format('n'), $day)->format('N') >= 6 ? 'weekend' : '' ?>"><?php if ($cellStatus !== ''): ?><span class="leave-marker <?= h($cellStatus) ?>" title="<?= h($statusLabels[$cellStatus]) ?>: <?= h(displayName($person)) ?>, <?= h($dayDateString) ?>" aria-label="<?= h($statusLabels[$cellStatus]) ?>"><?= $cellStatus === 'approved' ? '✓' : '•' ?></span><?php endif; ?></td><?php endfor; ?></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </section>
            <section class="panel approvals-panel"><div class="section-heading"><div><p class="eyebrow">VYŽADUJE AKCI</p><h2>Ke schválení</h2></div><span class="subtle-count"><?= count($pendingRequests) ?> žádostí</span></div><?php if (!$pendingRequests): ?><div class="empty-state">Nemáte žádné žádosti čekající na schválení.</div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Žadatel</th><th>Termín</th><th>Poznámka</th><th>Rozhodnutí</th></tr></thead><tbody><?php foreach ($pendingRequests as $request): ?><tr><td><strong><?= h(displayName($request)) ?></strong><small>@<?= h($request['login']) ?></small><small>Schvaluje: <?= h(approverDisplayName($request)) ?></small></td><td><?= h(date('j. n. Y', strtotime($request['start_date']))) ?> – <?= h(date('j. n. Y', strtotime($request['end_date']))) ?></td><td><?= h($request['note'] ?: '—') ?></td><td><form method="post" class="decision-form"><?= csrfField() ?><input type="hidden" name="action" value="decide_request"><input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>"><input name="decision_note" placeholder="Komentář (volitelné)" aria-label="Komentář k rozhodnutí"><button class="button small primary" name="decision" value="approved" type="submit">Schválit</button><button class="button small outline" name="decision" value="rejected" type="submit">Zamítnout</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
            <section class="panel team-panel"><div class="section-heading"><div><p class="eyebrow">STRUKTURA</p><h2><?= isAdmin($user) ? 'Všichni uživatelé a žádosti' : 'Podřízení a jejich žádosti' ?></h2></div><span class="subtle-count"><?= count($teamUsers) ?> lidí</span></div><?php if (!$teamUsers): ?><div class="empty-state">Ve vaší hierarchii zatím nejsou žádní podřízení.</div><?php else: ?><div class="hierarchy-list"><?php foreach ($teamUsers as $person): ?><section class="hierarchy-person" style="--depth: <?= min((int) $person['depth'], 8) ?>"><div class="person-line"><span class="tree-branch" aria-hidden="true"></span><span class="avatar small-avatar"><?= h(initial(displayName($person))) ?></span><strong><?= h(displayName($person)) ?></strong><span class="login-muted">@<?= h($person['login']) ?></span><span class="role-tag"><?= h($roleLabels[$person['role']]) ?></span><?php if (!(int) $person['active']): ?><span class="inactive-tag">Neaktivní</span><?php endif; ?></div><?php if (!empty($teamByUser[(int) $person['id']])): ?><div class="person-requests"><?php foreach ($teamByUser[(int) $person['id']] as $request): ?><div class="team-request"><span><?= h(date('j. n. Y', strtotime($request['start_date']))) ?> – <?= h(date('j. n. Y', strtotime($request['end_date']))) ?></span><span class="status-pill <?= h($request['status']) ?>"><?= h($statusLabels[$request['status']]) ?></span><?php if ($request['status'] === 'pending'): ?><span class="approver-detail">Schvaluje: <?= h(approverDisplayName($request)) ?></span><?php endif; ?><?php if ($request['note'] !== ''): ?><span class="team-note"><?= h($request['note']) ?></span><?php endif; ?></div><?php endforeach; ?></div><?php else: ?><p class="no-team-requests">Žádné žádosti</p><?php endif; ?></section><?php endforeach; ?></div><?php endif; ?></section>

        <?php elseif ($view === 'users' && isAdmin($user)): ?>
            <?php $allUsers = $db->query('SELECT * FROM users ORDER BY last_name, first_name, login')->fetchAll(); ?>
            <div class="page-heading"><div><p class="eyebrow">SPRÁVA PŘÍSTUPŮ</p><h1>Uživatelé a hierarchie</h1><p class="muted">Nadřízený určuje pořadí schvalování. Změny hierarchie platí i pro probíhající žádosti.</p></div></div>
            <section class="content-grid users-grid"><section class="panel create-user-panel" id="new-user"><p class="eyebrow">NOVÝ ÚČET</p><h2>Vytvořit uživatele</h2><form method="post" class="form-stack"><?= csrfField() ?><input type="hidden" name="action" value="user_create"><label>Login<input name="login" minlength="3" maxlength="32" pattern="[a-zA-Z0-9._-]+" required></label><div class="date-fields"><label>Jméno<input name="first_name"></label><label>Příjmení<input name="last_name"></label></div><label>E-mail<input type="email" name="email"></label><label>Počáteční heslo<input type="password" name="password" minlength="8" required></label><label>Oprávnění<select name="role"><option value="employee">Zaměstnanec</option><option value="manager">Vedoucí</option><option value="admin">Administrátor</option></select></label><label>Nadřízený<select name="manager_id"><option value="">Bez nadřízeného</option><?php foreach ($allUsers as $candidate): if (!(int) $candidate['active']) continue; ?><option value="<?= (int) $candidate['id'] ?>"><?= h(displayName($candidate)) ?> (@<?= h($candidate['login']) ?>)</option><?php endforeach; ?></select></label><button class="button primary wide" type="submit">Vytvořit účet</button></form></section>
                <section class="panel user-management-panel"><div class="section-heading"><div><p class="eyebrow">ÚČTY A VZTAHY</p><h2>Správa uživatelů</h2></div><span class="subtle-count"><?= count($allUsers) ?> účtů</span></div><div class="table-wrap"><table class="users-table"><thead><tr><th>Uživatel</th><th>Oprávnění</th><th>Nadřízený</th><th>Aktivní</th><th></th></tr></thead><tbody><?php foreach ($allUsers as $person): $blockedManagers = array_merge([(int) $person['id']], array_map(static fn(array $entry): int => (int) $entry['id'], descendants($db, (int) $person['id']))); $formId = 'user-form-' . (int) $person['id']; ?><tr><td><form id="<?= h($formId) ?>" method="post"><?= csrfField() ?><input type="hidden" name="action" value="user_update"><input type="hidden" name="user_id" value="<?= (int) $person['id'] ?>"></form><strong><?= h(displayName($person)) ?></strong><small>@<?= h($person['login']) ?></small></td><td><select form="<?= h($formId) ?>" name="role" aria-label="Oprávnění pro <?= h($person['login']) ?>"><?php foreach ($roleLabels as $key => $label): ?><option value="<?= h($key) ?>" <?= $person['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></td><td><select form="<?= h($formId) ?>" name="manager_id" aria-label="Nadřízený pro <?= h($person['login']) ?>"><option value="">Bez nadřízeného</option><?php foreach ($allUsers as $candidate): if (!(int) $candidate['active'] || in_array((int) $candidate['id'], $blockedManagers, true)) continue; ?><option value="<?= (int) $candidate['id'] ?>" <?= (int) $person['manager_id'] === (int) $candidate['id'] ? 'selected' : '' ?>><?= h(displayName($candidate)) ?></option><?php endforeach; ?></select></td><td><label class="switch-label"><input form="<?= h($formId) ?>" type="checkbox" name="active" value="1" <?= (int) $person['active'] ? 'checked' : '' ?> <?= (int) $person['id'] === (int) $user['id'] ? 'disabled' : '' ?>><span><?= (int) $person['active'] ? 'Ano' : 'Ne' ?></span></label><?php if ((int) $person['id'] === (int) $user['id']): ?><input form="<?= h($formId) ?>" type="hidden" name="active" value="1"><?php endif; ?></td><td><button form="<?= h($formId) ?>" class="button small outline" type="submit">Uložit</button></td></tr><?php endforeach; ?></tbody></table></div></section></section>

        <?php elseif ($view === 'profile'): ?>
            <div class="page-heading"><div><p class="eyebrow">OSOBNÍ NASTAVENÍ</p><h1>Můj profil</h1><p class="muted">Upravte jméno, e-mail nebo přístupové heslo.</p></div></div>
            <section class="panel profile-panel" id="profile-settings"><form method="post" class="form-stack profile-form"><?= csrfField() ?><input type="hidden" name="action" value="profile"><label>Login<input value="<?= h($user['login']) ?>" disabled></label><div class="date-fields"><label>Jméno<input name="first_name" value="<?= h($user['first_name']) ?>" autocomplete="given-name"></label><label>Příjmení<input name="last_name" value="<?= h($user['last_name']) ?>" autocomplete="family-name"></label></div><label>E-mail<input type="email" name="email" value="<?= h($user['email']) ?>" autocomplete="email"></label><hr><label id="password">Nové heslo <span class="optional">ponechte prázdné, pokud jej nechcete změnit</span><input type="password" name="new_password" minlength="8" autocomplete="new-password"></label><button class="button primary" type="submit">Uložit změny</button></form></section>
        <?php else: ?>
            <div class="page-heading"><div><p class="eyebrow">PŘEHLED</p><h1>Tato stránka není dostupná</h1><p class="muted">Nemáte oprávnění k této části nebo stránka neexistuje.</p></div><a class="button primary" href="index.php">Zpět na kalendář</a></div>
        <?php endif; ?>
        <footer class="page-footer"><span>Dovolená</span><span>Vaše data jsou uložena lokálně v SQLite.</span></footer>
    </main>
<?php endif; ?>
</body>
</html>