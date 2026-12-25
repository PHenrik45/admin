<?php
declare(strict_types=1);

/*
 * Pladsforbrug på webhotellet: mapper (hjemmemappe, public_html, Web/Prod-projekter) og databasens tabeller.
 * Beregningen er kun læsning. Resultatet gemmes i plads-cache.php i admin-mappen, så siden ikke skal
 * gennemløbe alle filer ved hver visning.
 */

const PLADS_CACHE_FILE = __DIR__ . '/plads-cache.php';
const PLADS_TIME_BUDGET = 25.0;   // sekunder; derefter stoppes og resultatet markeres som delvist

/** Plads på disk for en fil (blokke, som webhotellets kvote tæller), ellers filstørrelsen. */
function plads_file_bytes(array $st): int
{
    $blocks = (int)($st['blocks'] ?? -1);
    return $blocks > 0 ? $blocks * 512 : (int)($st['size'] ?? 0);
}

/**
 * Samlet størrelse og antal filer under $path (følger ikke symlinks).
 * $state: ['deadline' => float, 'partial' => bool, 'unreadable' => int]
 */
function plads_dir_size(string $path, array &$state): array
{
    $bytes = 0;
    $files = 0;
    $stack = [$path];
    while ($stack) {
        if (microtime(true) > $state['deadline']) {
            $state['partial'] = true;
            break;
        }
        $dir = array_pop($stack);
        $handle = @opendir($dir);
        if ($handle === false) {
            $state['unreadable']++;
            continue;
        }
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            $st = @lstat($full);
            if ($st === false) {
                continue;
            }
            $type = $st['mode'] & 0170000;
            if ($type === 0040000) {
                $stack[] = $full;
            } elseif ($type === 0100000) {
                $bytes += plads_file_bytes($st);
                $files++;
            }
        }
        closedir($handle);
    }
    return [$bytes, $files];
}

/**
 * En mappe som træ. Mapper i $expand (realpaths) deles op i deres undermapper; andre tælles samlet.
 * Node: ['navn', 'bytes', 'filer', 'born' => [nodes] | null]
 */
function plads_tree(string $path, string $name, array $expand, array &$state): array
{
    $real = (string)realpath($path);
    if (!in_array($real, $expand, true)) {
        [$bytes, $files] = plads_dir_size($path, $state);
        return ['navn' => $name, 'bytes' => $bytes, 'filer' => $files, 'born' => null];
    }
    $children = [];
    $looseBytes = 0;
    $looseFiles = 0;
    $entries = @scandir($path);
    if ($entries === false) {
        $state['unreadable']++;
        $entries = [];
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $path . DIRECTORY_SEPARATOR . $entry;
        $st = @lstat($full);
        if ($st === false) {
            continue;
        }
        $type = $st['mode'] & 0170000;
        if ($type === 0040000) {
            $children[] = plads_tree($full, $entry, $expand, $state);
        } elseif ($type === 0100000) {
            $looseBytes += plads_file_bytes($st);
            $looseFiles++;
        }
    }
    if ($looseFiles > 0) {
        $children[] = ['navn' => '(filer direkte i mappen)', 'bytes' => $looseBytes, 'filer' => $looseFiles, 'born' => null, 'loese' => true];
    }
    usort($children, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
    return [
        'navn'  => $name,
        'bytes' => array_sum(array_column($children, 'bytes')),
        'filer' => array_sum(array_column($children, 'filer')),
        'born'  => $children,
    ];
}

/** Tabellerne i den aktuelle database: [navn => ['bytes' => int, 'raekker' => int]]. */
function plads_db_tables(PDO $pdo): array
{
    $rows = $pdo->query('SELECT TABLE_NAME, COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS b, COALESCE(TABLE_ROWS, 0) AS r
        FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $out[(string)$row['TABLE_NAME']] = ['bytes' => (int)$row['b'], 'raekker' => (int)$row['r']];
    }
    return $out;
}

/**
 * Fordeler tabellerne på projekter. $projects: [navn => ['tabeller' => [tabelnavne fra config.php], 'prefixer' => [..]]].
 * En tabel hører til et projekt, hvis den står i projektets config.php, ellers via det længste prefix,
 * der kun bruges af ét projekt. Returnerer [tabel => projektnavn|''].
 */
function plads_assign_tables(array $tables, array $projects): array
{
    $exact = [];
    $prefixOwners = [];
    foreach ($projects as $name => $p) {
        foreach ($p['tabeller'] as $t) {
            $exact[strtolower($t)][$name] = true;
        }
        foreach ($p['prefixer'] as $prefix) {
            if ($prefix !== '') {
                $prefixOwners[strtolower($prefix)][$name] = true;
            }
        }
    }
    $out = [];
    foreach (array_keys($tables) as $table) {
        $lower = strtolower((string)$table);
        $owner = '';
        if (isset($exact[$lower]) && count($exact[$lower]) === 1) {
            $owner = (string)array_key_first($exact[$lower]);
        } elseif (!isset($exact[$lower])) {
            $best = '';
            foreach ($prefixOwners as $prefix => $owners) {
                if (str_starts_with($lower, (string)$prefix) && strlen((string)$prefix) > strlen($best)) {
                    $best = (string)$prefix;
                }
            }
            if ($best !== '' && count($prefixOwners[$best]) === 1) {
                $owner = (string)array_key_first($prefixOwners[$best]);
            }
        }
        $out[(string)$table] = $owner;
    }
    return $out;
}

function plads_cache_read(): ?array
{
    if (!is_file(PLADS_CACHE_FILE)) {
        return null;
    }
    $data = @include PLADS_CACHE_FILE;
    return is_array($data) ? $data : null;
}

function plads_cache_write(array $data): bool
{
    $tmp = PLADS_CACHE_FILE . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $code = "<?php\n// Beregnet pladsforbrug (genereres af admin-siden).\nreturn " . var_export($data, true) . ";\n";
    if (@file_put_contents($tmp, $code, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, PLADS_CACHE_FILE)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(PLADS_CACHE_FILE, true);
    }
    return true;
}

/** Bytes som tekst med dansk decimalkomma, fx "1,4 GB". */
function plads_format(int|float $bytes): string
{
    $units = ['B', 'kB', 'MB', 'GB', 'TB'];
    $i = 0;
    $value = (float)$bytes;
    while ($value >= 1024 && $i < count($units) - 1) {
        $value /= 1024;
        $i++;
    }
    $decimals = $i === 0 ? 0 : ($value < 10 ? 1 : 0);
    return number_format($value, $decimals, ',', '.') . ' ' . $units[$i];
}
