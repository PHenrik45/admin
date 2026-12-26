<?php
declare(strict_types=1);

/*
 * Hjælpefunktioner til deploy fra testmiljø (public_html/Web/<projekt>)
 * til produktionsmiljø (public_html/Prod/<projekt>).
 *
 * Udeladelser gemmes som relative stier (én pr. linje) i forhold til
 * projektmappen, fx "config.php", "uploads" eller "inc/local.php".
 * En udeladt folder udelader alt under den.
 */

/** Filer der altid er udeladt fra deploy (kan ikke fravælges). */
const DEPLOY_FORCED_FILES = ['config.php', '.htaccess', '.ftp-deploy-sync-state.json'];

/** Normaliserer en relativ sti. Returnerer null hvis den er tom eller ugyldig. */
function deploy_normalize_rel(string $path): ?string
{
    $path = trim(str_replace('\\', '/', $path));
    $path = trim($path, '/');
    if ($path === '' || str_contains($path, "\0")) {
        return null;
    }
    $parts = explode('/', $path);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return null;
        }
    }
    return implode('/', $parts);
}

/** Tekst fra databasen (én sti pr. linje) -> unik, sorteret liste. */
function deploy_parse_list(?string $text): array
{
    $out = [];
    foreach (preg_split('/\R/', (string)$text) ?: [] as $line) {
        $rel = deploy_normalize_rel($line);
        if ($rel !== null) {
            $out[$rel] = true;
        }
    }
    $list = array_keys($out);
    natcasesort($list);
    return array_values($list);
}

/** Liste -> tekst til databasen. */
function deploy_format_list(array $list): string
{
    return implode("\n", deploy_parse_list(implode("\n", $list)));
}

/** Filudeladelser, altid inklusive DEPLOY_FORCED_FILES. */
function deploy_excluded_files(?string $text): array
{
    return deploy_parse_list(implode("\n", DEPLOY_FORCED_FILES) . "\n" . (string)$text);
}

function deploy_is_valid_project_name(string $name): bool
{
    return $name !== ''
        && $name !== '.'
        && $name !== '..'
        && !str_starts_with($name, '.')
        && !preg_match('#[/\\\\\x00]#', $name);
}

/** Fuld sti til projektmappen under $root, eller null hvis den ikke findes. */
function deploy_project_dir(string $root, string $name): ?string
{
    if (!deploy_is_valid_project_name($name)) {
        return null;
    }
    $rootReal = realpath($root);
    if ($rootReal === false) {
        return null;
    }
    $dir = $rootReal . DIRECTORY_SEPARATOR . $name;
    if (is_link($dir) || !is_dir($dir)) {
        return null;
    }
    return $dir;
}

/** Direkte undermapper i $root (uden skjulte mapper). */
function deploy_list_dirs(string $root): array
{
    $dirs = [];
    $entries = @scandir($root);
    if ($entries === false) {
        return [];
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $full = $root . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($full) && !is_link($full)) {
            $dirs[] = $entry;
        }
    }
    natcasesort($dirs);
    return array_values($dirs);
}

function deploy_is_excluded(string $rel, bool $isDir, array $files, array $folders): bool
{
    foreach ($folders as $folder) {
        if ($rel === $folder || str_starts_with($rel, $folder . '/')) {
            return true;
        }
    }
    return !$isDir && in_array($rel, $files, true);
}

/**
 * Alle filer (relative stier) under $base, der ikke er udeladt.
 * Symbolske links springes over.
 */
function deploy_scan(string $base, array $files, array $folders, string $rel = ''): array
{
    $dir = $rel === '' ? $base : $base . '/' . $rel;
    $entries = @scandir($dir);
    if ($entries === false) {
        throw new RuntimeException('Kan ikke læse mappen: ' . ($rel === '' ? '/' : $rel));
    }

    $result = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $childRel = $rel === '' ? $entry : $rel . '/' . $entry;
        $full = $base . '/' . $childRel;
        if (is_link($full)) {
            continue;
        }
        if (is_dir($full)) {
            if (!deploy_is_excluded($childRel, true, $files, $folders)) {
                $result = array_merge($result, deploy_scan($base, $files, $folders, $childRel));
            }
        } elseif (is_file($full) && !deploy_is_excluded($childRel, false, $files, $folders)) {
            $result[] = $childRel;
        }
    }
    return $result;
}

/**
 * Filer i test, der mangler eller er anderledes i prod.
 * Returnerer [relativ sti => 'ny' | 'ændret'].
 * Filer der kun findes i prod tæller ikke med (deploy sletter intet).
 */
function deploy_diff(string $testDir, string $prodDir, array $files, array $folders): array
{
    $changes = [];
    foreach (deploy_scan($testDir, $files, $folders) as $rel) {
        $src = $testDir . '/' . $rel;
        $dst = $prodDir . '/' . $rel;

        if (!is_file($dst)) {
            $changes[$rel] = 'ny';
            continue;
        }
        if (filesize($src) !== filesize($dst)) {
            $changes[$rel] = 'ændret';
            continue;
        }
        // Deploy sætter samme ændringstid på kopien, så ens tid + størrelse = uændret.
        if (filemtime($src) === filemtime($dst)) {
            continue;
        }
        if (hash_file('sha1', $src) !== hash_file('sha1', $dst)) {
            $changes[$rel] = 'ændret';
        }
    }
    uksort($changes, 'strnatcasecmp');
    return $changes;
}

