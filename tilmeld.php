<?php
declare(strict_types=1);

/*
 * Tilmelding af en enhed: brugeren skriver sin mailadresse, får en 6-cifret kode
 * og skriver den her. Enheden får derefter en nøgle i en cookie (se auth_lib.php).
 * Siden kræver ikke admin-adgang.
 */

require_once __DIR__ . '/auth_lib.php';

function th(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

date_default_timezone_set('Europe/Copenhagen');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string)$_SESSION['csrf'];

$config = auth_config();
$pdo = auth_connect($config);
$t = auth_tables($config);
$ready = $pdo instanceof PDO && auth_tables_exist($pdo, $t);
$adminUrl = auth_admin_url();
$self = $adminUrl . 'tilmeld.php';
$retur = auth_safe_return($_POST['retur'] ?? $_GET['retur'] ?? '');
$codeMinutes = 10;
$maxAttempts = 5;
$mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];

$message = '';
$error = '';
$pending = $_SESSION['tilmeld'] ?? null;
if (is_array($pending) && time() > (int)$pending['expires']) {
    unset($_SESSION['tilmeld']);
    $pending = null;
}

/*
 * Opstart: fra en IP i IP-tabellen, og kun mens der ingen tilmeldt admin-enhed findes, kan man oprette
 * sig som admin, og koden vises også på skærmen (hvis mailen ikke når frem). Det giver ikke mere end
 * IP-adressen allerede giver i den situation: fuld adgang til admin-siden.
 */
$canBootstrap = false;
$userCount = $ready ? auth_count_users($pdo, $t) : 0;
if ($ready && auth_count_admin_devices($pdo, $t) === 0) {
    $ipTable = (string)($config['tables']['IP'] ?? 'BudgetIP');
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM ' . auth_qi($ipTable) . ' WHERE IP = :ip LIMIT 1');
        $stmt->execute([':ip' => $ip]);
        $canBootstrap = filter_var($ip, FILTER_VALIDATE_IP) && (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        $canBootstrap = false;
    }
}

$device = $ready ? auth_device($pdo, $t, 'TokenHash', $_COOKIE[AUTH_COOKIE] ?? null) : null;

