<?php
declare(strict_types=1);

/*
 * Pladsforbrug på webhotellet: mapper (hjemmemappe, public_html, Web/Prod-projekter) og databasens tabeller.
 * Beregningen er kun læsning. Resultatet gemmes i plads-cache.php i admin-mappen, så siden ikke skal
 * gennemløbe alle filer ved hver visning.
 */

const PLADS_CACHE_FILE = __DIR__ . '/plads-cache.php';
const PLADS_TIME_BUDGET = 25.0;
const PLADS_VERSION = 2;          // øges, når cachens indhold ændres   // sekunder; derefter stoppes og resultatet markeres som delvist

/** Plads på disk for en fil (blokke, som webhotellets kvote tæller), ellers filstørrelsen. */
function plads_file_bytes(array $st): int
{
    $blocks = (int)($st['blocks'] ?? -1);
    return $blocks > 0 ? $blocks * 512 : (int)($st['size'] ?? 0);
}

/**
 * Tom optælling. Felter: bytes (filer på disk), filer, tilsyn (filernes størrelse), mapper, mappe_bytes,
 * links (filer med flere hårde links) og fremmede (bytes i filer ejet af en anden bruger end kontoen).
 */
function plads_zero(): array
{
    return ['bytes' => 0, 'filer' => 0, 'tilsyn' => 0, 'mapper' => 0, 'mappe_bytes' => 0, 'links' => 0, 'fremmede' => 0];
}

function plads_add(array $a, array $b): array
{
    foreach ($a as $k => $v) {
        $a[$k] = $v + ($b[$k] ?? 0);
    }
    return $a;
}

/** Tæller én post (fil eller mappe) ud fra lstat. */
function plads_count_stat(array &$sum, array $st): void
{
    static $owner = null;
    $owner ??= getmyuid();
    $type = $st['mode'] & 0170000;
    if ($type === 0040000) {
        $sum['mapper']++;
        $sum['mappe_bytes'] += plads_file_bytes($st);
    } elseif ($type === 0100000) {
        $sum['bytes'] += plads_file_bytes($st);
        $sum['tilsyn'] += (int)$st['size'];
        $sum['filer']++;
        if ((int)($st['nlink'] ?? 1) > 1) {
            $sum['links']++;
        }
        if ($owner !== false && (int)$st['uid'] !== (int)$owner) {
            $sum['fremmede'] += plads_file_bytes($st);
        }
    }
}

/**
 * Optælling af alt under $path (følger ikke symlinks).
 * $state: ['deadline' => float, 'partial' => bool, 'unreadable' => int]
 */
function plads_dir_size(string $path, array &$state): array
{
    $sum = plads_zero();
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
            plads_count_stat($sum, $st);
            if (($st['mode'] & 0170000) === 0040000) {
                $stack[] = $full;
            }
        }
        closedir($handle);
    }
    return $sum;
}

/**
 * En mappe som træ. Mapper i $expand (realpaths) deles op i deres undermapper; andre tælles samlet.
 * Node: optællingens felter + ['navn', 'born' => [nodes] | null]. Undermappernes egen mappeplads tælles i forælderen.
 */
function plads_tree(string $path, string $name, array $expand, array &$state): array
{
    $real = (string)realpath($path);
    if (!in_array($real, $expand, true)) {
        return ['navn' => $name, 'born' => null] + plads_dir_size($path, $state);
    }
    $children = [];
    $loose = plads_zero();
    $own = plads_zero();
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
            plads_count_stat($own, $st);
            $children[] = plads_tree($full, $entry, $expand, $state);
        } elseif ($type === 0100000) {
            plads_count_stat($loose, $st);
        }
    }
    if ($loose['filer'] > 0) {
        $children[] = ['navn' => '(filer direkte i mappen)', 'born' => null, 'loese' => true] + $loose;
    }
    usort($children, static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
    $sum = $own;
    foreach ($children as $child) {
        $sum = plads_add($sum, array_intersect_key($child, plads_zero()));
    }
    return ['navn' => $name, 'born' => $children] + $sum;
}

/**
 * Tabellerne i den aktuelle database: [navn => ['bytes' (data + indeks), 'data', 'indeks', 'fri' (reserveret, ubrugt), 'raekker', 'motor']].
 */