/**
 * Kopierer de ændrede filer fra test til prod.
 * Returnerer ['copied' => int, 'errors' => string[]].
 */
function deploy_copy(string $testDir, string $prodDir, array $changes): array
{
    $copied = 0;
    $errors = [];

    foreach (array_keys($changes) as $rel) {
        $src = $testDir . '/' . $rel;
        $dst = $prodDir . '/' . $rel;
        $parent = dirname($dst);

        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            $errors[] = "Kunne ikke oprette mappen til {$rel}";
            continue;
        }

        // Kopiér til en midlertidig fil og omdøb, så prod aldrig ser en halv fil.
        $tmp = $parent . '/.deploy-' . bin2hex(random_bytes(6)) . '.tmp';
        if (!@copy($src, $tmp)) {
            $errors[] = "Kunne ikke kopiere {$rel}";
            @unlink($tmp);
            continue;
        }
        $mtime = filemtime($src);
        if ($mtime !== false) {
            @touch($tmp, $mtime);
        }
        if (!@rename($tmp, $dst)) {
            @unlink($tmp);
            $errors[] = "Kunne ikke erstatte {$rel} i produktion";
            continue;
        }
        $copied++;
    }

    return ['copied' => $copied, 'errors' => $errors];
}

/**
 * Hele mappetræet (filer og foldere) til valg af udeladelser.
 * Returnerer liste af ['rel', 'name', 'dir', 'depth']. Stopper ved $limit poster.
 */
function deploy_tree(string $base, int $limit, string $rel = '', int $depth = 0, array &$out = [], bool &$truncated = false): array
{
    $dir = $rel === '' ? $base : $base . '/' . $rel;
    $entries = @scandir($dir);
    if ($entries === false) {
        return $out;
    }

    $dirs = [];
    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $dir . '/' . $entry;
        if (is_link($full)) {
            continue;
        }
        if (is_dir($full)) {
            $dirs[] = $entry;
        } elseif (is_file($full)) {
            $files[] = $entry;
        }
    }
    natcasesort($dirs);
    natcasesort($files);

    foreach ($dirs as $name) {
        if (count($out) >= $limit) {
            $truncated = true;
            return $out;
        }
        $childRel = $rel === '' ? $name : $rel . '/' . $name;
        $out[] = ['rel' => $childRel, 'name' => $name, 'dir' => true, 'depth' => $depth];
        deploy_tree($base, $limit, $childRel, $depth + 1, $out, $truncated);
    }
    foreach ($files as $name) {
        if (count($out) >= $limit) {
            $truncated = true;
            return $out;
        }
        $childRel = $rel === '' ? $name : $rel . '/' . $name;
        $out[] = ['rel' => $childRel, 'name' => $name, 'dir' => false, 'depth' => $depth];
    }
    return $out;
}

/*
 * Automatisk deploy til prod.
 * Slås til og fra pr. projekt på admin-siden (gemmes i autodeploy-state.php).
 * Projektets GitHub-workflow kalder autodeploy.php efter FTP-uploadet. Kaldet udføres kun, når
 * FTP-Deploy-Actions tilstandsfil er ny og ikke allerede er deployet, så et kald udefra højst
 * kan udløse den kopiering, som et rigtigt upload alligevel skulle give.
 */
const AUTODEPLOY_SYNC_FILE = '.ftp-deploy-sync-state.json';
const AUTODEPLOY_MAX_AGE = 1800;      // tilstandsfilen skal være ændret inden for 30 min.
const AUTODEPLOY_LOG_MAX = 50;

function autodeploy_state_file(): string
{
    return __DIR__ . '/autodeploy-state.php';
}

/**
 * ['til' => [navn => true], 'kald' => [navn => seneste kald fra workflowet], 'projekter' => [navn => ['hash' => string, 'tid' => int]],
 *  'log' => [['tid', 'projekt', 'status', 'tekst']]]
 */
function autodeploy_state_read(): array
{
    $data = @include autodeploy_state_file();
    if (!is_array($data)) {
        $data = [];
    }
    return ['til' => (array)($data['til'] ?? []), 'kald' => (array)($data['kald'] ?? []), 'projekter' => (array)($data['projekter'] ?? []), 'log' => (array)($data['log'] ?? [])];
}

function autodeploy_state_write(array $state): void
{
    $state['log'] = array_slice($state['log'], 0, AUTODEPLOY_LOG_MAX);
    $file = autodeploy_state_file();
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, "<?php\nreturn " . var_export($state, true) . ";\n") === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        return;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
}

function autodeploy_enabled(array $state, string $project): bool
{
    return !empty($state['til'][$project]);
}

/** Eksklusiv lås på tilstandsfilen (frigives, når anmodningen slutter). Returnerer false ved fejl. */
function autodeploy_lock(): bool
{
    static $handle = null;
    if ($handle !== null) {
        return true;
    }
    $h = @fopen(autodeploy_state_file() . '.lock', 'c');
    if ($h === false || !flock($h, LOCK_EX)) {
        return false;
    }
    $handle = $h;
    return true;
}

/** Logposter for ét projekt (nyeste først). */
function autodeploy_log_for(array $state, string $project, int $limit = 5): array
{
    $out = [];
    foreach ($state['log'] as $entry) {
        if (($entry['projekt'] ?? '') === $project) {
            $out[] = $entry;
            if (count($out) >= $limit) {
                break;
            }
        }
    }
    return $out;
}
