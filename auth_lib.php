<?php
declare(strict_types=1);

/*
 * Brugere og godkendte enheder.
 *
 * En enhed tilmeldes én gang med en kode på mail (tilmeld.php). Derefter har den en lang,
 * tilfældig nøgle i en cookie. Databasen gemmer kun en hash af nøglen.
 *  - maybe_enhed (path /)          : bruges af webprojekterne via adgang.php
 *  - maybe_admin (path admin-mappe): kun for admin-brugere, giver adgang til admin-siden
 */

const AUTH_COOKIE = 'maybe_enhed';
const AUTH_ADMIN_COOKIE = 'maybe_admin';
const AUTH_DAYS = 730;
const AUTH_TOUCH_SECONDS = 600;

/** Admin-mappens config.php (indlæses kun én gang). */
function auth_config(): array
{
    static $config = null;
    if ($config === null) {
        $loaded = @include __DIR__ . '/config.php';
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config;
}

function auth_connect(array $config): ?PDO
{
    $db = $config['db'] ?? null;
    if (!is_array($db) || !isset($db['host'], $db['user'], $db['database'])) {
        return null;
    }
    try {
        return new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=%s', $db['host'], $db['database'], $db['charset'] ?? 'utf8mb4'),
            (string)$db['user'],
            (string)($db['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    } catch (Throwable $e) {
        return null;
    }
}

function auth_qi(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/** Tabelnavne (kan overstyres i config.php under 'tables'). */
function auth_tables(array $config): array
{
    $t = (array)($config['tables'] ?? []);
    return [
        'bruger' => (string)($t['Bruger'] ?? 'Bruger'),
        'enhed'  => (string)($t['BrugerEnhed'] ?? 'BrugerEnhed'),
        'adgang' => (string)($t['BrugerAdgang'] ?? 'BrugerAdgang'),
    ];
}

function auth_tables_exist(PDO $pdo, array $t): bool
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?)');
        $stmt->execute([$t['bruger'], $t['enhed'], $t['adgang']]);
        return (int)$stmt->fetchColumn() === 3;
    } catch (Throwable $e) {
        return false;
    }
}

function auth_create_sql(array $t): string
{
    [$b, $e, $a] = [auth_qi($t['bruger']), auth_qi($t['enhed']), auth_qi($t['adgang'])];
    return "CREATE TABLE {$b} (\n"
        . "  ID INT AUTO_INCREMENT PRIMARY KEY,\n"
        . "  Navn VARCHAR(100) NOT NULL,\n"
        . "  Email VARCHAR(190) NOT NULL UNIQUE,\n"
        . "  Admin TINYINT(1) NOT NULL DEFAULT 0,\n"
        . "  Aktiv TINYINT(1) NOT NULL DEFAULT 1\n"
        . ");\n\n"
        . "CREATE TABLE {$e} (\n"
        . "  ID INT AUTO_INCREMENT PRIMARY KEY,\n"
        . "  BrugerID INT NOT NULL,\n"
        . "  Navn VARCHAR(100) NOT NULL,\n"
        . "  TokenHash CHAR(64) NOT NULL UNIQUE,\n"
        . "  AdminTokenHash CHAR(64) NULL UNIQUE,\n"
        . "  Oprettet DATETIME NOT NULL,\n"
        . "  SidstSet DATETIME NULL,\n"
        . "  SidstIP VARCHAR(45) NULL,\n"
        . "  Spaerret TINYINT(1) NOT NULL DEFAULT 0,\n"
        . "  FOREIGN KEY (BrugerID) REFERENCES {$b}(ID)\n"
        . ");\n\n"
        . "CREATE TABLE {$a} (\n"
        . "  ID INT AUTO_INCREMENT PRIMARY KEY,\n"
        . "  BrugerID INT NOT NULL,\n"
        . "  Projekt VARCHAR(64) NOT NULL,\n"
        . "  Nummer INT NOT NULL,\n"
        . "  Beskrivelse VARCHAR(100) NOT NULL DEFAULT '',\n"
        . "  UNIQUE KEY (BrugerID, Projekt, Nummer),\n"
        . "  FOREIGN KEY (BrugerID) REFERENCES {$b}(ID)\n"
        . ");";
}

function auth_count_users(PDO $pdo, array $t): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM ' . auth_qi($t['bruger']))->fetchColumn();
}

/** Antal aktive admin-enheder. Indtil der findes én, giver den godkendte IP stadig adgang. */
function auth_count_admin_devices(PDO $pdo, array $t): int
{
    return (int)$pdo->query('SELECT COUNT(*) FROM ' . auth_qi($t['enhed']) . ' e JOIN ' . auth_qi($t['bruger']) . ' b ON b.ID = e.BrugerID'
        . ' WHERE b.Admin = 1 AND b.Aktiv = 1 AND e.Spaerret = 0 AND e.AdminTokenHash IS NOT NULL')->fetchColumn();
}

