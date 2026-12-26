<?php
declare(strict_types=1);

/*
 * Automatisk deploy fra test (Web/<projekt>) til prod (Prod/<projekt>).
 * Kaldes af projektets GitHub-workflow efter FTP-uploadet:
 *   curl -fsS -X POST --data-urlencode "projekt=<navn>" https://<domæne>/Web/admin/autodeploy.php
 * Slås til og fra pr. projekt på admin-siden (projektets Deploy-fane). Kræver en linje i
 * Deploy-tabellen (udeladelserne bruges).
 * Se deploy_lib.php for, hvorfor kaldet ikke kræver en nøgle.
 */

require_once __DIR__ . '/deploy_lib.php';
require_once __DIR__ . '/auth_lib.php';

date_default_timezone_set('Europe/Copenhagen');
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

function autodeploy_reply(int $status, string $text): never
{
    http_response_code($status);
    echo $text, "\n";
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    autodeploy_reply(405, 'Brug POST med projekt=<navn>.');
}

$name = is_string($_POST['projekt'] ?? null) ? trim($_POST['projekt']) : '';
$config = auth_config();
$webRoot = (string)($config['paths']['test'] ?? dirname(__DIR__));
$prodRoot = (string)($config['paths']['prod'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Prod');
$hidden = array_map('strtolower', array_merge(
    ['vendor', basename(__DIR__), 'GitPHPTemplate', 'GitTemplateWorkflowTarget'],
    array_filter((array)($config['skjulte_sites'] ?? []), 'is_string')
));
if (!deploy_is_valid_project_name($name) || in_array(strtolower($name), $hidden, true)) {
    autodeploy_reply(400, 'Ugyldigt projektnavn.');
}

$testDir = deploy_project_dir($webRoot, $name);
if ($testDir === null) {
    autodeploy_reply(404, "{$name} findes ikke i Web.");
}
if (!autodeploy_lock()) {
    autodeploy_reply(500, 'Kunne ikke låse admin-mappen.');
}
$state = autodeploy_state_read();
$state['kald'][$name] = time();       // viser på admin-siden, at workflowet er sat op
autodeploy_state_write($state);
if (!autodeploy_enabled($state, $name)) {
    // Ikke en fejl: projektets workflow skal ikke fejle, fordi det er slået fra.
    autodeploy_reply(200, "{$name}: automatisk deploy til Prod er slået fra på admin-siden – intet kopieret.");
}
$prodDir = deploy_project_dir($prodRoot, $name);
if ($prodDir === null) {
    autodeploy_reply(409, "{$name} findes ikke i Prod. Opret mappen Prod/{$name} først (fx fra admin-siden).");
}

$syncFile = $testDir . '/' . AUTODEPLOY_SYNC_FILE;
$syncHash = is_file($syncFile) ? (string)@sha1_file($syncFile) : '';
if ($syncHash === '') {
    autodeploy_reply(409, "{$name}: " . AUTODEPLOY_SYNC_FILE . ' findes ikke i Web – deploy med FTP-Deploy-Action først.');
}

if (($state['projekter'][$name]['hash'] ?? '') === $syncHash) {
    autodeploy_reply(200, "{$name}: seneste upload er allerede deployet til Prod.");
}
clearstatcache(true, $syncFile);
if (time() - (int)@filemtime($syncFile) > AUTODEPLOY_MAX_AGE) {
    autodeploy_reply(409, "{$name}: intet nyt upload til Web inden for de seneste " . (AUTODEPLOY_MAX_AGE / 60) . ' minutter.');
}

$log = static function (string $status, string $text) use (&$state, $name): void {
    array_unshift($state['log'], ['tid' => time(), 'projekt' => $name, 'status' => $status, 'tekst' => $text]);
};

$pdo = auth_connect($config);
$row = null;
if ($pdo instanceof PDO) {
    try {
        $table = (string)($config['tables']['Deploy'] ?? 'Deploy');
        $stmt = $pdo->prepare('SELECT EkskluderFiler, EkskluderFoldere FROM ' . auth_qi($table) . ' WHERE TRIM(Projektnavn) = :n LIMIT 1');
        $stmt->execute([':n' => $name]);
        $row = $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        $row = null;
    }
}
if ($row === null) {
    $log('fejl', 'Ingen linje i Deploy-tabellen.');
    autodeploy_state_write($state);
    autodeploy_reply(409, "{$name} har ingen linje i Deploy-tabellen. Opret den på admin-siden.");
}

@set_time_limit(300);
try {
    $changes = deploy_diff($testDir, $prodDir, deploy_excluded_files($row['EkskluderFiler']), deploy_parse_list($row['EkskluderFoldere']));
    $result = $changes ? deploy_copy($testDir, $prodDir, $changes) : ['copied' => 0, 'errors' => []];
} catch (Throwable $e) {
    $result = ['copied' => 0, 'errors' => [$e->getMessage()]];
    $changes = [];
}

if ($result['errors']) {
    $text = "{$result['copied']} af " . count($changes) . " filer kopieret. Fejl: " . implode('; ', array_slice($result['errors'], 0, 5));
    $log('fejl', $text);
    autodeploy_state_write($state);
    autodeploy_reply(500, "{$name}: {$text}");
}

$state['projekter'][$name] = ['hash' => $syncHash, 'tid' => time()];
$text = $changes ? $result['copied'] . ($result['copied'] === 1 ? ' fil' : ' filer') . ' kopieret til Prod.' : 'Ingen forskelle – intet kopieret.';
$log('ok', $text);
autodeploy_state_write($state);
autodeploy_reply(200, "{$name}: {$text}");
