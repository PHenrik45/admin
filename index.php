<?php
declare(strict_types=1);

require_once __DIR__ . '/deploy_lib.php';
require_once __DIR__ . '/project_lib.php';
require_once __DIR__ . '/github_lib.php';
require_once __DIR__ . '/sql_lib.php';
require_once __DIR__ . '/config_lib.php';
require_once __DIR__ . '/config_tree_lib.php';
require_once __DIR__ . '/auth_lib.php';
require_once __DIR__ . '/plads_lib.php';
require_once __DIR__ . '/dashboard_ikoner.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function quote_identifier(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

date_default_timezone_set('Europe/Copenhagen');
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string)$_SESSION['csrf'];

$selfUrl = strtok($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''), '?') ?: '';

function redirect_with_flash(string $url, string $type, string $text, array $query = [], string $anchor = ''): void
{
    $_SESSION['flash'] = ['type' => $type, 'text' => $text];
    header('Location: ' . $url . ($query ? '?' . http_build_query($query) : '') . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
    exit;
}

/* config.php returnerer et array (se config_eksempel.txt). */
$config = @include __DIR__ . '/config.php';
if (!is_array($config)) {
    $config = [];
}

/* Opret PDO-forbindelse ud fra $config['db']. Ved fejl: $pdo = null (fail closed). */
$pdo = null;
$db = $config['db'] ?? null;
if (is_array($db) && isset($db['host'], $db['user'], $db['database'])) {
    try {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            $db['host'],
            $db['database'],
            $db['charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, (string)$db['user'], (string)($db['password'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (Throwable $e) {
        $pdo = null;
    }
}

/* Faktiske tabelnavne slås op via synonymer i $config['tables']. */
$ipTableName = (string)($config['tables']['IP'] ?? 'BudgetIP');
$deployTableName = (string)($config['tables']['Deploy'] ?? 'Deploy');

/*
 * Siden ligger i /Web/admin. Testmiljøer = undermapper i /Web,
 * produktionsmiljøer = undermapper i /Prod (søskende til /Web).
 * Kan overstyres med $config['paths']['test'] og $config['paths']['prod'].
 */
$adminFolder = basename(__DIR__);
$webRoot = (string)($config['paths']['test'] ?? dirname(__DIR__));
$prodRoot = (string)($config['paths']['prod'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Prod');

$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/Web/admin/index.php'));
$webUrl = rtrim(str_replace('\\', '/', dirname($scriptDir)), '/');
$prodUrl = rtrim(str_replace('\\', '/', dirname($webUrl === '' ? '/' : $webUrl)), '/') . '/Prod';
if ($webUrl === '') {
    $webUrl = '/';
}

/*
 * Mapper der ikke vises som sites (sammenlignes uden forskel på store/små bogstaver).
 * Flere kan tilføjes i config.php med 'skjulte_sites' => ['Navn', ...].
 */
$hiddenSites = array_map('strtolower', array_merge(
    ['vendor', $adminFolder, 'GitPHPTemplate', 'GitTemplateWorkflowTarget'],
    array_filter((array)($config['skjulte_sites'] ?? []), 'is_string')
));
$isVisibleSite = static fn(string $d): bool => !in_array(strtolower($d), $hiddenSites, true);

$websites = array_values(array_filter(deploy_list_dirs($webRoot), $isVisibleSite));

/* Skabelon til nye projekter. Kan overstyres med $config['paths']['template']. */
$templateDir = (string)($config['paths']['template'] ?? rtrim($webRoot, '/\\') . DIRECTORY_SEPARATOR . 'GitPHPTemplate');
$deleteCodeMinutes = 10;
$deleteMaxAttempts = 5;
$envRoots = ['web' => ['label' => 'Web', 'root' => $webRoot], 'prod' => ['label' => 'Prod', 'root' => $prodRoot]];

/* GitHub: opret repository ud fra skabelon (kræver 'github' og 'ftp' i config.php). */
$githubConfigured = github_is_configured($config);
$githubSettings = github_settings($config);
$githubPrivateDefault = (bool)($config['github']['private'] ?? true);

/* Mapper der aldrig må slettes: skabelonen og admin-mappen selv. */
$protectedDirs = array_filter([realpath($templateDir), realpath(__DIR__)]);

/*
 * Adgang til admin-siden: en tilmeldt enhed, der tilhører en admin-bruger (se tilmeld.php).
 * Indtil brugertabellerne findes og der er oprettet en bruger, giver IP-tabellen
 * ($config['tables']['IP']) adgang som før. Ved fejl lukkes der (kun Websites vises).
 */
$visitorIp = $_SERVER['REMOTE_ADDR'] ?? '';
$ipAuthorized = false;
if ($pdo instanceof PDO && $ipTableName !== '' && filter_var($visitorIp, FILTER_VALIDATE_IP)) {
    try {
        $ipCheck = $pdo->prepare('SELECT 1 FROM ' . quote_identifier($ipTableName) . ' WHERE IP = :ip LIMIT 1');
        $ipCheck->execute([':ip' => $visitorIp]);
        $ipAuthorized = (bool)$ipCheck->fetchColumn();
    } catch (Throwable $e) {
        $ipAuthorized = false;
    }
}

$authTables = auth_tables($config);
$authReady = $pdo instanceof PDO && auth_tables_exist($pdo, $authTables);
$authUserCount = 0;
$authAdminDeviceCount = 0;
$adminDevice = null;
$adminCookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/Web/admin/index.php')), '/') . '/';
if ($authReady) {
    try {
        $authUserCount = auth_count_users($pdo, $authTables);
        $authAdminDeviceCount = auth_count_admin_devices($pdo, $authTables);
    } catch (Throwable $e) {
        $authReady = false;
    }
    $adminToken = $_COOKIE[AUTH_ADMIN_COOKIE] ?? null;
    $adminToken = is_string($adminToken) ? $adminToken : null;
    $device = $authReady ? auth_device($pdo, $authTables, 'AdminTokenHash', $adminToken) : null;
    if ($device !== null && $device['Admin']) {
        $adminDevice = $device;
        if (auth_touch($pdo, $authTables, $device, AUTH_ADMIN_COOKIE, (string)$adminToken, $adminCookiePath)) {
            // Forlæng også enhedens nøgle til projekterne.
            $projectToken = $_COOKIE[AUTH_COOKIE] ?? null;
            if (is_string($projectToken) && (auth_device($pdo, $authTables, 'TokenHash', $projectToken)['EnhedID'] ?? null) === $device['EnhedID']) {
                auth_set_cookie(AUTH_COOKIE, $projectToken, '/');
            }
        }
    }
}
$authByIp = $adminDevice === null && $ipAuthorized && (!$authReady || $authAdminDeviceCount === 0);
$isAuthorized = $adminDevice !== null || $authByIp;
$tilmeldUrl = $adminCookiePath . 'tilmeld.php';

/* ------------------------------------------------------------------ */
/* Deploy-tabellen                                                     */
/* ------------------------------------------------------------------ */

$deployAvailable = false;
$deployRows = [];
$deployError = '';

/* Kolonner til tabelprefixer (tilføjes med ALTER TABLE, se $prefixAlterSql). */
$prefixColumns = ['PrefixTest', 'PrefixProd', 'PrefixClaude'];
$prefixColumnsMissing = false;
$prefixAlterSql = 'ALTER TABLE ' . quote_identifier($deployTableName) . "\n"
    . "  ADD COLUMN `PrefixTest`   VARCHAR(64) NOT NULL DEFAULT '' AFTER `EkskluderFoldere`,\n"
    . "  ADD COLUMN `PrefixProd`   VARCHAR(64) NOT NULL DEFAULT '' AFTER `PrefixTest`,\n"
    . "  ADD COLUMN `PrefixClaude` VARCHAR(64) NOT NULL DEFAULT '' AFTER `PrefixProd`;";

$loadDeployRows = static function (bool $withPrefixes) use (&$pdo, $deployTableName, $prefixColumns): array {
    $columns = 'ID, Beskrivelse, Projektnavn, EkskluderFiler, EkskluderFoldere'
        . ($withPrefixes ? ', ' . implode(', ', $prefixColumns) : '');
    $stmt = $pdo->query(
        "SELECT {$columns} FROM " . quote_identifier($deployTableName) . ' ORDER BY Projektnavn'
    );
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $row['ID'] = (int)$row['ID'];
        $row['Projektnavn'] = trim((string)$row['Projektnavn']);
        foreach ($prefixColumns as $column) {
            $row[$column] = trim((string)($row[$column] ?? ''));
        }
        $rows[$row['ID']] = $row;
    }
    return $rows;
};

if ($isAuthorized) {
    try {
        $deployRows = $loadDeployRows(true);
        $deployAvailable = true;
    } catch (Throwable $e) {
        // Måske mangler prefix-kolonnerne endnu: prøv uden dem.
        try {
            $deployRows = $loadDeployRows(false);
            $deployAvailable = true;
            $prefixColumnsMissing = true;
        } catch (Throwable $e2) {
            $deployError = 'Deploy-tabellen "' . $deployTableName . '" kunne ikke læses.';
        }
    }
}

/*
 * Tabeller i projektets config.php (Web = test, Prod = produktion).
 * Sikkerhedskopier af ændrede config-filer gemmes som .php i admin/config-backup.
 */
$configBackupDir = __DIR__ . DIRECTORY_SEPARATOR . 'config-backup';

/** Stier til projektets config.php i test og prod (null hvis projektmappen mangler). */
$projectConfigFiles = static function (string $project) use ($webRoot, $prodRoot): array {
    $web = deploy_project_dir($webRoot, $project);
    $prod = deploy_project_dir($prodRoot, $project);
    return [
        'test' => $web === null ? null : $web . DIRECTORY_SEPARATOR . 'config.php',
        'prod' => $prod === null ? null : $prod . DIRECTORY_SEPARATOR . 'config.php',
    ];
};

/** Navnet på testkopien af en produktionstabel. */
$testCopyName = static function (array $row, string $prodTable): string {
    $rest = $row['PrefixProd'] !== '' && str_starts_with($prodTable, $row['PrefixProd'])
        ? substr($prodTable, strlen($row['PrefixProd']))
        : $prodTable;
    return $row['PrefixTest'] . $rest;
};

/**
 * Plan for at tilføje en tabel til prod (og test) i projektets config.php.
 * $mode: 'same' = test peger på samme tabel, 'copy' = test peger på en testkopi.
 */
$buildConfigTablePlan = static function (array $row, string $synonym, string $table, string $mode, array $dbTables, string $scope = 'both') use ($projectConfigFiles, $testCopyName): array {
    // $scope: 'both' = ny tabel i prod og test, 'test' = synonym der står i prod, men mangler i test.
    $scope = $scope === 'test' ? 'test' : 'both';
    $plan = ['error' => '', 'synonym' => $synonym, 'table' => $table, 'mode' => $mode, 'scope' => $scope,
             'testTable' => '', 'copyExists' => false, 'sql' => [], 'files' => []];
    if (!cfg_valid_name($synonym)) {
        $plan['error'] = 'Ugyldigt synonym. Brug bogstaver, tal og _ (må ikke starte med et tal).';
        return $plan;
    }
    if (!in_array($table, $dbTables, true)) {
        $plan['error'] = "Tabellen {$table} findes ikke i databasen.";
        return $plan;
    }
    $files = $projectConfigFiles($row['Projektnavn']);
    foreach (['prod' => 'Prod', 'test' => 'Web'] as $env => $label) {
        if ($files[$env] === null || !is_file($files[$env])) {
            $plan['error'] = "Projektet har ingen config.php i {$label}.";
            return $plan;
        }
        $current = cfg_read_tables($files[$env]);
        if ($current['error'] !== '') {
            $plan['error'] = "{$label}/config.php: " . $current['error'];
            return $plan;
        }
        if ($scope === 'test' && $env === 'prod') {
            if (($current['entries'][$synonym] ?? null) !== $table) {
                $plan['error'] = "Synonymet {$synonym} peger ikke længere på {$table} i Prod/config.php.";
                return $plan;
            }
            continue;
        }
        if (array_key_exists($synonym, $current['entries'])) {
            $plan['error'] = "Synonymet {$synonym} findes allerede i {$label}/config.php.";
            return $plan;
        }
    }
    if ($mode === 'copy') {
        if ($row['PrefixTest'] === '') {
            $plan['error'] = 'Projektet har intet testprefix, så der kan ikke laves en testkopi.';
            return $plan;
        }
        $plan['testTable'] = $testCopyName($row, $table);
        if (!cfg_valid_name($plan['testTable']) || $plan['testTable'] === $table) {
            $plan['error'] = "Testkopiens navn {$plan['testTable']} er ugyldigt.";
            return $plan;
        }
        $plan['copyExists'] = in_array($plan['testTable'], $dbTables, true);
        if (!$plan['copyExists']) {
            $t = sql_quote_ident($plan['testTable']);
            $p = sql_quote_ident($table);
            $plan['sql'] = ["CREATE TABLE {$t} LIKE {$p}", "INSERT INTO {$t} SELECT * FROM {$p}"];
        }
    } else {
        $plan['mode'] = 'same';
        $plan['testTable'] = $table;
    }
    $plan['files'] = [
        'prod' => ['path' => $files['prod'], 'label' => "Prod/{$row['Projektnavn']}/config.php", 'line' => "'{$synonym}' => '{$table}',"],
        'test' => ['path' => $files['test'], 'label' => "Web/{$row['Projektnavn']}/config.php", 'line' => "'{$synonym}' => '{$plan['testTable']}',"],
    ];
    if ($scope === 'test') {
        unset($plan['files']['prod']);
    }
    $plan['fingerprint'] = hash('sha256', json_encode([$scope, $synonym, $table, $plan['mode'], $plan['testTable'], $plan['sql']]));
    return $plan;
};
$cfgPlan = null;
$cfgInput = ['synonym' => '', 'table' => '', 'mode' => 'same'];

/* Tilstand for SQL-værktøjerne (udfyldes ved "Vis SQL til produktion"). */
$dbRowId = isset($_GET['db']) ? (int)$_GET['db'] : 0;
$sqlInput = '';
$sqlPreview = null;

/* Projekter der findes i både Web og Prod, men ikke er registreret endnu. */
$registeredNames = array_map(static fn(array $r): string => $r['Projektnavn'], $deployRows);
$prodDirs = array_values(array_filter(deploy_list_dirs($prodRoot), $isVisibleSite));

/* Alle sites: mapper i Web og/eller Prod. */
$allSites = array_values(array_unique(array_merge($websites, $prodDirs)));
natcasesort($allSites);
$allSites = array_values($allSites);
$suggestions = array_values(array_filter(
    array_intersect($websites, $prodDirs),
    static fn(string $d): bool => !in_array($d, $registeredNames, true)
));

/* ------------------------------------------------------------------ */
/* Projekter: siden er bygget op om ét valgt projekt (?p=navn&t=opgave) */
/* ------------------------------------------------------------------ */

$projectNames = $allSites;
foreach ($registeredNames as $registeredName) {
    if (!in_array($registeredName, $projectNames, true)) {
        $projectNames[] = $registeredName;
    }
}
natcasesort($projectNames);
$projectNames = array_values($projectNames);

$rowByName = static function (string $name) use (&$deployRows): ?array {
    foreach ($deployRows as $r) {
        if ($r['Projektnavn'] === $name) {
            return $r;
        }
    }
    return null;
};
$projectTabs = [
    'oversigt'      => 'Oversigt',
    'deploy'        => 'Deploy',
    'config'        => 'config.php',
    'db'            => 'Database',
    'claude'        => 'Tabeller til Claude',
    'adgang'        => 'Adgang',
    'dashboard'     => 'Dashboard',
    'indstillinger' => 'Indstillinger',
];
/** Query til et projekts opgave (bruges i links og redirects). */
$pq = static fn(string $name, string $tab = 'oversigt'): array => $tab === 'oversigt' ? ['p' => $name] : ['p' => $name, 't' => $tab];

$projectName = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
$projectTab = is_string($_GET['t'] ?? null) && isset($projectTabs[$_GET['t']]) ? $_GET['t'] : 'oversigt';
// Gamle adresser (?db=ID og ?edit=ID) virker stadig.
foreach (['db' => 'db', 'edit' => 'deploy'] as $legacyParam => $legacyTab) {
    if (isset($_GET[$legacyParam], $deployRows[(int)$_GET[$legacyParam]])) {
        $projectName = $deployRows[(int)$_GET[$legacyParam]]['Projektnavn'];
        $projectTab = $legacyTab;
    }
}
if (!$isAuthorized || !in_array($projectName, $projectNames, true)) {
    $projectName = '';
}
$projectRow = $projectName !== '' ? $rowByName($projectName) : null;

/* ------------------------------------------------------------------ */
/* config.php: test og prod side om side                               */
/* ------------------------------------------------------------------ */

$cfgEnvLabels = ['test' => 'Web', 'prod' => 'Prod'];

/** Læser projektets config.php i test og prod som definitioner. */
$readProjectConfigs = static function (string $name) use ($projectConfigFiles, $cfgEnvLabels): array {
    $files = $projectConfigFiles($name);
    $out = [];
    foreach ($cfgEnvLabels as $env => $label) {
        $state = ['path' => $files[$env], 'label' => "{$label}/{$name}/config.php", 'exists' => false, 'error' => '', 'code' => '', 'tree' => null];
        if ($files[$env] !== null && is_file($files[$env])) {
            $state['exists'] = true;
            $code = @file_get_contents($files[$env]);
            if ($code === false) {
                $state['error'] = 'Filen kunne ikke læses.';
            } else {
                $state['code'] = $code;
                $state['tree'] = cfg_parse_tree($code);
                $state['error'] = $state['tree']['error'];
            }
        }
        $out[$env] = $state;
    }
    return $out;
};

/** Om en tabeldefinition i test følger prefix-reglen (testkopien af prods tabel). */
/**
 * Om testværdien er prodværdien med testprefixet i stedet for prodprefixet (fx hnp_log / hnp_test_log).
 * For tabeller gælder testkopi-navnet (også når prod-tabellen ikke har prefix).
 */
$isPrefixRule = static function (array $path, ?array $testLeaf, ?array $prodLeaf, ?array $row) use ($testCopyName): bool {
    if ($row === null || $row['PrefixTest'] === '' || $testLeaf === null || $prodLeaf === null
        || !is_string($testLeaf['value']) || !is_string($prodLeaf['value']) || $testLeaf['value'] === $prodLeaf['value']) {
        return false;
    }
    [$test, $prod] = [$testLeaf['value'], $prodLeaf['value']];
    if (count($path) === 2 && $path[0] === 'tables') {
        return $test === $testCopyName($row, $prod);
    }
    return $row['PrefixProd'] !== '' && str_starts_with($prod, $row['PrefixProd'])
        && $test === $row['PrefixTest'] . substr($prod, strlen($row['PrefixProd']));
};

/**
 * Plan for én ændring i config.php (kopiér, ret, slet eller tilføj).
 * Intet gemmes her; resultatet vises og gemmes først ved cfgedit_apply med samme fingerprint.
 */
$buildConfigEdit = static function (string $name, array $in) use ($readProjectConfigs, $rowByName, $testCopyName, $cfgEnvLabels, &$pdo): array {
    $str = static fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
    $op = $str('op');
    $edit = ['error' => '', 'title' => '', 'notes' => [], 'files' => [], 'fingerprint' => '',
             'params' => ['op' => $op], 'secret' => false, 'prefixChoice' => null];
    $configs = $readProjectConfigs($name);
    $row = $rowByName($name);
    $targets = []; // env => liste af ['set', path, src] | ['delete', path]

    try {
        $path = null;
        if (in_array($op, ['copy', 'edit', 'delete'], true)) {
            $path = cfg_path_from_json($str('path'));
            if ($path === null) {
                throw new ConfigEditException('Ugyldig definition.');
            }
            $edit['params']['path'] = cfg_path_key($path);
        }
        $readEnv = static function (string $env) use ($configs, $cfgEnvLabels): array {
            $c = $configs[$env];
            if (!$c['exists']) {
                throw new ConfigEditException("{$c['label']} findes ikke.");
            }
            if ($c['error'] !== '') {
                throw new ConfigEditException("{$c['label']}: {$c['error']}");
            }
            return $c;
        };
        $valueFromForm = static function (array $path) use ($str, &$edit): string {
            $type = $str('type');
            $value = str_replace("\r\n", "\n", $str('vaerdi'));
            $edit['params']['type'] = $type;
            $edit['params']['vaerdi'] = $value;
            if (cfg_is_secret_path($path) && $type === 'tekst' && $value === '') {
                throw new ConfigEditException('Skriv den nye værdi.');
            }
            return cfg_value_source($type, $value);
        };
        /*
         * Værdien der skal kopieres fra $from. Starter den med miljøets prefix, foreslås det at
         * skifte til det andet miljøs prefix ($choiceInput: skift, behold eller tom = forslag).
         */
        $copyValue = static function (array $path, string $from, string $choiceInput) use ($readEnv, $row, &$pdo): array {
            $source = $readEnv($from);
            $leaf = $source['tree']['leaves'][cfg_path_key($path)] ?? null;
            if ($leaf === null) {
                throw new ConfigEditException(cfg_path_label($path) . " findes ikke i {$source['label']}.");
            }
            $out = ['src' => $leaf['src'], 'prefix' => null, 'notes' => []];
            if ($row === null || !is_string($leaf['value'])) {
                return $out;
            }
            $value = $leaf['value'];
            $fromPrefix = $from === 'prod' ? $row['PrefixProd'] : $row['PrefixTest'];
            $toPrefix = $from === 'prod' ? $row['PrefixTest'] : $row['PrefixProd'];
            $hasPrefix = $fromPrefix !== '' && $toPrefix !== '' && str_starts_with($value, $fromPrefix)
                // fx hnp_test_x i prod, når prod-prefixet er hnp_: har allerede testprefixet
                && !(strlen($toPrefix) > strlen($fromPrefix) && str_starts_with($value, $toPrefix));
            if (!$hasPrefix) {
                return $out;
            }
            $switched = $toPrefix . substr($value, strlen($fromPrefix));
            $isTable = count($path) === 2 && $path[0] === 'tables';
            $dbTablesNow = $isTable && $pdo instanceof PDO ? sql_base_tables($pdo) : [];
            $choice = $choiceInput;
            if (!in_array($choice, ['skift', 'behold'], true)) {
                // Forslag: skift – for tabeller dog ikke, hvis kun tabellen med det gamle prefix findes.
                $choice = $isTable && !in_array($switched, $dbTablesNow, true) && in_array($value, $dbTablesNow, true) ? 'behold' : 'skift';
            }
            $out['prefix'] = ['choice' => $choice, 'from' => $fromPrefix, 'to' => $toPrefix, 'original' => $value, 'switched' => $switched];
            $final = $choice === 'skift' ? $switched : $value;
            if ($choice === 'skift') {
                $out['src'] = cfg_string_source($switched);
            }
            if ($isTable && !in_array($final, $dbTablesNow, true)) {
                $out['notes'][] = "Bemærk: tabellen {$final} findes ikke i databasen.";
            }
            return $out;
        };

        switch ($op) {
            case 'copy':
                $from = $str('fra') === 'test' ? 'test' : 'prod';
                $to = $from === 'test' ? 'prod' : 'test';
                $edit['params']['fra'] = $from;
                $copied = $copyValue($path, $from, $str('prefix'));
                if ($copied['prefix'] !== null) {
                    $edit['params']['prefix'] = $copied['prefix']['choice'];
                    $edit['prefixChoice'] = $copied['prefix'];
                }
                array_push($edit['notes'], ...$copied['notes']);
                $targets[$to][] = ['set', $path, $copied['src']];
                $edit['title'] = 'Kopiér ' . cfg_path_label($path) . " fra {$cfgEnvLabels[$from]} til {$cfgEnvLabels[$to]}.";
                break;

            case 'copymany':
                $from = $str('fra') === 'test' ? 'test' : 'prod';
                $to = $from === 'test' ? 'prod' : 'test';
                $prefixChoice = $str('prefix') === 'behold' ? 'behold' : 'skift';
                $paths = [];
                foreach (array_filter((array)($in['paths'] ?? []), 'is_string') as $json) {
                    $one = cfg_path_from_json($json);
                    if ($one !== null) {
                        $paths[cfg_path_key($one)] = $one;
                    }
                }
                if (!$paths) {
                    throw new ConfigEditException('Vælg mindst én linje.');
                }
                if (count($paths) > 200) {
                    throw new ConfigEditException('Vælg højst 200 linjer ad gangen.');
                }
                $edit['params'] += ['fra' => $from, 'prefix' => $prefixChoice, 'paths' => array_keys($paths)];
                $sourceLabel = $readEnv($from)['label'];
                $targetTree = $readEnv($to)['tree'];
                $included = [];
                $skipped = [];
                foreach ($paths as $key => $one) {
                    if (!isset($configs[$from]['tree']['leaves'][$key])) {
                        $skipped[] = cfg_path_label($one) . " (findes ikke i {$sourceLabel})";
                        continue;
                    }
                    $copied = $copyValue($one, $from, $prefixChoice);
                    $existing = $targetTree['leaves'][$key] ?? null;
                    if ($existing !== null && trim($existing['src']) === trim($copied['src'])) {
                        $skipped[] = cfg_path_label($one) . ' (har allerede værdien)';
                        continue;
                    }
                    if ($copied['prefix'] !== null && $prefixChoice === 'skift' && !cfg_is_secret_path($one)) {
                        $copied['notes'][] = cfg_path_label($one) . ": {$copied['prefix']['original']} → {$copied['prefix']['switched']}";
                    }
                    array_push($edit['notes'], ...$copied['notes']);
                    $targets[$to][] = ['set', $one, $copied['src']];
                    $included[] = cfg_path_label($one);
                    if (cfg_is_secret_path($one)) {
                        $edit['secret'] = true;
                    }
                }
                if (!$included) {
                    throw new ConfigEditException('Der er intet at overføre: ' . implode(', ', $skipped) . '.');
                }
                if ($skipped) {
                    $edit['notes'][] = 'Springes over: ' . implode(', ', $skipped) . '.';
                }
                $edit['title'] = 'Overfør ' . count($included) . ' ' . (count($included) === 1 ? 'linje' : 'linjer')
                    . " fra {$cfgEnvLabels[$from]} til {$cfgEnvLabels[$to]}: " . implode(', ', $included) . '.';
                break;

            case 'edit':
                $env = $str('miljo') === 'prod' ? 'prod' : 'test';
                $edit['params']['miljo'] = $env;
                $c = $readEnv($env);
                if (!isset($c['tree']['leaves'][cfg_path_key($path)])) {
                    throw new ConfigEditException(cfg_path_label($path) . " findes ikke i {$c['label']}.");
                }
                $targets[$env][] = ['set', $path, $valueFromForm($path)];
                $edit['title'] = 'Ret ' . cfg_path_label($path) . " i {$cfgEnvLabels[$env]}.";
                break;

            case 'delete':
                $envs = array_values(array_intersect(['test', 'prod'], array_filter((array)($in['miljoer'] ?? []), 'is_string')));
                if (!$envs) {
                    $envs = [$str('miljo') === 'prod' ? 'prod' : 'test'];
                }
                $edit['params']['miljoer'] = $envs;
                foreach ($envs as $env) {
                    $targets[$env][] = ['delete', $path];
                }
                $edit['title'] = 'Slet ' . cfg_path_label($path) . ' i ' . implode(' og ', array_map(static fn($e) => $cfgEnvLabels[$e], $envs)) . '.';
                break;

            case 'add':
                $path = cfg_path_from_text($str('sti'));
                $edit['params']['sti'] = $str('sti');
                if ($path === null) {
                    throw new ConfigEditException('Ugyldig nøgle. Skriv fx mail.emne – brug bogstaver, tal, _ og -, og punktum mellem niveauerne.');
                }
                $envs = array_values(array_intersect(['test', 'prod'], array_filter((array)($in['miljoer'] ?? []), 'is_string')));
                if (!$envs) {
                    throw new ConfigEditException('Vælg test, prod eller begge.');
                }
                $edit['params']['miljoer'] = $envs;
                $src = $valueFromForm($path);
                foreach ($envs as $env) {
                    $c = $readEnv($env);
                    if (isset($c['tree']['leaves'][cfg_path_key($path)])) {
                        throw new ConfigEditException(cfg_path_label($path) . " findes allerede i {$c['label']}. Brug Ret i stedet.");
                    }
                    $targets[$env][] = ['set', $path, $src];
                }
                $edit['title'] = 'Tilføj ' . cfg_path_label($path) . ' i ' . implode(' og ', array_map(static fn($e) => $cfgEnvLabels[$e], $envs)) . '.';
                break;

            default:
                throw new ConfigEditException('Ukendt ændring.');
        }

        $edit['secret'] = $edit['secret'] || ($path !== null && cfg_is_secret_path($path));
        foreach ($targets as $env => $ops) {
            $c = $readEnv($env);
            $new = $c['code'];
            foreach ($ops as $target) {
                $new = $target[0] === 'set' ? cfg_tree_set($new, $target[1], $target[2]) : cfg_tree_delete($new, $target[1]);
            }
            if ($new === $c['code']) {
                throw new ConfigEditException("{$c['label']} har allerede denne værdi.");
            }
            $trees = [$c['tree'], cfg_parse_tree($new)];
            $diff = array_map(static fn(array $l): array => [$l[0], $l[1], cfg_mask_secrets($l[2], $trees)], cfg_line_diff($c['code'], $new));
            $edit['files'][$env] = ['path' => $c['path'], 'label' => $c['label'], 'old' => $c['code'], 'new' => $new, 'diff' => $diff];
        }
    } catch (ConfigEditException $e) {
        $edit['error'] = $e->getMessage();
        $edit['files'] = [];
        return $edit;
    } catch (Throwable $e) {
        $edit['error'] = 'Ændringen kunne ikke laves: ' . $e->getMessage();
        $edit['files'] = [];
        return $edit;
    }
    $edit['fingerprint'] = hash('sha256', json_encode([$name, $edit['params'],
        array_map(static fn(array $f): array => [sha1($f['old']), sha1($f['new'])], $edit['files'])]));
    return $edit;
};
$cfgEdit = null;

/* ------------------------------------------------------------------ */
/* POST-handlinger (kræver IP-adgang og gyldig CSRF-token)             */
/* ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ */
/* Pladsforbrug                                                        */
/* ------------------------------------------------------------------ */

/** Beregner pladsforbruget (mapper og database) og gemmer det. Kun læsning, bortset fra cache-filen. */
$pladsScan = static function () use ($config, $authTables, $webRoot, $prodRoot, $allSites, $deployRows, $prefixColumnsMissing, $readProjectConfigs, &$pdo): array {
    @set_time_limit(120);
    $started = microtime(true);
    $state = ['deadline' => $started + PLADS_TIME_BUDGET, 'partial' => false, 'unreadable' => 0];

    $web = (string)realpath($webRoot);
    $prod = (string)realpath($prodRoot);
    $public = $web !== '' ? dirname($web) : '';
    $home = $public !== '' ? dirname($public) : '';
    // Hjemmemappen kan være utilgængelig (open_basedir); så startes der i public_html.
    $root = ($home !== '' && @opendir($home) !== false) ? $home : $public;
    $rootLabel = $root === $home ? 'Hjemmemappe' : basename($public);
    $expand = array_values(array_filter([$home, $public, $web, $prod], static fn($p) => $p !== ''));
    $tree = $root !== '' ? plads_tree($root, $rootLabel, $expand, $state) : null;

    // Find projekternes mapper i træet.
    $findChild = static function (?array $node, string $name): ?array {
        foreach ($node['born'] ?? [] as $child) {
            if ($child['navn'] === $name) {
                return $child;
            }
        }
        return null;
    };
    $publicNode = $root === $home ? $findChild($tree, basename($public)) : $tree;
    $webNode = $findChild($publicNode, basename($web));
    $prodNode = $findChild($publicNode, basename($prod));

    $projects = [];
    foreach ($allSites as $name) {
        $w = $findChild($webNode, $name);
        $p = $findChild($prodNode, $name);
        $projects[$name] = [
            'web' => $w['bytes'] ?? null, 'web_filer' => $w['filer'] ?? 0, 'web_tilsyn' => $w['tilsyn'] ?? 0,
            'prod' => $p['bytes'] ?? null, 'prod_filer' => $p['filer'] ?? 0, 'prod_tilsyn' => $p['tilsyn'] ?? 0,
            'db' => 0, 'db_tabeller' => 0,
        ];
    }

    // Database: tabeller fordelt på projekter (config.php's tabeller, ellers prefix).
    $db = ['bytes' => 0, 'data' => 0, 'indeks' => 0, 'fri' => 0, 'motorer' => [], 'tabeller' => [], 'fejl' => ''];
    if ($pdo instanceof PDO) {
        try {
            $tables = plads_db_tables($pdo);
            $owners = [];
            foreach ($allSites as $name) {
                $names = [];
                foreach ($readProjectConfigs($name) as $cfg) {
                    foreach ($cfg['tree']['leaves'] ?? [] as $leaf) {
                        if (($leaf['path'][0] ?? '') === 'tables' && count($leaf['path']) === 2 && is_string($leaf['value'])) {
                            $names[] = $leaf['value'];
                        }
                    }
                }
                $row = null;
                foreach ($deployRows as $r) {
                    if (strcasecmp((string)$r['Projektnavn'], $name) === 0) {
                        $row = $r;
                    }
                }
                $prefixes = $row !== null && !$prefixColumnsMissing ? [(string)($row['PrefixTest'] ?? ''), (string)($row['PrefixProd'] ?? '')] : [];
                $owners[$name] = ['tabeller' => $names, 'prefixer' => $prefixes];
            }
            $assigned = plads_assign_tables($tables, $owners);
            // Admin-sidens egne tabeller (Deploy, IP-tabel og brugertabellerne).
            $adminTables = array_map('strtolower', array_merge(
                array_values(array_filter((array)($config['tables'] ?? []), 'is_string')),
                array_values($authTables)
            ));
            foreach ($tables as $tname => $info) {
                $owner = $assigned[$tname] ?? '';
                if ($owner === '' && in_array(strtolower((string)$tname), $adminTables, true)) {
                    $owner = '(admin)';
                }
                $db['bytes'] += $info['bytes'];
                $db['data'] += $info['data'];
                $db['indeks'] += $info['indeks'];
                $db['fri'] += $info['fri'];
                $db['motorer'][$info['motor']] = ($db['motorer'][$info['motor']] ?? 0) + 1;
                $db['tabeller'][] = ['navn' => $tname, 'bytes' => $info['bytes'], 'fri' => $info['fri'], 'raekker' => $info['raekker'], 'projekt' => $owner];
                if ($owner !== '' && isset($projects[$owner])) {
                    $projects[$owner]['db'] += $info['bytes'];
                    $projects[$owner]['db_tabeller']++;
                }
            }
            usort($db['tabeller'], static fn(array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        } catch (Throwable $e) {
            $db['fejl'] = 'Databasens størrelse kunne ikke læses.';
        }
    }

    return [
        'version'    => PLADS_VERSION,
        'tid'        => time(),
        'varighed'   => round(microtime(true) - $started, 1),
        'delvis'     => $state['partial'],
        'ulaeselige' => $state['unreadable'],
        'rod'        => $rootLabel,
        'hjemme'     => $root === $home,
        'web_navn'   => basename($web),
        'prod_navn'  => basename($prod),
        'public_navn'=> basename($public),
        'trae'       => $tree,
        'projekter'  => $projects,
        'db'         => $db,
    ];
};

$action = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($action) && $action !== '') {
    if (!$isAuthorized) {
        http_response_code(403);
        exit('Adgang nægtet.');
    }
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrfToken, $_POST['csrf'])) {
        redirect_with_flash($selfUrl, 'error', 'Formularen er udløbet. Prøv igen.');
    }

    $id = (int)($_POST['id'] ?? 0);
    $row = $deployRows[$id] ?? null;
    $table = quote_identifier($deployTableName);

    if (str_starts_with($action, 'deploy_') && !$deployAvailable) {
        redirect_with_flash($selfUrl, 'error', $deployError ?: 'Deploy-tabellen er ikke tilgængelig.');
    }

    try {
        switch ($action) {
            case 'deploy_add':
                $name = is_string($_POST['projektnavn'] ?? null) ? $_POST['projektnavn'] : '';
                $description = is_string($_POST['beskrivelse'] ?? null) ? trim($_POST['beskrivelse']) : '';
                if (!in_array($name, $suggestions, true)) {
                    redirect_with_flash($selfUrl, 'error', 'Projektet findes ikke i både Web og Prod, eller er allerede registreret.');
                }
                $stmt = $pdo->prepare(
                    "INSERT INTO {$table} (Beskrivelse, Projektnavn, EkskluderFiler, EkskluderFoldere)
                     VALUES (:b, :p, :f, :d)"
                );
                $stmt->execute([
                    ':b' => $description,
                    ':p' => $name,
                    ':f' => deploy_format_list(DEPLOY_FORCED_FILES),
                    ':d' => '',
                ]);
                redirect_with_flash($selfUrl, 'ok', "Projektet {$name} er registreret til deploy.", $pq($name));

            case 'deploy_remove':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $pdo->prepare("DELETE FROM {$table} WHERE ID = :id")->execute([':id' => $id]);
                redirect_with_flash($selfUrl, 'ok', "Projektet {$row['Projektnavn']} er fjernet fra deploy-listen. Ingen filer er slettet.", $pq($row['Projektnavn'], 'indstillinger'));

            case 'deploy_save_description':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $description = is_string($_POST['beskrivelse'] ?? null) ? trim($_POST['beskrivelse']) : '';
                $pdo->prepare("UPDATE {$table} SET Beskrivelse = :b WHERE ID = :id")->execute([':b' => $description, ':id' => $id]);
                redirect_with_flash($selfUrl, 'ok', "Beskrivelsen for {$row['Projektnavn']} er gemt.", $pq($row['Projektnavn'], 'indstillinger'));

            case 'deploy_save_prefixes':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                if ($prefixColumnsMissing) {
                    redirect_with_flash($selfUrl, 'error', "Kolonnerne til prefixer mangler i Deploy-tabellen. Kør først:\n" . $prefixAlterSql, $pq($row['Projektnavn'], 'db'));
                }
                $values = [];
                foreach (['PrefixTest' => 'prefix_test', 'PrefixProd' => 'prefix_prod', 'PrefixClaude' => 'prefix_claude'] as $column => $field) {
                    $value = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
                    if (!sql_valid_prefix($value)) {
                        redirect_with_flash($selfUrl, 'error', "Ugyldigt prefix \"{$value}\". Brug kun bogstaver, tal og _ (max 64 tegn).", $pq($row['Projektnavn'], 'db'));
                    }
                    $values[$column] = $value;
                }
                if ($values['PrefixTest'] !== '' && $values['PrefixTest'] === $values['PrefixProd']) {
                    redirect_with_flash($selfUrl, 'error', 'Test- og produktionsprefix må ikke være ens.', $pq($row['Projektnavn'], 'db'));
                }
                $pdo->prepare("UPDATE {$table} SET PrefixTest = :t, PrefixProd = :p, PrefixClaude = :c WHERE ID = :id")
                    ->execute([':t' => $values['PrefixTest'], ':p' => $values['PrefixProd'], ':c' => $values['PrefixClaude'], ':id' => $id]);
                redirect_with_flash($selfUrl, 'ok', "Prefixer for {$row['Projektnavn']} er gemt.", $pq($row['Projektnavn'], 'db'));

            case 'deploy_sql_preview':
            case 'deploy_sql_execute':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $sqlInput = is_string($_POST['claude_sql'] ?? null) ? str_replace("\r\n", "\n", $_POST['claude_sql']) : '';
                $dbRowId = $id;
                if ($row['PrefixClaude'] === '' || $row['PrefixProd'] === '') {
                    redirect_with_flash($selfUrl, 'error', 'Udfyld både Claudes prefix og produktionsprefix for projektet først.', $pq($row['Projektnavn'], 'db'));
                }
                if (trim($sqlInput) === '') {
                    redirect_with_flash($selfUrl, 'error', 'Indsæt SQL-koden fra Claude.', $pq($row['Projektnavn'], 'db'));
                }
                $sqlPreview = sql_process($sqlInput, $row['PrefixClaude'], $row['PrefixProd']);
                $sqlPreview['fingerprint'] = sql_fingerprint($sqlPreview['statements']);
                if ($action === 'deploy_sql_preview') {
                    [$projectName, $projectRow, $projectTab] = [$row['Projektnavn'], $row, 'db'];
                    break; // Vis resultatet på siden – intet udføres.
                }

                if (!hash_equals($sqlPreview['fingerprint'], (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'SQL-koden eller prefixerne er ændret siden visningen. Intet er udført. Vis SQL igen.', $pq($row['Projektnavn'], 'db'));
                }
                @set_time_limit(600);
                $result = sql_execute($pdo, $sqlPreview['statements']);
                $total = count($sqlPreview['statements']);
                if ($result['error'] !== null) {
                    redirect_with_flash($selfUrl, 'error', "{$result['done']} af {$total} sætninger blev udført.\n{$result['error']}\nDe udførte sætninger er ikke rullet tilbage.", $pq($row['Projektnavn'], 'db'));
                }
                redirect_with_flash($selfUrl, 'ok', "Alle {$total} sætninger er udført på databasen for {$row['Projektnavn']}.", $pq($row['Projektnavn'], 'db'));

            case 'deploy_cfgtable_preview':
            case 'deploy_cfgtable_apply':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $dbRowId = $id;
                $cfgInput = [
                    'synonym' => is_string($_POST['cfg_synonym'] ?? null) ? trim($_POST['cfg_synonym']) : '',
                    'table'   => is_string($_POST['cfg_table'] ?? null) ? $_POST['cfg_table'] : '',
                    'mode'    => ($_POST['cfg_mode'] ?? '') === 'copy' ? 'copy' : 'same',
                ];
                $cfgScope = ($_POST['cfg_scope'] ?? '') === 'test' ? 'test' : 'both';
                $cfgPlan = $buildConfigTablePlan($row, $cfgInput['synonym'], $cfgInput['table'], $cfgInput['mode'], sql_base_tables($pdo), $cfgScope);
                if ($cfgScope === 'test') {
                    $cfgInput = ['synonym' => '', 'table' => '', 'mode' => 'same']; // formularen "Tilføj tabel til prod" røres ikke
                }
                if ($action === 'deploy_cfgtable_preview') {
                    [$projectName, $projectRow, $projectTab] = [$row['Projektnavn'], $row, 'config'];
                    break; // Vis planen på siden – intet ændres.
                }
                if ($cfgPlan['error'] !== '') {
                    redirect_with_flash($selfUrl, 'error', $cfgPlan['error'] . "\nIntet er ændret.", $pq($row['Projektnavn'], 'config'), 'config-tabeller');
                }
                if (!hash_equals($cfgPlan['fingerprint'], (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'Tabellerne eller filerne er ændret siden visningen. Intet er ændret. Vis ændringerne igen.', $pq($row['Projektnavn'], 'config'), 'config-tabeller');
                }

                $done = [];
                if ($cfgPlan['sql']) {
                    $result = sql_execute($pdo, $cfgPlan['sql']);
                    if ($result['error'] !== null) {
                        redirect_with_flash($selfUrl, 'error', "Testkopien kunne ikke laves. Config-filerne er ikke ændret.\n{$result['error']}", $pq($row['Projektnavn'], 'config'), 'config-tabeller');
                    }
                    $done[] = "Testkopien {$cfgPlan['testTable']} er oprettet med data fra {$cfgPlan['table']}.";
                }
                foreach (array_keys($cfgPlan['files']) as $env) {
                    $file = $cfgPlan['files'][$env];
                    try {
                        cfg_add_table_to_file($file['path'], $cfgPlan['synonym'], $env === 'prod' ? $cfgPlan['table'] : $cfgPlan['testTable'],
                            $configBackupDir, $row['Projektnavn'] . '-' . $env);
                        $done[] = "{$file['label']}: {$file['line']}";
                    } catch (Throwable $e) {
                        redirect_with_flash($selfUrl, 'error', implode("\n", $done) . ($done ? "\n" : '')
                            . "{$file['label']} kunne ikke ændres: " . $e->getMessage(), $pq($row['Projektnavn'], 'config'), 'config-tabeller');
                    }
                }
                redirect_with_flash($selfUrl, 'ok', "Tabellen er tilføjet som {$cfgPlan['synonym']}.\n" . implode("\n", $done), $pq($row['Projektnavn'], 'config'), 'config-tabeller');

            case 'cfgedit_preview':
            case 'cfgedit_apply':
                $name = is_string($_POST['projekt'] ?? null) ? $_POST['projekt'] : '';
                if (!in_array($name, $projectNames, true)) {
                    redirect_with_flash($selfUrl, 'error', 'Projektet findes ikke.');
                }
                $cfgEdit = $buildConfigEdit($name, $_POST);
                if ($action === 'cfgedit_preview') {
                    [$projectName, $projectRow, $projectTab] = [$name, $rowByName($name), 'config'];
                    break; // Vis ændringen på siden – intet gemmes.
                }
                if ($cfgEdit['error'] !== '') {
                    redirect_with_flash($selfUrl, 'error', $cfgEdit['error'] . "\nIntet er gemt.", $pq($name, 'config'), 'config-editor');
                }
                if (!hash_equals($cfgEdit['fingerprint'], (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'Config-filen er ændret siden visningen. Intet er gemt. Prøv igen.', $pq($name, 'config'), 'config-editor');
                }
                $done = [];
                foreach ($cfgEdit['files'] as $env => $file) {
                    try {
                        cfg_write_file($file['path'], $file['old'], $file['new'], $configBackupDir, $name . '-' . $env);
                        $done[] = $file['label'];
                    } catch (Throwable $e) {
                        redirect_with_flash($selfUrl, 'error', ($done ? 'Gemt: ' . implode(', ', $done) . "\n" : '')
                            . "{$file['label']} kunne ikke gemmes: " . $e->getMessage(), $pq($name, 'config'), 'config-editor');
                    }
                }
                redirect_with_flash($selfUrl, 'ok', $cfgEdit['title'] . "\nGemt i " . implode(' og ', $done) . '. Sikkerhedskopi i admin/config-backup.', $pq($name, 'config'), 'config-editor');

            case 'deploy_copy_prod_test':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $plan = sql_copy_plan(sql_base_tables($pdo), $row['PrefixProd'], $row['PrefixTest']);
                if ($plan['error'] !== '' || !$plan['pairs']) {
                    redirect_with_flash($selfUrl, 'error', $plan['error'] ?: 'Der er ingen produktionstabeller at kopiere.', $pq($row['Projektnavn'], 'db'));
                }
                if (!hash_equals(sql_fingerprint($plan['statements']), (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'Tabellerne eller prefixerne er ændret siden visningen. Intet er udført. Se planen igen.', $pq($row['Projektnavn'], 'db'));
                }
                @set_time_limit(0);
                $result = sql_execute($pdo, $plan['statements']);
                if ($result['error'] !== null) {
                    // Sørg for at fremmednøgletjek altid slås til igen.
                    try {
                        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    } catch (Throwable $ignored) {
                    }
                    redirect_with_flash($selfUrl, 'error', "Kopieringen stoppede. {$result['done']} af " . count($plan['statements']) . " sætninger blev udført.\n{$result['error']}", $pq($row['Projektnavn'], 'db'));
                }
                redirect_with_flash($selfUrl, 'ok', count($plan['pairs']) . " produktionstabeller er kopieret til test for {$row['Projektnavn']}.", $pq($row['Projektnavn'], 'db'));

            case 'deploy_save_excludes':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $files = array_filter((array)($_POST['files'] ?? []), 'is_string');
                $folders = array_filter((array)($_POST['folders'] ?? []), 'is_string');
                $folderList = deploy_parse_list(implode("\n", $folders));
                // Filer under en udeladt folder er allerede dækket af folderen.
                $fileList = array_filter(
                    deploy_excluded_files(implode("\n", $files)),
                    static fn(string $f): bool => in_array($f, DEPLOY_FORCED_FILES, true)
                        || !deploy_is_excluded($f, false, [], $folderList)
                );
                $pdo->prepare("UPDATE {$table} SET EkskluderFiler = :f, EkskluderFoldere = :d WHERE ID = :id")
                    ->execute([
                        ':f' => deploy_format_list($fileList),
                        ':d' => deploy_format_list($folderList),
                        ':id' => $id,
                    ]);
                redirect_with_flash($selfUrl, 'ok', "Udeladelser for {$row['Projektnavn']} er gemt.", $pq($row['Projektnavn'], 'deploy'), 'udelad');

            case 'ikon_godkend':
            case 'ikon_fjern':
                $ikonProjekt = is_string($_POST['projekt'] ?? null) ? $_POST['projekt'] : '';
                $ikonNavn = is_string($_POST['ikon'] ?? null) ? $_POST['ikon'] : '';
                $ikonWeb = deploy_project_dir($webRoot, $ikonProjekt);
                $ikonProd = deploy_project_dir($prodRoot, $ikonProjekt);
                if (!$isVisibleSite($ikonProjekt) || ($ikonWeb === null && $ikonProd === null) || !dashboard_ikon_navn_ok($ikonNavn)) {
                    redirect_with_flash($selfUrl, 'error', 'Ukendt projekt eller ikon.');
                }
                $ikonBack = $pq($ikonProjekt, 'dashboard');
                $ekstra = dashboard_ikoner_ekstra();
                if ($action === 'ikon_fjern') {
                    unset($ekstra[$ikonNavn]);
                    if (!dashboard_ikoner_ekstra_gem($ekstra)) {
                        redirect_with_flash($selfUrl, 'error', 'Kunne ikke gemme ikonsættet (kan admin-mappen skrives?).', $ikonBack, 'ikoner');
                    }
                    redirect_with_flash($selfUrl, 'ok', "Ikonet {$ikonNavn} er fjernet fra sættet.", $ikonBack, 'ikoner');
                }
                $forslag = dashboard_ikon_forslag(array_filter(['test' => $ikonWeb, 'prod' => $ikonProd]))[$ikonNavn] ?? null;
                if ($forslag === null) {
                    redirect_with_flash($selfUrl, 'error', "Projektet foreslår ikke længere {$ikonNavn}.", $ikonBack, 'ikoner');
                }
                if (isset(dashboard_ikoner_grund()[$ikonNavn])) {
                    redirect_with_flash($selfUrl, 'error', "Navnet {$ikonNavn} bruges allerede i grundsættet. Projektet skal vælge et andet navn.", $ikonBack, 'ikoner');
                }
                $ekstra[$ikonNavn] = [$forslag['beskrivelse'], $forslag['svg'], $ikonProjekt, time()];
                if (!dashboard_ikoner_ekstra_gem($ekstra)) {
                    redirect_with_flash($selfUrl, 'error', 'Kunne ikke gemme ikonsættet (kan admin-mappen skrives?).', $ikonBack, 'ikoner');
                }
                redirect_with_flash($selfUrl, 'ok', "Ikonet {$ikonNavn} er føjet til det fælles sæt.", $ikonBack, 'ikoner');

            case 'autodeploy_toggle':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $name = $row['Projektnavn'];
                $on = ($_POST['til'] ?? '') === '1';
                if (!autodeploy_lock()) {
                    redirect_with_flash($selfUrl, 'error', 'Kunne ikke låse admin-mappen.', $pq($name, 'deploy'), 'autoprod');
                }
                $autoState = autodeploy_state_read();
                if ($on) {
                    $autoState['til'][$name] = true;
                } else {
                    unset($autoState['til'][$name]);
                }
                autodeploy_state_write($autoState);
                if (autodeploy_enabled(autodeploy_state_read(), $name) !== $on) {
                    redirect_with_flash($selfUrl, 'error', 'Indstillingen kunne ikke gemmes (kan admin-mappen skrives?).', $pq($name, 'deploy'), 'autoprod');
                }
                redirect_with_flash($selfUrl, 'ok', "Automatisk deploy til Prod er slået " . ($on ? 'til' : 'fra') . " for {$name}.", $pq($name, 'deploy'), 'autoprod');

            case 'deploy_run':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $name = $row['Projektnavn'];
                $back = ($_POST['tilbage'] ?? '') === 'projekt' ? $pq($name, 'deploy') : [];
                $testDir = deploy_project_dir($webRoot, $name);
                $prodDir = deploy_project_dir($prodRoot, $name);
                if ($testDir === null || $prodDir === null) {
                    redirect_with_flash($selfUrl, 'error', "{$name} findes ikke i både Web og Prod.", $back);
                }
                @set_time_limit(300);
                $files = deploy_excluded_files($row['EkskluderFiler']);
                $folders = deploy_parse_list($row['EkskluderFoldere']);
                $changes = deploy_diff($testDir, $prodDir, $files, $folders);
                if (!$changes) {
                    redirect_with_flash($selfUrl, 'ok', "{$name}: ingen forskelle – intet at deploye.", $back);
                }
                $result = deploy_copy($testDir, $prodDir, $changes);
                if ($result['errors']) {
                    $shown = array_slice($result['errors'], 0, 10);
                    $more = count($result['errors']) - count($shown);
                    redirect_with_flash(
                        $selfUrl,
                        'error',
                        "{$name}: {$result['copied']} af " . count($changes) . " filer kopieret. Fejl:\n"
                        . implode("\n", $shown) . ($more > 0 ? "\n… og {$more} mere" : ''),
                        $back
                    );
                }
                redirect_with_flash($selfUrl, 'ok', "{$name} er deployet: {$result['copied']} filer kopieret til produktion.", $back);

            case 'project_create':
                $name = is_string($_POST['nyt_navn'] ?? null) ? trim($_POST['nyt_navn']) : '';
                $description = is_string($_POST['beskrivelse'] ?? null) ? trim($_POST['beskrivelse']) : '';
                if (!project_is_valid_new_name($name)) {
                    redirect_with_flash($selfUrl, 'error', 'Ugyldigt projektnavn. Brug kun bogstaver (a-z), tal, - og _ (max 64 tegn).');
                }
                if (!$isVisibleSite($name)) {
                    redirect_with_flash($selfUrl, 'error', "Navnet {$name} er reserveret og kan ikke bruges.");
                }
                $templateReal = realpath($templateDir);
                if ($templateReal === false || !is_dir($templateReal)) {
                    redirect_with_flash($selfUrl, 'error', 'Skabelonmappen findes ikke: ' . $templateDir);
                }
                $targets = [];
                foreach ($envRoots as $env) {
                    $rootReal = realpath($env['root']);
                    if ($rootReal === false || !is_dir($rootReal)) {
                        redirect_with_flash($selfUrl, 'error', "Mappen {$env['label']} findes ikke: {$env['root']}");
                    }
                    $existing = array_map('strtolower', deploy_list_dirs($rootReal));
                    $target = $rootReal . DIRECTORY_SEPARATOR . $name;
                    if (file_exists($target) || in_array(strtolower($name), $existing, true)) {
                        redirect_with_flash($selfUrl, 'error', "Der findes allerede et projekt med navnet {$name} i {$env['label']}.");
                    }
                    $targets[] = $target;
                }

                $wantGithub = !empty($_POST['github']);
                $githubPrivate = !empty($_POST['github_privat']);
                if ($wantGithub) {
                    if (!$githubConfigured) {
                        redirect_with_flash($selfUrl, 'error', "GitHub er ikke sat op i config.php ('github' => token, owner og template).");
                    }
                    try {
                        if (github_repo_exists($githubSettings, $name)) {
                            redirect_with_flash($selfUrl, 'error', "Der findes allerede et GitHub-repository {$githubSettings['owner']}/{$name}. Intet er oprettet.");
                        }
                    } catch (GithubException $e) {
                        redirect_with_flash($selfUrl, 'error', $e->getMessage() . "\nIntet er oprettet.");
                    }
                }

                @set_time_limit(300);
                try {
                    project_create_from_template($templateReal, $targets);
                } catch (Throwable $e) {
                    redirect_with_flash($selfUrl, 'error', 'Projektet kunne ikke oprettes: ' . $e->getMessage() . "\nIntet er oprettet.");
                }

                $message = "Projektet {$name} er oprettet i Web og Prod ud fra skabelonen.";
                if (!empty($_POST['registrer'])) {
                    if ($deployAvailable) {
                        $pdo->prepare(
                            "INSERT INTO {$table} (Beskrivelse, Projektnavn, EkskluderFiler, EkskluderFoldere)
                             VALUES (:b, :p, :f, :d)"
                        )->execute([
                            ':b' => $description,
                            ':p' => $name,
                            ':f' => deploy_format_list(DEPLOY_FORCED_FILES),
                            ':d' => '',
                        ]);
                        $message .= ' Det er også registreret til deploy.';
                    } else {
                        $message .= ' Det kunne ikke registreres til deploy, fordi Deploy-tabellen ikke kan læses.';
                    }
                }
                if ($wantGithub) {
                    try {
                        $result = github_create_project_repo($config, $name, $description, $githubPrivate);
                        $message .= "\n\nGitHub:\n– " . implode("\n– ", $result['steps'])
                            . "\nDet første deploy fra GitHub starter nu og lægger filerne i Web/{$name}.";
                    } catch (Throwable $e) {
                        redirect_with_flash($selfUrl, 'error', $message . "\n\nGitHub fejlede: " . $e->getMessage()
                            . "\nMapperne på webhotellet er oprettet. Ret fejlen og gør resten på GitHub i hånden, eller slet projektet og prøv igen.", $pq($name));
                    }
                }
                redirect_with_flash($selfUrl, 'ok', $message, $pq($name));

            case 'project_delete_request':
                $name = is_string($_POST['slet_navn'] ?? null) ? $_POST['slet_navn'] : '';
                $envs = array_values(array_intersect(array_keys($envRoots), array_filter((array)($_POST['miljoer'] ?? []), 'is_string')));
                if (!in_array($name, $allSites, true)) {
                    redirect_with_flash($selfUrl, 'error', 'Projektet findes ikke eller kan ikke slettes.');
                }
                $deleteGithub = !empty($_POST['slet_github']);
                if (!$envs && !$deleteGithub) {
                    redirect_with_flash($selfUrl, 'error', 'Vælg mindst én ting at slette (Web, Prod og/eller GitHub).');
                }
                if ($deleteGithub) {
                    if (!$githubConfigured) {
                        redirect_with_flash($selfUrl, 'error', 'GitHub er ikke sat op i config.php.');
                    }
                    if (!$isVisibleSite($name) || strcasecmp($name, $githubSettings['template']) === 0) {
                        redirect_with_flash($selfUrl, 'error', "{$name} er beskyttet og kan ikke slettes på GitHub.");
                    }
                    try {
                        if (!github_repo_exists($githubSettings, $name)) {
                            redirect_with_flash($selfUrl, 'error', "Der findes intet GitHub-repository {$githubSettings['owner']}/{$name}. Intet er slettet.");
                        }
                    } catch (GithubException $e) {
                        redirect_with_flash($selfUrl, 'error', $e->getMessage() . "\nIntet er slettet.");
                    }
                }
                foreach ($envs as $env) {
                    $dir = deploy_project_dir($envRoots[$env]['root'], $name);
                    if ($dir === null) {
                        redirect_with_flash($selfUrl, 'error', "{$name} findes ikke i {$envRoots[$env]['label']}.");
                    }
                    if (in_array(realpath($dir), $protectedDirs, true)) {
                        redirect_with_flash($selfUrl, 'error', "{$name} er beskyttet og kan ikke slettes.");
                    }
                }

                $mail = is_array($config['mail'] ?? null) ? $config['mail'] : [];
                if (empty($mail['aktiv']) || trim((string)($mail['til'] ?? '')) === '') {
                    redirect_with_flash($selfUrl, 'error', "Mail er ikke sat op i config.php ('mail' => 'aktiv' og 'til'). Sletning kræver en kode på mail.");
                }

                $code = sprintf('%04d', random_int(0, 9999));
                $labels = array_map(static fn(string $e): string => $envRoots[$e]['label'], $envs);
                if ($deleteGithub) {
                    $labels[] = "GitHub-repository {$githubSettings['owner']}/{$name}";
                }
                if (!project_send_code($mail, $name, $labels, $code, $visitorIp, $deleteCodeMinutes)) {
                    redirect_with_flash($selfUrl, 'error', 'Mailen med koden kunne ikke sendes. Intet er slettet.');
                }

                $_SESSION['delete_pending'] = [
                    'name'     => $name,
                    'envs'     => $envs,
                    'github'   => $deleteGithub,
                    'labels'   => $labels,
                    'hash'     => password_hash($code, PASSWORD_DEFAULT),
                    'expires'  => time() + $deleteCodeMinutes * 60,
                    'attempts' => 0,
                    'to'       => project_mask_emails((string)$mail['til']),
                ];
                redirect_with_flash($selfUrl, 'ok', 'En 4-cifret kode er sendt til ' . project_mask_emails((string)$mail['til']) . '. Indtast den for at bekræfte sletningen.', $pq($name, 'indstillinger'), 'slet');

            case 'project_delete_confirm':
                $pending = $_SESSION['delete_pending'] ?? null;
                if (!is_array($pending)) {
                    redirect_with_flash($selfUrl, 'error', 'Der er ingen sletning, der venter på bekræftelse.');
                }
                if (time() > (int)$pending['expires']) {
                    unset($_SESSION['delete_pending']);
                    redirect_with_flash($selfUrl, 'error', 'Koden er udløbet. Intet er slettet. Start forfra.');
                }
                $code = is_string($_POST['kode'] ?? null) ? trim($_POST['kode']) : '';
                if (!preg_match('/^\d{4}$/', $code) || !password_verify($code, (string)$pending['hash'])) {
                    $pending['attempts'] = (int)$pending['attempts'] + 1;
                    if ($pending['attempts'] >= $deleteMaxAttempts) {
                        unset($_SESSION['delete_pending']);
                        redirect_with_flash($selfUrl, 'error', 'For mange forkerte forsøg. Intet er slettet. Start forfra.');
                    }
                    $_SESSION['delete_pending'] = $pending;
                    $left = $deleteMaxAttempts - $pending['attempts'];
                    redirect_with_flash($selfUrl, 'error', "Forkert kode. Du har {$left} forsøg tilbage.", $pq((string)$pending['name'], 'indstillinger'), 'slet');
                }
                unset($_SESSION['delete_pending']);

                $name = (string)$pending['name'];
                @set_time_limit(300);
                $deleted = [];
                $errors = [];
                foreach ((array)$pending['envs'] as $env) {
                    if (!isset($envRoots[$env])) {
                        continue;
                    }
                    $label = $envRoots[$env]['label'];
                    $dir = deploy_project_dir($envRoots[$env]['root'], $name);
                    if ($dir === null) {
                        $errors[] = "{$label}: mappen findes ikke længere";
                        continue;
                    }
                    if (!$isVisibleSite($name) || in_array(realpath($dir), $protectedDirs, true)) {
                        $errors[] = "{$label}: mappen er beskyttet";
                        continue;
                    }
                    try {
                        project_delete_tree($dir);
                        $deleted[] = $label;
                    } catch (Throwable $e) {
                        $errors[] = "{$label}: " . $e->getMessage();
                    }
                }

                $foldersDeleted = (bool)$deleted;
                if (!empty($pending['github'])) {
                    if (!$isVisibleSite($name)) {
                        $errors[] = 'GitHub: repository\'et er beskyttet';
                    } else {
                        try {
                            github_delete_repo($config, $name);
                            $deleted[] = "GitHub ({$githubSettings['owner']}/{$name})";
                        } catch (Throwable $e) {
                            $errors[] = 'GitHub: ' . $e->getMessage();
                        }
                    }
                }

                $message = $deleted
                    ? "Projektet {$name} er slettet fra " . implode(' og ', $deleted) . '.'
                    : "Projektet {$name} blev ikke slettet.";
                if ($foldersDeleted && $deployAvailable) {
                    $pdo->prepare("DELETE FROM {$table} WHERE Projektnavn = :p")->execute([':p' => $name]);
                    $message .= ' Det er også fjernet fra deploy-listen.';
                }
                if ($errors) {
                    redirect_with_flash($selfUrl, 'error', $message . "\nFejl:\n" . implode("\n", $errors));
                }
                redirect_with_flash($selfUrl, 'ok', $message);

            case 'bruger_add':
            case 'bruger_save':
            case 'enhed_toggle':
            case 'enhed_delete':
            case 'enhed_rename':
            case 'adgang_add':
            case 'adgang_save':
            case 'adgang_remove':
                if (!$authReady) {
                    redirect_with_flash($selfUrl, 'error', 'Brugertabellerne findes ikke endnu.');
                }
                [$tb, $te, $ta] = [quote_identifier($authTables['bruger']), quote_identifier($authTables['enhed']), quote_identifier($authTables['adgang'])];
                $backProject = is_string($_POST['tilbage_projekt'] ?? null) && in_array($_POST['tilbage_projekt'], $projectNames, true) ? $_POST['tilbage_projekt'] : '';
                $back = $backProject !== '' ? [$pq($backProject, 'adgang'), 'adgang'] : [[], 'brugere'];
                $ownUserId = $adminDevice['BrugerID'] ?? 0;
                $ownDeviceId = $adminDevice['EnhedID'] ?? 0;
                $postId = (int)($_POST['id'] ?? 0);

                if ($action === 'bruger_add' || $action === 'bruger_save') {
                    $navn = trim((string)($_POST['navn'] ?? ''));
                    $email = strtolower(trim((string)($_POST['email'] ?? '')));
                    $isAdmin = !empty($_POST['admin']) ? 1 : 0;
                    $aktiv = $action === 'bruger_add' || !empty($_POST['aktiv']) ? 1 : 0;
                    if ($navn === '' || strlen($navn) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        redirect_with_flash($selfUrl, 'error', 'Skriv et navn og en gyldig mailadresse.', ...$back);
                    }
                    if ($action === 'bruger_save' && $postId === $ownUserId && (!$isAdmin || !$aktiv)) {
                        redirect_with_flash($selfUrl, 'error', 'Du kan ikke fjerne din egen admin-adgang eller deaktivere dig selv.', ...$back);
                    }
                    try {
                        if ($action === 'bruger_add') {
                            $pdo->prepare("INSERT INTO {$tb} (Navn, Email, Admin, Aktiv) VALUES (:n, :e, :a, 1)")
                                ->execute([':n' => $navn, ':e' => $email, ':a' => $isAdmin]);
                            redirect_with_flash($selfUrl, 'ok', "{$navn} er oprettet. Brugeren tilmelder selv sin enhed på {$tilmeldUrl} med mailadressen {$email}.", ...$back);
                        }
                        $pdo->prepare("UPDATE {$tb} SET Navn = :n, Email = :e, Admin = :a, Aktiv = :ak WHERE ID = :id")
                            ->execute([':n' => $navn, ':e' => $email, ':a' => $isAdmin, ':ak' => $aktiv, ':id' => $postId]);
                    } catch (PDOException $e) {
                        redirect_with_flash($selfUrl, 'error', 'Mailadressen bruges allerede af en anden bruger.', ...$back);
                    }
                    redirect_with_flash($selfUrl, 'ok', "{$navn} er gemt.", ...$back);
                }
                if ($action === 'enhed_rename') {
                    $navn = trim((string)($_POST['navn'] ?? ''));
                    if ($navn === '' || strlen($navn) > 100) {
                        redirect_with_flash($selfUrl, 'error', 'Skriv et navn til enheden (højst 100 tegn).', ...$back);
                    }
                    $pdo->prepare("UPDATE {$te} SET Navn = :n WHERE ID = :id")->execute([':n' => $navn, ':id' => $postId]);
                    redirect_with_flash($selfUrl, 'ok', "Enheden hedder nu {$navn}.", ...$back);
                }
                if ($action === 'adgang_save') {
                    $nummer = filter_var($_POST['nummer'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999]]);
                    $beskrivelse = trim((string)($_POST['beskrivelse'] ?? ''));
                    if ($nummer === false || strlen($beskrivelse) > 100) {
                        redirect_with_flash($selfUrl, 'error', 'Skriv et nummer (1 eller større) og en beskrivelse på højst 100 tegn.', ...$back);
                    }
                    try {
                        $pdo->prepare("UPDATE {$ta} SET Nummer = :n, Beskrivelse = :d WHERE ID = :id")
                            ->execute([':n' => $nummer, ':d' => $beskrivelse, ':id' => $postId]);
                    } catch (PDOException $e) {
                        redirect_with_flash($selfUrl, 'error', 'Brugeren har allerede det nummer i projektet.', ...$back);
                    }
                    redirect_with_flash($selfUrl, 'ok', "Adgangen er gemt (nr. {$nummer}).", ...$back);
                }
                if ($action === 'enhed_toggle' || $action === 'enhed_delete') {
                    if ($postId === $ownDeviceId) {
                        redirect_with_flash($selfUrl, 'error', 'Du kan ikke spærre eller slette den enhed, du bruger lige nu.', ...$back);
                    }
                    if ($action === 'enhed_toggle') {
                        $pdo->prepare("UPDATE {$te} SET Spaerret = 1 - Spaerret WHERE ID = :id")->execute([':id' => $postId]);
                        redirect_with_flash($selfUrl, 'ok', 'Enheden er ' . (!empty($_POST['spaer']) ? 'spærret.' : 'åbnet igen.'), ...$back);
                    }
                    $pdo->prepare("DELETE FROM {$te} WHERE ID = :id")->execute([':id' => $postId]);
                    redirect_with_flash($selfUrl, 'ok', 'Enheden er slettet. Den skal tilmeldes igen for at få adgang.', ...$back);
                }
                if ($action === 'adgang_add') {
                    $brugerId = (int)($_POST['bruger_id'] ?? 0);
                    $projekt = is_string($_POST['projekt'] ?? null) ? $_POST['projekt'] : '';
                    $nummer = filter_var($_POST['nummer'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999999999]]);
                    $beskrivelse = trim((string)($_POST['beskrivelse'] ?? ''));
                    if (!in_array($projekt, $projectNames, true) || $nummer === false || strlen($beskrivelse) > 100) {
                        redirect_with_flash($selfUrl, 'error', 'Vælg et projekt og skriv et nummer (1 eller større).', ...$back);
                    }
                    try {
                        $pdo->prepare("INSERT INTO {$ta} (BrugerID, Projekt, Nummer, Beskrivelse) VALUES (:b, :p, :n, :d)")
                            ->execute([':b' => $brugerId, ':p' => $projekt, ':n' => $nummer, ':d' => $beskrivelse]);
                    } catch (PDOException $e) {
                        redirect_with_flash($selfUrl, 'error', 'Brugeren har allerede det nummer i projektet, eller brugeren findes ikke.', ...$back);
                    }
                    redirect_with_flash($selfUrl, 'ok', "Adgang til {$projekt} nr. {$nummer} er givet.", ...$back);
                }
                $pdo->prepare("DELETE FROM {$ta} WHERE ID = :id")->execute([':id' => $postId]);
                redirect_with_flash($selfUrl, 'ok', 'Adgangen er fjernet.', ...$back);

            case 'plads_scan':
                $result = $pladsScan();
                if (!plads_cache_write($result)) {
                    redirect_with_flash($selfUrl, 'error', 'Pladsforbruget blev beregnet, men kunne ikke gemmes i admin-mappen (plads-cache.php).', [], 'plads');
                }
                redirect_with_flash($selfUrl, 'ok', 'Pladsforbruget er beregnet på ' . number_format((float)$result['varighed'], 1, ',', '') . ' sek.'
                    . ($result['delvis'] ? ' Beregningen tog for lang tid og blev stoppet, så tallene er for lave.' : ''), [], 'plads');

            case 'project_delete_cancel':
                $cancelled = (string)($_SESSION['delete_pending']['name'] ?? '');
                unset($_SESSION['delete_pending']);
                redirect_with_flash($selfUrl, 'ok', 'Sletningen er annulleret. Intet er slettet.',
                    in_array($cancelled, $projectNames, true) ? $pq($cancelled, 'indstillinger') : []);

            default:
                redirect_with_flash($selfUrl, 'error', 'Ukendt handling.');
        }
    } catch (Throwable $e) {
        redirect_with_flash($selfUrl, 'error', 'Handlingen fejlede: ' . $e->getMessage());
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* En sletning der venter på kode vises under projektets indstillinger. */
if ($isAuthorized && $projectName === '' && is_array($_SESSION['delete_pending'] ?? null)
    && in_array((string)$_SESSION['delete_pending']['name'], $projectNames, true)) {
    $projectName = (string)$_SESSION['delete_pending']['name'];
    $projectRow = $rowByName($projectName);
    $projectTab = 'indstillinger';
}

/* Database-værktøjer for et projekt (?db=ID). */
$dbRow = $deployAvailable ? $projectRow : null;
$dbTables = [];
$copyPlan = null;
$dbToolError = '';
if ($dbRow !== null && !$prefixColumnsMissing) {
    try {
        $dbTables = sql_base_tables($pdo);
        if ($dbRow['PrefixProd'] !== '' || $dbRow['PrefixTest'] !== '') {
            $copyPlan = sql_copy_plan($dbTables, $dbRow['PrefixProd'], $dbRow['PrefixTest']);
        }
    } catch (Throwable $e) {
        $dbToolError = 'Tabellerne i databasen kunne ikke læses: ' . $e->getMessage();
    }
}
$dbTableSet = array_flip($dbTables);

/* Tabeller i projektets config.php for test og prod. */
$cfgView = null;
if ($dbRow !== null && !$prefixColumnsMissing && $dbToolError === '') {
    $files = $projectConfigFiles($dbRow['Projektnavn']);
    $cfgView = [
        'test' => $files['test'] === null ? ['exists' => false, 'found' => false, 'entries' => [], 'error' => ''] : cfg_read_tables($files['test']),
        'prod' => $files['prod'] === null ? ['exists' => false, 'found' => false, 'entries' => [], 'error' => ''] : cfg_read_tables($files['prod']),
    ];
    $synonyms = array_unique(array_merge(array_keys($cfgView['prod']['entries']), array_keys($cfgView['test']['entries'])));
    natcasesort($synonyms);
    $cfgView['synonyms'] = array_values($synonyms);

    // Tabeller der kan tilføjes: produktionstabeller der ikke allerede bruges i Prod/config.php.
    $used = array_flip(array_filter($cfgView['prod']['entries'], 'is_string'));
    $prodPrefix = $dbRow['PrefixProd'];
    $testPrefix = $dbRow['PrefixTest'];
    $testInsideProd = $testPrefix !== '' && strlen($testPrefix) > strlen($prodPrefix) && str_starts_with($testPrefix, $prodPrefix);
    $cfgView['candidates'] = array_values(array_filter($dbTables, static fn(string $t): bool =>
        !isset($used[$t])
        && ($prodPrefix === '' || str_starts_with($t, $prodPrefix))
        && !($testPrefix !== '' && ($testInsideProd || $prodPrefix === '') && str_starts_with($t, $testPrefix))
    ));
    // Alle tabeller i databasen (valgfrit i formularen), med besked om dem der allerede bruges i prod.
    $cfgView['all'] = array_map(static fn(string $t): array =>
        [$t, isset($used[$t]) ? "{$t}  (bruges som {$used[$t]})" : $t], $dbTables);
}

/* Brugere, enheder og adgang (til afsnittet Brugere og projektfanen Adgang). */
$authUsers = [];
$authDevicesByUser = [];
$authAccessByUser = [];
$authAccessByProject = [];
if ($isAuthorized && $authReady) {
    try {
        $authUsers = $pdo->query('SELECT ID, Navn, Email, Admin, Aktiv FROM ' . quote_identifier($authTables['bruger']) . ' ORDER BY Navn')->fetchAll();
        foreach ($pdo->query('SELECT ID, BrugerID, Navn, Oprettet, SidstSet, SidstIP, Spaerret, AdminTokenHash IS NOT NULL AS HarAdmin FROM '
                     . quote_identifier($authTables['enhed']) . ' ORDER BY SidstSet DESC') as $d) {
            $authDevicesByUser[(int)$d['BrugerID']][] = $d;
        }
        foreach ($pdo->query('SELECT ID, BrugerID, Projekt, Nummer, Beskrivelse FROM ' . quote_identifier($authTables['adgang']) . ' ORDER BY Projekt, Nummer') as $a) {
            $authAccessByUser[(int)$a['BrugerID']][] = $a;
            $authAccessByProject[strtolower((string)$a['Projekt'])][] = $a;
        }
    } catch (Throwable $e) {
        $authUsers = [];
    }
}
$authUserNames = array_column($authUsers, 'Navn', 'ID');

/* config.php for test og prod side om side, med forskelle. */
$cfgCompare = null;
if ($projectName !== '') {
    $cfgConfigs = $readProjectConfigs($projectName);
    $envOk = [];
    $order = [];
    $groupPaths = [];
    foreach (['prod', 'test'] as $env) {
        $envOk[$env] = $cfgConfigs[$env]['exists'] && $cfgConfigs[$env]['error'] === '';
        if (!$envOk[$env]) {
            continue;
        }
        foreach ($cfgConfigs[$env]['tree']['leaves'] as $k => $leaf) {
            $order[$k] ??= $leaf['path'];
        }
        foreach ($cfgConfigs[$env]['tree']['groups'] as $g) {
            if ($g['path']) {
                $groupPaths[implode('.', $g['path'])] = true;
            }
        }
    }
    $groups = [];
    $diffCount = 0;
    foreach ($order as $k => $path) {
        $testLeaf = $envOk['test'] ? ($cfgConfigs['test']['tree']['leaves'][$k] ?? null) : null;
        $prodLeaf = $envOk['prod'] ? ($cfgConfigs['prod']['tree']['leaves'][$k] ?? null) : null;
        $note = '';
        if (!$envOk['test'] || !$envOk['prod']) {
            $status = 'ukendt';
        } elseif ($testLeaf === null) {
            $status = 'kun_prod';
        } elseif ($prodLeaf === null) {
            $status = 'kun_test';
        } elseif (cfg_leaf_equal($testLeaf, $prodLeaf)) {
            $status = 'ens';
            $note = $path[0] === 'tables' && count($path) === 2 ? 'samme tabel' : '';
        } elseif ($isPrefixRule($path, $testLeaf, $prodLeaf, $projectRow)) {
            $status = 'regel';
            $note = $path[0] === 'tables' && count($path) === 2 ? 'testkopi' : 'prefix';
        } else {
            $status = 'forskel';
        }
        if (in_array($status, ['kun_prod', 'kun_test', 'forskel'], true)) {
            $diffCount++;
        }
        $groups[count($path) > 1 ? $path[0] : ''][] = [
            'key' => $k, 'path' => $path, 'test' => $testLeaf, 'prod' => $prodLeaf,
            'status' => $status, 'note' => $note, 'secret' => cfg_is_secret_path($path),
        ];
    }
    $cfgCompare = ['configs' => $cfgConfigs, 'envOk' => $envOk, 'groups' => $groups, 'diffCount' => $diffCount,
                   'groupPaths' => array_keys($groupPaths)];
}

/* Sletning der venter på kode fra mail. */
$deletePending = $_SESSION['delete_pending'] ?? null;
if (is_array($deletePending) && time() > (int)$deletePending['expires']) {
    unset($_SESSION['delete_pending']);
    $deletePending = null;
}

/* Status (forskelle mellem test og prod) for hvert registreret projekt. */
$deployStatus = [];
if ($deployAvailable) {
    foreach ($deployRows as $row) {
        $name = $row['Projektnavn'];
        $status = ['row' => $row, 'changes' => [], 'error' => ''];
        $testDir = deploy_project_dir($webRoot, $name);
        $prodDir = deploy_project_dir($prodRoot, $name);
        if ($testDir === null) {
            $status['error'] = 'Findes ikke i Web';
        } elseif ($prodDir === null) {
            $status['error'] = 'Findes ikke i Prod';
        } else {
            try {
                $status['changes'] = deploy_diff(
                    $testDir,
                    $prodDir,
                    deploy_excluded_files($row['EkskluderFiler']),
                    deploy_parse_list($row['EkskluderFoldere'])
                );
            } catch (Throwable $e) {
                $status['error'] = $e->getMessage();
            }
        }
        $deployStatus[$name] = $status;
    }
}

/* Redigering af udeladelser (?edit=ID). */
$editRow = null;
$editTree = [];
$editTruncated = false;
$editMissing = ['files' => [], 'folders' => []];
$editFiles = [];
$editFolders = [];
$treeLimit = 3000;
if ($deployAvailable && $projectRow !== null && $projectTab === 'deploy') {
    $editRow = $projectRow;
    if ($editRow !== null) {
        $editFiles = deploy_excluded_files($editRow['EkskluderFiler']);
        $editFolders = deploy_parse_list($editRow['EkskluderFoldere']);
        $testDir = deploy_project_dir($webRoot, $editRow['Projektnavn']);
        if ($testDir !== null) {
            $editTree = deploy_tree($testDir, $treeLimit, '', 0, $editTree, $editTruncated);
        }
        $existing = [];
        foreach ($editTree as $node) {
            $existing[($node['dir'] ? 'd:' : 'f:') . $node['rel']] = true;
        }
        foreach ($editFiles as $f) {
            if (!isset($existing['f:' . $f]) && !in_array($f, DEPLOY_FORCED_FILES, true)) {
                $editMissing['files'][] = $f;
            }
        }
        foreach ($editFolders as $d) {
            if (!isset($existing['d:' . $d])) {
                $editMissing['folders'][] = $d;
            }
        }
    }
}

/* ------------------------------------------------------------------ */
/* Tabelstrukturer (uændret funktion)                                  */
/* ------------------------------------------------------------------ */

$allTables = [];
if ($isAuthorized) {
    try {
        $tableQuery = $pdo->query(
            "SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME"
        );
        $allTables = $tableQuery->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $isAuthorized = false;
        $allTables = [];
    }
}

$selectedTables = $_POST['tables'] ?? [];
if (!is_array($selectedTables)) {
    $selectedTables = [];
}
$selectedTables = array_values(array_unique(array_filter(
    $selectedTables,
    static fn($name): bool => is_string($name) && in_array($name, $allTables, true)
)));

$prefixToRemove = isset($_POST['prefix']) && is_string($_POST['prefix'])
    ? trim($_POST['prefix'])
    : 'tbl_';

$output = '';
$errorMessage = '';

/* Filter i tabelvalget: projekter med prefixer, og valgt projekt/miljø. */
$tableFilterProjects = $prefixColumnsMissing ? [] : array_values(array_filter(
    $deployRows,
    static fn(array $r): bool => $r['PrefixTest'] !== '' || $r['PrefixProd'] !== ''
));
$filterProjectId = isset($_POST['filter_projekt']) ? (int)$_POST['filter_projekt'] : (int)($projectRow['ID'] ?? 0);
if (!isset($_POST['prefix']) && $projectRow !== null && $projectRow['PrefixTest'] !== '') {
    $prefixToRemove = $projectRow['PrefixTest'];
}
$filterEnv = ($_POST['filter_miljo'] ?? 'test') === 'prod' ? 'prod' : 'test';

/* Eksempel på config.php (vises kun for godkendte IP-adresser). */
$configExample = null;
if ($isAuthorized) {
    $example = @file_get_contents(__DIR__ . '/config_eksempel.txt');
    $configExample = $example === false ? null : $example;
}

if ($isAuthorized && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate'])) {
    if (!$selectedTables) {
        $errorMessage = 'Vælg mindst én tabel.';
    } else {
        $sections = [];

        foreach ($selectedTables as $tableName) {
            $displayName = $tableName;
            if ($prefixToRemove !== '' && str_starts_with($displayName, $prefixToRemove)) {
                $displayName = substr($displayName, strlen($prefixToRemove));
            }

            try {
                $statement = $pdo->query('DESCRIBE ' . quote_identifier($tableName));
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

                $lines = [];
                // Exact requested heading text. Do not expose the original table name.
                $lines[] = 'Table symbol: ' . $displayName;
                $lines[] = str_repeat('-', 100);

                if ($rows) {
                    $columns = ['Field', 'Type', 'Null', 'Key', 'Default', 'Extra'];
                    $widths = [];
                    foreach ($columns as $column) {
                        $widths[$column] = strlen($column);
                    }

                    foreach ($rows as $row) {
                        foreach ($columns as $column) {
                            $value = $row[$column] ?? 'NULL';
                            $value = $value === null ? 'NULL' : (string)$value;
                            $widths[$column] = max($widths[$column], strlen($value));
                        }
                    }

                    $header = [];
                    foreach ($columns as $column) {
                        $header[] = str_pad($column, $widths[$column]);
                    }
                    $lines[] = implode(' | ', $header);
                    $lines[] = implode('-+-', array_map(
                        static fn($column) => str_repeat('-', $widths[$column]),
                        $columns
                    ));

                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($columns as $column) {
                            $value = $row[$column] ?? 'NULL';
                            $value = $value === null ? 'NULL' : (string)$value;
                            $values[] = str_pad($value, $widths[$column]);
                        }
                        $lines[] = implode(' | ', $values);
                    }
                } else {
                    $lines[] = '(No columns returned.)';
                }

                $sections[] = implode("\n", $lines);
            } catch (Throwable $e) {
                // Do not reveal the underlying table name in generated text.
                $sections[] = 'Table symbol: ' . $displayName . "\nERROR: Could not describe this table.";
            }
        }

        $output = implode("\n\n\n", $sections);
    }
}
?>
<!doctype html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Maybe – Weboversigt</title>
    <style>
        :root { color-scheme: light; --bg:#f4f6f8; --card:#fff; --text:#17202a; --muted:#667085; --line:#d9e0e7; --accent:#2457c5; --ok:#1f7a4d; --warn:#b54708; }
        * { box-sizing: border-box; }
        body { margin:0; padding:24px; background:var(--bg); color:var(--text); font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
        main { max-width:1100px; margin:0 auto; }
        h1 { margin:0 0 6px; font-size:28px; }
        h2 { margin:0 0 14px; font-size:20px; }
        h3 { margin:0 0 6px; font-size:16px; }
        .intro { margin:0 0 22px; color:var(--muted); }
        .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:20px; margin:0 0 20px; }
        .sites { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:10px; }
        .site { display:flex; flex-direction:column; gap:6px; padding:12px 14px; border:1px solid var(--line); border-radius:9px; overflow-wrap:anywhere; }
        .site a { color:var(--accent); text-decoration:none; }
        .site a:hover { text-decoration:underline; }
        .site form { margin:0; }
        .badge { display:inline-block; padding:1px 8px; border-radius:999px; font-size:12px; font-weight:600; }
        .badge.ok { background:#e7f6ee; color:var(--ok); }
        .badge.warn { background:#fff4e5; color:var(--warn); }
        .badge.err { background:#fff1f0; color:#9d241b; }
        .muted { color:var(--muted); font-size:13px; }
        details.card > summary { cursor:pointer; list-style:none; display:flex; align-items:center; gap:10px; user-select:none; }
        details.card > summary::-webkit-details-marker { display:none; }
        details.card > summary::before { content:'▸'; color:var(--muted); font-size:14px; width:12px; transition:transform .15s; }
        details.card[open] > summary::before { transform:rotate(90deg); }
        details.card > summary h2 { margin:0; }
        details.card[open] > summary { margin-bottom:14px; }
        .table-filter { display:flex; flex-wrap:wrap; align-items:center; gap:8px 14px; padding:10px 12px; margin:10px 0 4px; background:#f5f7fa; border-radius:8px; }
        .table-filter select { width:auto; min-width:180px; padding:7px 10px; }
        .env-choice { display:flex; align-items:center; gap:5px; }
        .table-option[hidden] { display:none; }
        .env-links { display:flex; gap:6px; }
        .env { flex:1; text-align:center; padding:5px 8px; border-radius:7px; font-size:13px; font-weight:600; text-decoration:none; }
        .site a.env:hover { text-decoration:none; filter:brightness(.95); }
        .env.test { background:#eef3ff; color:var(--accent); border:1px solid #c9d7f5; }
        .env.prod { background:#e7f6ee; color:var(--ok); border:1px solid #b5e2c8; }
        .env.none { background:#f4f6f8; color:#a0a8b3; border:1px dashed var(--line); }
        .table-list { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:8px 14px; max-height:380px; overflow:auto; padding:2px; }
        .table-option { display:flex; align-items:center; gap:9px; padding:7px 8px; border-radius:7px; overflow-wrap:anywhere; }
        .table-option:hover { background:#f5f7fa; }
        input[type="text"], select { width:100%; max-width:420px; padding:10px 12px; border:1px solid var(--line); border-radius:8px; font:inherit; background:#fff; }
        input[type="checkbox"] { width:17px; height:17px; flex:0 0 auto; }
        button, .button { display:inline-block; border:0; border-radius:8px; padding:10px 16px; background:var(--accent); color:#fff; font:inherit; font-weight:600; cursor:pointer; text-decoration:none; }
        button.secondary, .button.secondary { background:#e9edf3; color:var(--text); }
        .ikon-galleri { display:grid; grid-template-columns:repeat(auto-fill, minmax(120px, 1fr)); gap:8px; }
        .ikon-galleri { align-items:start; }
        .ikon-kort { display:flex; flex-direction:column; align-items:center; gap:6px; padding:12px 6px; border:1px solid var(--line, #e3e7ee); border-radius:10px; text-align:center; font-size:12px; }
        .ikon-kort code { font-size:12px; }
        .ikon-vis svg { vertical-align:middle; }
        .ikon-tabel td { vertical-align:middle; }
        .auto-toggle { display:flex; align-items:center; gap:10px; margin:6px 0 4px; }
        button.danger { background:#fbe9e7; color:#9d241b; }
        button.small, .button.small { padding:5px 10px; font-size:13px; }
        .actions { display:flex; flex-wrap:wrap; align-items:center; gap:9px; margin:14px 0; }
        textarea { width:100%; min-height:360px; padding:14px; border:1px solid var(--line); border-radius:8px; background:#101820; color:#e7edf5; font:13px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace; white-space:pre; }
        .error { padding:10px 12px; margin:12px 0; background:#fff1f0; border:1px solid #ffc9c4; border-radius:8px; color:#9d241b; white-space:pre-line; }
        .success { padding:10px 12px; margin:0 0 20px; background:#e7f6ee; border:1px solid #b5e2c8; border-radius:8px; color:var(--ok); white-space:pre-line; }
        table.list { width:100%; border-collapse:collapse; }
        table.list th, table.list td { text-align:left; padding:8px; border-bottom:1px solid var(--line); vertical-align:top; }
        table.list th { font-size:13px; color:var(--muted); font-weight:600; }
        .paths { font:12px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace; white-space:pre-line; }
        td.prefixes { white-space:nowrap; font-size:13px; line-height:1.7; }
        td.prefixes code { font-size:12px; }
        .prefix-form { display:grid; grid-template-columns:repeat(3,minmax(150px,1fr)) auto; gap:10px; align-items:end; margin-top:8px; }
        .prefix-form label { display:block; font-size:13px; font-weight:600; margin-bottom:4px; }
        .cfg-form { display:grid; grid-template-columns:minmax(180px,1fr) minmax(160px,1fr) auto auto; gap:10px 16px; align-items:end; }
        .cfg-form > div > label:first-child { display:block; font-size:13px; font-weight:600; margin-bottom:4px; }
        .cfg-form select, .cfg-form input[type="text"] { max-width:none; }
        form.fix-test { display:flex; flex-wrap:wrap; align-items:center; gap:4px 12px; margin:6px 0 0; font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
        .prefix-form input[type="text"] { max-width:none; }
        textarea.sql-input { min-height:220px; background:#fff; color:var(--text); }
        .sql-preview { margin-top:14px; padding:14px; border:2px solid #f3c4bf; border-radius:10px; background:#fffafa; }
        ol.sql-list { margin:8px 0; padding-left:34px; font:12px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace; color:var(--muted); }
        ol.sql-list li { margin:0 0 8px; }
        ol.sql-list pre { margin:0; padding:9px 11px; background:#101820; color:#e7edf5; border-radius:7px; white-space:pre-wrap; overflow-wrap:anywhere; font:inherit; }
        code { font:13px ui-monospace,SFMono-Regular,Consolas,monospace; background:#eef1f5; padding:1px 5px; border-radius:4px; }
        .add-form { display:grid; grid-template-columns:minmax(180px,1fr) minmax(180px,2fr) auto; gap:10px; align-items:end; margin-top:16px; }
        .add-form label { display:block; font-size:13px; font-weight:600; margin-bottom:4px; }
        .tree { max-height:520px; overflow:auto; border:1px solid var(--line); border-radius:8px; padding:6px 0; font:13px/1.4 ui-monospace,SFMono-Regular,Consolas,monospace; }
        .tree label { display:flex; align-items:center; gap:8px; padding:3px 10px; cursor:pointer; }
        .tree label:hover { background:#f5f7fa; }
        .tree label.covered { opacity:.4; }
        .tree .folder { font-weight:600; }
        details summary { cursor:pointer; }
        details ul { margin:6px 0 0; padding-left:18px; max-height:200px; overflow:auto; font:12px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace; }
        .site a.site-name { color:var(--text); }
        .proj-nav { display:flex; flex-wrap:wrap; gap:6px; }
        .pill { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border:1px solid var(--line); border-radius:999px; color:var(--text); text-decoration:none; font-size:14px; background:#fff; }
        .pill:hover { background:#f5f7fa; }
        .pill.active { background:var(--accent); border-color:var(--accent); color:#fff; }
        .pill.new { border-style:dashed; color:var(--accent); }
        .dot { width:8px; height:8px; border-radius:50%; display:inline-block; }
        .dot.warn { background:#f79009; }
        a.proj-link { color:var(--text); text-decoration:none; }
        .proj-head { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:10px 20px; }
        .proj-head .env-links { min-width:240px; }
        .env.gh { background:#f2f4f7; color:var(--text); border:1px solid var(--line); }
        .tabs { display:flex; flex-wrap:wrap; gap:2px; margin:16px 0 18px; border-bottom:1px solid var(--line); }
        .tab { padding:8px 14px; color:var(--muted); text-decoration:none; border-bottom:2px solid transparent; margin-bottom:-1px; font-weight:600; font-size:14px; }
        .tab:hover { color:var(--text); }
        .tab.active { color:var(--accent); border-bottom-color:var(--accent); }
        .tab .count { display:inline-block; min-width:18px; padding:0 6px; border-radius:999px; background:#fff4e5; color:var(--warn); font-size:12px; text-align:center; }
        .tiles { display:grid; grid-template-columns:repeat(auto-fill,minmax(230px,1fr)); gap:12px; }
        .tile { display:flex; flex-direction:column; gap:6px; padding:14px; border:1px solid var(--line); border-radius:10px; color:var(--text); text-decoration:none; }
        .tile:hover { border-color:var(--accent); }
        ul.file-list { max-height:260px; overflow:auto; margin:6px 0; padding-left:18px; font:12px/1.6 ui-monospace,SFMono-Regular,Consolas,monospace; }
        details.inline > summary { cursor:pointer; color:var(--accent); margin:4px 0 8px; }
        .cfg-toolbar { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:8px 16px; margin:4px 0 8px; }
        table.cfg-table { table-layout:fixed; }
        table.cfg-table tr.group th { background:#f5f7fa; color:var(--text); font-size:13px; text-transform:none; padding:6px 8px; }
        table.cfg-table tr.diff td { background:#fffaf2; }
        table.cfg-table td.val { overflow-wrap:anywhere; }
        table.cfg-table code.v { background:none; padding:0; white-space:pre-wrap; }
        table.cfg-table th.arrows, table.cfg-table td.arrows { width:120px; text-align:center; }
        table.cfg-table td.arrows form { margin:0 0 4px; }
        table.cfg-table td.arrows button { white-space:nowrap; }
        table.cfg-table.only-diff tr.same, table.cfg-table.only-diff tr.group.empty { display:none; }
        .summary-note { font-size:14px; font-weight:500; color:var(--muted); margin-left:8px; }
        .plads-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:12px; margin:6px 0 12px; }
        .plads-stats .stat { border:1px solid var(--line); border-radius:10px; padding:10px 14px; }
        .plads-stats .stat-label { font-size:12px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; }
        .plads-stats .stat-value { font-size:22px; font-weight:700; margin:2px 0; }
        .quota { height:10px; border-radius:999px; background:#eef1f5; overflow:hidden; margin:0 0 14px; }
        .quota span { display:block; height:100%; background:#2457c5; }
        .quota.high span { background:#c4320a; }
        .table-scroll { overflow-x:auto; }
        table.plads-table td.num, table.plads-table th.num { text-align:right; white-space:nowrap; }
        table.plads-table td.share, table.plads-table th.share { width:200px; white-space:nowrap; }
        table.plads-table tr.muted-row td { color:var(--muted); }
        .pbar { display:inline-block; width:110px; height:8px; vertical-align:middle; border-radius:999px; background:#eef1f5; overflow:hidden; margin-right:6px; }
        .pbar span { display:block; height:100%; background:#7ea0e6; }
        .whoami { margin:-14px 0 18px; font-size:13px; color:var(--muted); }
        .whoami a { color:var(--accent); }
        .access-form { display:grid; grid-template-columns:minmax(150px,1fr) minmax(100px,.6fr) minmax(160px,1.4fr) auto; gap:10px 14px; align-items:end; }
        .access-form label { display:block; font-size:13px; font-weight:600; margin-bottom:4px; }
        .access-form input[type="text"], .access-form input[type="number"], .access-form select { width:100%; max-width:none; padding:10px 12px; border:1px solid var(--line); border-radius:8px; font:inherit; }
        .users { display:grid; gap:12px; }
        .user { border:1px solid var(--line); border-radius:10px; padding:12px 14px; }
        .user.inactive { opacity:.65; }
        .user-head { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; }
        .user-head details.cell-edit[open] { flex:1 1 100%; }
        .user-cols { display:grid; grid-template-columns:1fr 1fr; gap:14px 24px; margin-top:10px; }
        .user .sub { font-size:12px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; margin-bottom:4px; }
        .user .line { display:flex; justify-content:space-between; gap:10px; font-size:14px; padding:3px 0; border-bottom:1px dashed #edf0f4; }
        td.access-actions { width:1%; white-space:nowrap; }
        td.access-actions:not(:has(details.cell-edit[open])) .cell-actions { flex-wrap:nowrap; }
        td.access-actions:has(details.cell-edit[open]) { width:auto; white-space:normal; min-width:440px; }
        td.access-actions .cell-actions { justify-content:flex-end; }
        td.access-actions details.cell-edit[open] { order:2; }
        .user .line { flex-wrap:wrap; }
        .user .line-actions { display:flex; flex-wrap:wrap; justify-content:flex-end; align-items:baseline; gap:0 12px; }
        .user .line-actions details.cell-edit { margin-top:0; }
        .user .line:has(details.cell-edit[open]) .line-actions { flex:1 1 100%; justify-content:flex-start; }
        .user .line-actions details.cell-edit[open] { flex:1 1 100%; order:2; }
        details.cell-edit input[type="number"] { width:90px; padding:5px 8px; font-size:13px; border:1px solid var(--line); border-radius:6px; }
        .access-inline { display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; }
        .access-inline select, .access-inline input { width:auto; padding:5px 8px; font-size:13px; border:1px solid var(--line); border-radius:6px; }
        .access-inline input[type="number"] { width:80px; }
        .access-inline input[type="text"] { flex:1 1 120px; }
        .bulk-bar { display:flex; flex-wrap:wrap; align-items:center; gap:6px 14px; padding:8px 12px; margin:0 0 8px; background:#f5f7fa; border-radius:8px; }
        .bulk-bar button:disabled { opacity:.5; cursor:default; }
        input.pick { vertical-align:-3px; margin-right:6px; }
        .codediff .gap { color:#7d8a99; }
        .prefix-choice { padding:10px 12px; margin:0 0 12px; background:#eef3ff; border:1px solid #c9d7f5; border-radius:8px; }
        .cell-actions { display:flex; flex-wrap:wrap; align-items:flex-start; gap:0 12px; margin-top:4px; }
        .cell-actions details.cell-edit { margin-top:0; flex:0 0 auto; }
        .cell-actions details.cell-edit[open] { flex:1 1 100%; }
        form.cell-delete { margin:0; display:inline; }
        td form.cell-delete.row-delete { display:block; }
        button.link-danger { background:none; border:0; padding:0; color:#b42318; font-size:12px; font-weight:400; cursor:pointer; }
        button.link-danger:hover { text-decoration:underline; }
        details.cell-edit { margin-top:4px; }
        details.cell-edit > summary { display:inline; font-size:12px; color:var(--accent); cursor:pointer; }
        details.cell-edit form { display:flex; flex-wrap:wrap; gap:6px; margin:6px 0 0; }
        details.cell-edit select, details.cell-edit input[type="text"], details.cell-edit input[type="password"] { width:auto; flex:1 1 140px; padding:5px 8px; font-size:13px; max-width:none; border:1px solid var(--line); border-radius:6px; }
        details.cell-edit select { flex:0 0 auto; }
        .cfg-add { display:grid; grid-template-columns:minmax(160px,1.2fr) auto minmax(160px,1.5fr) auto auto; gap:10px 14px; align-items:end; }
        .cfg-add > div > label:first-child { display:block; font-size:13px; font-weight:600; margin-bottom:4px; }
        .cfg-add input[type="text"], .cfg-add select { max-width:none; }
        .codediff { border-radius:8px; overflow:auto; background:#101820; padding:8px 0; font:12px/1.55 ui-monospace,SFMono-Regular,Consolas,monospace; color:#e7edf5; }
        .codediff > div { white-space:pre; padding:0 12px; }
        .codediff .add { background:#123b26; }
        .codediff .del { background:#4a1c1c; }
        .codediff .ln { display:inline-block; width:34px; color:#7d8a99; text-align:right; margin-right:8px; }
        .codediff .sign { display:inline-block; width:14px; color:#9fb0c3; }
        @media (max-width:700px) { body { padding:14px; } .card { padding:15px; } h1 { font-size:23px; } .add-form, .prefix-form, .cfg-form, .cfg-add, .access-form, .user-cols { grid-template-columns:1fr; } table.cfg-table { table-layout:auto; } }
    </style>
</head>
<body>
<main>
    <h1>Maybe – Weboversigt</h1>
    <p class="intro">Genveje til websites og projekter med deploy, config.php og database.</p>

    <?php if ($adminDevice !== null): ?>
        <p class="whoami">Du er genkendt som <strong><?= h((string)$adminDevice['Navn']) ?></strong> på <?= h((string)$adminDevice['EnhedNavn']) ?> · <a href="<?= h($tilmeldUrl) ?>">Enhed</a> · <a href="dashboard.php">Dashboard</a></p>
    <?php elseif (!$isAuthorized): ?>
        <p class="whoami"><a href="<?= h($tilmeldUrl) ?>">Tilmeld denne enhed</a></p>
    <?php endif; ?>

    <?php if (is_array($flash)): ?>
        <div class="<?= $flash['type'] === 'ok' ? 'success' : 'error' ?>"><?= h((string)$flash['text']) ?></div>
    <?php endif; ?>

    <?php if ($authByIp): ?>
        <div class="error" style="white-space:normal">
            <?php if (!$authReady): ?>
                <strong>Adgang via IP-adresse.</strong> Opret tabellerne til brugere og enheder (fx i phpMyAdmin), så adgangen i stedet gives til godkendte enheder:
                <ol class="sql-list" style="list-style:none; padding-left:0"><li><pre><?= h(auth_create_sql($authTables)) ?></pre></li></ol>
            <?php else: ?>
                <strong>Adgang via IP-adresse.</strong> Tabellerne findes nu. <a href="<?= h($tilmeldUrl) ?>">Opret dig som admin og tilmeld denne enhed</a>.
                Når en admin-enhed er tilmeldt, giver IP-adressen ikke længere adgang.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="card">
        <h2>Websites</h2>
        <?php if ($allSites): ?>
            <div class="sites">
                <?php foreach ($allSites as $website): ?>
                    <?php
                    $testSiteUrl = in_array($website, $websites, true) ? rtrim($webUrl, '/') . '/' . rawurlencode($website) . '/' : null;
                    $prodSiteUrl = in_array($website, $prodDirs, true) ? $prodUrl . '/' . rawurlencode($website) . '/' : null;
                    ?>
                    <div class="site">
                        <?php if ($isAuthorized && in_array($website, $projectNames, true)): ?>
                            <a class="site-name" href="?<?= h(http_build_query($pq($website))) ?>#projekt"><strong><?= h($website) ?></strong></a>
                        <?php else: ?>
                            <strong><?= h($website) ?></strong>
                        <?php endif; ?>
                        <div class="env-links">
                            <?php if ($testSiteUrl !== null): ?>
                                <a class="env test" href="<?= h($testSiteUrl) ?>" target="_blank" rel="noopener" title="<?= h($testSiteUrl) ?>">Test</a>
                            <?php else: ?>
                                <span class="env none" title="Findes ikke i Web">Test</span>
                            <?php endif; ?>
                            <?php if ($prodSiteUrl !== null): ?>
                                <a class="env prod" href="<?= h($prodSiteUrl) ?>" target="_blank" rel="noopener" title="<?= h($prodSiteUrl) ?>">Prod</a>
                            <?php else: ?>
                                <span class="env none" title="Findes ikke i Prod">Prod</span>
                            <?php endif; ?>
                        </div>

                        <?php if (isset($deployStatus[$website])): ?>
                            <?php
                            $st = $deployStatus[$website];
                            $count = count($st['changes']);
                            ?>
                            <?php if ($st['error'] !== ''): ?>
                                <span><span class="badge err"><?= h($st['error']) ?></span></span>
                            <?php elseif ($count === 0): ?>
                                <span><span class="badge ok">Prod er opdateret</span></span>
                            <?php else: ?>
                                <details>
                                    <summary><span class="badge warn"><?= $count ?> <?= $count === 1 ? 'fil' : 'filer' ?> afviger</span></summary>
                                    <ul>
                                        <?php foreach (array_slice($st['changes'], 0, 200, true) as $rel => $kind): ?>
                                            <li><?= h($rel) ?> <span class="muted">(<?= h($kind) ?>)</span></li>
                                        <?php endforeach; ?>
                                        <?php if ($count > 200): ?><li class="muted">… og <?= $count - 200 ?> mere</li><?php endif; ?>
                                    </ul>
                                </details>
                                <form method="post" onsubmit="return confirm(<?= h(json_encode("Deploy {$website} til produktion?\n{$count} filer kopieres fra test til prod.", JSON_UNESCAPED_UNICODE)) ?>);">
                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="deploy_run">
                                    <input type="hidden" name="id" value="<?= (int)$st['row']['ID'] ?>">
                                    <button type="submit" class="small">Deploy til prod</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted">Der blev ikke fundet nogen undermapper.</p>
        <?php endif; ?>
    </section>

    <?php if ($isAuthorized): ?>
    <?php
    /* Blokken "MySQL – vælg tabeller" bruges både under et projekt og alene. */
    ob_start();
    ?>
    <form method="post">
        <p class="muted">Vælg de tabeller, som Claude skal arbejde med.</p>

        <?php if ($tableFilterProjects): ?>
            <div class="table-filter">
                <label for="filterProject"><strong>Projekt</strong></label>
                <select id="filterProject" name="filter_projekt">
                    <option value="">Alle tabeller</option>
                    <?php foreach ($tableFilterProjects as $fp): ?>
                        <option value="<?= (int)$fp['ID'] ?>" data-test="<?= h($fp['PrefixTest']) ?>" data-prod="<?= h($fp['PrefixProd']) ?>"
                            <?= $filterProjectId === (int)$fp['ID'] ? 'selected' : '' ?>><?= h($fp['Projektnavn']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="env-choice"><input type="radio" name="filter_miljo" value="test" <?= $filterEnv === 'test' ? 'checked' : '' ?>> Test</label>
                <label class="env-choice"><input type="radio" name="filter_miljo" value="prod" <?= $filterEnv === 'prod' ? 'checked' : '' ?>> Prod</label>
                <span class="muted" id="filterInfo"></span>
            </div>
        <?php endif; ?>

        <div class="actions">
            <button type="button" class="secondary" id="selectAll">Vælg alle</button>
            <button type="button" class="secondary" id="selectNone">Fravælg alle</button>
            <span class="muted" id="selectedCount"><?= count($selectedTables) ?> valgt</span>
        </div>

        <div class="table-list">
            <?php foreach ($allTables as $table): ?>
                <label class="table-option" data-table="<?= h((string)$table) ?>">
                    <input type="checkbox" name="tables[]" value="<?= h((string)$table) ?>"
                        <?= in_array($table, $selectedTables, true) ? 'checked' : '' ?>>
                    <span><?= h((string)$table) ?></span>
                </label>
            <?php endforeach; ?>
        </div>

        <p style="margin:20px 0 6px"><label for="prefix"><strong>Tekst der skal fjernes fra starten af tabelnavnet</strong></label></p>
        <input type="text" id="prefix" name="prefix" value="<?= h($prefixToRemove) ?>" placeholder="Fx tbl_">
        <p class="muted">Eksempel: tbl_budget_items bliver vist som budget_items. Det oprindelige tabelnavn bruges kun internt til SQL-forespørgslen.</p>

        <div class="actions">
            <button type="submit" name="generate" value="1">Vis tabelstrukturer</button>
        </div>

        <?php if ($errorMessage !== ''): ?>
            <div class="error"><?= h($errorMessage) ?></div>
        <?php endif; ?>

        <?php if ($output !== ''): ?>
            <h3 style="margin-top:24px" data-scroll>Resultat – ren tekst</h3>
            <div class="actions">
                <button type="button" class="copy-btn" data-target="result">Kopiér til Claude</button>
            </div>
            <textarea id="result" readonly spellcheck="false"><?= h($output) ?></textarea>
            <p class="muted">Kopier hele teksten og indsæt den i Claude.</p>
        <?php endif; ?>
    </form>
    <?php $mysqlHtml = (string)ob_get_clean(); ?>

    <?php if (is_array($deletePending) && (string)$deletePending['name'] !== $projectName): ?>
        <div class="error" style="white-space:normal">
            Sletning af <strong><?= h((string)$deletePending['name']) ?></strong> venter på koden fra mailen.
            <a href="?<?= h(http_build_query($pq((string)$deletePending['name'], 'indstillinger'))) ?>#slet">Gå til sletningen</a>
        </div>
    <?php endif; ?>

    <section class="card" id="projekter">
        <h2>Projekter</h2>
        <?php if ($deployError !== ''): ?>
            <div class="error"><?= h($deployError) ?></div>
        <?php endif; ?>
        <nav class="proj-nav">
            <a class="pill <?= $projectName === '' ? 'active' : '' ?>" href="<?= h($selfUrl) ?>#projekter">Alle projekter</a>
            <?php foreach ($projectNames as $pn): ?>
                <?php $pst = $deployStatus[$pn] ?? null; ?>
                <a class="pill <?= $pn === $projectName ? 'active' : '' ?>" href="?<?= h(http_build_query($pq($pn))) ?>#projekt">
                    <?= h($pn) ?><?php if ($pst !== null && $pst['error'] === '' && $pst['changes']): ?> <span class="dot warn" title="<?= count($pst['changes']) ?> filer afviger fra prod"></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
            <a class="pill new" href="?ny=1#nyt-projekt">+ Nyt projekt</a>
        </nav>

        <?php if ($projectName === ''): ?>
            <?php if ($projectNames): ?>
                <table class="list" style="margin-top:14px">
                    <thead><tr><th>Projekt</th><th>Beskrivelse</th><th>Miljøer</th><th>Deploy</th><?php if (!$prefixColumnsMissing): ?><th>Tabelprefixer</th><?php endif; ?><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($projectNames as $pn): ?>
                        <?php $pr = $rowByName($pn); $pst = $deployStatus[$pn] ?? null; ?>
                        <tr>
                            <td><a class="proj-link" href="?<?= h(http_build_query($pq($pn))) ?>#projekt"><strong><?= h($pn) ?></strong></a></td>
                            <td><?= $pr !== null ? h((string)$pr['Beskrivelse']) : '' ?></td>
                            <td style="white-space:nowrap">
                                <span class="badge <?= in_array($pn, $websites, true) ? 'ok' : 'err' ?>">Web</span>
                                <span class="badge <?= in_array($pn, $prodDirs, true) ? 'ok' : 'err' ?>">Prod</span>
                            </td>
                            <td>
                                <?php if ($pr === null): ?>
                                    <span class="muted">Ikke registreret</span>
                                    <?php if (in_array($pn, $suggestions, true)): ?>
                                        <form method="post" style="display:inline; margin:0 0 0 6px">
                                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="deploy_add">
                                            <input type="hidden" name="projektnavn" value="<?= h($pn) ?>">
                                            <button type="submit" class="secondary small">Registrér</button>
                                        </form>
                                    <?php endif; ?>
                                <?php elseif ($pst !== null && $pst['error'] !== ''): ?>
                                    <span class="badge err"><?= h($pst['error']) ?></span>
                                <?php elseif ($pst !== null && $pst['changes']): ?>
                                    <a href="?<?= h(http_build_query($pq($pn, 'deploy'))) ?>#projekt"><span class="badge warn"><?= count($pst['changes']) ?> <?= count($pst['changes']) === 1 ? 'fil' : 'filer' ?> afviger</span></a>
                                <?php else: ?>
                                    <span class="badge ok">Prod er opdateret</span>
                                <?php endif; ?>
                            </td>
                            <?php if (!$prefixColumnsMissing): ?>
                                <td class="prefixes">
                                    <?php if ($pr !== null): ?>
                                        <?php foreach (['Test' => 'PrefixTest', 'Prod' => 'PrefixProd', 'Claude' => 'PrefixClaude'] as $label => $column): ?>
                                            <div><span class="muted"><?= $label ?>:</span> <?= $pr[$column] !== '' ? '<code>' . h($pr[$column]) . '</code>' : '<span class="muted">–</span>' ?></div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td><a class="button secondary small" href="?<?= h(http_build_query($pq($pn))) ?>#projekt">Åbn</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="muted">Der er ingen projekter endnu.</p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if ($projectName !== ''): ?>
    <?php
    $pTestUrl = in_array($projectName, $websites, true) ? rtrim($webUrl, '/') . '/' . rawurlencode($projectName) . '/' : null;
    $pProdUrl = in_array($projectName, $prodDirs, true) ? $prodUrl . '/' . rawurlencode($projectName) . '/' : null;
    $pStatus = $deployStatus[$projectName] ?? null;
    $tabUrl = static fn(string $tab): string => '?' . http_build_query($pq($projectName, $tab)) . '#projekt';
    $notRegistered = static function () use ($projectName, $suggestions, $csrfToken, $deployAvailable): void { ?>
        <p class="muted">Projektet er ikke registreret i Deploy-tabellen, så denne opgave kan ikke bruges endnu.</p>
        <?php if ($deployAvailable && in_array($projectName, $suggestions, true)): ?>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="deploy_add">
                <input type="hidden" name="projektnavn" value="<?= h($projectName) ?>">
                <button type="submit">Registrér <?= h($projectName) ?></button>
            </form>
        <?php else: ?>
            <p class="muted">Det kan registreres, når det findes i både Web og Prod.</p>
        <?php endif; ?>
    <?php };
    ?>
    <section class="card project" id="projekt">
        <div class="proj-head">
            <div>
                <h2 style="margin:0"><?= h($projectName) ?></h2>
                <p class="muted" style="margin:2px 0 0"><?= $projectRow !== null ? (h((string)$projectRow['Beskrivelse']) ?: 'Ingen beskrivelse') : 'Ikke registreret til deploy' ?></p>
            </div>
            <div class="env-links">
                <?php if ($pTestUrl !== null): ?><a class="env test" href="<?= h($pTestUrl) ?>" target="_blank" rel="noopener">Test</a><?php else: ?><span class="env none">Test</span><?php endif; ?>
                <?php if ($pProdUrl !== null): ?><a class="env prod" href="<?= h($pProdUrl) ?>" target="_blank" rel="noopener">Prod</a><?php else: ?><span class="env none">Prod</span><?php endif; ?>
                <?php if ($githubConfigured): ?>
                    <a class="env gh" href="https://github.com/<?= h(rawurlencode($githubSettings['owner'])) ?>/<?= h(rawurlencode($projectName)) ?>" target="_blank" rel="noopener">GitHub</a>
                <?php endif; ?>
            </div>
        </div>

        <nav class="tabs">
            <?php foreach ($projectTabs as $tabKey => $tabLabel): ?>
                <?php
                $tabBadge = '';
                if ($tabKey === 'deploy' && $pStatus !== null && $pStatus['error'] === '' && $pStatus['changes']) {
                    $tabBadge = (string)count($pStatus['changes']);
                } elseif ($tabKey === 'config' && $cfgCompare !== null && $cfgCompare['diffCount'] > 0) {
                    $tabBadge = (string)$cfgCompare['diffCount'];
                } elseif ($tabKey === 'dashboard') {
                    $nyeIkoner = 0;
                    $saet = dashboard_ikoner();
                    foreach (dashboard_ikon_forslag(array_filter(['test' => deploy_project_dir($webRoot, $projectName), 'prod' => deploy_project_dir($prodRoot, $projectName)])) as $fNavn => $f) {
                        if (!isset($saet[$fNavn]) || ($saet[$fNavn]['ekstra'] && $saet[$fNavn]['svg'] !== $f['svg'])) {
                            $nyeIkoner++;
                        }
                    }
                    $tabBadge = $nyeIkoner > 0 ? (string)$nyeIkoner : '';
                }
                ?>
                <a class="tab <?= $tabKey === $projectTab ? 'active' : '' ?>" href="<?= h($tabUrl($tabKey)) ?>">
                    <?= h($tabLabel) ?><?php if ($tabBadge !== ''): ?> <span class="count"><?= h($tabBadge) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="tab-body">
        <?php if ($projectTab === 'oversigt'): ?>
            <div class="tiles">
                <a class="tile" href="<?= h($tabUrl('deploy')) ?>">
                    <strong>Deploy</strong>
                    <?php if ($pStatus === null): ?>
                        <span class="muted">Ikke registreret</span>
                    <?php elseif ($pStatus['error'] !== ''): ?>
                        <span class="badge err"><?= h($pStatus['error']) ?></span>
                    <?php elseif ($pStatus['changes']): ?>
                        <span class="badge warn"><?= count($pStatus['changes']) ?> <?= count($pStatus['changes']) === 1 ? 'fil' : 'filer' ?> afviger fra prod</span>
                    <?php else: ?>
                        <span class="badge ok">Prod er opdateret</span>
                    <?php endif; ?>
                </a>
                <a class="tile" href="<?= h($tabUrl('config')) ?>">
                    <strong>config.php</strong>
                    <?php if ($cfgCompare === null || !$cfgCompare['envOk']['test'] || !$cfgCompare['envOk']['prod']): ?>
                        <span class="badge err">Kan ikke sammenlignes</span>
                    <?php elseif ($cfgCompare['diffCount'] > 0): ?>
                        <span class="badge warn"><?= $cfgCompare['diffCount'] ?> <?= $cfgCompare['diffCount'] === 1 ? 'forskel' : 'forskelle' ?> mellem test og prod</span>
                    <?php else: ?>
                        <span class="badge ok">Test og prod stemmer overens</span>
                    <?php endif; ?>
                </a>
                <a class="tile" href="<?= h($tabUrl('db')) ?>">
                    <strong>Database</strong>
                    <?php if ($projectRow === null || $prefixColumnsMissing): ?>
                        <span class="muted">–</span>
                    <?php else: ?>
                        <span class="muted">
                            Test: <?= $projectRow['PrefixTest'] !== '' ? '<code>' . h($projectRow['PrefixTest']) . '</code>' : '–' ?>
                            · Prod: <?= $projectRow['PrefixProd'] !== '' ? '<code>' . h($projectRow['PrefixProd']) . '</code>' : '–' ?>
                            · Claude: <?= $projectRow['PrefixClaude'] !== '' ? '<code>' . h($projectRow['PrefixClaude']) . '</code>' : '–' ?>
                        </span>
                    <?php endif; ?>
                </a>
                <a class="tile" href="<?= h($tabUrl('claude')) ?>">
                    <strong>Tabeller til Claude</strong>
                    <span class="muted">Udtræk tabelstrukturer til Claude</span>
                </a>
            </div>

        <?php elseif ($projectTab === 'deploy'): ?>
            <?php if ($projectRow === null): ?>
                <?php $notRegistered(); ?>
            <?php else: ?>
                <p class="muted">Test: <?= h($webRoot . DIRECTORY_SEPARATOR . $projectName) ?><br>Prod: <?= h($prodRoot . DIRECTORY_SEPARATOR . $projectName) ?></p>
                <?php if ($pStatus === null): ?>
                <?php elseif ($pStatus['error'] !== ''): ?>
                    <div class="error"><?= h($pStatus['error']) ?></div>
                <?php elseif (!$pStatus['changes']): ?>
                    <p><span class="badge ok">Prod er opdateret</span> – der er ingen forskelle mellem test og prod.</p>
                <?php else: ?>
                    <?php $count = count($pStatus['changes']); ?>
                    <p><strong><?= $count ?> <?= $count === 1 ? 'fil afviger' : 'filer afviger' ?> fra prod:</strong></p>
                    <ul class="file-list">
                        <?php foreach (array_slice($pStatus['changes'], 0, 300, true) as $rel => $kind): ?>
                            <li><?= h($rel) ?> <span class="muted">(<?= h($kind) ?>)</span></li>
                        <?php endforeach; ?>
                        <?php if ($count > 300): ?><li class="muted">… og <?= $count - 300 ?> mere</li><?php endif; ?>
                    </ul>
                    <form method="post" onsubmit="return confirm(<?= h(json_encode("Deploy {$projectName} til produktion?\n{$count} filer kopieres fra test til prod.", JSON_UNESCAPED_UNICODE)) ?>);">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="deploy_run">
                        <input type="hidden" name="tilbage" value="projekt">
                        <input type="hidden" name="id" value="<?= (int)$projectRow['ID'] ?>">
                        <div class="actions"><button type="submit">Deploy <?= $count ?> <?= $count === 1 ? 'fil' : 'filer' ?> til prod</button></div>
                    </form>
                <?php endif; ?>

                <?php
                $autoState = autodeploy_state_read();
                $autoOn = autodeploy_enabled($autoState, $projectName);
                $autoCalled = (int)($autoState['kald'][$projectName] ?? 0);
                $autoLog = autodeploy_log_for($autoState, $projectName);
                $autoUrl = (auth_is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'DOMÆNE') . rtrim($scriptDir, '/') . '/autodeploy.php';
                $autoSnippet = "Gør projektet {$projectName} klar til automatisk deploy til Prod.\n\n"
                    . "Når der pushes til main, uploader GitHub-workflowet projektet til testmiljøet (public_html/Web/{$projectName}/).\n"
                    . "Bagefter skal admin-siden kopiere test til prod (public_html/Prod/{$projectName}/) med projektets udeladelser.\n\n"
                    . "Automatisk deploy slås til og fra på admin-siden, ikke i projektet. Når det er slået fra, svarer admin-siden OK uden at kopiere noget.\n\n"
                    . "Tilføj dette trin sidst i deploy-jobbet i .github/workflows/deploy.yml, efter \"Deploy via FTP\":\n\n"
                    . "      - name: Deploy til Prod\n"
                    . "        run: curl -fsS --retry 2 -X POST --data-urlencode \"projekt={$projectName}\" {$autoUrl}\n\n"
                    . "Regler:\n"
                    . "- server-dir i FTP-trinnet skal blive ved med at være public_html/Web/{$projectName}/. Upload aldrig direkte til public_html/Prod/ eller en mappe i den.\n"
                    . "- Trinnet skal ikke have nøgler eller secrets. Admin-siden deployer kun, når der lige er uploadet nyt til testmiljøet.\n"
                    . "- Fejler trinnet, fejler workflowet. Svaret fra admin-siden står i loggen.\n"
                    . "- config.php og .htaccess kopieres aldrig til prod. Andre udeladelser styres på admin-siden.\n";
                ?>
                <h3 id="autoprod" style="margin-top:26px">Automatisk deploy til Prod</h3>
                <form method="post" class="auto-toggle">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="autodeploy_toggle">
                    <input type="hidden" name="id" value="<?= (int)$projectRow['ID'] ?>">
                    <input type="hidden" name="til" value="<?= $autoOn ? '0' : '1' ?>">
                    <span class="badge <?= $autoOn ? 'ok' : '' ?>"><?= $autoOn ? 'Slået til' : 'Slået fra' ?></span>
                    <button type="submit" class="<?= $autoOn ? 'secondary' : '' ?>"><?= $autoOn ? 'Slå fra' : 'Slå til' ?></button>
                </form>
                <p class="muted">
                    <?php if ($autoOn): ?>
                        Når projektets workflow har uploadet til test, kopieres ændringerne til prod med udeladelserne nedenfor.
                    <?php else: ?>
                        Prod opdateres kun, når du deployer manuelt ovenfor.
                    <?php endif; ?>
                    <?php if ($autoCalled > 0): ?>
                        Workflowet er sat op (seneste kald <?= h(date('d.m.Y H:i', $autoCalled)) ?>).
                    <?php elseif (!$autoOn): ?>
                        Projektets workflow har endnu ikke kaldt admin-siden.
                    <?php endif; ?>
                </p>
                <?php if ($autoCalled === 0): ?>
                    <div class="<?= $autoOn ? 'error' : 'muted' ?>"><?= $autoOn ? '<strong>Virker ikke endnu:</strong> ' : '' ?>Projektets GitHub-workflow kalder ikke admin-siden, så der sker intet automatisk, selv om det er slået til her.
                        Giv instruktionen nedenfor til projektets Claude, så den tilføjer trinnet "Deploy til Prod" i workflowet.</div>
                <?php endif; ?>
                <?php if ($autoLog): ?>
                    <ul class="file-list">
                        <?php foreach ($autoLog as $entry): ?>
                            <li><span class="badge <?= ($entry['status'] ?? '') === 'ok' ? 'ok' : 'warn' ?>"><?= ($entry['status'] ?? '') === 'ok' ? 'OK' : 'Fejl' ?></span>
                                <?= h(date('d.m.Y H:i', (int)$entry['tid'])) ?> – <?= h((string)$entry['tekst']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <details class="cell-edit" style="margin-top:8px"<?= $autoCalled === 0 ? ' open' : '' ?>><summary>Instruktion til projektets Claude</summary>
                    <div class="actions" style="margin-top:6px"><button type="button" class="copy-btn" data-target="autoSnippet">Kopiér til Claude</button></div>
                    <textarea id="autoSnippet" readonly spellcheck="false" style="min-height:300px; margin-top:6px"><?= h($autoSnippet) ?></textarea>
                </details>

                <h3 id="udelad" style="margin-top:26px">Udeladelser</h3>
                <form method="post">
                    <p class="muted">
                        Markér filer og foldere, der ikke skal kopieres til produktion. En markeret folder udelader alt indhold.
                        <?= h(implode(', ', array_slice(DEPLOY_FORCED_FILES, 0, -1)) . ' og ' . DEPLOY_FORCED_FILES[count(DEPLOY_FORCED_FILES) - 1]) ?> i projektets rod er altid udeladt.
                    </p>
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="deploy_save_excludes">
                    <input type="hidden" name="id" value="<?= (int)$projectRow['ID'] ?>">

                    <?php if ($editMissing['files'] || $editMissing['folders']): ?>
                        <p><strong>Gemte udeladelser der ikke findes i test lige nu</strong></p>
                        <div class="tree" style="max-height:160px; margin-bottom:14px">
                            <?php foreach ($editMissing['folders'] as $d): ?>
                                <label><input type="checkbox" name="folders[]" value="<?= h($d) ?>" checked> <span class="folder"><?= h($d) ?>/</span></label>
                            <?php endforeach; ?>
                            <?php foreach ($editMissing['files'] as $f): ?>
                                <label><input type="checkbox" name="files[]" value="<?= h($f) ?>" checked> <span><?= h($f) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($editTree): ?>
                        <div class="tree" id="tree">
                            <?php foreach ($editTree as $node): ?>
                                <?php
                                $forced = !$node['dir'] && in_array($node['rel'], DEPLOY_FORCED_FILES, true);
                                $checked = $node['dir'] ? in_array($node['rel'], $editFolders, true) : in_array($node['rel'], $editFiles, true);
                                ?>
                                <label style="padding-left:<?= 10 + $node['depth'] * 20 ?>px" data-path="<?= h($node['rel']) ?>" data-dir="<?= $node['dir'] ? '1' : '0' ?>">
                                    <input type="checkbox"
                                           name="<?= $node['dir'] ? 'folders[]' : 'files[]' ?>"
                                           value="<?= h($node['rel']) ?>"
                                        <?= $checked || $forced ? 'checked' : '' ?>
                                        <?= $forced ? 'disabled title="Altid udeladt"' : '' ?>>
                                    <span class="<?= $node['dir'] ? 'folder' : '' ?>"><?= h($node['name']) ?><?= $node['dir'] ? '/' : '' ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($editTruncated): ?>
                            <p class="muted">Listen er afkortet ved <?= $treeLimit ?> poster.</p>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="muted">Projektmappen i Web er tom eller findes ikke.</p>
                    <?php endif; ?>

                    <div class="actions"><button type="submit">Gem udeladelser</button></div>
                </form>
            <?php endif; ?>

        <?php elseif ($projectTab === 'config'): ?>
            <?php $cc = $cfgCompare; ?>
            <div id="config-editor"></div>
            <?php if ($cfgEdit !== null): ?>
                <div class="sql-preview" id="cfg-preview" data-scroll>
                    <?php if ($cfgEdit['prefixChoice'] !== null && ($cfgEdit['params']['op'] ?? '') === 'copy'): ?>
                        <?php $pc = $cfgEdit['prefixChoice']; $pcSecret = cfg_is_secret_path(cfg_path_from_json((string)$cfgEdit['params']['path']) ?? []); ?>
                        <div class="prefix-choice">
                            <p style="margin:0 0 8px">Værdien starter med prefixet <code><?= h($pc['from']) ?></code>. Skal det skiftes til <code><?= h($pc['to']) ?></code>?</p>
                            <div class="actions" style="margin:0">
                                <?php foreach (['skift' => 'Skift prefix', 'behold' => 'Behold værdien'] as $pcValue => $pcLabel): ?>
                                    <form method="post" style="margin:0">
                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="cfgedit_preview">
                                        <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                        <input type="hidden" name="op" value="copy">
                                        <input type="hidden" name="fra" value="<?= h((string)$cfgEdit['params']['fra']) ?>">
                                        <input type="hidden" name="path" value="<?= h((string)$cfgEdit['params']['path']) ?>">
                                        <input type="hidden" name="prefix" value="<?= $pcValue ?>">
                                        <button type="submit" class="small <?= $pc['choice'] === $pcValue ? '' : 'secondary' ?>"<?= $pc['choice'] === $pcValue ? ' aria-pressed="true"' : '' ?>>
                                            <?= $pc['choice'] === $pcValue ? '✓ ' : '' ?><?= h($pcLabel) ?><?php if (!$pcSecret): ?>: <?= h($pcValue === 'skift' ? $pc['switched'] : $pc['original']) ?><?php endif; ?>
                                        </button>
                                    </form>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($cfgEdit['error'] !== ''): ?>
                        <div class="error" style="margin:0"><?= h($cfgEdit['error']) ?></div>
                        <div class="actions" style="margin-bottom:0"><a class="button secondary" href="<?= h($tabUrl('config')) ?>">Luk</a></div>
                    <?php else: ?>
                        <p style="margin-top:0"><strong><?= h($cfgEdit['title']) ?></strong></p>
                        <?php foreach ($cfgEdit['notes'] as $note): ?><p class="muted"><?= h($note) ?></p><?php endforeach; ?>
                        <?php foreach ($cfgEdit['files'] as $file): ?>
                            <p class="muted" style="margin:10px 0 4px"><?= h($file['label']) ?>:</p>
                            <div class="codediff">
                                <?php foreach ($file['diff'] as [$sign, $lineNo, $text]): ?>
                                    <div class="<?= $sign === '+' ? 'add' : ($sign === '-' ? 'del' : ($sign === '…' ? 'gap' : 'ctx')) ?>"><span class="ln"><?= $lineNo > 0 ? (int)$lineNo : '' ?></span><span class="sign"><?= h($sign) ?></span><?= h($text) ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($cfgEdit['secret']): ?><p class="muted">Hemmelige værdier er skjult med ••••••.</p><?php endif; ?>
                        <p class="muted">Der gemmes en sikkerhedskopi af <?= count($cfgEdit['files']) === 1 ? 'filen' : 'filerne' ?> i admin/config-backup før ændringen.</p>
                        <form method="post" class="actions" style="margin-bottom:0">
                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="action" value="cfgedit_apply">
                            <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                            <?php foreach ($cfgEdit['params'] as $pk => $pv): ?>
                                <?php foreach ((array)$pv as $one): ?>
                                    <input type="hidden" name="<?= h(is_array($pv) ? $pk . '[]' : $pk) ?>" value="<?= h((string)$one) ?>">
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <input type="hidden" name="fingerprint" value="<?= h($cfgEdit['fingerprint']) ?>">
                            <button type="submit">Gem ændringen</button>
                            <a class="button secondary" href="<?= h($tabUrl('config')) ?>">Fortryd</a>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach (['test', 'prod'] as $env): ?>
                <?php $c = $cc['configs'][$env]; ?>
                <?php if (!$c['exists']): ?>
                    <p class="muted"><?= h($c['label']) ?> findes ikke.</p>
                <?php elseif ($c['error'] !== ''): ?>
                    <div class="error"><?= h($c['label']) ?>: <?= h($c['error']) ?></div>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($cc['groups']): ?>
                <div class="cfg-toolbar">
                    <span>
                        <?php if ($cc['envOk']['test'] && $cc['envOk']['prod']): ?>
                            <?= $cc['diffCount'] > 0
                                ? '<span class="badge warn">' . $cc['diffCount'] . ' ' . ($cc['diffCount'] === 1 ? 'forskel' : 'forskelle') . '</span>'
                                : '<span class="badge ok">Test og prod stemmer overens</span>' ?>
                            <span class="muted">Værdier der kun afviger ved prefixet (fx <?= $projectRow !== null && $projectRow['PrefixTest'] !== '' ? h($projectRow['PrefixTest']) . ' / ' . h($projectRow['PrefixProd']) : 'testkopier af tabeller' ?>) tæller ikke som forskelle.</span>
                        <?php endif; ?>
                    </span>
                    <label class="env-choice"><input type="checkbox" id="onlyDiff"> Vis kun forskelle</label>
                </div>
                <?php if ($cc['envOk']['test'] && $cc['envOk']['prod']): ?>
                    <form method="post" id="bulkForm" class="bulk-bar">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="cfgedit_preview">
                        <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                        <input type="hidden" name="op" value="copymany">
                        <label class="env-choice"><input type="checkbox" id="pickAll"> Vælg alle forskelle</label>
                        <span class="muted" id="pickCount">0 valgt</span>
                        <button type="submit" name="fra" value="prod" class="secondary small bulk-btn" disabled>← Overfør valgte til test</button>
                        <button type="submit" name="fra" value="test" class="secondary small bulk-btn" disabled>Overfør valgte til prod →</button>
                        <?php if ($projectRow !== null && $projectRow['PrefixTest'] !== '' && $projectRow['PrefixProd'] !== ''): ?>
                            <input type="hidden" name="prefix" value="behold">
                            <label class="env-choice"><input type="checkbox" name="prefix" value="skift" checked> Skift prefix (<?= h($projectRow['PrefixTest']) ?> / <?= h($projectRow['PrefixProd']) ?>)</label>
                        <?php endif; ?>
                    </form>
                <?php endif; ?>
                <table class="list cfg-table" id="cfgTable">
                    <thead><tr><th style="width:22%">Definition</th><th>Test – Web</th><th class="arrows"></th><th>Prod</th></tr></thead>
                    <tbody>
                    <?php foreach ($cc['groups'] as $groupName => $rows): ?>
                        <tr class="group"><th colspan="4"><?= $groupName === '' ? '<span class="muted">Øverste niveau</span>' : h($groupName) ?></th></tr>
                        <?php foreach ($rows as $r): ?>
                            <?php
                            $isDiff = in_array($r['status'], ['forskel', 'kun_test', 'kun_prod'], true);
                            $keyLabel = cfg_path_label(count($r['path']) > 1 ? array_slice($r['path'], 1) : $r['path']);
                            $pathJson = cfg_path_key($r['path']);
                            $isTableRow = count($r['path']) === 2 && $r['path'][0] === 'tables';
                            ?>
                            <tr class="<?= $isDiff ? 'diff' : 'same' ?>">
                                <td>
                                    <?php if ($isDiff): ?><input type="checkbox" class="pick" form="bulkForm" name="paths[]" value="<?= h($pathJson) ?>" aria-label="Vælg <?= h($keyLabel) ?>"><?php endif; ?>
                                    <strong><?= h($keyLabel) ?></strong>
                                    <?php if ($r['status'] === 'forskel'): ?><br><span class="badge warn">forskellig</span><?php endif; ?>
                                    <?php if ($r['test'] !== null && $r['prod'] !== null): ?>
                                        <form method="post" class="cell-delete row-delete" style="margin-top:4px">
                                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="cfgedit_preview">
                                            <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                            <input type="hidden" name="op" value="delete">
                                            <input type="hidden" name="miljoer[]" value="test">
                                            <input type="hidden" name="miljoer[]" value="prod">
                                            <input type="hidden" name="path" value="<?= h($pathJson) ?>">
                                            <button type="submit" class="link-danger" title="Slet linjen i både Web og Prod">Slet i begge</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                                <?php foreach (['test', 'prod'] as $env): ?>
                                    <?php $leaf = $r[$env]; ?>
                                    <?php if ($env === 'prod'): ?>
                                        <td class="arrows">
                                            <?php if ($r['status'] !== 'ens' && $r['status'] !== 'ukendt' && $r['status'] !== 'regel'): ?>
                                                <?php foreach (['prod' => '←', 'test' => '→'] as $from => $arrow): ?>
                                                    <?php if ($r[$from] === null) { continue; } ?>
                                                    <?php if ($from === 'prod' && $r['test'] === null && $isTableRow && $dbRow !== null && is_string($r['prod']['value']) && isset($dbTableSet[$r['prod']['value']])) { continue; } ?>
                                                    <form method="post">
                                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="cfgedit_preview">
                                                        <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                                        <input type="hidden" name="op" value="copy">
                                                        <input type="hidden" name="fra" value="<?= $from ?>">
                                                        <input type="hidden" name="path" value="<?= h($pathJson) ?>">
                                                        <button type="submit" class="secondary small" title="Kopiér <?= $from === 'prod' ? 'prods værdi til test' : 'tests værdi til prod' ?>"><?= $from === 'prod' ? '← til test' : 'til prod →' ?></button>
                                                    </form>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td class="val">
                                        <?php if (!$cc['envOk'][$env]): ?>
                                            <span class="muted">–</span>
                                        <?php elseif ($leaf === null): ?>
                                            <span class="badge err">mangler</span>
                                            <?php if ($env === 'test' && $isTableRow && $dbRow !== null && is_string($r['prod']['value'] ?? null) && isset($dbTableSet[$r['prod']['value']])): ?>
                                                <form method="post" class="fix-test">
                                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="deploy_cfgtable_preview">
                                                    <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                                                    <input type="hidden" name="cfg_scope" value="test">
                                                    <input type="hidden" name="cfg_synonym" value="<?= h($r['path'][1]) ?>">
                                                    <input type="hidden" name="cfg_table" value="<?= h($r['prod']['value']) ?>">
                                                    <label class="env-choice"><input type="radio" name="cfg_mode" value="same" checked> Samme tabel</label>
                                                    <label class="env-choice"><input type="radio" name="cfg_mode" value="copy" <?= $dbRow['PrefixTest'] === '' ? 'disabled' : '' ?>> Testkopi</label>
                                                    <button type="submit" class="secondary small">Tilføj til test</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <?php if ($r['secret']): ?>
                                                <span class="badge">skjult</span>
                                            <?php else: ?>
                                                <code class="v"><?= h(strlen($leaf['src']) > 300 ? substr($leaf['src'], 0, 300) . ' …' : $leaf['src']) ?></code>
                                            <?php endif; ?>
                                            <?php if ($isTableRow && $dbRow !== null && is_string($leaf['value']) && !isset($dbTableSet[$leaf['value']])): ?>
                                                <span class="badge err">findes ikke i databasen</span>
                                            <?php endif; ?>
                                            <?php if ($env === 'test' && $r['note'] !== ''): ?>
                                                <span class="badge <?= $r['note'] === 'samme tabel' ? 'warn' : 'ok' ?>"><?= h(['testkopi' => 'testkopi', 'prefix' => 'prefix-regel', 'samme tabel' => 'samme tabel som prod'][$r['note']] ?? $r['note']) ?></span>
                                            <?php endif; ?>
                                            <?php [$formType, $formValue] = cfg_leaf_form_value($leaf); if ($r['secret']) { $formType = 'tekst'; $formValue = ''; } ?>
                                            <div class="cell-actions">
                                            <details class="cell-edit">
                                                <summary>Ret</summary>
                                                <form method="post" class="edit-form">
                                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="cfgedit_preview">
                                                    <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                                    <input type="hidden" name="op" value="edit">
                                                    <input type="hidden" name="miljo" value="<?= $env ?>">
                                                    <input type="hidden" name="path" value="<?= h($pathJson) ?>">
                                                    <select name="type" class="type-select">
                                                        <?php foreach (['tekst' => 'Tekst', 'tal' => 'Tal', 'sand' => 'true', 'falsk' => 'false', 'null' => 'null', 'php' => 'PHP-udtryk'] as $tv => $tl): ?>
                                                            <option value="<?= $tv ?>" <?= $formType === $tv ? 'selected' : '' ?>><?= $tl ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <input type="<?= $r['secret'] ? 'password' : 'text' ?>" name="vaerdi" value="<?= h($formValue) ?>" autocomplete="off" <?= $r['secret'] ? 'placeholder="Ny værdi"' : '' ?>>
                                                    <button type="submit" class="small">Vis ændring</button>
                                                </form>
                                            </details>
                                            <form method="post" class="cell-delete">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="cfgedit_preview">
                                                <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                                <input type="hidden" name="op" value="delete">
                                                <input type="hidden" name="miljoer[]" value="<?= $env ?>">
                                                <input type="hidden" name="path" value="<?= h($pathJson) ?>">
                                                <button type="submit" class="link-danger" title="Slet linjen i <?= $cfgEnvLabels[$env] ?>/config.php">Slet</button>
                                            </form>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php elseif ($cc['envOk']['test'] || $cc['envOk']['prod']): ?>
                <p class="muted">Config-filerne har ingen definitioner endnu.</p>
            <?php endif; ?>

            <?php if ($cc['envOk']['test'] || $cc['envOk']['prod']): ?>
                <h3 id="cfg-tilfoej" style="margin-top:26px">Tilføj ny definition</h3>
                <form method="post" class="cfg-add">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="cfgedit_preview">
                    <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                    <input type="hidden" name="op" value="add">
                    <div>
                        <label for="cfgSti">Nøgle</label>
                        <input type="text" id="cfgSti" name="sti" required list="cfgGroups" placeholder="Fx mail.emne" pattern="[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*"
                               value="<?= h(($cfgEdit['params']['op'] ?? '') === 'add' ? (string)($cfgEdit['params']['sti'] ?? '') : '') ?>">
                        <datalist id="cfgGroups">
                            <?php foreach ($cc['groupPaths'] as $gp): ?><option value="<?= h($gp) ?>."></option><?php endforeach; ?>
                        </datalist>
                    </div>
                    <div>
                        <label for="cfgType">Type</label>
                        <select id="cfgType" name="type" class="type-select">
                            <?php foreach (['tekst' => 'Tekst', 'tal' => 'Tal', 'sand' => 'true', 'falsk' => 'false', 'null' => 'null', 'php' => 'PHP-udtryk'] as $tv => $tl): ?>
                                <option value="<?= $tv ?>"><?= $tl ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="cfgVaerdi">Værdi</label>
                        <input type="text" id="cfgVaerdi" name="vaerdi" autocomplete="off">
                    </div>
                    <div>
                        <label>Tilføj i</label>
                        <label class="env-choice"><input type="checkbox" name="miljoer[]" value="test" checked <?= $cc['envOk']['test'] ? '' : 'disabled' ?>> Test</label>
                        <label class="env-choice"><input type="checkbox" name="miljoer[]" value="prod" checked <?= $cc['envOk']['prod'] ? '' : 'disabled' ?>> Prod</label>
                    </div>
                    <div><button type="submit" class="secondary">Vis ændring</button></div>
                </form>
                <p class="muted">Skriv nøglen med punktum mellem niveauerne, fx <code>mail.emne</code> eller <code>tables.kunder</code>. Mangler en gruppe, oprettes den. Alle ændringer vises, før de gemmes.</p>
            <?php endif; ?>

            <?php if ($dbRow !== null && $cfgView !== null && $cfgView['test']['exists'] && $cfgView['prod']['exists']): ?>
                <h3 id="config-tabeller" style="margin-top:26px">Tilføj tabel fra databasen</h3>
                <?php if (!$cfgView['all']): ?>
                    <p class="muted">Der er ingen tabeller i databasen.</p>
                <?php else: ?>
                    <?php
                    $cfgCandidateOptions = array_map(static fn(string $t): array => [$t, $t], $cfgView['candidates']);
                    $cfgShowAll = !$cfgView['candidates'] || ($cfgInput['table'] !== '' && !in_array($cfgInput['table'], $cfgView['candidates'], true));
                    ?>
                    <form method="post" class="cfg-form">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="deploy_cfgtable_preview">
                        <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                        <div>
                            <label for="cfg_table">Produktionstabel</label>
                            <select id="cfg_table" name="cfg_table" required data-prod-prefix="<?= h($dbRow['PrefixProd']) ?>"
                                    data-candidates="<?= h(json_encode($cfgCandidateOptions, JSON_UNESCAPED_UNICODE)) ?>"
                                    data-all="<?= h(json_encode($cfgView['all'], JSON_UNESCAPED_UNICODE)) ?>">
                                <?php foreach ($cfgShowAll ? $cfgView['all'] : $cfgCandidateOptions as [$t, $label]): ?>
                                    <option value="<?= h($t) ?>" <?= $cfgInput['table'] === $t ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label class="env-choice" style="margin-top:6px; font-size:13px">
                                <input type="checkbox" id="cfgShowAll" <?= $cfgShowAll ? 'checked' : '' ?>>
                                Vis alle tabeller i databasen (<?= count($cfgView['all']) ?>)
                            </label>
                            <?php if (!$cfgView['candidates']): ?>
                                <p class="muted" style="margin:4px 0 0">Alle <?= $dbRow['PrefixProd'] !== '' ? 'tabeller med prefixet ' . h($dbRow['PrefixProd']) : 'tabeller' ?> står allerede i Prod/config.php.</p>
                            <?php endif; ?>
                        </div>
                        <div>
                            <label for="cfg_synonym">Synonym (bruges i koden)</label>
                            <input type="text" id="cfg_synonym" name="cfg_synonym" required maxlength="64" pattern="[A-Za-z_][A-Za-z0-9_]*" value="<?= h($cfgInput['synonym']) ?>">
                        </div>
                        <div>
                            <label>Test skal pege på</label>
                            <label class="env-choice"><input type="radio" name="cfg_mode" value="same" <?= $cfgInput['mode'] !== 'copy' ? 'checked' : '' ?>> Samme tabel</label>
                            <label class="env-choice"><input type="radio" name="cfg_mode" value="copy" <?= $cfgInput['mode'] === 'copy' ? 'checked' : '' ?> <?= $dbRow['PrefixTest'] === '' ? 'disabled' : '' ?>>
                                En testkopi<?= $dbRow['PrefixTest'] !== '' ? ' (' . h($dbRow['PrefixTest']) . '…)' : ' (kræver testprefix)' ?></label>
                        </div>
                        <div><button type="submit" class="secondary">Vis ændringer</button></div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($cfgPlan !== null): ?>
                <div class="sql-preview" data-scroll>
                    <?php if ($cfgPlan['error'] !== ''): ?>
                        <div class="error" style="margin:0"><?= h($cfgPlan['error']) ?></div>
                    <?php else: ?>
                        <p><strong>Disse ændringer udføres<?= $cfgPlan['scope'] === 'test' ? ' (synonymet ' . h($cfgPlan['synonym']) . ' tilføjes kun i test)' : '' ?>:</strong></p>
                        <?php if ($cfgPlan['sql']): ?>
                            <p class="muted">1. Testkopien <code><?= h($cfgPlan['testTable']) ?></code> oprettes med data fra <code><?= h($cfgPlan['table']) ?></code>:</p>
                            <ol class="sql-list">
                                <?php foreach ($cfgPlan['sql'] as $statement): ?>
                                    <li><pre><?= h($statement) ?>;</pre></li>
                                <?php endforeach; ?>
                            </ol>
                        <?php elseif ($cfgPlan['mode'] === 'copy'): ?>
                            <p class="muted">Testkopien <code><?= h($cfgPlan['testTable']) ?></code> findes allerede og bruges uændret. Der udføres ingen SQL.</p>
                        <?php endif; ?>
                        <?php foreach ($cfgPlan['files'] as $file): ?>
                            <p class="muted" style="margin:10px 0 4px"><?= h($file['label']) ?> får i <code>'tables'</code> linjen:</p>
                            <ol class="sql-list" style="list-style:none; padding-left:0"><li><pre><?= h($file['line']) ?></pre></li></ol>
                        <?php endforeach; ?>
                        <p class="muted">Der gemmes en sikkerhedskopi af <?= count($cfgPlan['files']) === 1 ? 'config-filen' : 'begge config-filer' ?> i admin/config-backup.</p>
                        <form method="post" onsubmit="return confirm(<?= h(json_encode("Tilføj {$cfgPlan['synonym']} til config.php i " . ($cfgPlan['scope'] === 'test' ? 'Web (test)' : 'Prod og Web') . ($cfgPlan['sql'] ? " og opret testkopien {$cfgPlan['testTable']}" : '') . '?', JSON_UNESCAPED_UNICODE)) ?>);">
                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="action" value="deploy_cfgtable_apply">
                            <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                            <input type="hidden" name="cfg_table" value="<?= h($cfgPlan['table']) ?>">
                            <input type="hidden" name="cfg_synonym" value="<?= h($cfgPlan['synonym']) ?>">
                            <input type="hidden" name="cfg_mode" value="<?= h($cfgPlan['mode']) ?>">
                            <input type="hidden" name="cfg_scope" value="<?= h($cfgPlan['scope']) ?>">
                            <input type="hidden" name="fingerprint" value="<?= h($cfgPlan['fingerprint']) ?>">
                            <div class="actions"><button type="submit" class="danger">Udfør ændringerne</button></div>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

        <?php elseif ($projectTab === 'db'): ?>
            <?php if ($projectRow === null): ?>
                <?php $notRegistered(); ?>
            <?php elseif ($prefixColumnsMissing): ?>
                <div class="error">Kolonnerne til tabelprefixer mangler i Deploy-tabellen. Kør denne SQL i databasen (fx i phpMyAdmin) og genindlæs siden:</div>
                <ol class="sql-list"><li><pre><?= h($prefixAlterSql) ?></pre></li></ol>
            <?php else: ?>
                <?php if ($dbToolError !== ''): ?><div class="error"><?= h($dbToolError) ?></div><?php endif; ?>

                <h3>Tabelprefixer</h3>
                <form method="post" class="prefix-form">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="deploy_save_prefixes">
                    <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                    <div>
                        <label for="prefix_test">Testprefix</label>
                        <input type="text" id="prefix_test" name="prefix_test" value="<?= h($dbRow['PrefixTest']) ?>" maxlength="64" pattern="[A-Za-z0-9_]*" placeholder="Fx test_hnp_">
                    </div>
                    <div>
                        <label for="prefix_prod">Produktionsprefix</label>
                        <input type="text" id="prefix_prod" name="prefix_prod" value="<?= h($dbRow['PrefixProd']) ?>" maxlength="64" pattern="[A-Za-z0-9_]*" placeholder="Fx hnp_">
                    </div>
                    <div>
                        <label for="prefix_claude">Claudes prefix (fjernes)</label>
                        <input type="text" id="prefix_claude" name="prefix_claude" value="<?= h($dbRow['PrefixClaude']) ?>" maxlength="64" pattern="[A-Za-z0-9_]*" placeholder="Fx tbl_">
                    </div>
                    <div><button type="submit">Gem prefixer</button></div>
                </form>
                <p class="muted">Tabellerne i config.php redigeres under <a href="<?= h($tabUrl('config')) ?>">config.php</a>.</p>

                <h3 style="margin-top:26px">SQL fra Claude → produktion</h3>
                <?php if ($dbRow['PrefixClaude'] === '' || $dbRow['PrefixProd'] === ''): ?>
                    <p class="muted">Udfyld Claudes prefix og produktionsprefix ovenfor for at bruge denne funktion.</p>
                <?php else: ?>
                    <p class="muted">
                        Tabelnavne der starter med <code><?= h($dbRow['PrefixClaude']) ?></code> får i stedet prefixet <code><?= h($dbRow['PrefixProd']) ?></code>.
                        Kun tabelnavne ændres – kolonner, aliaser, tekst i anførselstegn og kommentarer ændres ikke.
                        Intet udføres, før du har set resultatet og trykket på knappen.
                    </p>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="deploy_sql_preview">
                        <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                        <textarea name="claude_sql" class="sql-input" spellcheck="false" placeholder="Indsæt SQL-koden fra Claude her"><?= h($sqlInput) ?></textarea>
                        <div class="actions"><button type="submit" class="secondary">Vis SQL til produktion</button></div>
                    </form>

                    <?php if ($sqlPreview !== null): ?>
                        <?php $statementCount = count($sqlPreview['statements']); ?>
                        <div class="sql-preview" data-scroll>
                            <p><strong>Denne SQL udføres på databasen (<?= $statementCount ?> <?= $statementCount === 1 ? 'sætning' : 'sætninger' ?>):</strong></p>
                            <?php if ($sqlPreview['tables']): ?>
                                <p class="muted">Tabeller efter omdøbning:
                                    <?php foreach ($sqlPreview['tables'] as $t): ?>
                                        <span class="badge <?= isset($dbTableSet[$t]) ? 'warn' : 'ok' ?>"><?= h($t) ?> – <?= isset($dbTableSet[$t]) ? 'findes' : 'ny' ?></span>
                                    <?php endforeach; ?>
                                </p>
                            <?php else: ?>
                                <div class="error">Der blev ikke fundet nogen tabelnavne, der starter med <?= h($dbRow['PrefixClaude']) ?>. Tjek Claudes prefix.</div>
                            <?php endif; ?>
                            <?php if ($sqlPreview['untouched']): ?>
                                <p class="muted">Ikke ændret (kolonner og aliaser med prefixet):
                                    <?php foreach ($sqlPreview['untouched'] as $name): ?>
                                        <code><?= h($name) ?></code>
                                    <?php endforeach; ?>
                                </p>
                            <?php endif; ?>
                            <ol class="sql-list">
                                <?php foreach ($sqlPreview['statements'] as $statement): ?>
                                    <li><pre><?= h($statement) ?>;</pre></li>
                                <?php endforeach; ?>
                            </ol>
                            <?php if ($statementCount > 0): ?>
                                <form method="post" onsubmit="return confirm(<?= h(json_encode("Udfør {$statementCount} SQL-sætninger på databasen?\nÆndringer af tabeller kan ikke rulles tilbage.", JSON_UNESCAPED_UNICODE)) ?>);">
                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="action" value="deploy_sql_execute">
                                    <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                                    <input type="hidden" name="claude_sql" value="<?= h($sqlInput) ?>">
                                    <input type="hidden" name="fingerprint" value="<?= h($sqlPreview['fingerprint']) ?>">
                                    <div class="actions"><button type="submit" class="danger">Udfør <?= $statementCount ?> <?= $statementCount === 1 ? 'sætning' : 'sætninger' ?> på databasen</button></div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <h3 style="margin-top:26px">Kopiér produktion → test</h3>
                <?php if ($copyPlan === null): ?>
                    <p class="muted">Udfyld test- og produktionsprefix ovenfor for at bruge denne funktion.</p>
                <?php elseif ($copyPlan['error'] !== ''): ?>
                    <p class="muted"><?= h($copyPlan['error']) ?></p>
                <?php elseif (!$copyPlan['pairs']): ?>
                    <p class="muted">Der er ingen tabeller, der starter med <?= h($dbRow['PrefixProd']) ?>.</p>
                <?php else: ?>
                    <details class="inline">
                        <summary><?= count($copyPlan['pairs']) ?> produktionstabeller kan kopieres til test – vis plan</summary>
                        <p class="muted">
                            Alle tabeller med prefixet <code><?= h($dbRow['PrefixProd']) ?></code> kopieres fuldstændigt (struktur og data) til tabeller med prefixet <code><?= h($dbRow['PrefixTest']) ?></code>.
                            Eksisterende testtabeller slettes først. Testtabeller uden en tilsvarende produktionstabel røres ikke.
                            <code>CREATE TABLE … LIKE</code> kopierer kolonner og indeks, men ikke fremmednøgler og triggere.
                        </p>
                        <table class="list">
                            <thead><tr><th>Produktionstabel</th><th>Testtabel</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($copyPlan['pairs'] as [$prod, $test, $testExists]): ?>
                                <tr>
                                    <td class="paths"><?= h($prod) ?></td>
                                    <td class="paths"><?= h($test) ?></td>
                                    <td><span class="badge <?= $testExists ? 'warn' : 'ok' ?>"><?= $testExists ? 'slettes og genskabes' : 'oprettes' ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if ($copyPlan['skipped']): ?>
                            <p class="muted">Springes over: <?= h(implode('; ', $copyPlan['skipped'])) ?></p>
                        <?php endif; ?>
                        <p style="margin-top:14px"><strong>Denne SQL udføres (<?= count($copyPlan['statements']) ?> sætninger):</strong></p>
                        <ol class="sql-list">
                            <?php foreach ($copyPlan['statements'] as $statement): ?>
                                <li><pre><?= h($statement) ?>;</pre></li>
                            <?php endforeach; ?>
                        </ol>
                        <form method="post" onsubmit="return confirm(<?= h(json_encode('Slet ' . count(array_filter($copyPlan['pairs'], static fn($p) => $p[2])) . ' testtabeller og kopiér ' . count($copyPlan['pairs']) . " produktionstabeller til test?\nData i testtabellerne går tabt.", JSON_UNESCAPED_UNICODE)) ?>);">
                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="action" value="deploy_copy_prod_test">
                            <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                            <input type="hidden" name="fingerprint" value="<?= h(sql_fingerprint($copyPlan['statements'])) ?>">
                            <div class="actions"><button type="submit" class="danger">Kopiér <?= count($copyPlan['pairs']) ?> produktionstabeller til test</button></div>
                        </form>
                    </details>
                <?php endif; ?>
            <?php endif; ?>

        <?php elseif ($projectTab === 'claude'): ?>
            <?= $mysqlHtml ?>

        <?php elseif ($projectTab === 'adgang'): ?>
            <?php if (!$authReady): ?>
                <p class="muted">Brugertabellerne findes ikke endnu (se øverst på siden).</p>
            <?php else: ?>
                <?php $projectAccess = $authAccessByProject[strtolower($projectName)] ?? []; ?>
                <p class="muted">Brugere med adgang til <?= h($projectName) ?> i både test og prod. Nummeret bestemmer, hvad brugeren ser (fx hvilket budget). Admin har altid adgang og kan vælge nummer.</p>
                <?php if ($projectAccess): ?>
                    <table class="list">
                        <thead><tr><th>Bruger</th><th>Nummer</th><th>Beskrivelse</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($projectAccess as $a): ?>
                            <tr>
                                <td><?= h((string)($authUserNames[(int)$a['BrugerID']] ?? '?')) ?></td>
                                <td><strong><?= (int)$a['Nummer'] ?></strong></td>
                                <td><?= h((string)$a['Beskrivelse']) ?></td>
                                <td class="access-actions">
                                    <div class="cell-actions">
                                        <details class="cell-edit">
                                            <summary>Ret</summary>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="adgang_save">
                                                <input type="hidden" name="id" value="<?= (int)$a['ID'] ?>">
                                                <input type="hidden" name="tilbage_projekt" value="<?= h($projectName) ?>">
                                                <input type="number" name="nummer" value="<?= (int)$a['Nummer'] ?>" min="1" required aria-label="Nummer">
                                                <input type="text" name="beskrivelse" value="<?= h((string)$a['Beskrivelse']) ?>" maxlength="100" placeholder="Beskrivelse" aria-label="Beskrivelse">
                                                <button type="submit" class="small">Gem</button>
                                            </form>
                                        </details>
                                        <form method="post" class="cell-delete">
                                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="adgang_remove">
                                            <input type="hidden" name="id" value="<?= (int)$a['ID'] ?>">
                                            <input type="hidden" name="tilbage_projekt" value="<?= h($projectName) ?>">
                                            <button type="submit" class="link-danger">Fjern</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="muted">Ingen brugere har adgang endnu.</p>
                <?php endif; ?>

                <?php if ($authUsers): ?>
                    <h3 style="margin-top:22px">Giv adgang</h3>
                    <form method="post" class="access-form">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="adgang_add">
                        <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                        <input type="hidden" name="tilbage_projekt" value="<?= h($projectName) ?>">
                        <div><label for="accUser">Bruger</label>
                            <select id="accUser" name="bruger_id" required>
                                <?php foreach ($authUsers as $u): ?><option value="<?= (int)$u['ID'] ?>"><?= h((string)$u['Navn']) ?></option><?php endforeach; ?>
                            </select></div>
                        <div><label for="accNr">Nummer</label><input type="number" id="accNr" name="nummer" min="1" required></div>
                        <div><label for="accDesc">Beskrivelse</label><input type="text" id="accDesc" name="beskrivelse" maxlength="100" placeholder="Fx Annes budget"></div>
                        <div><button type="submit">Giv adgang</button></div>
                    </form>
                <?php else: ?>
                    <p class="muted">Opret først brugere under <a href="#brugere">Brugere</a>.</p>
                <?php endif; ?>

                <h3 style="margin-top:22px">Brug i projektets kode</h3>
                <p class="muted">Sæt dette øverst i projektets sider (før output og før en evt. session_start()). Det virker i både Web og Prod.</p>
                <div class="actions"><button type="button" class="copy-btn" data-target="adgangSnippet">Kopiér til Claude</button></div>
                <textarea id="adgangSnippet" readonly spellcheck="false" style="min-height:360px"><?= h("<?php
"
                    . "// Adgang: enheden skal være tilmeldt, og brugeren skal have adgang til {$projectName}.
"
                    . "require dirname(__DIR__, 2) . '/Web/admin/adgang.php';
"
                    . "\$bruger = adgang_kraev();
"
                    . "// \$bruger['nummer']  – det nummer brugeren ser (int, eller null for admin uden valgt nummer)
"
                    . "// \$bruger['numre']   – alle numre brugeren har adgang til: [['nummer' => 12, 'beskrivelse' => '…'], …]
"
                    . "// \$bruger['navn'], \$bruger['email'], \$bruger['admin'] (bool), \$bruger['miljo'] ('test' eller 'prod')
"
                    . "// Brug ALTID nummeret i SQL, fx: WHERE BudgetID = :nummer

"
                    . "// Valg af nummer (vises kun, hvis brugeren har flere numre eller er admin):
"
                    . "echo adgang_vaelger();\n\n"
                    . "// Menu (samme design i alle projekter): sæt den øverst til højre i sidehovedet.\n"
                    . "// Projektet bestemmer kun ikonet (tom tekst = standardikon med tre streger) og placeringen via class:\n"
                    . "echo adgang_dropdown('', 'projekt-menu');\n"
                    . "// fx: echo adgang_dropdown('<svg viewBox=\"0 0 24 24\" width=\"24\" height=\"24\">...</svg>', 'projekt-menu');\n"
                    . "// CSS i projektet: .projekt-menu { margin-left:auto; }  .projekt-menu .adgang-ikon { color:#fff; }\n") ?></textarea>
            <?php endif; ?>

        <?php elseif ($projectTab === 'dashboard'): ?>
            <?php
            $dbWeb = is_file($webRoot . DIRECTORY_SEPARATOR . $projectName . '/dashboard.php');
            $dbProd = is_file($prodRoot . DIRECTORY_SEPARATOR . $projectName . '/dashboard.php');
            $alleIkoner = dashboard_ikoner();
            $ikonListe = '';
            foreach ($alleIkoner as $iNavn => $i) {
                $ikonListe .= "- {$iNavn}: {$i['beskrivelse']}\n";
            }
            $ikonListe = rtrim($ikonListe);
            $ikonForslag = dashboard_ikon_forslag(array_filter([
                'test' => deploy_project_dir($webRoot, $projectName),
                'prod' => deploy_project_dir($prodRoot, $projectName),
            ]));
            $dashSnippet = "Lav fliser til det fælles dashboard for projektet {$projectName}.\n\n"
                . "Dashboardet (admin/dashboard.php) vises fx på en tablet, der altid er tændt. Admin-siden tegner fliserne; projektet leverer kun indholdet.\n"
                . "Opret filen dashboard.php i projektets rod:\n\n"
                . "<?php\n"
                . "declare(strict_types=1);\n"
                . "require dirname(__DIR__, 2) . '/Web/admin/dashboard_lib.php';   // virker fra både Web/{$projectName} og Prod/{$projectName}\n\n"
                . "dashboard_fliser([\n"
                . "    'eksempel' => [\n"
                . "        'titel'    => 'Kort titel',\n"
                . "        'type'     => 'tal',      // tal | liste | graf | tekst\n"
                . "        'str'      => '1x1',      // standardstørrelse: 1x1 | 2x1 | 1x2 | 2x2 (bredde x højde)\n"
                . "        'interval' => 300,        // sekunder mellem opdateringer (mindst 15)\n"
                . "        'adgang'   => false,      // true: kun for enheder med adgang til projektet\n"
                . "        'ikon'     => 'temperatur', // valgfrit ikon foran titlen\n"
                . "        // valgfrit: 'trin' => 7, 'tilbage' => 15 – tryk på flisen bladrer trin 0…6, og efter 15 sek. går den tilbage til trin 0.\n"
                . "        // Så får data-funktionen trinnet som 2. argument: function (?array \$bruger, int \$trin): array\n"
                . "        // valgfrit: tryk på flisen åbner en betjeningsside med valg og knapper (kræver adgang til projektet):\n"
                . "        // 'betjening' => fn(?array \$bruger): array => ['tekst' => …, 'valg' => [['navn' => 'scenarie', 'tekst' => 'Scenarie', 'valgt' => '3',\n"
                . "        //     'muligheder' => [['vaerdi' => '3', 'tekst' => 'Nat'], …], 'handling' => 'scenarie']],\n"
                . "        //     'knapper' => [['handling' => 'start', 'tekst' => 'Start nu', 'ikon' => 'afspil', 'bekraeft' => true]]],\n"
                . "        // 'handling'  => function (?array \$bruger, string \$handling, array \$vaerdier): array { … return ['besked' => 'Gemt.', 'luk' => false]; },\n"
                . "        //     Kast DashboardFejl('tekst') for en fejl, brugeren skal se. Se dashboard_lib.php for detaljer.\n"
                . "        // 'knap' => ['handling' => 'opdater', 'tekst' => 'Opdatér status', 'ikon' => 'opdater'] – lille ikonknap på flisens forside\n"
                . "        'data'     => function (?array \$bruger): array {   // \$bruger = adgang_bruger(), null for ukendt enhed\n"
                . "            return ['vaerdi' => 21.5, 'enhed' => '°C', 'tekst' => 'Stuen', 'status' => 'ok', 'ikon' => 'temperatur'];\n"
                . "        },\n"
                . "    ],\n"
                . "]);\n\n"
                . "Data pr. type (* = krævet):\n"
                . "- tal:   vaerdi*, enhed, tekst, status, ikon, detaljer => [['tekst' => '08:36'*, 'ikon' => 'solopgang', 'status' => …], …] (højst 4 små felter nederst; status farver ikonet)\n"
                . "- liste: linjer* => [['tekst' => …*, 'vaerdi' => …, 'status' => …, 'ikon' => …], …] (højst 16 linjer; linjer, der ikke er plads til, skæres fra forneden)\n"
                . "- graf, én serie: punkter* => [['x' => etiket*, 'y' => tal*], …], form ('linje' eller 'soejler'), min, max, markering (index for \"nu\"), vaerdi, enhed, tekst, status, ikon, akser (true: tal på y-aksen)\n"
                . "- graf, flere serier (fx temperaturkurve med nedbørssøjler): x* => [etiket, …], xenhed (fx 'kl.'), markering, vaerdi, tekst, status, ikon,\n"
                . "  serier* => [['navn' => 'Temperatur', 'enhed' => '°C', 'form' => 'linje', 'akse' => 'venstre', 'farve' => 'orange', 'vaerdier'* => [tal eller null, …], 'vaerdi' => '5° – 8°'],\n"
                . "              ['navn' => 'Nedbør', 'enhed' => 'mm', 'form' => 'soejler', 'akse' => 'hoejre', 'farve' => 'blaa', 'vaerdier' => […], 'max' => 2]]\n"
                . "  Højst 4 serier på to y-akser (venstre/hoejre); hver akse får tal og enhed. Søjler starter ved 0; null giver et hul i kurven.\n"
                . "  farve: blaa, orange, groen, gul, roed, lilla, cyan eller graa. 'vaerdi' vises i forklaringen (ellers værdien ved markering). min/max fastlåser aksen.\n"
                . "- tekst: tekst*, undertekst, status, ikon\n"
                . "status: 'ok' (grøn), 'advarsel' (gul), 'fejl' (rød) eller 'neutral'. Tal formateres automatisk med dansk komma.\n\n"
                . "Ikoner: angiv kun et navn fra det fælles ikonsæt; dashboardet tegner ikonet i samme stil på alle fliser og farver det efter status.\n"
                . "Ikonet står foran værdien (tal, graf), teksten (tekst) eller linjen (liste); 'ikon' i flisens definition står foran titlen.\n"
                . "Vejrikoner kan få '-nat' (fx 'regnbyger-nat'); findes der ikke et natikon, bruges dagikonet. Ukendte navne vises ikke.\n"
                . "Ikonerne i sættet nu:\n" . $ikonListe . "\n\n"
                . "Mangler der et ikon, så foreslå det i filen dashboard-ikoner.json i projektets rod (admin godkender det i projektets Dashboard-fane):\n"
                . "{\n"
                . "  \"varmepumpe\": {\"beskrivelse\": \"Varmepumpe set forfra\", \"svg\": \"<rect x=\\\"3\\\" y=\\\"4\\\" width=\\\"18\\\" height=\\\"16\\\" rx=\\\"2\\\"/><path d=\\\"M8 12h8\\\"/>\"}\n"
                . "}\n"
                . "Krav til et forslag: navn med små bogstaver, tal og bindestreg; tegnet på 24×24 som streger (ingen fyld, farver, tekst eller billeder);\n"
                . "kun path, circle, ellipse, rect, line, polyline og polygon. Tegn i samme stil som sættet (2 px streg, runde ender, luft til kanten).\n"
                . "Brug ikonet i fliserne med det samme: indtil det er godkendt, vises det bare ikke.\n\n"
                . "Regler:\n"
                . "- Lav 1–5 fliser med det vigtigste fra projektet, set fra en skærm på væggen: et tal eller en status, man forstår på to sekunder.\n"
                . "- Fliserne har intet eget design, ingen HTML og ingen JavaScript. Dashboardet bestemmer udseendet.\n"
                . "- data-funktionen skal være hurtig (under 1 sek.) og må ikke ændre noget. Brug projektets eksisterende funktioner, config og cache.\n"
                . "- Brug 'adgang' => true for personlige data; kræver data et nummer, så brug \$bruger['nummer'].\n"
                . "- Vælg interval efter hvor tit data ændrer sig (fx 60 for målinger, 900 for vejrudsigter).\n"
                . "- Test med {$projectName}/dashboard.php?liste og {$projectName}/dashboard.php?flise=<id> i testmiljøet.\n"
                . "- Fliserne vælges og placeres på dashboardet (✎ nederst til højre). Med ?miljo=test vises testmiljøets fliser.\n";
            ?>
            <p>
                Test: <?= $dbWeb ? '<span class="badge ok">dashboard.php findes</span> <a href="' . h($webUrl . '/' . rawurlencode($projectName) . '/dashboard.php?liste') . '">vis fliser</a>' : '<span class="badge">ingen fliser</span>' ?>
                &nbsp; Prod: <?= $dbProd ? '<span class="badge ok">dashboard.php findes</span> <a href="' . h($prodUrl . '/' . rawurlencode($projectName) . '/dashboard.php?liste') . '">vis fliser</a>' : '<span class="badge">ingen fliser</span>' ?>
            </p>
            <p class="muted">Projektet leverer fliser til <a href="dashboard.php">dashboardet</a> med filen dashboard.php i sin rod. Fliserne vælges på selve dashboardet (✎ nederst til højre); <a href="dashboard.php?miljo=test">testmiljøets fliser</a>.</p>
            <div class="actions"><button type="button" class="copy-btn" data-target="dashSnippet">Kopiér til Claude</button></div>
            <textarea id="dashSnippet" readonly spellcheck="false" style="min-height:420px"><?= h($dashSnippet) ?></textarea>

            <h3 id="ikoner" style="margin-top:26px">Ikonforslag fra <?= h($projectName) ?></h3>
            <?php if (!$ikonForslag): ?>
                <p class="muted">Projektet foreslår ingen ikoner. Forslag lægges i <code><?= h(DASHBOARD_IKON_FORSLAG) ?></code> i projektets rod (se instruktionen ovenfor).</p>
            <?php else: ?>
                <div class="table-scroll"><table class="plads-table ikon-tabel">
                    <thead><tr><th>Forslag</th><th>Navn</th><th>Beskrivelse</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($ikonForslag as $fNavn => $f): ?>
                        <?php
                        $iSat = $alleIkoner[$fNavn] ?? null;
                        $iGrund = $iSat !== null && !$iSat['ekstra'];
                        $iSamme = $iSat !== null && $iSat['svg'] === $f['svg'];
                        ?>
                        <tr>
                            <td class="ikon-vis"><?= dashboard_ikon_svg($f['svg'], 40) ?></td>
                            <td><code><?= h($fNavn) ?></code><br><span class="muted"><?= h(implode(', ', $f['miljoer'])) ?></span></td>
                            <td><?= h($f['beskrivelse']) ?></td>
                            <td>
                                <?php if ($iSamme): ?><span class="badge ok">Godkendt</span>
                                <?php elseif ($iGrund): ?><span class="badge warn">Navnet findes i grundsættet</span>
                                <?php elseif ($iSat !== null): ?><span class="badge warn">Ændret</span> <span class="ikon-vis"><?= dashboard_ikon_svg($iSat['svg'], 24) ?></span> nu
                                <?php else: ?><span class="badge">Nyt</span><?php endif; ?>
                            </td>
                            <td>
                                <?php if (!$iSamme && !$iGrund): ?>
                                    <form method="post" style="margin:0">
                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="ikon_godkend">
                                        <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                        <input type="hidden" name="ikon" value="<?= h($fNavn) ?>">
                                        <button type="submit" class="small"><?= $iSat !== null ? 'Erstat' : 'Godkend' ?></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>

            <h3 style="margin-top:26px">Det fælles ikonsæt (<?= count($alleIkoner) ?>)</h3>
            <div class="ikon-galleri">
                <?php foreach ($alleIkoner as $iNavn => $i): ?>
                    <div class="ikon-kort" title="<?= h($i['beskrivelse']) ?>">
                        <?= dashboard_ikon_svg($i['svg'], 28) ?>
                        <code><?= h($iNavn) ?></code>
                        <?php if ($i['ekstra']): ?>
                            <?php $ex = dashboard_ikoner_ekstra()[$iNavn] ?? []; ?>
                            <span class="muted">fra <?= h((string)($ex[2] ?? '?')) ?></span>
                            <form method="post" style="margin:0" onsubmit="return confirm('Fjern ikonet <?= h($iNavn) ?> fra sættet?');">
                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="action" value="ikon_fjern">
                                <input type="hidden" name="projekt" value="<?= h($projectName) ?>">
                                <input type="hidden" name="ikon" value="<?= h($iNavn) ?>">
                                <button type="submit" class="small secondary">Fjern</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

        <?php elseif ($projectTab === 'indstillinger'): ?>
            <?php if ($projectRow !== null): ?>
                <h3>Beskrivelse</h3>
                <form method="post" class="add-form" style="grid-template-columns:minmax(180px,1fr) auto; margin-top:6px">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="deploy_save_description">
                    <input type="hidden" name="id" value="<?= (int)$projectRow['ID'] ?>">
                    <div><input type="text" name="beskrivelse" maxlength="1000" value="<?= h((string)$projectRow['Beskrivelse']) ?>" style="max-width:none" aria-label="Beskrivelse"></div>
                    <div><button type="submit">Gem</button></div>
                </form>

                <h3 style="margin-top:26px">Deploy-listen</h3>
                <form method="post" onsubmit="return confirm(<?= h(json_encode("Fjern {$projectName} fra deploy-listen?\nDer slettes ingen filer.", JSON_UNESCAPED_UNICODE)) ?>);">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="deploy_remove">
                    <input type="hidden" name="id" value="<?= (int)$projectRow['ID'] ?>">
                    <p class="muted">Projektet er registreret. Fjernes det, forsvinder udeladelser og prefixer, men ingen filer slettes.</p>
                    <button type="submit" class="danger small">Fjern fra deploy-listen</button>
                </form>
            <?php else: ?>
                <h3>Deploy-listen</h3>
                <?php $notRegistered(); ?>
            <?php endif; ?>

            <h3 id="slet" style="margin-top:26px">Slet projekt</h3>
            <?php if (is_array($deletePending) && (string)$deletePending['name'] === $projectName): ?>
                <div class="error" style="white-space:normal">
                    Sletning af <strong><?= h((string)$deletePending['name']) ?></strong>
                    fra <?= h(implode(' og ', (array)($deletePending['labels'] ?? $deletePending['envs']))) ?>
                    venter på bekræftelse. Koden er sendt til <?= h((string)$deletePending['to']) ?>
                    og udløber kl. <?= h(date('H:i', (int)$deletePending['expires'])) ?>.
                    Alt slettes permanent<?= !empty($deletePending['github']) ? ', også repository\'et på GitHub med hele dets historik' : '' ?>.
                </div>
                <div class="actions">
                    <form method="post" style="display:flex; gap:9px; margin:0">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="project_delete_confirm">
                        <input type="text" name="kode" required inputmode="numeric" pattern="\d{4}" maxlength="4"
                               autocomplete="one-time-code" placeholder="4-cifret kode" style="max-width:150px" autofocus>
                        <button type="submit" class="danger">Slet permanent</button>
                    </form>
                    <form method="post" style="margin:0">
                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="project_delete_cancel">
                        <button type="submit" class="secondary">Annullér</button>
                    </form>
                </div>
            <?php elseif (is_array($deletePending)): ?>
                <p class="muted">En anden sletning (<?= h((string)$deletePending['name']) ?>) venter allerede på en kode.</p>
            <?php elseif (in_array($projectName, $allSites, true) || $githubConfigured): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="project_delete_request">
                    <input type="hidden" name="slet_navn" value="<?= h($projectName) ?>">
                    <div class="actions" style="margin:6px 0 10px">
                        <span>Slet fra:</span>
                        <label class="table-option" style="padding:0"><input type="checkbox" name="miljoer[]" value="web" <?= in_array($projectName, $websites, true) ? 'checked' : 'disabled' ?>> Web (test)</label>
                        <label class="table-option" style="padding:0"><input type="checkbox" name="miljoer[]" value="prod" <?= in_array($projectName, $prodDirs, true) ? 'checked' : 'disabled' ?>> Prod</label>
                        <?php if ($githubConfigured): ?>
                            <label class="table-option" style="padding:0"><input type="checkbox" name="slet_github" value="1"> GitHub-repository</label>
                        <?php endif; ?>
                        <button type="submit" class="danger">Send kode på mail</button>
                    </div>
                </form>
                <p class="muted">Der sendes en 4-cifret kode til mailadressen i config.php. Der slettes først noget, når koden er indtastet. Projektet fjernes også fra deploy-listen.<?php if ($githubConfigured): ?> Afkrydses GitHub-repository, slettes <?= h($githubSettings['owner']) ?>/<?= h($projectName) ?> permanent på GitHub.<?php endif; ?></p>
            <?php endif; ?>
        <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php
    $plads = plads_cache_read();
    $pladsKvote = (float)($config['plads']['kvote_gb'] ?? 0) * 1024 ** 3;
    ?>
    <details class="card" id="plads">
        <summary><h2>Pladsforbrug<?php if ($plads !== null): ?> <span class="summary-note"><?= h(plads_format((int)(($plads['trae']['bytes'] ?? 0) + $plads['db']['bytes']))) ?></span><?php endif; ?></h2></summary>
        <?php if ($plads === null): ?>
            <p class="muted">Pladsforbruget er ikke beregnet endnu. Beregningen gennemløber alle filer på webhotellet og læser databasens tabelstørrelser. Intet bliver ændret.</p>
        <?php else: ?>
            <?php
            $pFiles = (int)($plads['trae']['bytes'] ?? 0);
            $pDb = (int)$plads['db']['bytes'];
            $pTotal = $pFiles + $pDb;
            $pMax = $pladsKvote > 0 ? $pladsKvote : max(1, $pTotal);
            $pct = static fn(int|float $part, int|float $whole): string => $whole > 0 ? number_format(100 * $part / $whole, $part / $whole < 0.1 ? 1 : 0, ',', '') . ' %' : '';
            $bar = static fn(int|float $part, int|float $whole): string => '<span class="pbar"><span style="width:' . ($whole > 0 ? min(100, round(100 * $part / $whole, 1)) : 0) . '%"></span></span>';
            ?>
            <div class="plads-stats">
                <div class="stat"><div class="stat-label">I alt</div><div class="stat-value"><?= h(plads_format($pTotal)) ?></div>
                    <?php if ($pladsKvote > 0): ?><div class="muted"><?= h($pct($pTotal, $pladsKvote)) ?> af <?= h(plads_format($pladsKvote)) ?></div><?php endif; ?></div>
                <div class="stat"><div class="stat-label">Filer (<?= h(strtolower((string)$plads['rod'])) ?>)</div><div class="stat-value"><?= h(plads_format($pFiles)) ?></div>
                    <div class="muted"><?= h(number_format((int)($plads['trae']['filer'] ?? 0), 0, ',', '.')) ?> filer</div></div>
                <div class="stat"><div class="stat-label">Database</div><div class="stat-value"><?= h(plads_format($pDb)) ?></div>
                    <div class="muted"><?= count($plads['db']['tabeller']) ?> tabeller</div></div>
            </div>
            <?php if ($pladsKvote > 0): ?>
                <div class="quota <?= $pTotal / $pladsKvote > 0.9 ? 'high' : '' ?>"><span style="width:<?= min(100, round(100 * $pTotal / $pladsKvote, 1)) ?>%"></span></div>
            <?php endif; ?>
            <?php if ($plads['delvis']): ?>
                <div class="error">Beregningen tog for lang tid og blev stoppet, så tallene er for lave.</div>
            <?php endif; ?>
            <?php if (!$plads['hjemme']): ?>
                <p class="muted">Hjemmemappen kan ikke læses fra PHP, så kun <?= h((string)$plads['public_navn']) ?> er talt med (fx ikke mail og logfiler).</p>
            <?php endif; ?>
            <?php if ($plads['db']['fejl'] !== ''): ?><div class="error"><?= h($plads['db']['fejl']) ?></div><?php endif; ?>

            <h3>Projekter</h3>
            <?php
            $pRows = $plads['projekter'];
            uasort($pRows, static fn(array $a, array $b): int => ((int)$b['web'] + (int)$b['prod'] + $b['db']) <=> ((int)$a['web'] + (int)$a['prod'] + $a['db']));
            ?>
            <div class="table-scroll">
            <table class="list plads-table">
                <thead><tr><th>Projekt</th><th class="num">Test (<?= h((string)$plads['web_navn']) ?>)</th><th class="num">Prod</th><th class="num">Database</th><th class="num">I alt</th><th class="share">Andel</th></tr></thead>
                <tbody>
                <?php foreach ($pRows as $pn => $pr): ?>
                    <?php $sum = (int)$pr['web'] + (int)$pr['prod'] + (int)$pr['db']; ?>
                    <tr>
                        <td><?php if (in_array($pn, $projectNames, true)): ?><a href="<?= h($selfUrl . '?' . http_build_query($pq($pn, 'oversigt'))) ?>"><?= h((string)$pn) ?></a><?php else: ?><?= h((string)$pn) ?><?php endif; ?></td>
                        <td class="num"><?= $pr['web'] === null ? '<span class="muted">–</span>' : h(plads_format((int)$pr['web'])) ?></td>
                        <td class="num"><?= $pr['prod'] === null ? '<span class="muted">–</span>' : h(plads_format((int)$pr['prod'])) ?></td>
                        <td class="num"><?= $pr['db_tabeller'] > 0 ? h(plads_format((int)$pr['db'])) . ' <span class="muted">(' . (int)$pr['db_tabeller'] . ')</span>' : '<span class="muted">–</span>' ?></td>
                        <td class="num"><strong><?= h(plads_format($sum)) ?></strong></td>
                        <td class="share"><?= $bar($sum, $pTotal) ?> <span class="muted"><?= h($pct($sum, $pTotal)) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <p class="muted">Database-kolonnen tæller tabellerne i projektets config.php og ellers tabeller med projektets prefix (tal i parentes = antal tabeller).</p>

            <h3>Mapper</h3>
            <?php
            $projectSet = array_flip(array_map('strtolower', array_keys($plads['projekter'])));
            $treeRows = [];
            $walk = static function (array $node, int $depth, bool $inSites) use (&$walk, &$treeRows, $projectSet, $plads): void {
                $treeRows[] = [$node, $depth];
                if ($node['born'] === null) {
                    return;
                }
                $isSites = $node['navn'] === $plads['web_navn'] || $node['navn'] === $plads['prod_navn'];
                $projBytes = 0;
                $projTilsyn = 0;
                $projCount = 0;
                foreach ($node['born'] as $child) {
                    if ($isSites && isset($projectSet[strtolower($child['navn'])])) {
                        $projBytes += $child['bytes'];
                        $projTilsyn += (int)($child['tilsyn'] ?? 0);
                        $projCount++;
                        continue;
                    }
                    $walk($child, $depth + 1, $isSites);
                }
                if ($projCount > 0) {
                    $treeRows[] = [['navn' => "Projekter ({$projCount}) – se ovenfor", 'bytes' => $projBytes, 'tilsyn' => $projTilsyn, 'filer' => null, 'born' => null, 'loese' => true], $depth + 1];
                }
            };
            if (is_array($plads['trae'])) {
                $walk($plads['trae'], 0, false);
            }
            ?>
            <div class="table-scroll">
            <table class="list plads-table">
                <thead><tr><th>Mappe</th><th class="num">På disk</th><th class="num">Filstørrelse</th><th class="num">Filer</th><th class="share">Andel</th></tr></thead>
                <tbody>
                <?php foreach ($treeRows as [$node, $depth]): ?>
                    <tr class="<?= !empty($node['loese']) ? 'muted-row' : '' ?>">
                        <td style="padding-left:<?= 8 + $depth * 18 ?>px"><?= $node['born'] !== null ? '<strong>' . h((string)$node['navn']) . '</strong>' : h((string)$node['navn']) ?></td>
                        <td class="num"><?= h(plads_format((int)$node['bytes'])) ?></td>
                        <td class="num"><?= isset($node['tilsyn']) ? h(plads_format((int)$node['tilsyn'])) : '' ?></td>
                        <td class="num"><?= $node['filer'] === null ? '' : h(number_format((int)$node['filer'], 0, ',', '.')) ?></td>
                        <td class="share"><?= $bar((int)$node['bytes'], $pTotal) ?> <span class="muted"><?= h($pct((int)$node['bytes'], $pTotal)) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <?php if ($plads['db']['tabeller']): ?>
                <h3>Største tabeller</h3>
                <div class="table-scroll">
                <table class="list plads-table">
                    <thead><tr><th>Tabel</th><th>Projekt</th><th class="num">Rækker (ca.)</th><th class="num">Størrelse</th><th class="share">Andel</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($plads['db']['tabeller'], 0, 15) as $t): ?>
                        <tr>
                            <td><code><?= h((string)$t['navn']) ?></code></td>
                            <td><?= $t['projekt'] !== '' ? h((string)$t['projekt']) : '<span class="muted">ikke tilknyttet</span>' ?></td>
                            <td class="num"><?= h(number_format((int)$t['raekker'], 0, ',', '.')) ?></td>
                            <td class="num"><?= h(plads_format((int)$t['bytes'])) ?></td>
                            <td class="share"><?= $bar((int)$t['bytes'], $pTotal) ?> <span class="muted"><?= h($pct((int)$t['bytes'], $pTotal)) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php
                $unassigned = array_filter($plads['db']['tabeller'], static fn(array $t): bool => $t['projekt'] === '');
                $adminOwned = array_filter($plads['db']['tabeller'], static fn(array $t): bool => $t['projekt'] === '(admin)');
                ?>
                <p class="muted"><?= count($plads['db']['tabeller']) ?> tabeller i alt. Admin-sidens egne tabeller: <?= count($adminOwned) ?>, <?= h(plads_format(array_sum(array_column($adminOwned, 'bytes')))) ?>. Ikke tilknyttet: <?= count($unassigned) ?> tabeller, <?= h(plads_format(array_sum(array_column($unassigned, 'bytes')))) ?>.</p>
            <?php endif; ?>

            <h3>Til Claude</h3>
            <?php if ((int)($plads['version'] ?? 1) < PLADS_VERSION): ?>
                <p class="muted">Klik "Beregn igen" for at få alle tal med (filstørrelser, mapper og databasens ubrugte plads).</p>
            <?php else: ?>
                <p class="muted">Kopiér tallene og indsæt dem i samtalen med Claude. Teksten indeholder mappe- og tabelnavne og størrelser, men ingen stier, koder eller brugerdata. Skriv gerne kontrolpanelets tal i linjen "Webhotellets kontrolpanel viser".</p>
                <div class="actions"><button type="button" class="copy-btn" data-target="pladsClaude">Kopiér til Claude</button></div>
                <details class="cell-edit" style="margin-top:8px"><summary>Vis teksten</summary>
                    <textarea id="pladsClaude" readonly spellcheck="false" style="min-height:300px; margin-top:6px"><?= h(plads_claude_text($plads, $pladsKvote)) ?></textarea>
                </details>
            <?php endif; ?>
        <?php endif; ?>

        <form method="post" class="actions" style="margin-top:14px">
            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="plads_scan">
            <button type="submit"><?= $plads === null ? 'Beregn pladsforbrug' : 'Beregn igen' ?></button>
            <?php if ($plads !== null): ?>
                <span class="muted">Beregnet <?= h(date('d.m.Y H:i', (int)$plads['tid'])) ?> (<?= h(number_format((float)$plads['varighed'], 1, ',', '')) ?> sek.)<?= $plads['ulaeselige'] > 0 ? ' · ' . (int)$plads['ulaeselige'] . ' mapper kunne ikke læses' : '' ?><?= $pladsKvote <= 0 ? ' · Sæt \'plads\' => [\'kvote_gb\' => …] i config.php for at se forbruget i forhold til kvoten.' : '' ?></span>
            <?php endif; ?>
        </form>
    </details>

    <?php if ($authReady): ?>
    <details class="card" id="brugere">
        <summary><h2>Brugere</h2></summary>
        <p class="muted">Brugere tilmelder selv deres enheder på <a href="<?= h($tilmeldUrl) ?>"><?= h($tilmeldUrl) ?></a> med en kode på mail. Kun admin-brugere har adgang til denne side.</p>
        <?php if ($authUsers): ?>
            <div class="users">
            <?php foreach ($authUsers as $u): ?>
                <?php $uid = (int)$u['ID']; $isMe = $uid === (int)($adminDevice['BrugerID'] ?? 0); ?>
                <div class="user <?= $u['Aktiv'] ? '' : 'inactive' ?>">
                    <div class="user-head">
                        <div>
                            <strong><?= h((string)$u['Navn']) ?></strong>
                            <?php if ($u['Admin']): ?><span class="badge warn">admin</span><?php endif; ?>
                            <?php if (!$u['Aktiv']): ?><span class="badge err">deaktiveret</span><?php endif; ?>
                            <?php if ($isMe): ?><span class="badge ok">dig</span><?php endif; ?>
                            <div class="muted"><?= h((string)$u['Email']) ?></div>
                        </div>
                        <details class="cell-edit">
                            <summary>Ret</summary>
                            <form method="post">
                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="action" value="bruger_save">
                                <input type="hidden" name="id" value="<?= $uid ?>">
                                <input type="text" name="navn" value="<?= h((string)$u['Navn']) ?>" required maxlength="100" aria-label="Navn">
                                <input type="text" name="email" value="<?= h((string)$u['Email']) ?>" required maxlength="190" aria-label="Mail">
                                <label class="env-choice"><input type="checkbox" name="admin" value="1" <?= $u['Admin'] ? 'checked' : '' ?> <?= $isMe ? 'disabled' : '' ?>> Admin</label>
                                <label class="env-choice"><input type="checkbox" name="aktiv" value="1" <?= $u['Aktiv'] ? 'checked' : '' ?> <?= $isMe ? 'disabled' : '' ?>> Aktiv</label>
                                <?php if ($isMe): ?><input type="hidden" name="admin" value="1"><input type="hidden" name="aktiv" value="1"><?php endif; ?>
                                <button type="submit" class="small">Gem</button>
                            </form>
                        </details>
                    </div>

                    <div class="user-cols">
                        <div>
                            <div class="sub">Enheder</div>
                            <?php foreach ($authDevicesByUser[$uid] ?? [] as $d): ?>
                                <?php $isThis = (int)$d['ID'] === (int)($adminDevice['EnhedID'] ?? 0); ?>
                                <div class="line">
                                    <span><?= h((string)$d['Navn']) ?>
                                        <?php if ($d['Spaerret']): ?><span class="badge err">spærret</span><?php endif; ?>
                                        <?php if ($isThis): ?><span class="badge ok">denne</span><?php endif; ?>
                                        <span class="muted">· sidst <?= $d['SidstSet'] ? h(date('d.m.Y H:i', (int)strtotime((string)$d['SidstSet']))) : '–' ?><?= $d['SidstIP'] ? ' fra ' . h((string)$d['SidstIP']) : '' ?></span>
                                    </span>
                                    <span class="line-actions">
                                        <details class="cell-edit">
                                            <summary>Ret</summary>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="enhed_rename">
                                                <input type="hidden" name="id" value="<?= (int)$d['ID'] ?>">
                                                <input type="text" name="navn" value="<?= h((string)$d['Navn']) ?>" required maxlength="100" aria-label="Enhedens navn">
                                                <button type="submit" class="small">Gem</button>
                                            </form>
                                        </details>
                                    <?php if (!$isThis): ?>
                                            <form method="post" class="cell-delete">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="enhed_toggle">
                                                <input type="hidden" name="id" value="<?= (int)$d['ID'] ?>">
                                                <input type="hidden" name="spaer" value="<?= $d['Spaerret'] ? '' : '1' ?>">
                                                <button type="submit" class="link-danger"><?= $d['Spaerret'] ? 'Åbn' : 'Spær' ?></button>
                                            </form>
                                            <form method="post" class="cell-delete" onsubmit="return confirm('Slet enheden? Den skal tilmeldes igen for at få adgang.');">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="enhed_delete">
                                                <input type="hidden" name="id" value="<?= (int)$d['ID'] ?>">
                                                <button type="submit" class="link-danger">Slet</button>
                                            </form>
                                    <?php endif; ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                            <?php if (empty($authDevicesByUser[$uid])): ?><div class="muted">Ingen tilmeldte enheder endnu.</div><?php endif; ?>
                        </div>
                        <div>
                            <div class="sub">Adgang til projekter</div>
                            <?php foreach ($authAccessByUser[$uid] ?? [] as $a): ?>
                                <div class="line">
                                    <span><?= h((string)$a['Projekt']) ?> <strong>nr. <?= (int)$a['Nummer'] ?></strong><?= $a['Beskrivelse'] !== '' ? ' <span class="muted">· ' . h((string)$a['Beskrivelse']) . '</span>' : '' ?></span>
                                    <span class="line-actions">
                                        <details class="cell-edit">
                                            <summary>Ret</summary>
                                            <form method="post">
                                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="adgang_save">
                                                <input type="hidden" name="id" value="<?= (int)$a['ID'] ?>">
                                                <input type="number" name="nummer" value="<?= (int)$a['Nummer'] ?>" min="1" required aria-label="Nummer">
                                                <input type="text" name="beskrivelse" value="<?= h((string)$a['Beskrivelse']) ?>" maxlength="100" placeholder="Beskrivelse" aria-label="Beskrivelse">
                                                <button type="submit" class="small">Gem</button>
                                            </form>
                                        </details>
                                        <form method="post" class="cell-delete">
                                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="adgang_remove">
                                            <input type="hidden" name="id" value="<?= (int)$a['ID'] ?>">
                                            <button type="submit" class="link-danger">Fjern</button>
                                        </form>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($u['Admin']): ?><div class="muted">Admin har adgang til alle projekter.</div><?php endif; ?>
                            <form method="post" class="access-inline">
                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="action" value="adgang_add">
                                <input type="hidden" name="bruger_id" value="<?= $uid ?>">
                                <select name="projekt" required aria-label="Projekt">
                                    <?php foreach ($projectNames as $pn): ?><option value="<?= h($pn) ?>"><?= h($pn) ?></option><?php endforeach; ?>
                                </select>
                                <input type="number" name="nummer" min="1" required placeholder="Nr." aria-label="Nummer">
                                <input type="text" name="beskrivelse" maxlength="100" placeholder="Beskrivelse" aria-label="Beskrivelse">
                                <button type="submit" class="secondary small">Giv adgang</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted">Der er ingen brugere endnu.</p>
        <?php endif; ?>

        <h3 style="margin-top:22px">Ny bruger</h3>
        <form method="post" class="access-form">
            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="bruger_add">
            <div><label for="nyNavn">Navn</label><input type="text" id="nyNavn" name="navn" required maxlength="100"></div>
            <div><label for="nyEmail">Mailadresse</label><input type="text" id="nyEmail" name="email" required maxlength="190" inputmode="email"></div>
            <div><label>&nbsp;</label><label class="env-choice"><input type="checkbox" name="admin" value="1"> Admin</label></div>
            <div><button type="submit">Opret bruger</button></div>
        </form>
    </details>
    <?php endif; ?>

    <details class="card" id="nyt-projekt" <?= isset($_GET['ny']) ? 'open' : '' ?>>
        <summary><h2>Nyt projekt</h2></summary>
        <p class="muted">
            Kopierer skabelonen <?= h($templateDir) ?><?= is_dir($templateDir) ? '' : ' (findes ikke!)' ?>
            til både Web/&lt;navn&gt; og Prod/&lt;navn&gt;. <?= h(implode(' og ', PROJECT_COPY_SKIP)) ?> kopieres ikke.
        </p>
        <form method="post" class="add-form" style="margin-top:8px">
            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
            <input type="hidden" name="action" value="project_create">
            <div>
                <label for="nyt_navn">Projektnavn</label>
                <input type="text" id="nyt_navn" name="nyt_navn" required maxlength="64"
                       pattern="[A-Za-z0-9][A-Za-z0-9_\-]{0,63}" title="Bogstaver (a-z), tal, - og _" placeholder="Fx MitNyeSite">
            </div>
            <div>
                <label for="ny_beskrivelse">Beskrivelse</label>
                <input type="text" id="ny_beskrivelse" name="beskrivelse" maxlength="1000">
            </div>
            <div><button type="submit">Opret projekt</button></div>
            <?php if ($deployAvailable): ?>
                <label class="table-option" style="padding:0; grid-column:1 / -1">
                    <input type="checkbox" name="registrer" value="1" checked>
                    <span>Registrér også projektet til deploy</span>
                </label>
            <?php endif; ?>
            <?php if ($githubConfigured): ?>
                <div style="grid-column:1 / -1; display:flex; flex-wrap:wrap; gap:4px 22px">
                    <label class="table-option" style="padding:0">
                        <input type="checkbox" name="github" value="1" checked>
                        <span>Opret også GitHub-repository <?= h($githubSettings['owner']) ?>/&lt;navn&gt; fra <?= h($githubSettings['template']) ?></span>
                    </label>
                    <label class="table-option" style="padding:0">
                        <input type="checkbox" name="github_privat" value="1" <?= $githubPrivateDefault ? 'checked' : '' ?>>
                        <span>Privat repository</span>
                    </label>
                </div>
            <?php else: ?>
                <p class="muted" style="grid-column:1 / -1; margin:0">GitHub er ikke sat op i config.php – der oprettes kun mapper på webhotellet.</p>
            <?php endif; ?>
        </form>
    </details>

    <?php if ($projectName === ''): ?>
    <details class="card" id="mysql" <?= ($output !== '' || $errorMessage !== '') ? 'open' : '' ?>>
        <summary><h2>MySQL – vælg tabeller til Claude</h2></summary>
        <?= $mysqlHtml ?>
    </details>
    <?php endif; ?>

    <details class="card" id="config">
        <summary><h2>Eksempel på config.php</h2></summary>
        <?php if ($configExample === null): ?>
            <p class="muted">Filen config_eksempel.txt blev ikke fundet i admin-mappen.</p>
        <?php else: ?>
            <p class="muted">Sådan ser config.php ud. Den rigtige config.php ligger kun på serveren og er ikke med i git.</p>
            <div class="actions">
                <button type="button" class="copy-btn" data-target="configExample">Kopiér til Claude</button>
            </div>
            <textarea id="configExample" readonly spellcheck="false" style="min-height:260px"><?= h($configExample) ?></textarea>
        <?php endif; ?>
    </details>
    <?php endif; ?>
</main>
<script>
    const checkboxes = () => Array.from(document.querySelectorAll('input[name="tables[]"]')).filter(cb => !cb.disabled);
    const updateCount = () => {
        const count = checkboxes().filter(cb => cb.checked).length;
        const el = document.getElementById('selectedCount');
        if (el) el.textContent = count + ' valgt';
    };

    document.getElementById('selectAll')?.addEventListener('click', () => {
        checkboxes().forEach(cb => cb.checked = true);
        updateCount();
    });
    document.getElementById('selectNone')?.addEventListener('click', () => {
        checkboxes().forEach(cb => cb.checked = false);
        updateCount();
    });
    checkboxes().forEach(cb => cb.addEventListener('change', updateCount));

    document.querySelectorAll('.copy-btn').forEach(btn => btn.addEventListener('click', async () => {
        const target = document.getElementById(btn.dataset.target);
        if (!target) return;
        try {
            await navigator.clipboard.writeText(target.value);
        } catch (e) {
            target.focus();
            target.select();
            document.execCommand('copy');
        }
        btn.textContent = 'Kopieret!';
        setTimeout(() => { btn.textContent = 'Kopiér til Claude'; }, 2000);
    }));

    /* Tabelfilter: vis kun test- eller produktionstabeller for et projekt. */
    const filterProject = document.getElementById('filterProject');
    const applyTableFilter = (fillPrefix) => {
        if (!filterProject) return;
        const opt = filterProject.selectedOptions[0];
        const envInput = document.querySelector('input[name="filter_miljo"]:checked');
        const env = envInput ? envInput.value : 'test';
        const active = !!(opt && opt.value);
        const prefix = active ? (env === 'test' ? opt.dataset.test : opt.dataset.prod) : '';
        const other = active ? (env === 'test' ? opt.dataset.prod : opt.dataset.test) : '';
        const labels = Array.from(document.querySelectorAll('.table-option[data-table]'));
        let shown = 0;
        labels.forEach(label => {
            const t = label.dataset.table;
            // Starter det andet prefix med dette (fx hnp_ og hnp_test_), hører de tabeller ikke med.
            const show = !active || (prefix !== '' && t.startsWith(prefix) && t.length > prefix.length
                && !(other.length > prefix.length && other.startsWith(prefix) && t.startsWith(other)));
            label.hidden = !show;
            label.querySelector('input').disabled = !show;
            if (show) shown++;
        });
        document.querySelectorAll('input[name="filter_miljo"]').forEach(r => r.disabled = !active);
        const info = document.getElementById('filterInfo');
        if (info) {
            info.textContent = !active ? labels.length + ' tabeller'
                : prefix === '' ? 'Projektet har intet ' + (env === 'test' ? 'test' : 'produktions') + 'prefix'
                : shown + ' tabeller med prefixet ' + prefix;
        }
        const prefixInput = document.getElementById('prefix');
        if (fillPrefix && active && prefix && prefixInput) prefixInput.value = prefix;
        updateCount();
    };
    if (filterProject) {
        filterProject.addEventListener('change', () => applyTableFilter(true));
        document.querySelectorAll('input[name="filter_miljo"]').forEach(r => r.addEventListener('change', () => applyTableFilter(true)));
        applyTableFilter(false);
    }

    /* Foreslå synonym ud fra produktionstabellen (uden prefix), indtil brugeren selv skriver. */
    const cfgTable = document.getElementById('cfg_table');
    const cfgSynonym = document.getElementById('cfg_synonym');
    if (cfgTable && cfgSynonym) {
        const suggest = () => {
            const prefix = cfgTable.dataset.prodPrefix || '';
            const t = cfgTable.value || '';
            return prefix && t.startsWith(prefix) ? t.slice(prefix.length) : t;
        };
        let lastSuggestion = suggest();
        if (cfgSynonym.value === '') cfgSynonym.value = lastSuggestion;
        cfgTable.addEventListener('change', () => {
            if (cfgSynonym.value === '' || cfgSynonym.value === lastSuggestion) cfgSynonym.value = suggest();
            lastSuggestion = suggest();
        });

        /* Vis alle tabeller i databasen eller kun forslagene. */
        const showAll = document.getElementById('cfgShowAll');
        if (showAll) {
            showAll.addEventListener('change', () => {
                const current = cfgTable.value;
                const list = JSON.parse(showAll.checked ? cfgTable.dataset.all : cfgTable.dataset.candidates);
                cfgTable.replaceChildren(...list.map(([value, label]) => new Option(label, value, false, value === current)));
                cfgTable.dispatchEvent(new Event('change'));
            });
        }
    }

    /* config.php: vis kun forskelle (husk valget). */
    const onlyDiff = document.getElementById('onlyDiff');
    const cmpTable = document.getElementById('cfgTable');
    if (onlyDiff && cmpTable) {
        const applyOnlyDiff = () => {
            cmpTable.classList.toggle('only-diff', onlyDiff.checked);
            let group = null, visible = 0;
            const finish = () => { if (group) group.classList.toggle('empty', visible === 0); };
            cmpTable.querySelectorAll('tbody tr').forEach(tr => {
                if (tr.classList.contains('group')) { finish(); group = tr; visible = 0; }
                else if (!onlyDiff.checked || tr.classList.contains('diff')) { visible++; }
            });
            finish();
            try { localStorage.setItem('cfgOnlyDiff', onlyDiff.checked ? '1' : ''); } catch (e) {}
        };
        try { onlyDiff.checked = localStorage.getItem('cfgOnlyDiff') === '1'; } catch (e) {}
        onlyDiff.addEventListener('change', applyOnlyDiff);
        applyOnlyDiff();
    }

    /* Flervalg: overfør valgte linjer på én gang. */
    const bulkForm = document.getElementById('bulkForm');
    if (bulkForm) {
        const picks = () => Array.from(document.querySelectorAll('input.pick'));
        const pickAll = document.getElementById('pickAll');
        const refreshPicks = () => {
            const n = picks().filter(cb => cb.checked).length;
            document.getElementById('pickCount').textContent = n + ' valgt';
            bulkForm.querySelectorAll('.bulk-btn').forEach(btn => btn.disabled = n === 0);
            if (pickAll) pickAll.checked = n > 0 && n === picks().length;
        };
        picks().forEach(cb => cb.addEventListener('change', refreshPicks));
        pickAll?.addEventListener('change', () => { picks().forEach(cb => cb.checked = pickAll.checked); refreshPicks(); });
        refreshPicks();
    }

    /* Typevalg: true/false/null har ingen værdi. */
    document.querySelectorAll('select.type-select').forEach(sel => {
        const input = sel.form.querySelector('[name="vaerdi"]');
        const sync = () => { if (input) input.disabled = ['sand', 'falsk', 'null'].includes(sel.value); };
        sel.addEventListener('change', sync);
        sync();
    });

    /* Rul til en visning af ændringer/SQL efter "Vis …". */
    if (!location.hash) document.querySelector('[data-scroll]')?.scrollIntoView({ block: 'start' });

    /* Åbn den sektion, som et #anker i adressen peger på. */
    const openFromHash = () => {
        if (!location.hash) return;
        const target = document.getElementById(decodeURIComponent(location.hash.slice(1)));
        const section = target && target.closest('details');
        if (section) {
            section.open = true;
            target.scrollIntoView();
        }
    };
    window.addEventListener('hashchange', openFromHash);
    openFromHash();

    /* Udeladelser: indhold under en markeret folder er dækket af folderen. */
    const tree = document.getElementById('tree');
    if (tree) {
        const labels = Array.from(tree.querySelectorAll('label[data-path]'));
        const refreshCovered = () => {
            const excludedFolders = labels
                .filter(l => l.dataset.dir === '1' && l.querySelector('input').checked)
                .map(l => l.dataset.path + '/');
            labels.forEach(l => {
                const covered = excludedFolders.some(f => l.dataset.path.startsWith(f));
                const input = l.querySelector('input');
                l.classList.toggle('covered', covered);
                if (!input.hasAttribute('title')) input.disabled = covered;
            });
        };
        tree.addEventListener('change', refreshCovered);
        refreshCovered();
    }
</script>
</body>
</html>
