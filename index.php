<?php
declare(strict_types=1);

require_once __DIR__ . '/deploy_lib.php';
require_once __DIR__ . '/project_lib.php';
require_once __DIR__ . '/github_lib.php';
require_once __DIR__ . '/sql_lib.php';
require_once __DIR__ . '/config_lib.php';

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
 * IP allowlist: only IP addresses present in the table mapped as
 * $config['tables']['IP'] can access database/table information and deploy.
 * On any DB/check error, fail closed and keep website shortcuts visible only.
 */
$isAuthorized = false;
$visitorIp = $_SERVER['REMOTE_ADDR'] ?? '';

if ($pdo instanceof PDO && $ipTableName !== '' && filter_var($visitorIp, FILTER_VALIDATE_IP)) {
    try {
        $ipCheck = $pdo->prepare('SELECT 1 FROM ' . quote_identifier($ipTableName) . ' WHERE IP = :ip LIMIT 1');
        $ipCheck->execute([':ip' => $visitorIp]);
        $isAuthorized = (bool)$ipCheck->fetchColumn();
    } catch (Throwable $e) {
        $isAuthorized = false;
    }
}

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
/* POST-handlinger (kræver IP-adgang og gyldig CSRF-token)             */
/* ------------------------------------------------------------------ */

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
                redirect_with_flash($selfUrl, 'ok', "Projektet {$name} er tilføjet.");

            case 'deploy_remove':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $pdo->prepare("DELETE FROM {$table} WHERE ID = :id")->execute([':id' => $id]);
                redirect_with_flash($selfUrl, 'ok', "Projektet {$row['Projektnavn']} er fjernet fra deploy-listen. Ingen filer er slettet.");

            case 'deploy_save_prefixes':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                if ($prefixColumnsMissing) {
                    redirect_with_flash($selfUrl, 'error', "Kolonnerne til prefixer mangler i Deploy-tabellen. Kør først:\n" . $prefixAlterSql, ['db' => $id], 'database');
                }
                $values = [];
                foreach (['PrefixTest' => 'prefix_test', 'PrefixProd' => 'prefix_prod', 'PrefixClaude' => 'prefix_claude'] as $column => $field) {
                    $value = is_string($_POST[$field] ?? null) ? trim($_POST[$field]) : '';
                    if (!sql_valid_prefix($value)) {
                        redirect_with_flash($selfUrl, 'error', "Ugyldigt prefix \"{$value}\". Brug kun bogstaver, tal og _ (max 64 tegn).", ['db' => $id], 'database');
                    }
                    $values[$column] = $value;
                }
                if ($values['PrefixTest'] !== '' && $values['PrefixTest'] === $values['PrefixProd']) {
                    redirect_with_flash($selfUrl, 'error', 'Test- og produktionsprefix må ikke være ens.', ['db' => $id], 'database');
                }
                $pdo->prepare("UPDATE {$table} SET PrefixTest = :t, PrefixProd = :p, PrefixClaude = :c WHERE ID = :id")
                    ->execute([':t' => $values['PrefixTest'], ':p' => $values['PrefixProd'], ':c' => $values['PrefixClaude'], ':id' => $id]);
                redirect_with_flash($selfUrl, 'ok', "Prefixer for {$row['Projektnavn']} er gemt.", ['db' => $id], 'database');

            case 'deploy_sql_preview':
            case 'deploy_sql_execute':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $sqlInput = is_string($_POST['claude_sql'] ?? null) ? str_replace("\r\n", "\n", $_POST['claude_sql']) : '';
                $dbRowId = $id;
                if ($row['PrefixClaude'] === '' || $row['PrefixProd'] === '') {
                    redirect_with_flash($selfUrl, 'error', 'Udfyld både Claudes prefix og produktionsprefix for projektet først.', ['db' => $id], 'database');
                }
                if (trim($sqlInput) === '') {
                    redirect_with_flash($selfUrl, 'error', 'Indsæt SQL-koden fra Claude.', ['db' => $id], 'database');
                }
                $sqlPreview = sql_process($sqlInput, $row['PrefixClaude'], $row['PrefixProd']);
                $sqlPreview['fingerprint'] = sql_fingerprint($sqlPreview['statements']);
                if ($action === 'deploy_sql_preview') {
                    break; // Vis resultatet på siden – intet udføres.
                }

                if (!hash_equals($sqlPreview['fingerprint'], (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'SQL-koden eller prefixerne er ændret siden visningen. Intet er udført. Vis SQL igen.', ['db' => $id], 'database');
                }
                @set_time_limit(600);
                $result = sql_execute($pdo, $sqlPreview['statements']);
                $total = count($sqlPreview['statements']);
                if ($result['error'] !== null) {
                    redirect_with_flash($selfUrl, 'error', "{$result['done']} af {$total} sætninger blev udført.\n{$result['error']}\nDe udførte sætninger er ikke rullet tilbage.", ['db' => $id], 'database');
                }
                redirect_with_flash($selfUrl, 'ok', "Alle {$total} sætninger er udført på databasen for {$row['Projektnavn']}.", ['db' => $id], 'database');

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
                    break; // Vis planen på siden – intet ændres.
                }
                if ($cfgPlan['error'] !== '') {
                    redirect_with_flash($selfUrl, 'error', $cfgPlan['error'] . "\nIntet er ændret.", ['db' => $id], 'config-tabeller');
                }
                if (!hash_equals($cfgPlan['fingerprint'], (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'Tabellerne eller filerne er ændret siden visningen. Intet er ændret. Vis ændringerne igen.', ['db' => $id], 'config-tabeller');
                }

                $done = [];
                if ($cfgPlan['sql']) {
                    $result = sql_execute($pdo, $cfgPlan['sql']);
                    if ($result['error'] !== null) {
                        redirect_with_flash($selfUrl, 'error', "Testkopien kunne ikke laves. Config-filerne er ikke ændret.\n{$result['error']}", ['db' => $id], 'config-tabeller');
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
                            . "{$file['label']} kunne ikke ændres: " . $e->getMessage(), ['db' => $id], 'config-tabeller');
                    }
                }
                redirect_with_flash($selfUrl, 'ok', "Tabellen er tilføjet som {$cfgPlan['synonym']}.\n" . implode("\n", $done), ['db' => $id], 'config-tabeller');

            case 'deploy_copy_prod_test':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $plan = sql_copy_plan(sql_base_tables($pdo), $row['PrefixProd'], $row['PrefixTest']);
                if ($plan['error'] !== '' || !$plan['pairs']) {
                    redirect_with_flash($selfUrl, 'error', $plan['error'] ?: 'Der er ingen produktionstabeller at kopiere.', ['db' => $id], 'database');
                }
                if (!hash_equals(sql_fingerprint($plan['statements']), (string)($_POST['fingerprint'] ?? ''))) {
                    redirect_with_flash($selfUrl, 'error', 'Tabellerne eller prefixerne er ændret siden visningen. Intet er udført. Se planen igen.', ['db' => $id], 'database');
                }
                @set_time_limit(0);
                $result = sql_execute($pdo, $plan['statements']);
                if ($result['error'] !== null) {
                    // Sørg for at fremmednøgletjek altid slås til igen.
                    try {
                        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                    } catch (Throwable $ignored) {
                    }
                    redirect_with_flash($selfUrl, 'error', "Kopieringen stoppede. {$result['done']} af " . count($plan['statements']) . " sætninger blev udført.\n{$result['error']}", ['db' => $id], 'database');
                }
                redirect_with_flash($selfUrl, 'ok', count($plan['pairs']) . " produktionstabeller er kopieret til test for {$row['Projektnavn']}.", ['db' => $id], 'database');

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
                redirect_with_flash($selfUrl, 'ok', "Udeladelser for {$row['Projektnavn']} er gemt.");

            case 'deploy_run':
                if ($row === null) {
                    redirect_with_flash($selfUrl, 'error', 'Linjen findes ikke.');
                }
                $name = $row['Projektnavn'];
                $testDir = deploy_project_dir($webRoot, $name);
                $prodDir = deploy_project_dir($prodRoot, $name);
                if ($testDir === null || $prodDir === null) {
                    redirect_with_flash($selfUrl, 'error', "{$name} findes ikke i både Web og Prod.");
                }
                @set_time_limit(300);
                $files = deploy_excluded_files($row['EkskluderFiler']);
                $folders = deploy_parse_list($row['EkskluderFoldere']);
                $changes = deploy_diff($testDir, $prodDir, $files, $folders);
                if (!$changes) {
                    redirect_with_flash($selfUrl, 'ok', "{$name}: ingen forskelle – intet at deploye.");
                }
                $result = deploy_copy($testDir, $prodDir, $changes);
                if ($result['errors']) {
                    $shown = array_slice($result['errors'], 0, 10);
                    $more = count($result['errors']) - count($shown);
                    redirect_with_flash(
                        $selfUrl,
                        'error',
                        "{$name}: {$result['copied']} af " . count($changes) . " filer kopieret. Fejl:\n"
                        . implode("\n", $shown) . ($more > 0 ? "\n… og {$more} mere" : '')
                    );
                }
                redirect_with_flash($selfUrl, 'ok', "{$name} er deployet: {$result['copied']} filer kopieret til produktion.");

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
                            . "\nMapperne på webhotellet er oprettet. Ret fejlen og gør resten på GitHub i hånden, eller slet projektet og prøv igen.");
                    }
                }
                redirect_with_flash($selfUrl, 'ok', $message);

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
                redirect_with_flash($selfUrl, 'ok', 'En 4-cifret kode er sendt til ' . project_mask_emails((string)$mail['til']) . '. Indtast den for at bekræfte sletningen.', [], 'slet');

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
                    redirect_with_flash($selfUrl, 'error', "Forkert kode. Du har {$left} forsøg tilbage.", [], 'slet');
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

            case 'project_delete_cancel':
                unset($_SESSION['delete_pending']);
                redirect_with_flash($selfUrl, 'ok', 'Sletningen er annulleret. Intet er slettet.');

            default:
                redirect_with_flash($selfUrl, 'error', 'Ukendt handling.');
        }
    } catch (Throwable $e) {
        redirect_with_flash($selfUrl, 'error', 'Handlingen fejlede: ' . $e->getMessage());
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

/* Database-værktøjer for et projekt (?db=ID). */
$dbRow = $deployAvailable ? ($deployRows[$dbRowId] ?? null) : null;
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
if ($deployAvailable && isset($_GET['edit'])) {
    $editRow = $deployRows[(int)$_GET['edit']] ?? null;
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
$filterProjectId = (int)($_POST['filter_projekt'] ?? 0);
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
        @media (max-width:700px) { body { padding:14px; } .card { padding:15px; } h1 { font-size:23px; } .add-form, .prefix-form, .cfg-form { grid-template-columns:1fr; } }
    </style>
</head>
<body>
<main>
    <h1>Maybe – Weboversigt</h1>
    <p class="intro">Genveje til websites, deploy fra test til produktion og udtræk af MySQL-tabelstrukturer.</p>

    <?php if (is_array($flash)): ?>
        <div class="<?= $flash['type'] === 'ok' ? 'success' : 'error' ?>"><?= h((string)$flash['text']) ?></div>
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
                        <strong><?= h($website) ?></strong>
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
    <details class="card" id="deploy">
        <summary><h2>Deploy – sites med test og produktion</h2></summary>
        <?php if ($deployError !== ''): ?>
            <div class="error"><?= h($deployError) ?></div>
        <?php else: ?>
            <p class="muted">
                Test: <?= h($webRoot) ?><br>
                Prod: <?= h($prodRoot) ?><?= is_dir($prodRoot) ? '' : ' (findes ikke)' ?>
            </p>

            <?php if ($deployRows): ?>
                <table class="list">
                    <thead>
                    <tr><th>Projekt</th><th>Beskrivelse</th><th>Udeladte filer</th><th>Udeladte foldere</th><?php if (!$prefixColumnsMissing): ?><th>Tabelprefixer</th><?php endif; ?><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($deployRows as $row): ?>
                        <tr>
                            <td><strong><?= h($row['Projektnavn']) ?></strong></td>
                            <td><?= h((string)$row['Beskrivelse']) ?></td>
                            <td class="paths"><?= h(implode("\n", deploy_excluded_files($row['EkskluderFiler']))) ?></td>
                            <td class="paths"><?= h(implode("\n", deploy_parse_list($row['EkskluderFoldere']))) ?: '<span class="muted">–</span>' ?></td>
                            <?php if (!$prefixColumnsMissing): ?>
                                <td class="prefixes">
                                    <?php foreach (['Test' => 'PrefixTest', 'Prod' => 'PrefixProd', 'Claude' => 'PrefixClaude'] as $label => $column): ?>
                                        <div><span class="muted"><?= $label ?>:</span> <?= $row[$column] !== '' ? '<code>' . h($row[$column]) . '</code>' : '<span class="muted">–</span>' ?></div>
                                    <?php endforeach; ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <div class="actions" style="margin:0">
                                    <a class="button secondary small" href="?edit=<?= (int)$row['ID'] ?>#udelad">Udeladelser</a>
                                    <a class="button secondary small" href="?db=<?= (int)$row['ID'] ?>#database">Database</a>
                                    <form method="post" onsubmit="return confirm(<?= h(json_encode("Fjern {$row['Projektnavn']} fra deploy-listen?\nDer slettes ingen filer.", JSON_UNESCAPED_UNICODE)) ?>);" style="margin:0">
                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="action" value="deploy_remove">
                                        <input type="hidden" name="id" value="<?= (int)$row['ID'] ?>">
                                        <button type="submit" class="danger small">Fjern</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="muted">Ingen projekter er registreret endnu.</p>
            <?php endif; ?>

            <?php if ($suggestions): ?>
                <form method="post" class="add-form">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="deploy_add">
                    <div>
                        <label for="projektnavn">Nyt projekt (findes i både Web og Prod)</label>
                        <select id="projektnavn" name="projektnavn" required>
                            <?php foreach ($suggestions as $s): ?>
                                <option value="<?= h($s) ?>"><?= h($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="beskrivelse">Beskrivelse</label>
                        <input type="text" id="beskrivelse" name="beskrivelse" maxlength="1000">
                    </div>
                    <div><button type="submit">Tilføj</button></div>
                </form>
                <p class="muted">Nye projekter får automatisk <?= h(implode(' og ', DEPLOY_FORCED_FILES)) ?> som udeladte filer.</p>
            <?php else: ?>
                <p class="muted">Ingen nye forslag – alle mapper der findes i både Web og Prod er registreret.</p>
            <?php endif; ?>
        <?php endif; ?>
    </details>

    <details class="card" id="projekter" <?= is_array($deletePending) ? 'open' : '' ?>>
        <summary><h2>Projekter – opret og slet</h2></summary>

        <h3>Opret nyt projekt</h3>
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

        <h3 id="slet" style="margin-top:28px">Slet projekt</h3>
        <?php if (is_array($deletePending)): ?>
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
        <?php elseif ($allSites): ?>
            <form method="post" class="add-form" style="margin-top:8px">
                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="project_delete_request">
                <div>
                    <label for="slet_navn">Projekt</label>
                    <select id="slet_navn" name="slet_navn" required>
                        <?php foreach ($allSites as $s): ?>
                            <option value="<?= h($s) ?>"><?= h($s) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Slet fra</label>
                    <div class="actions" style="margin:6px 0 0">
                        <label class="table-option" style="padding:0"><input type="checkbox" name="miljoer[]" value="web" checked> Web (test)</label>
                        <label class="table-option" style="padding:0"><input type="checkbox" name="miljoer[]" value="prod" checked> Prod</label>
                        <?php if ($githubConfigured): ?>
                            <label class="table-option" style="padding:0"><input type="checkbox" name="slet_github" value="1"> GitHub-repository</label>
                        <?php endif; ?>
                    </div>
                </div>
                <div><button type="submit" class="danger">Send kode på mail</button></div>
            </form>
            <p class="muted">Der sendes en 4-cifret kode til mailadressen i config.php. Der slettes først noget, når koden er indtastet. Projektet fjernes også fra deploy-listen.<?php if ($githubConfigured): ?> Afkrydses GitHub-repository, slettes <?= h($githubSettings['owner']) ?>/&lt;projekt&gt; permanent på GitHub.<?php endif; ?></p>
        <?php else: ?>
            <p class="muted">Der er ingen projekter at slette.</p>
        <?php endif; ?>
    </details>

    <?php if ($dbRow !== null): ?>
    <details class="card" id="database" open>
        <summary><h2>Database – <?= h($dbRow['Projektnavn']) ?></h2></summary>
        <?php if ($prefixColumnsMissing): ?>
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

            <h3 id="config-tabeller" style="margin-top:26px">Tabeller i config.php</h3>
            <?php if ($cfgView === null): ?>
                <p class="muted">Tabellerne kan ikke vises lige nu.</p>
            <?php else: ?>
                <?php foreach (['test' => 'Web', 'prod' => 'Prod'] as $env => $label): ?>
                    <?php if (!$cfgView[$env]['exists']): ?>
                        <p class="muted"><?= h($label) ?>/<?= h($dbRow['Projektnavn']) ?>/config.php findes ikke.</p>
                    <?php elseif ($cfgView[$env]['error'] !== ''): ?>
                        <div class="error"><?= h($label) ?>/config.php: <?= h($cfgView[$env]['error']) ?></div>
                    <?php elseif (!$cfgView[$env]['found']): ?>
                        <p class="muted"><?= h($label) ?>/config.php har ingen 'tables'-blok endnu. Den oprettes, når du tilføjer en tabel.</p>
                    <?php endif; ?>
                <?php endforeach; ?>

                <?php if ($cfgView['synonyms']): ?>
                    <table class="list">
                        <thead><tr><th>Synonym</th><th>Test – Web/<?= h($dbRow['Projektnavn']) ?>/config.php</th><th>Prod – Prod/<?= h($dbRow['Projektnavn']) ?>/config.php</th></tr></thead>
                        <tbody>
                        <?php foreach ($cfgView['synonyms'] as $syn): ?>
                            <?php
                            $hasTest = array_key_exists($syn, $cfgView['test']['entries']);
                            $hasProd = array_key_exists($syn, $cfgView['prod']['entries']);
                            $testVal = $cfgView['test']['entries'][$syn] ?? null;
                            $prodVal = $cfgView['prod']['entries'][$syn] ?? null;
                            ?>
                            <tr>
                                <td><strong><?= h($syn) ?></strong></td>
                                <?php foreach ([[$hasTest, $testVal, true], [$hasProd, $prodVal, false]] as [$has, $val, $isTest]): ?>
                                    <td class="paths">
                                        <?php if (!$has): ?>
                                            <span class="badge err">mangler</span>
                                            <?php if ($isTest && is_string($prodVal) && isset($dbTableSet[$prodVal]) && $cfgView['test']['exists']): ?>
                                                <form method="post" class="fix-test">
                                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="deploy_cfgtable_preview">
                                                    <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                                                    <input type="hidden" name="cfg_scope" value="test">
                                                    <input type="hidden" name="cfg_synonym" value="<?= h($syn) ?>">
                                                    <input type="hidden" name="cfg_table" value="<?= h($prodVal) ?>">
                                                    <label class="env-choice"><input type="radio" name="cfg_mode" value="same" checked> Samme tabel</label>
                                                    <label class="env-choice"><input type="radio" name="cfg_mode" value="copy" <?= $dbRow['PrefixTest'] === '' ? 'disabled' : '' ?>> Testkopi</label>
                                                    <button type="submit" class="secondary small">Tilføj til test</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php elseif ($val === null): ?>
                                            <span class="muted">(ikke en simpel tekst)</span>
                                        <?php else: ?>
                                            <?= h($val) ?>
                                            <?php if (!isset($dbTableSet[$val])): ?><span class="badge err">findes ikke i databasen</span><?php endif; ?>
                                            <?php if ($isTest && $hasProd && $prodVal !== null): ?>
                                                <span class="badge <?= $val === $prodVal ? 'warn' : 'ok' ?>"><?= $val === $prodVal ? 'samme tabel som prod' : 'testkopi' ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p class="muted">Der er ingen tabeller i projektets config-filer endnu.</p>
                <?php endif; ?>

                <?php if ($cfgView['test']['exists'] && $cfgView['prod']['exists']): ?>
                    <p style="margin:18px 0 4px"><strong>Tilføj tabel til prod</strong></p>
                    <?php if (!$cfgView['candidates'] && $cfgPlan === null): ?>
                        <p class="muted">Der er ingen <?= $dbRow['PrefixProd'] !== '' ? 'tabeller med prefixet ' . h($dbRow['PrefixProd']) : 'tabeller' ?>, som ikke allerede står i Prod/config.php.</p>
                    <?php else: ?>
                        <form method="post" class="cfg-form">
                            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                            <input type="hidden" name="action" value="deploy_cfgtable_preview">
                            <input type="hidden" name="id" value="<?= (int)$dbRow['ID'] ?>">
                            <div>
                                <label for="cfg_table">Produktionstabel</label>
                                <select id="cfg_table" name="cfg_table" required data-prod-prefix="<?= h($dbRow['PrefixProd']) ?>">
                                    <?php foreach ($cfgView['candidates'] as $t): ?>
                                        <option value="<?= h($t) ?>" <?= $cfgInput['table'] === $t ? 'selected' : '' ?>><?= h($t) ?></option>
                                    <?php endforeach; ?>
                                </select>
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

                    <?php if ($cfgPlan !== null): ?>
                        <div class="sql-preview">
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
                <?php endif; ?>
            <?php endif; ?>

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
                    <div class="sql-preview">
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
            <?php endif; ?>
        <?php endif; ?>
        <div class="actions"><a class="button secondary" href="<?= h($selfUrl) ?>">Luk</a></div>
    </details>
    <?php endif; ?>

    <?php if ($editRow !== null): ?>
    <details class="card" id="udelad" open>
        <summary><h2>Udeladelser – <?= h($editRow['Projektnavn']) ?></h2></summary>
    <form method="post">
        <p class="muted">
            Markér filer og foldere, der ikke skal kopieres til produktion. En markeret folder udelader alt indhold.
            <?= h(implode(' og ', DEPLOY_FORCED_FILES)) ?> i projektets rod er altid udeladt.
        </p>
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="action" value="deploy_save_excludes">
        <input type="hidden" name="id" value="<?= (int)$editRow['ID'] ?>">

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

        <div class="actions">
            <button type="submit">Gem udeladelser</button>
            <a class="button secondary" href="<?= h($selfUrl) ?>">Luk</a>
        </div>
    </form>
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

    <details class="card" id="mysql" <?= ($output !== '' || $errorMessage !== '') ? 'open' : '' ?>>
        <summary><h2>MySQL – vælg tabeller</h2></summary>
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
            <h2 style="margin-top:24px">Resultat – ren tekst</h2>
            <div class="actions">
                <button type="button" class="copy-btn" data-target="result">Kopiér til Claude</button>
            </div>
            <textarea id="result" readonly spellcheck="false"><?= h($output) ?></textarea>
            <p class="muted">Kopier hele teksten og indsæt den i Claude.</p>
        <?php endif; ?>
    </form>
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
    }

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