/** Sender en kode til brugeren med $email (hvis den findes) og husker den i sessionen. */
$shownCode = '';
$mailSent = false;
$startCode = static function (string $email) use ($pdo, $t, $mail, $codeMinutes, $canBootstrap, &$pending, &$shownCode, &$mailSent): bool {
    $stmt = $pdo->prepare('SELECT ID, Navn, Email, Admin FROM ' . auth_qi($t['bruger']) . ' WHERE Email = :e AND Aktiv = 1 LIMIT 1');
    $stmt->execute([':e' => $email]);
    $user = $stmt->fetch();
    $code = sprintf('%06d', random_int(0, 999999));
    // Findes adressen ikke, huskes en kode der aldrig passer (ingen afsløring af hvilke adresser der findes).
    $pending = [
        'bruger'   => $user ? (int)$user['ID'] : 0,
        'email'    => $email,
        'hash'     => password_hash($user ? $code : bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        'expires'  => time() + $codeMinutes * 60,
        'attempts' => 0,
    ];
    $_SESSION['tilmeld'] = $pending;
    if (!$user) {
        return true;
    }
    $body = "Hej {$user['Navn']}\n\n"
        . "Din kode til at tilmelde en enhed er: {$code}\n\n"
        . "Koden udløber om {$codeMinutes} minutter.\n"
        . 'Anmodningen kom fra IP-adressen ' . ($_SERVER['REMOTE_ADDR'] ?? '') . ".\n\n"
        . "Har du ikke bedt om koden, skal du ikke gøre noget.\n";
    $sent = $mailSent = auth_send_mail($mail, (string)$user['Email'], 'Kode til tilmelding af enhed', $body);
    if ($canBootstrap && (int)$user['Admin'] === 1) {
        $shownCode = $code;
        return true;
    }
    return $sent;
};

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
        $error = 'Formularen er udløbet. Prøv igen.';
    } elseif ($action === 'kode' || $action === 'opret_admin') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $sent = array_values(array_filter((array)($_SESSION['tilmeld_sendt'] ?? []), static fn($ts) => (int)$ts > time() - 900));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Skriv en gyldig mailadresse.';
        } elseif (count($sent) >= 3) {
            $error = 'Der er sendt for mange koder. Vent et kvarter og prøv igen.';
        } elseif (empty($mail['aktiv']) && !$canBootstrap) {
            $error = 'Mail er ikke sat op i admin-mappens config.php, så der kan ikke sendes koder.';
        } else {
            if ($action === 'opret_admin') {
                $name = trim((string)($_POST['navn'] ?? ''));
                if (!$canBootstrap) {
                    $error = 'Den første admin kan kun oprettes fra en godkendt IP-adresse, før der findes brugere.';
                } elseif ($name === '' || strlen($name) > 100) {
                    $error = 'Skriv dit navn.';
                } else {
                    $stmt = $pdo->prepare('SELECT Admin, Aktiv FROM ' . auth_qi($t['bruger']) . ' WHERE Email = :e LIMIT 1');
                    $stmt->execute([':e' => $email]);
                    $existing = $stmt->fetch();
                    if ($existing === false) {
                        $pdo->prepare('INSERT INTO ' . auth_qi($t['bruger']) . ' (Navn, Email, Admin, Aktiv) VALUES (:n, :e, 1, 1)')
                            ->execute([':n' => $name, ':e' => $email]);
                    } elseif ((int)$existing['Admin'] !== 1 || (int)$existing['Aktiv'] !== 1) {
                        $error = 'Mailadressen findes allerede som en bruger, der ikke er aktiv admin.';
                    }
                }
            }
            if ($error === '') {
                $_SESSION['tilmeld_sendt'] = array_merge($sent, [time()]);
                if ($startCode($email)) {
                    $message = $shownCode !== ''
                        ? ($mailSent ? "Koden er sendt til {$email}." : 'Mailen kunne ikke sendes.')
                            . " Da denne IP-adresse er godkendt, og der endnu ikke er tilmeldt en admin-enhed, vises koden her: {$shownCode}"
                        : "Hvis {$email} er oprettet som bruger, er der nu sendt en 6-cifret kode dertil.";
                } else {
                    $error = 'Mailen kunne ikke sendes. Prøv igen senere.';
                }
            }
        }
    } elseif ($action === 'bekraeft' && is_array($pending)) {
        $code = preg_replace('/\D/', '', (string)($_POST['kode'] ?? ''));
        $deviceName = trim((string)($_POST['enhed'] ?? '')) ?: auth_guess_device_name();
        $deviceName = function_exists('mb_substr') ? mb_substr($deviceName, 0, 100) : substr($deviceName, 0, 100);
        if ($pending['bruger'] > 0 && strlen($code) === 6 && password_verify($code, (string)$pending['hash'])) {
            $stmt = $pdo->prepare('SELECT ID, Navn, Email, Admin FROM ' . auth_qi($t['bruger']) . ' WHERE ID = :id AND Aktiv = 1');
            $stmt->execute([':id' => $pending['bruger']]);
            $user = $stmt->fetch();
            unset($_SESSION['tilmeld']);
            $pending = null;
            if (!$user) {
                $error = 'Brugeren findes ikke længere.';
            } else {
                $token = auth_new_token();
                $adminToken = $user['Admin'] ? auth_new_token() : null;
                $pdo->prepare('INSERT INTO ' . auth_qi($t['enhed'])
                    . ' (BrugerID, Navn, TokenHash, AdminTokenHash, Oprettet, SidstSet, SidstIP) VALUES (:b, :n, :t, :a, NOW(), NOW(), :ip)')
                    ->execute([
                        ':b' => (int)$user['ID'], ':n' => $deviceName, ':t' => auth_hash($token),
                        ':a' => $adminToken !== null ? auth_hash($adminToken) : null,
                        ':ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                    ]);
                auth_set_cookie(AUTH_COOKIE, $token, '/');
                if ($adminToken !== null) {
                    auth_set_cookie(AUTH_ADMIN_COOKIE, $adminToken, $adminUrl);
                }
                session_regenerate_id(true);
                // Besked til admin om den nye enhed.
                $adminTo = trim((string)($mail['til'] ?? ''));
                if ($adminTo !== '') {
                    auth_send_mail($mail, $adminTo, "Ny enhed tilmeldt: {$user['Navn']}",
                        "{$user['Navn']} ({$user['Email']}) har tilmeldt enheden \"{$deviceName}\".\n"
                        . 'IP-adresse: ' . ($_SERVER['REMOTE_ADDR'] ?? '') . "\n"
                        . 'Tidspunkt: ' . date('d.m.Y H:i') . "\n\n"
                        . "Kender du ikke til det, kan enheden spærres under Brugere på admin-siden.\n");
                }
                header('Location: ' . ($retur !== '' ? $retur : ($user['Admin'] ? $adminUrl : $self)), true, 303);
                exit;
            }
        } else {
            $pending['attempts'] = (int)$pending['attempts'] + 1;
            if ($pending['attempts'] >= $maxAttempts) {
                unset($_SESSION['tilmeld']);
                $pending = null;
                $error = 'For mange forkerte forsøg. Bed om en ny kode.';
            } else {
                $_SESSION['tilmeld'] = $pending;
                $error = 'Koden er forkert. Du har ' . ($maxAttempts - $pending['attempts']) . ' forsøg tilbage.';
            }
        }
    } elseif ($action === 'annuller') {
        unset($_SESSION['tilmeld']);
        $pending = null;
    } elseif ($action === 'afmeld' && $device !== null) {
        $pdo->prepare('DELETE FROM ' . auth_qi($t['enhed']) . ' WHERE ID = :id')->execute([':id' => $device['EnhedID']]);
        auth_clear_cookie(AUTH_COOKIE, '/');
        auth_clear_cookie(AUTH_ADMIN_COOKIE, $adminUrl);
        $device = null;
        $message = 'Enheden er afmeldt.';
    }
}
?>
<!doctype html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tilmeld enhed</title>
    <style>
        * { box-sizing: border-box; }
        body { margin:0; padding:24px; background:#f4f6f8; color:#17202a; font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
        main { max-width:440px; margin:6vh auto 0; background:#fff; border:1px solid #d9e0e7; border-radius:14px; padding:26px; }
        h1 { margin:0 0 6px; font-size:22px; }
        p { margin:0 0 14px; }
        .muted { color:#667085; font-size:14px; }
        label { display:block; font-size:14px; font-weight:600; margin:12px 0 4px; }
        input { width:100%; padding:11px 12px; border:1px solid #d9e0e7; border-radius:8px; font:inherit; }
        input.code { font-size:24px; letter-spacing:6px; text-align:center; }
        button { margin-top:16px; width:100%; border:0; border-radius:8px; padding:12px 16px; background:#2457c5; color:#fff; font:inherit; font-weight:600; cursor:pointer; }
        button.secondary { background:#e9edf3; color:#17202a; }
        .error { padding:10px 12px; margin:0 0 14px; background:#fff1f0; border:1px solid #ffc9c4; border-radius:8px; color:#9d241b; }
        .ok { padding:10px 12px; margin:0 0 14px; background:#e7f6ee; border:1px solid #b5e2c8; border-radius:8px; color:#1f7a4d; }
        a { color:#2457c5; }
        hr { border:0; border-top:1px solid #d9e0e7; margin:22px 0; }
    </style>
</head>
<body>
<main>
    <?php if (!$ready): ?>
        <h1>Tilmelding</h1>
        <p class="muted">Tilmelding af enheder er ikke sat op endnu.</p>
    <?php else: ?>
        <?php if ($error !== ''): ?><div class="error"><?= th($error) ?></div><?php endif; ?>
        <?php if ($message !== ''): ?><div class="ok"><?= th($message) ?></div><?php endif; ?>

        <?php if ($device !== null): ?>
            <h1>Enheden er tilmeldt</h1>
            <p>Du er genkendt som <strong><?= th((string)$device['Navn']) ?></strong> på enheden <strong><?= th((string)$device['EnhedNavn']) ?></strong>.</p>
            <?php if ($retur !== ''): ?><p><a href="<?= th($retur) ?>">Fortsæt</a></p><?php endif; ?>
            <?php if ($device['Admin']): ?><p><a href="<?= th($adminUrl) ?>">Gå til admin-siden</a></p><?php endif; ?>
            <form method="post" onsubmit="return confirm('Afmeld denne enhed? Du skal tilmelde den igen for at få adgang.');">
                <input type="hidden" name="csrf" value="<?= th($csrf) ?>">
                <input type="hidden" name="action" value="afmeld">
                <button type="submit" class="secondary">Afmeld denne enhed</button>
            </form>
        <?php elseif (is_array($pending)): ?>
            <h1>Skriv koden</h1>
            <p class="muted">Koden er sendt til <?= th((string)$pending['email']) ?>, hvis adressen er oprettet som bruger. Den udløber kl. <?= th(date('H:i', (int)$pending['expires'])) ?>.</p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= th($csrf) ?>">
                <input type="hidden" name="action" value="bekraeft">
                <input type="hidden" name="retur" value="<?= th($retur) ?>">
                <label for="kode">Kode</label>
                <input type="text" id="kode" name="kode" class="code" required inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" autofocus>
                <label for="enhed">Navn på denne enhed</label>
                <input type="text" id="enhed" name="enhed" maxlength="100" value="<?= th(auth_guess_device_name()) ?>">
                <button type="submit">Tilmeld enheden</button>
            </form>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= th($csrf) ?>">
                <input type="hidden" name="action" value="annuller">
                <input type="hidden" name="retur" value="<?= th($retur) ?>">
                <button type="submit" class="secondary">Brug en anden mailadresse</button>
            </form>
        <?php else: ?>
            <h1>Tilmeld denne enhed</h1>
            <p class="muted">Skriv din mailadresse. Du får en kode på mail, og derefter husker siden denne enhed, så du ikke skal logge ind igen.</p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= th($csrf) ?>">
                <input type="hidden" name="action" value="kode">
                <input type="hidden" name="retur" value="<?= th($retur) ?>">
                <label for="email">Mailadresse</label>
                <input type="email" id="email" name="email" required autocomplete="email" autofocus>
                <button type="submit">Send kode</button>
            </form>

            <?php if ($canBootstrap): ?>
                <hr>
                <h1 style="font-size:18px">Opret dig som admin</h1>
                <p class="muted">Der er endnu ingen tilmeldt admin-enhed. Fra denne godkendte IP-adresse kan du oprette dig selv som admin<?= $userCount > 0 ? ' eller tilmelde en enhed til en eksisterende admin' : '' ?>. Koden vises også her på siden.</p>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= th($csrf) ?>">
                    <input type="hidden" name="action" value="opret_admin">
                    <label for="navn">Navn</label>
                    <input type="text" id="navn" name="navn" required maxlength="100">
                    <label for="aemail">Mailadresse</label>
                    <input type="email" id="aemail" name="email" required value="<?= th((string)($mail['til'] ?? '')) ?>">
                    <button type="submit">Opret mig som admin og send kode</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