function auth_new_token(): string
{
    return bin2hex(random_bytes(32));
}

function auth_hash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Den enhed, som nøglen i cookien hører til, sammen med brugeren.
 * $column: TokenHash (projekter) eller AdminTokenHash (admin-siden).
 * Null hvis nøglen er ukendt, enheden er spærret eller brugeren ikke er aktiv.
 */
function auth_device(PDO $pdo, array $t, string $column, ?string $token): ?array
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $column = $column === 'AdminTokenHash' ? 'AdminTokenHash' : 'TokenHash';
    try {
        $stmt = $pdo->prepare(
            'SELECT e.ID AS EnhedID, e.Navn AS EnhedNavn, e.SidstSet, b.ID AS BrugerID, b.Navn, b.Email, b.Admin
             FROM ' . auth_qi($t['enhed']) . ' e JOIN ' . auth_qi($t['bruger']) . " b ON b.ID = e.BrugerID
             WHERE e.{$column} = :h AND e.Spaerret = 0 AND b.Aktiv = 1 LIMIT 1"
        );
        $stmt->execute([':h' => auth_hash($token)]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        return null;
    }
    if (!$row) {
        return null;
    }
    $row['EnhedID'] = (int)$row['EnhedID'];
    $row['BrugerID'] = (int)$row['BrugerID'];
    $row['Admin'] = (bool)$row['Admin'];
    return $row;
}

/** Noterer at enheden er set, og forlænger cookien (højst hvert 10. minut). */
function auth_touch(PDO $pdo, array $t, array $device, string $cookie, string $token, string $path): bool
{
    $last = $device['SidstSet'] !== null ? strtotime((string)$device['SidstSet']) : 0;
    if ($last !== false && time() - $last < AUTH_TOUCH_SECONDS) {
        return false;
    }
    try {
        $pdo->prepare('UPDATE ' . auth_qi($t['enhed']) . ' SET SidstSet = NOW(), SidstIP = :ip WHERE ID = :id')
            ->execute([':ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), ':id' => $device['EnhedID']]);
    } catch (Throwable $e) {
        return false;
    }
    auth_set_cookie($cookie, $token, $path);
    return true;
}

function auth_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function auth_set_cookie(string $name, string $token, string $path, int $days = AUTH_DAYS): void
{
    if (headers_sent()) {
        return;
    }
    setcookie($name, $token, [
        'expires'  => $days > 0 ? time() + $days * 86400 : time() - 3600,
        'path'     => $path,
        'secure'   => auth_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function auth_clear_cookie(string $name, string $path): void
{
    auth_set_cookie($name, '', $path, 0);
}

/** URL-stien til admin-mappen (fx /Web/admin/), fundet ud fra det kørende script. */
function auth_admin_url(): string
{
    $configured = auth_config()['adgang']['admin_url'] ?? null;
    if (is_string($configured) && $configured !== '') {
        return rtrim($configured, '/') . '/';
    }
    $scriptFile = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $adminDir = str_replace('\\', '/', (string)realpath(__DIR__));
    if ($scriptFile !== '' && $scriptName !== '' && str_ends_with($scriptFile, $scriptName)) {
        $docRoot = substr($scriptFile, 0, -strlen($scriptName));
        if ($docRoot !== '' && str_starts_with($adminDir, $docRoot)) {
            return rtrim(substr($adminDir, strlen($docRoot)), '/') . '/';
        }
    }
    return '/Web/admin/';
}

/** Sikker adresse at sende brugeren tilbage til (kun stier på samme websted). */
function auth_safe_return(mixed $url): string
{
    if (!is_string($url) || $url === '' || strlen($url) > 1000) {
        return '';
    }
    if ($url[0] !== '/' || str_starts_with($url, '//') || str_contains($url, '\\') || preg_match('/[\x00-\x1F\x7F]/', $url)) {
        return '';
    }
    return $url;
}

/** Sender en tekstmail med afsenderen fra config.php ('mail' => 'fra'). */
function auth_send_mail(array $mail, string $to, string $subject, string $body): bool
{
    $from = trim((string)($mail['fra'] ?? ''));
    if (empty($mail['aktiv']) || $to === '' || preg_match('/[\r\n]/', $to . $from)) {
        return false;
    }
    $headers = ['MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'];
    if ($from !== '') {
        $headers[] = 'From: ' . $from;
    }
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
}

/** Et kort navn til enheden ud fra browseren (kan rettes ved tilmelding). */
function auth_guess_device_name(): string
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $map = ['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Macintosh' => 'Mac', 'Windows' => 'Windows-pc', 'Linux' => 'Linux'];
    foreach ($map as $needle => $name) {
        if (str_contains($ua, $needle)) {
            return $name;
        }
    }
    return 'Ny enhed';
}
