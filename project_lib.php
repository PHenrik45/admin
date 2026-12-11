<?php
declare(strict_types=1);

/*
 * Oprettelse og sletning af projekter (mapper i public_html/Web og public_html/Prod).
 */

/** Navne der aldrig kopieres fra skabelonen (uanset niveau). */
const PROJECT_COPY_SKIP = ['.git', '.ftp-deploy-sync-state.json'];

/** Gyldigt navn til et nyt projekt: bogstaver, tal, - og _, max 64 tegn. */
function project_is_valid_new_name(string $name): bool
{
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $name);
}

/**
 * Kopierer $src rekursivt til en NY mappe $dst. Symbolske links springes over,
 * ændringstider bevares. Kaster RuntimeException ved fejl.
 */
function project_copy_tree(string $src, string $dst, array $skip = PROJECT_COPY_SKIP): void
{
    if (file_exists($dst) || is_link($dst)) {
        throw new RuntimeException('Mappen findes allerede: ' . basename($dst));
    }
    if (!@mkdir($dst, 0755)) {
        throw new RuntimeException('Kunne ikke oprette mappen: ' . basename($dst));
    }

    $entries = @scandir($src);
    if ($entries === false) {
        throw new RuntimeException('Kunne ikke læse skabelonmappen.');
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || in_array($entry, $skip, true)) {
            continue;
        }
        $from = $src . '/' . $entry;
        $to = $dst . '/' . $entry;
        if (is_link($from)) {
            continue;
        }
        if (is_dir($from)) {
            project_copy_tree($from, $to, $skip);
        } elseif (is_file($from)) {
            if (!@copy($from, $to)) {
                throw new RuntimeException('Kunne ikke kopiere filen: ' . $entry);
            }
            $mtime = filemtime($from);
            if ($mtime !== false) {
                @touch($to, $mtime);
            }
        }
    }

    $mtime = filemtime($src);
    if ($mtime !== false) {
        @touch($dst, $mtime);
    }
}

/**
 * Sletter mappen $dir og alt indhold. Symbolske links fjernes som links
 * (deres mål røres ikke). Kaster RuntimeException ved fejl.
 */
function project_delete_tree(string $dir): void
{
    if (is_link($dir)) {
        if (!@unlink($dir)) {
            throw new RuntimeException('Kunne ikke slette linket: ' . basename($dir));
        }
        return;
    }

    $entries = @scandir($dir);
    if ($entries === false) {
        throw new RuntimeException('Kunne ikke læse mappen: ' . basename($dir));
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException('Kunne ikke slette filen: ' . $entry);
            }
        } else {
            project_delete_tree($path);
        }
    }
    if (!@rmdir($dir)) {
        throw new RuntimeException('Kunne ikke slette mappen: ' . basename($dir));
    }
}

/** Skjuler mailadresser delvist: info@maybe.dk -> i***@maybe.dk */
function project_mask_emails(string $addresses): string
{
    $masked = [];
    foreach (explode(',', $addresses) as $address) {
        $address = trim($address);
        if ($address === '') {
            continue;
        }
        $at = strpos($address, '@');
        $masked[] = $at === false || $at === 0
            ? '***'
            : substr($address, 0, 1) . '***' . substr($address, $at);
    }
    return implode(', ', $masked);
}

/**
 * Sender bekræftelseskoden med PHP mail(). Returnerer true hvis mailen blev afleveret.
 */
function project_send_code(array $mail, string $project, array $envLabels, string $code, string $ip, int $minutes): bool
{
    $to = trim((string)($mail['til'] ?? ''));
    $from = trim((string)($mail['fra'] ?? ''));
    if ($to === '' || empty($mail['aktiv'])) {
        return false;
    }
    // Afvis linjeskift i adresser (header injection).
    if (preg_match('/[\r\n]/', $to . $from)) {
        return false;
    }

    $subject = 'Bekræft sletning af ' . $project;
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $body = "Der er anmodet om at slette projektet {$project} ("
        . implode(' og ', $envLabels) . ") fra admin-siden.\n\n"
        . "Bekræftelseskode: {$code}\n\n"
        . "Koden udløber om {$minutes} minutter.\n"
        . "Anmodningen kom fra IP-adressen {$ip}.\n\n"
        . "Har du ikke bedt om dette, skal du ikke gøre noget.\n";

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];
    if ($from !== '') {
        $headers[] = 'From: ' . $from;
    }

    return @mail($to, $encodedSubject, $body, implode("\r\n", $headers));
}

/**
 * Opretter hver mappe i $targets som en kopi af $template.
 * Fejler en kopiering, fjernes de mapper der allerede er oprettet, så intet halvt projekt efterlades.
 */
function project_create_from_template(string $template, array $targets): void
{
    foreach ($targets as $target) {
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('Mappen findes allerede: ' . basename($target));
        }
    }

    $created = [];
    try {
        foreach ($targets as $target) {
            $created[] = $target;
            project_copy_tree($template, $target);
        }
    } catch (Throwable $e) {
        foreach ($created as $dir) {
            if (is_dir($dir) && !is_link($dir)) {
                try {
                    project_delete_tree($dir);
                } catch (Throwable $ignored) {
                }
            }
        }
        throw $e;
    }
}