function plads_db_tables(PDO $pdo): array
{
    $rows = $pdo->query('SELECT TABLE_NAME, COALESCE(DATA_LENGTH, 0) AS d, COALESCE(INDEX_LENGTH, 0) AS i, COALESCE(DATA_FREE, 0) AS f,
            COALESCE(TABLE_ROWS, 0) AS r, COALESCE(ENGINE, \'\') AS e
        FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'')->fetchAll();
    $out = [];
    foreach ($rows as $row) {
        $out[(string)$row['TABLE_NAME']] = [
            'bytes' => (int)$row['d'] + (int)$row['i'], 'data' => (int)$row['d'], 'indeks' => (int)$row['i'],
            'fri' => (int)$row['f'], 'raekker' => (int)$row['r'], 'motor' => (string)$row['e'],
        ];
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

/** Bytes med både læsbar størrelse og det præcise tal, fx "1,4 GB (1.503.238.553 bytes)". */
function plads_exact(int|float $bytes): string
{
    return plads_format($bytes) . ' (' . number_format((float)$bytes, 0, ',', '.') . ' bytes)';
}

/** Tekst med alle tal fra beregningen, til at indsætte i en samtale med Claude. Indeholder ingen stier eller koder. */
function plads_claude_text(array $p, float $kvoteBytes): string
{
    $tree = is_array($p['trae'] ?? null) ? $p['trae'] : null;
    $files = (int)($tree['bytes'] ?? 0);
    $db = $p['db'];
    $total = $files + (int)$db['bytes'];
    $n = static fn(int|float $v): string => number_format((float)$v, 0, ',', '.');
    $lines = [];
    $lines[] = 'Pladsforbrug på webhotellet (fra admin-siden)';
    $lines[] = 'Beregnet: ' . date('d.m.Y H:i', (int)$p['tid']) . ' (' . number_format((float)$p['varighed'], 1, ',', '') . ' sek.)'
        . ($p['delvis'] ? ' – DELVIS: stoppet efter tidsgrænsen, tallene er for lave' : '');
    $lines[] = 'Optalt fra: ' . ($p['hjemme'] ? 'hjemmemappen' : $p['public_navn'] . ' (hjemmemappen kunne ikke læses fra PHP)')
        . '; mapper der ikke kunne læses: ' . (int)$p['ulaeselige'];
    if ($kvoteBytes > 0) {
        $lines[] = 'Kvote: ' . plads_format($kvoteBytes) . ', brugt ' . number_format(100 * $total / $kvoteBytes, 1, ',', '') . ' %';
    }
    $lines[] = 'Webhotellets kontrolpanel viser: ______ (udfyld)';
    $lines[] = '';
    $lines[] = 'I alt (filer på disk + database): ' . plads_exact($total);
    $lines[] = 'Filer, plads på disk (blokke): ' . plads_exact($files);
    $lines[] = 'Filer, sum af filstørrelser: ' . plads_exact((int)($tree['tilsyn'] ?? 0));
    $lines[] = 'Mapper: ' . $n((int)($tree['mapper'] ?? 0)) . ' stk., mappernes egen plads: ' . plads_exact((int)($tree['mappe_bytes'] ?? 0));
    $lines[] = 'Filer: ' . $n((int)($tree['filer'] ?? 0)) . ' stk.; med flere hårde links: ' . $n((int)($tree['links'] ?? 0))
        . '; ejet af en anden bruger end kontoen: ' . plads_exact((int)($tree['fremmede'] ?? 0));
    $engines = [];
    foreach ($db['motorer'] ?? [] as $engine => $count) {
        $engines[] = ($engine !== '' ? $engine : 'ukendt') . ' ' . $count;
    }
    $lines[] = 'Database (data + indeks): ' . plads_exact((int)$db['bytes']) . '; data ' . plads_format((int)($db['data'] ?? 0))
        . ', indeks ' . plads_format((int)($db['indeks'] ?? 0)) . ', reserveret men ubrugt (DATA_FREE) ' . plads_format((int)($db['fri'] ?? 0))
        . '; ' . count($db['tabeller']) . ' tabeller' . ($engines ? ' (' . implode(', ', $engines) . ')' : '');
    if (($db['fejl'] ?? '') !== '') {
        $lines[] = 'Database-fejl: ' . $db['fejl'];
    }

    $lines[] = '';
    $lines[] = 'Mapper (på disk / filstørrelse / filer / mapper):';
    $walk = static function (array $node, int $depth) use (&$walk, &$lines, $n): void {
        $lines[] = str_repeat('  ', $depth + 1) . $node['navn'] . ': ' . plads_format((int)$node['bytes']) . ' / ' . plads_format((int)($node['tilsyn'] ?? 0))
            . ' / ' . $n((int)$node['filer']) . ' / ' . $n((int)($node['mapper'] ?? 0));
        foreach ($node['born'] ?? [] as $child) {
            $walk($child, $depth + 1);
        }
    };
    if ($tree !== null) {
        $walk($tree, 0);
    }

    $lines[] = '';
    $lines[] = 'Projekter (test / prod / database):';
    foreach ($p['projekter'] as $name => $pr) {
        $lines[] = '  ' . $name . ': ' . ($pr['web'] === null ? '–' : plads_format((int)$pr['web']))
            . ' / ' . ($pr['prod'] === null ? '–' : plads_format((int)$pr['prod']))
            . ' / ' . plads_format((int)$pr['db']) . ' (' . (int)$pr['db_tabeller'] . ' tabeller)';
    }

    $lines[] = '';
    $lines[] = 'Største tabeller (data + indeks / ubrugt / rækker ca. / projekt):';
    foreach (array_slice($db['tabeller'], 0, 20) as $t) {
        $lines[] = '  ' . $t['navn'] . ': ' . plads_format((int)$t['bytes']) . ' / ' . plads_format((int)($t['fri'] ?? 0))
            . ' / ' . $n((int)$t['raekker']) . ' / ' . ($t['projekt'] !== '' ? $t['projekt'] : 'ikke tilknyttet');
    }
    return implode("\n", $lines) . "\n";
}
