<?php
declare(strict_types=1);

/*
 * Fælles dashboard til fx en tablet, der altid er tændt.
 * Projekterne leverer fliser med dashboard.php i deres rod (se dashboard_lib.php); denne side tegner dem.
 * Kræver en tilmeldt enhed. Valget af fliser gemmes pr. enhed i dashboard-data.php (ikke i databasen).
 * Admin kan redigere en anden enheds dashboard med ?enhed=<id>. ?miljo=test viser testmiljøets fliser.
 * En enhed kan låses (fx en kiosk-tablet): så har den ingen ✎ og kan ikke gemme. Låsen sættes og fjernes fra en anden enhed.
 */

require_once __DIR__ . '/auth_lib.php';
require_once __DIR__ . '/dashboard_lib.php';

date_default_timezone_set('Europe/Copenhagen');
header('Cache-Control: no-store');
header('X-Frame-Options: SAMEORIGIN');

const DASHBOARD_DATA_FILE = __DIR__ . '/dashboard-data.php';
const DASHBOARD_MAX_FLISER = 40;

function dh(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dashboard_data_read(): array
{
    $data = @include DASHBOARD_DATA_FILE;
    return is_array($data) ? $data + ['enheder' => []] : ['enheder' => []];
}

function dashboard_data_write(array $data): bool
{
    $tmp = DASHBOARD_DATA_FILE . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, "<?php\nreturn " . var_export($data, true) . ";\n") === false || !@rename($tmp, DASHBOARD_DATA_FILE)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(DASHBOARD_DATA_FILE, true);
    }
    return true;
}

function dashboard_projekt_ok(string $name): bool
{
    return $name !== '' && $name[0] !== '.' && strlen($name) <= 64 && !preg_match('#[/\\\\\x00]#', $name);
}

/* Enheden bag cookien. Ukendt enhed sendes til tilmeldingen og tilbage hertil. */
$config = auth_config();
$pdo = auth_connect($config);
$t = auth_tables($config);
$token = $_COOKIE[AUTH_COOKIE] ?? null;
$device = $pdo instanceof PDO ? auth_device($pdo, $t, 'TokenHash', is_string($token) ? $token : null) : null;
if (!$pdo instanceof PDO) {
    http_response_code(503);
    exit('Databasen kan ikke nås.');
}
if ($device === null) {
    $retur = auth_safe_return((string)($_SERVER['REQUEST_URI'] ?? ''));
    header('Location: ' . auth_admin_url() . 'tilmeld.php' . ($retur !== '' ? '?retur=' . rawurlencode($retur) : ''), true, 303);
    exit;
}
auth_touch($pdo, $t, $device, AUTH_COOKIE, (string)$token, '/');

/* Hvis dashboard: egen enhed, eller (kun admin) en anden enhed. */
$devices = [];
if ($device['Admin']) {
    $stmt = $pdo->query('SELECT e.ID, e.Navn, b.Navn AS Bruger FROM ' . auth_qi($t['enhed']) . ' e JOIN ' . auth_qi($t['bruger']) . ' b ON b.ID = e.BrugerID'
        . ' WHERE e.Spaerret = 0 AND b.Aktiv = 1 ORDER BY b.Navn, e.Navn');
    foreach ($stmt->fetchAll() as $r) {
        $devices[(int)$r['ID']] = $r['Bruger'] . ' – ' . $r['Navn'];
    }
}
$targetId = $device['EnhedID'];
if ($device['Admin'] && is_string($_GET['enhed'] ?? null) && isset($devices[(int)$_GET['enhed']])) {
    $targetId = (int)$_GET['enhed'];
}

/* Miljø og projekter med fliser. */
$miljo = ($_GET['miljo'] ?? '') === 'test' ? 'test' : 'prod';
$webRoot = (string)($config['paths']['test'] ?? dirname(__DIR__));
$prodRoot = (string)($config['paths']['prod'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Prod');
$root = $miljo === 'prod' ? $prodRoot : $webRoot;
$webBase = rtrim(str_replace('\\', '/', dirname(rtrim(auth_admin_url(), '/'))), '/') . '/';
$base = $miljo === 'prod' ? rtrim(str_replace('\\', '/', dirname(rtrim($webBase, '/'))), '/') . '/Prod/' : $webBase;
$hidden = array_map('strtolower', array_merge(
    ['vendor', basename(__DIR__), 'GitPHPTemplate', 'GitTemplateWorkflowTarget'],
    array_filter((array)($config['skjulte_sites'] ?? []), 'is_string')
));
$titles = [];
try {
    $deployTable = (string)($config['tables']['Deploy'] ?? 'Deploy');
    foreach ($pdo->query('SELECT Projektnavn, Beskrivelse FROM ' . auth_qi($deployTable))->fetchAll() as $r) {
        $titles[strtolower(trim((string)$r['Projektnavn']))] = trim((string)$r['Beskrivelse']);
    }
} catch (Throwable $e) {
    // Uden Deploy-tabellen bruges mappenavnene.
}
$projects = [];
foreach (@scandir($root) ?: [] as $entry) {
    $dir = $root . DIRECTORY_SEPARATOR . $entry;
    if ($entry[0] !== '.' && !in_array(strtolower($entry), $hidden, true) && !is_link($dir) && is_file($dir . '/dashboard.php')) {
        $title = $titles[strtolower($entry)] ?? '';
        $projects[$entry] = ['navn' => $entry, 'titel' => $title !== '' ? $title : $entry, 'url' => $base . rawurlencode($entry) . '/dashboard.php'];
    }
}
uasort($projects, static fn(array $a, array $b): int => strnatcasecmp($a['titel'], $b['titel']));

$data = dashboard_data_read();
$layout = (array)($data['enheder'][$targetId] ?? []);
$layout += ['fliser' => [['p' => '', 'f' => 'ur', 'str' => '2x1', 'titel' => 'Ur']], 'nat' => null, 'rev' => 0, 'laast' => false];
/* Den enhed, der bruges lige nu, er låst: ingen redigering herfra. Låsen kan kun ændres fra en anden enhed. */
$selvLaast = !empty($data['enheder'][$device['EnhedID']]['laast']);
$andenEnhed = $targetId !== $device['EnhedID'];
foreach ($devices as $id => $navn) {
    if (!empty($data['enheder'][$id]['laast'])) {
        $devices[$id] = $navn . ' (låst)';
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['dashboard_csrf'])) {
    $_SESSION['dashboard_csrf'] = bin2hex(random_bytes(16));
}
$csrf = (string)$_SESSION['dashboard_csrf'];
session_write_close();

/* Versionen ændres, når siden er deployet igen, eller dashboardet er gemt (også fra en anden enhed). */
$version = substr(sha1(filemtime(__FILE__) . '|' . filemtime(__DIR__ . '/dashboard_lib.php') . '|' . filemtime(__DIR__ . '/dashboard_ikoner.php')
    . '|' . (int)@filemtime(DASHBOARD_IKON_FIL_EKSTRA) . '|' . (int)$layout['rev']), 0, 12);
if (isset($_GET['version'])) {
    dashboard_json(200, ['version' => $version]);
}
/* Friske valgmuligheder til redigeringen: projekter med fliser og hele ikonsættet. */
if (isset($_GET['valg'])) {
    dashboard_json(200, ['projekter' => array_values($projects), 'ikoner' => array_map(static fn(array $i): string => $i['svg'], dashboard_ikoner())]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in) || !hash_equals($csrf, (string)($in['csrf'] ?? ''))) {
        dashboard_json(400, ['ok' => false, 'fejl' => 'Siden er forældet. Genindlæs og prøv igen.']);
    }
    if ($selvLaast) {
        dashboard_json(403, ['ok' => false, 'fejl' => 'Redigering er låst på denne enhed. Ret dashboardet fra en anden enhed.']);
    }
    $fliser = [];
    foreach (array_slice((array)($in['fliser'] ?? []), 0, DASHBOARD_MAX_FLISER) as $f) {
        $p = is_string($f['p'] ?? null) ? $f['p'] : '';
        $fid = is_string($f['f'] ?? null) ? $f['f'] : '';
        if (!preg_match('/^[a-z0-9_-]{1,40}$/i', $fid) || ($p === '' ? $fid !== 'ur' : !dashboard_projekt_ok($p))) {
            continue;
        }
        $fliser[] = [
            'p'     => $p,
            'f'     => $fid,
            'str'   => in_array($f['str'] ?? '', DASHBOARD_STR, true) ? $f['str'] : '1x1',
            'titel' => dashboard_kort(dashboard_tekst($f['titel'] ?? ''), 60),
        ];
    }
    $nat = null;
    $fra = (string)($in['nat']['fra'] ?? '');
    $til = (string)($in['nat']['til'] ?? '');
    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $fra) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $til) && $fra !== $til) {
        $nat = ['fra' => $fra, 'til' => $til];
    }
    $lock = @fopen(DASHBOARD_DATA_FILE . '.lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    $data = dashboard_data_read();
    $rev = (int)($data['enheder'][$targetId]['rev'] ?? 0) + 1;
    $laast = $andenEnhed ? ($in['laast'] ?? false) === true : !empty($data['enheder'][$targetId]['laast']);
    $data['enheder'][$targetId] = ['fliser' => $fliser, 'nat' => $nat, 'laast' => $laast, 'rev' => $rev, 'gemt' => time()];
    if (!dashboard_data_write($data)) {
        dashboard_json(500, ['ok' => false, 'fejl' => 'Kunne ikke gemme (kan admin-mappen skrives?).']);
    }
    dashboard_json(200, ['ok' => true]);
}

$boot = [
    'projekter' => array_values($projects),
    'fliser'    => array_values($layout['fliser']),
    'nat'       => $layout['nat'],
    'laast'     => (bool)$layout['laast'],
    'csrf'      => $csrf,
    'version'   => $version,
    'gemUrl'    => (string)($_SERVER['REQUEST_URI'] ?? ''),
    'miljo'     => $miljo,
    'ikoner'    => array_map(static fn(array $i): string => $i['svg'], dashboard_ikoner()),
];
$selfPath = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') ?: '';
?>
<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#0e1116">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<title>Dashboard</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'><rect x='2' y='2' width='9' height='9' rx='2' fill='%234f8cff'/><rect x='13' y='2' width='9' height='9' rx='2' fill='%233fb950'/><rect x='2' y='13' width='20' height='9' rx='2' fill='%23d29922'/></svg>">
<style>
:root { --bg:#0e1116; --flise:#181c24; --kant:#262b36; --tekst:#e9ecf2; --svag:#97a0b0; --ok:#3fb950; --advarsel:#e3a008; --fejl:#f85149; --neutral:#4f8cff; --gap:12px; --kol:2; }
@media (min-width: 700px)  { :root { --kol:3; } }
@media (min-width: 1000px) { :root { --kol:4; } }
@media (min-width: 1500px) { :root { --kol:6; } }
* { box-sizing:border-box; }
html, body { margin:0; height:100%; background:var(--bg); color:var(--tekst); font-family:system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
body { padding:calc(var(--gap) + env(safe-area-inset-top)) var(--gap) var(--gap); -webkit-user-select:none; user-select:none; transition:filter 2s; }
body.nat { filter:brightness(.35); }
.gitter { display:grid; gap:var(--gap); grid-template-columns:repeat(var(--kol), minmax(0, 1fr));
  grid-auto-rows:var(--raekke, max(160px, calc((100dvh - 4 * var(--gap)) / 3))); grid-auto-flow:dense; }
.flise { position:relative; background:var(--flise); border:1px solid var(--kant); border-radius:16px; padding:14px 16px 12px; overflow:hidden;
  display:flex; flex-direction:column; min-width:0; border-left:5px solid var(--kant); container-type:size; }
.flise[data-str="2x1"], .flise[data-str="2x2"] { grid-column:span min(2, var(--kol)); }
.flise[data-str="1x2"], .flise[data-str="2x2"] { grid-row:span 2; }
.flise.s-ok { border-left-color:var(--ok); } .flise.s-advarsel { border-left-color:var(--advarsel); } .flise.s-fejl { border-left-color:var(--fejl); }
.hoved { display:flex; justify-content:space-between; align-items:baseline; gap:8px; font-size:15px; color:var(--svag); min-width:0; }
.hoved .titel { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-weight:600; letter-spacing:.01em; }
.hoved .kilde { margin-left:auto; font-size:12px; white-space:nowrap; opacity:.7; font-variant-numeric:tabular-nums; }
.hoved .kilde .navn:not(:empty) + .tid::before { content:" · "; }
.hoved .kilde .tid { opacity:.75; }
.flise[data-str="1x1"] .hoved .kilde .navn { display:none; }   /* i en lille flise kun tiden */
.flise[data-str="1x1"] .hoved .kilde .tid::before { content:none; }
.krop { flex:1; min-height:0; display:flex; flex-direction:column; justify-content:center; }
.forældet .krop { opacity:.45; }
.forældet .hoved .kilde::after { content:" · forældet"; color:var(--advarsel); }
.vaerdi { font-size:clamp(34px, 6vw, 72px); font-weight:700; line-height:1; letter-spacing:-.02em; font-variant-numeric:tabular-nums; }
.flise[data-str="1x1"] .vaerdi { font-size:clamp(30px, 4.6vw, 58px); }
.vaerdi .enhed { font-size:.4em; font-weight:500; color:var(--svag); margin-left:.2em; letter-spacing:0; }
.under { margin-top:8px; color:var(--svag); font-size:16px; line-height:1.3; }
.linjer { list-style:none; margin:0; padding:0; display:flex; flex-direction:column; gap:6px; overflow:hidden; font-size:17px; }
.linjer li { display:flex; justify-content:space-between; gap:12px; align-items:baseline; }
.linjer .t { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.linjer .v { font-variant-numeric:tabular-nums; font-weight:600; white-space:nowrap; }
.prik { display:inline-block; width:9px; height:9px; border-radius:50%; margin-right:8px; background:var(--kant); vertical-align:middle; }
.prik.s-ok { background:var(--ok); } .prik.s-advarsel { background:var(--advarsel); } .prik.s-fejl { background:var(--fejl); } .prik.s-neutral { background:var(--neutral); }
.tekststor { font-size:clamp(20px, 2.6vw, 30px); line-height:1.25; font-weight:600; }
.graf { flex:1; min-height:60px; display:flex; flex-direction:column; }
.graf .top { display:flex; align-items:baseline; gap:10px; }
.graf .top .vaerdi { font-size:clamp(26px, 3.4vw, 44px); }
.graf .forklaring { display:flex; flex-wrap:wrap; gap:4px 16px; font-size:13px; color:var(--svag); margin-top:4px; }
.graf .forklaring .serie { display:inline-flex; align-items:center; gap:6px; white-space:nowrap; }
.graf .forklaring b { color:var(--tekst); font-weight:600; }
.graf .stregprik { width:14px; height:3px; border-radius:2px; display:inline-block; }
.graf .feltprik { width:10px; height:10px; border-radius:2px; display:inline-block; }
.graf .plot { flex:1; min-height:0; display:grid; grid-template-columns:auto 1fr auto; grid-template-rows:auto 1fr auto; margin-top:6px; }
.graf .plot:not(.med-akser) { grid-template-rows:1fr auto; }
.graf .flade { position:relative; min-height:0; }
.graf .flade svg { position:absolute; inset:0; width:100%; height:100%; overflow:visible; }
.graf .yakse { position:relative; font-size:11px; color:var(--svag); font-variant-numeric:tabular-nums; }
.graf .yakse span { position:absolute; transform:translateY(-50%); white-space:nowrap; line-height:1; }
.graf .yakse.venstre span { right:6px; } .graf .yakse.hoejre span { left:6px; }
.graf .yakse .maal { position:static; visibility:hidden; display:block; height:0; padding:0 6px; transform:none; }
.graf .yenhed { font-size:11px; color:var(--svag); padding-bottom:6px; white-space:nowrap; }
.graf .yenhed.hoejre { text-align:right; }
.graf .ikonraekke { position:relative; height:34px; margin-bottom:2px; }
.graf .ikonraekke .ikon { position:absolute; top:0; width:32px; height:32px; transform:translateX(-50%); stroke-width:2.2; }
.graf .akse { display:flex; justify-content:space-between; font-size:12px; color:var(--svag); margin-top:3px; }
.detaljer { display:flex; flex-wrap:wrap; gap:4px 18px; margin-top:10px; font-size:clamp(14px, 1.5vw, 18px); color:var(--tekst); font-variant-numeric:tabular-nums; }
.detalje { display:inline-flex; align-items:center; gap:6px; white-space:nowrap; }
.detalje .ikon { width:1.15em; height:1.15em; color:var(--svag); }
.ikon { width:1em; height:1em; flex:none; stroke:currentColor; fill:none; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.vaerdi .ikon { width:.78em; height:.78em; margin-right:.18em; vertical-align:-.04em; color:var(--svag); }
.tekststor .ikon { width:1.15em; height:1.15em; margin-right:.3em; vertical-align:-.2em; color:var(--svag); }
.hoved .titel .ikon { width:16px; height:16px; margin-right:6px; vertical-align:-3px; }
.linjer .ikon { width:20px; height:20px; margin-right:8px; vertical-align:-4px; color:var(--svag); }
/* Vejrsymboler i farver: sol gul, måne lys, skyer grå, regn blå, slud/sne lyseblå/hvid, torden lilla */
svg.ikon[data-vejr="klart"], svg.ikon[data-vejr="letskyet"] { color:#f5c542; }
svg.ikon[data-vejr="delvisskyet"] { color:#e3c770; }
svg.ikon[data-vejr$="-nat"] { color:#e8dca0; }
svg.ikon[data-vejr="overskyet"] { color:#c3cad6; }
svg.ikon[data-vejr="taage"] { color:#8f98a8; }
svg.ikon[data-vejr="letregn"], svg.ikon[data-vejr^="regnbyger"] { color:#6aa8ff; }
svg.ikon[data-vejr="regn"] { color:#4f8cff; }
svg.ikon[data-vejr="kraftigregn"] { color:#2f6fff; }
svg.ikon[data-vejr="slud"] { color:#6fd3e6; }
svg.ikon[data-vejr="sne"], svg.ikon[data-vejr="snebyger"] { color:#e6f4ff; }
svg.ikon[data-vejr="torden"] { color:#b88cff; }
.ikon.s-ok { color:var(--ok); } .ikon.s-advarsel { color:var(--advarsel); } .ikon.s-fejl { color:var(--fejl); }
.kan-bladres { cursor:pointer; -webkit-tap-highlight-color:transparent; }
.kan-bladres:active { transform:scale(.995); }
.trinprikker { position:absolute; left:0; right:0; bottom:6px; display:flex; justify-content:center; gap:5px; pointer-events:none; }
.trinprikker i { width:5px; height:5px; border-radius:50%; background:var(--kant); }
.trinprikker i.aktiv { background:var(--svag); }
.betjent { cursor:default; border-left-color:var(--neutral); }
.betjening { display:flex; flex-direction:column; gap:10px; margin-top:6px; min-height:0; }
.btekst { font-size:17px; }
.bvalg { display:flex; align-items:center; gap:10px; font-size:15px; color:var(--svag); }
.bvalg select { flex:1; min-width:0; font:inherit; font-size:17px; color:var(--tekst); background:var(--bg); border:1px solid var(--kant); border-radius:10px; padding:8px 10px; }
.bknapper { display:flex; flex-wrap:wrap; gap:14px 24px; }   /* god afstand, så man ikke rammer forkert på en tablet */
.bknap { font:inherit; font-size:17px; font-weight:600; color:var(--tekst); background:#24406f; border:0; border-radius:10px; padding:10px 16px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; }
.bknap .ikon { width:20px; height:20px; }
.bknap.kunikon { padding:12px 18px; min-width:56px; min-height:48px; justify-content:center; }
.bknap.kunikon .ikon { width:24px; height:24px; }
.bknap .tryk { font-size:15px; }
.hoved .hurtigknap { align-self:center; flex:none; margin:-8px -8px -8px 2px; background:var(--kant); min-width:44px; min-height:36px; padding:6px 10px; }
.hoved .hurtigknap .ikon { width:20px; height:20px; }
.betjent .hurtigknap, .redigerer .hurtigknap { display:none; }
.hurtigknap.arbejder .ikon { animation:drej 1s linear infinite; }
@keyframes drej { to { transform:rotate(360deg); } }
.hurtigbesked { position:absolute; left:16px; right:16px; bottom:12px; font-size:14px; color:var(--svag); background:var(--flise); opacity:0; transition:opacity .2s; pointer-events:none; }
.hurtigbesked.vis { opacity:1; }
.hurtigbesked.fejl { color:var(--fejl); }
.bknap.bekraeft { background:var(--advarsel); color:#111; }
.bknap.tilbage { background:var(--kant); font-weight:500; margin-left:auto; }   /* tilbage helt til højre, væk fra handlingerne */
.besked { font-size:15px; color:var(--svag); min-height:1.2em; }
.besked.fejl { color:var(--fejl); }
.fejltekst { color:var(--svag); font-size:15px; }
.ur .hoved { display:none; }
.ur .tid { font-size:clamp(28px, min(26cqi, 52cqh), 150px); font-weight:700; letter-spacing:-.03em; line-height:1; font-variant-numeric:tabular-nums; }
.ur .dato { font-size:clamp(12px, min(6.5cqi, 11cqh), 28px); color:var(--svag); margin-top:.3em; text-transform:capitalize; }
.tom { grid-column:1 / -1; display:flex; align-items:center; justify-content:center; color:var(--svag); font-size:18px; text-align:center; }
/* Redigering */
.rediger-knap { position:fixed; right:10px; bottom:10px; width:44px; height:44px; border-radius:50%; border:1px solid var(--kant); background:var(--flise);
  color:var(--svag); opacity:.25; font-size:20px; cursor:pointer; z-index:5; }
.rediger-knap:hover, .rediger-knap:focus { opacity:1; }
.redigerer .rediger-knap { display:none; }
.rediger-knap.opdater { right:62px; font-size:20px; }
.rediger-knap.opdater.alene { right:10px; }
.bjaelke { display:none; position:sticky; top:0; z-index:10; background:#11151c; border:1px solid var(--kant); border-radius:14px; padding:10px 12px; margin-bottom:var(--gap);
  gap:10px; flex-wrap:wrap; align-items:center; font-size:15px; }
.redigerer .bjaelke { display:flex; }
.bjaelke select, .bjaelke input, .bjaelke button, .styr select, .styr button { font:inherit; font-size:15px; color:var(--tekst); background:#1f2430; border:1px solid #333a48;
  border-radius:9px; padding:7px 10px; }
.bjaelke button.primaer { background:#2f6feb; border-color:#2f6feb; font-weight:600; }
.bjaelke .mellem { flex:1; }
.bjaelke label { color:var(--svag); display:flex; gap:6px; align-items:center; }
.bjaelke .besked { color:var(--advarsel); }
.styr { display:none; position:absolute; inset:auto 8px 8px 8px; gap:6px; justify-content:flex-end; z-index:2; }
.redigerer .styr { display:flex; }
.redigerer .flise { outline:2px dashed #3b4456; outline-offset:-2px; }
.styr button { padding:6px 10px; min-width:38px; }
.styr .fjern { color:var(--fejl); }
</style>
</head>
<body>
<div class="bjaelke" id="bjaelke">
    <select id="nyFlise" aria-label="Flise"><option value="">Henter fliser …</option></select>
    <button type="button" id="tilfoej">Tilføj</button>
    <label>Nat fra <input type="time" id="natFra"> til <input type="time" id="natTil"></label>
    <?php if ($andenEnhed): ?>
        <label title="Den valgte enhed får ingen ✎ og kan ikke ændre sit dashboard. Låsen fjernes herfra igen."><input type="checkbox" id="laast"<?= $layout['laast'] ? ' checked' : '' ?>> Lås redigering på enheden</label>
    <?php endif; ?>
    <?php if ($device['Admin'] && count($devices) > 1): ?>
        <label>Enhed <select id="enhedValg">
            <?php foreach ($devices as $id => $navn): ?>
                <option value="<?= $id ?>"<?= $id === $targetId ? ' selected' : '' ?>><?= dh($navn) ?></option>
            <?php endforeach; ?>
        </select></label>
    <?php endif; ?>
    <span class="besked" id="besked"></span>
    <span class="mellem"></span>
    <a href="<?= dh(auth_admin_url()) ?>" style="color:var(--svag)"><?= $device['Admin'] ? 'Admin' : '' ?></a>
    <button type="button" id="annuller">Annullér</button>
    <button type="button" class="primaer" id="gem">Gem</button>
</div>
<main class="gitter" id="gitter"></main>
<button type="button" class="rediger-knap opdater<?= $selvLaast ? ' alene' : '' ?>" id="opdater" title="Opdatér dashboardet" aria-label="Opdatér dashboardet">↻</button>
<?php if (!$selvLaast): ?>
<button type="button" class="rediger-knap" id="rediger" title="Redigér dashboard" aria-label="Redigér dashboard">✎</button>
<?php endif; ?>

<script>
'use strict';
const BOOT = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
let projekter = Object.fromEntries(BOOT.projekter.map(p => [p.navn, p]));
let manifest = {};            // projekt -> { id -> flise }
let fliser = BOOT.fliser.map(f => ({ ...f }));
let nat = BOOT.nat;
const timere = [];
const gitter = document.getElementById('gitter');

const el = (tag, cls, txt) => { const e = document.createElement(tag); if (cls) e.className = cls; if (txt !== undefined) e.textContent = txt; return e; };
const STR = ['1x1', '2x1', '1x2', '2x2'];

/* Ikon fra det fælles sæt; '-nat' falder tilbage til dagikonet. Ukendte navne giver null. */
function ikon(navn, status) {
    if (!navn) return null;
    const svg = BOOT.ikoner[navn] ?? (navn.endsWith('-nat') ? BOOT.ikoner[navn.slice(0, -4)] : undefined);
    if (!svg) return null;
    const NS = 'http://www.w3.org/2000/svg';
    const e = document.createElementNS(NS, 'svg');
    e.setAttribute('viewBox', '0 0 24 24');
    e.setAttribute('class', 'ikon' + (status && status !== 'neutral' ? ' s-' + status : ''));
    if (!status || status === 'neutral') e.dataset.vejr = navn;   // vejrsymboler får farve i CSS (ukendte navne påvirkes ikke)
    e.setAttribute('aria-hidden', 'true');
    e.innerHTML = svg;
    return e;
}
const medIkon = (elm, navn, status) => { const i = ikon(navn, status); if (i) elm.prepend(i); return elm; };

async function hentManifest(navn) {
    if (manifest[navn]) return manifest[navn];
    const p = projekter[navn];
    if (!p) return (manifest[navn] = {});
    try {
        const r = await fetch(p.url + '?liste', { credentials: 'same-origin', cache: 'no-store' });
        const j = await r.json();
        manifest[navn] = Object.fromEntries((j.fliser || []).map(f => [f.id, f]));
    } catch (e) {
        manifest[navn] = null;   // kunne ikke hentes; prøv igen næste gang
        return {};
    }
    return manifest[navn];
}

/* ---------- Tegning af de enkelte typer ---------- */
function tegnTal(krop, d) {
    const v = medIkon(el('div', 'vaerdi', d.vaerdi), d.ikon, d.status);
    if (d.enhed) v.append(el('span', 'enhed', d.enhed));
    krop.append(v);
    if (d.tekst) krop.append(el('div', 'under', d.tekst));
    if (d.detaljer?.length) {
        const r = el('div', 'detaljer');
        for (const dt of d.detaljer) r.append(medIkon(el('span', 'detalje', dt.tekst), dt.ikon, dt.status));
        krop.append(r);
    }
}
function tegnListe(krop, d) {
    const ul = el('ul', 'linjer');
    for (const l of d.linjer) {
        const li = el('li');
        const t = el('span', 't');
        const li_ikon = ikon(l.ikon, l.status);
        if (li_ikon) t.append(li_ikon);
        else if (l.status !== 'neutral') t.append(el('span', 'prik s-' + l.status));
        t.append(document.createTextNode(l.tekst));
        li.append(t);
        if (l.vaerdi) li.append(el('span', 'v', l.vaerdi));
        ul.append(li);
    }
    krop.style.justifyContent = 'flex-start';
    krop.append(ul);
}
function tegnTekst(krop, d) {
    krop.append(medIkon(el('div', 'tekststor', d.tekst), d.ikon, d.status));
    if (d.undertekst) krop.append(el('div', 'under', d.undertekst));
}
const FARVER = { blaa:'#4f8cff', orange:'#f2994a', groen:'#3fb950', gul:'#e3a008', roed:'#f85149', lilla:'#a78bfa', cyan:'#22c3d6', graa:'#97a0b0' };
const STANDARDFARVER = ['blaa', 'orange', 'lilla', 'cyan'];
const fmtTal = v => v.toLocaleString('da-DK', { maximumFractionDigits: 2 });

/* Pæn akseinddeling: n lige store trin (1, 2, 2,5 eller 5 · 10^k), der dækker [min, max]. */
function skala(min, max, n) {
    if (!(max > min)) { max = min + 1; min -= 1; }
    let trin = Math.pow(10, Math.floor(Math.log10((max - min) / n)));
    for (let forsoeg = 0; forsoeg < 20; forsoeg++) {
        for (const f of [1, 2, 2.5, 5]) {
            const t = trin * f, lo = Math.floor(min / t + 1e-9) * t;
            if (lo + n * t >= max - 1e-9) return { lo, hi: lo + n * t, trin: t };
        }
        trin *= 10;
    }
    return { lo: min, hi: max, trin: (max - min) / n };
}

function tegnGraf(krop, d) {
    const g = el('div', 'graf');
    if (d.vaerdi || d.tekst) {
        const top = el('div', 'top');
        if (d.vaerdi) { const v = medIkon(el('div', 'vaerdi', d.vaerdi), d.ikon, d.status); if (d.enhed) v.append(el('span', 'enhed', d.enhed)); top.append(v); }
        if (d.tekst) top.append(el('div', 'under', d.tekst));
        g.append(top);
    }
    const n = d.x.length, serier = d.serier.filter(sr => sr.vaerdier.some(v => v !== null));
    const statusFarve = getComputedStyle(document.documentElement).getPropertyValue('--' + (d.status === 'neutral' ? 'neutral' : d.status)).trim();
    serier.forEach((sr, i) => { sr.hex = FARVER[sr.farve] || (d.serier.length === 1 ? statusFarve : FARVER[STANDARDFARVER[i % 4]]); });

    // Forklaring: navn og værdi pr. serie
    if (serier.length > 1 || serier.some(sr => sr.navn)) {
        const fk = el('div', 'forklaring');
        for (const sr of serier) {
            const v = sr.vaerdi ?? (d.markering !== undefined && sr.vaerdier[d.markering] !== null ? fmtTal(sr.vaerdier[d.markering]) + (sr.enhed ? ' ' + sr.enhed : '') : '');
            const del = el('span', 'serie');
            const prik = el('i', sr.form === 'soejler' ? 'feltprik' : 'stregprik'); prik.style.background = sr.hex;
            del.append(prik, el('span', '', sr.navn));
            if (v) del.append(el('b', '', v));
            fk.append(del);
        }
        g.append(fk);
    }

    // Akser: hver side samler sine serier; søjler starter altid ved 0
    const TRIN = 4, akser = {};
    for (const side of ['venstre', 'hoejre']) {
        const ss = serier.filter(sr => sr.akse === side);
        if (!ss.length) continue;
        const vs = ss.flatMap(sr => sr.vaerdier.filter(v => v !== null));
        const harSoejler = ss.some(sr => sr.form === 'soejler');
        let min = Math.min(...vs), max = Math.max(...vs);
        if (harSoejler) { min = Math.min(min, 0); max = Math.max(max, 0); }
        const fastMin = ss.map(sr => sr.min).find(v => v !== undefined), fastMax = ss.map(sr => sr.max).find(v => v !== undefined);
        if (fastMin !== undefined) min = fastMin;
        if (fastMax !== undefined) max = fastMax;
        let sk;
        if (d.akser) sk = skala(min, max, TRIN);
        else if (harSoejler) sk = { lo: min, hi: max > min ? max : min + 1 };
        else {
            const luft = Math.max((max - min) * 0.15, 0.5);
            sk = { lo: fastMin ?? min - luft, hi: fastMax ?? max + luft };
        }
        sk.enhed = ss.find(sr => sr.enhed)?.enhed || '';
        akser[side] = sk;
    }

    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 100 100');
    svg.setAttribute('preserveAspectRatio', 'none');
    const kant = d.akser ? 0 : 2;
    const Y = (sk, v) => 100 - kant - (v - sk.lo) / (sk.hi - sk.lo) * (100 - 2 * kant);
    const mk = (navn, attr) => { const e = document.createElementNS(NS, navn); for (const k in attr) e.setAttribute(k, attr[k]); return e; };

    if (d.akser) {
        for (let i = 0; i <= TRIN; i++) {
            const y = (i / TRIN * 100).toFixed(2);
            svg.append(mk('line', { x1: 0, x2: 100, y1: y, y2: y, stroke: '#e9ecf2', 'stroke-opacity': i === TRIN ? '.25' : '.08', 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke' }));
        }
    }
    const soejler = serier.filter(sr => sr.form === 'soejler');
    const w = n ? 100 / n : 100;
    const X = soejler.length ? (i => (i + .5) * w) : (i => n === 1 ? 50 : i / (n - 1) * 100);
    soejler.forEach((sr, si) => {
        const sk = akser[sr.akse], bw = w * .76 / soejler.length;
        const y0 = Y(sk, Math.min(Math.max(0, sk.lo), sk.hi));
        sr.vaerdier.forEach((v, i) => {
            if (v === null || v === 0) return;
            const y = Y(sk, Math.min(Math.max(v, sk.lo), sk.hi));
            svg.append(mk('rect', {
                x: (i * w + w * .12 + si * bw).toFixed(2), width: bw.toFixed(2), rx: '.6',
                y: Math.min(y, y0).toFixed(2), height: Math.max(.4, Math.abs(y0 - y)).toFixed(2), fill: sr.hex,
                opacity: i === d.markering ? '1' : (d.markering !== undefined ? '.45' : '.85'),
            }));
        });
    });
    for (const sr of serier.filter(sr => sr.form === 'linje')) {
        const sk = akser[sr.akse];
        // Kurven brydes, hvor der mangler værdier
        const stykker = [[]];
        sr.vaerdier.forEach((v, i) => { if (v === null) { if (stykker.at(-1).length) stykker.push([]); } else stykker.at(-1).push(X(i).toFixed(2) + ',' + Y(sk, v).toFixed(2)); });
        for (const st of stykker.filter(st => st.length)) {
            if (serier.length === 1 && !soejler.length) {
                const bund = Y(sk, sk.lo).toFixed(2);
                svg.append(mk('polygon', { points: st[0].split(',')[0] + ',' + bund + ' ' + st.join(' ') + ' ' + st.at(-1).split(',')[0] + ',' + bund, fill: sr.hex, opacity: '.15' }));
            }
            if (st.length === 1) st.push(st[0]);
            svg.append(mk('polyline', { points: st.join(' '), fill: 'none', stroke: sr.hex, 'stroke-width': 2.5, 'vector-effect': 'non-scaling-stroke', 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }));
        }
    }
    if (d.markering !== undefined && (serier.some(sr => sr.form === 'linje') || serier.length > 1)) {
        const x = X(d.markering).toFixed(2);
        svg.append(mk('line', { x1: x, x2: x, y1: 0, y2: 100, stroke: '#e9ecf2', 'stroke-opacity': '.5', 'stroke-width': 1, 'vector-effect': 'non-scaling-stroke', 'stroke-dasharray': '3 3' }));
    }

    // Gitter: enheder øverst, tal i siderne, x-etiketter nederst
    const plot = el('div', 'plot' + (d.akser ? ' med-akser' : ''));
    const akseKolonne = side => {
        const sk = akser[side], k = el('div', 'yakse ' + side);
        if (!d.akser || !sk) return k;
        const etiketter = [];
        for (let i = 0; i <= TRIN; i++) etiketter.push(fmtTal(Math.round((sk.lo + i * (sk.hi - sk.lo) / TRIN) * 1e6) / 1e6));
        etiketter.forEach((t, i) => { const e = el('span', '', t); e.style.top = (100 - i / TRIN * 100) + '%'; k.append(e); });
        k.append(el('span', 'maal', etiketter.reduce((a, b) => b.length > a.length ? b : a, '')));
        return k;
    };
    if (d.akser) {
        plot.append(el('div', 'yenhed venstre', akser.venstre?.enhed || ''), el('div'), el('div', 'yenhed hoejre', akser.hoejre?.enhed || ''));
    }
    if (d.ikoner && n > 0) {
        // Ikonrække over grafen, på samme x som punkterne; ved mange punkter kun hvert 3. (højst ca. 10)
        const hvert = Math.max(1, Math.ceil(n / 10));
        const raekke = el('div', 'ikonraekke');
        d.ikoner.forEach((navn, i) => {
            if (i % hvert || !navn) return;
            const ik = ikon(navn);
            if (!ik) return;
            ik.style.left = X(i) + '%';
            raekke.append(ik);
        });
        plot.append(el('div'), raekke, el('div'));
        plot.style.gridTemplateRows = (d.akser ? 'auto ' : '') + 'auto 1fr' + (n > 1 ? ' auto' : '');
    }
    const flade = el('div', 'flade'); flade.append(svg);
    plot.append(akseKolonne('venstre'), flade, akseKolonne('hoejre'));
    if (n > 1) {
        const xa = el('div', 'akse');
        const midt = Math.floor((n - 1) / 2);
        xa.append(el('span', '', d.x[0]), el('span', '', d.x[midt]), el('span', '', d.x[n - 1] + (d.xenhed ? ' ' + d.xenhed : '')));
        plot.append(el('div'), xa, el('div'));
    }
    g.append(plot);
    krop.append(g);
}
const TEGN = { tal: tegnTal, liste: tegnListe, graf: tegnGraf, tekst: tegnTekst };

/* ---------- Fliser ---------- */
function urFlise(boks) {
    boks.classList.add('ur');
    const krop = boks.querySelector('.krop');
    const tid = el('div', 'tid'), dato = el('div', 'dato');
    krop.append(tid, dato);
    const opdater = () => {
        const n = new Date();
        tid.textContent = n.toLocaleTimeString('da-DK', { hour: '2-digit', minute: '2-digit' });
        dato.textContent = n.toLocaleDateString('da-DK', { weekday: 'long', day: 'numeric', month: 'long' });
    };
    opdater();
    timere.push(setInterval(opdater, 1000));
}

/*
 * Rækkehøjde: fliserne skal være nogenlunde kvadratiske og fylde skærmen ud i højden.
 * Liggende tablet: 3 rækker; stående: flere og lavere rækker i stedet for høje, smalle fliser.
 */
function tilpasRaekker() {
    const rod = document.documentElement, cs = getComputedStyle(rod);
    const gap = parseFloat(cs.getPropertyValue('--gap')) || 12;
    const kol = parseInt(cs.getPropertyValue('--kol'), 10) || 2;
    const bredde = document.getElementById('gitter').clientWidth || innerWidth - 2 * gap;
    const hoejde = innerHeight - 2 * gap;
    const kolBredde = (bredde - (kol - 1) * gap) / kol;
    const raekker = Math.max(2, Math.round((hoejde + gap) / (kolBredde * 0.85 + gap)));
    const h = Math.max(120, (hoejde - (raekker - 1) * gap) / raekker);
    rod.style.setProperty('--raekke', h.toFixed(1) + 'px');
}
addEventListener('resize', tilpasRaekker);
addEventListener('orientationchange', () => setTimeout(tilpasRaekker, 300));

async function projektFlise(boks, f) {
    const m = await hentManifest(f.p);
    const info = m[f.f];
    const krop = boks.querySelector('.krop');
    if (!info) {
        krop.append(el('div', 'fejltekst', manifest[f.p] === null ? 'Projektet svarer ikke.' : 'Flisen findes ikke længere eller kræver adgang.'));
        return;
    }
    const titel = boks.querySelector('.titel');
    titel.textContent = info.titel;
    medIkon(titel, info.ikon);
    const url = projekter[f.p].url + '?flise=' + encodeURIComponent(f.f);
    let sidstOk = 0;
    // Bladring: tryk går et trin frem (og rundt); efter 'tilbage' sekunder uden tryk går flisen til trin 0.
    const antal = Math.max(1, info.trin || 1);
    let trin = 0, kald = 0, tilbageTimer = 0, prikker = null;
    const visPrikker = () => {
        if (antal < 2) return;
        if (!prikker) { prikker = el('div', 'trinprikker'); boks.append(prikker); }
        prikker.replaceChildren(...Array.from({ length: antal }, (_, i) => el('i', i === trin ? 'aktiv' : '')));
    };
    let betjent = false;   // betjeningssiden er åben: almindelige opdateringer venter
    const hent = async () => {
        if (betjent) return;
        const mit = ++kald;
        try {
            const r = await fetch(url + (trin ? '&trin=' + trin : ''), { credentials: 'same-origin', cache: 'no-store' });
            const j = await r.json();
            if (mit !== kald || betjent) return;   // et nyere tryk er allerede på vej
            if (!j.ok) throw new Error(j.fejl || 'fejl');
            krop.replaceChildren();
            boks.classList.remove('s-ok', 's-advarsel', 's-fejl', 'forældet');
            visTid(boks, j.tid);
            if (j.data.status && j.data.status !== 'neutral') boks.classList.add('s-' + j.data.status);
            if (j.type && j.type !== info.type) info.type = j.type;   // projektet har skiftet flisens type siden sidelæsningen
            (TEGN[info.type] || tegnTekst)(krop, j.data);
            sidstOk = Date.now();
        } catch (e) {
            if (!sidstOk) { krop.replaceChildren(el('div', 'fejltekst', 'Ingen data lige nu.')); }
        }
    };
    if (info.knap) {
        // Hurtigknap på forsiden: udfører handlingen og henter flisen igen, uden at åbne betjeningen.
        const k = ikonKnap(info.knap.tekst, info.knap.ikon);
        k.classList.add('hurtigknap');
        const besked = el('div', 'hurtigbesked');
        let beskedTimer = 0;
        const vis = (t, fejl) => { besked.textContent = t; besked.classList.toggle('fejl', !!fejl); besked.classList.add('vis');
            clearTimeout(beskedTimer); beskedTimer = setTimeout(() => besked.classList.remove('vis'), 4000); };
        k.addEventListener('click', async e => {
            e.stopPropagation();
            if (betjent || k.disabled || document.body.classList.contains('redigerer')) return;
            k.disabled = true; k.classList.add('arbejder');
            try {
                const j = await sendHandling(projekter[f.p].url + '?flise=' + encodeURIComponent(f.f), info.knap.handling, {});
                vis(j.ok ? (j.besked || 'Udført.') : (j.fejl || 'Det lykkedes ikke.'), !j.ok);
                await hent();
            } catch (err) { vis('Ingen forbindelse. Prøv igen.', true); }
            k.disabled = false; k.classList.remove('arbejder');
        });
        boks.querySelector('.hoved').append(k);   // øverst til højre i flisens hoved, efter kilde og tid
        boks.append(besked);
    }
    if (info.betjening) {
        boks.classList.add('kan-bladres');
        const luk = () => { betjent = false; boks.classList.remove('betjent'); hent(); };
        boks.addEventListener('click', e => {
            if (betjent || document.body.classList.contains('redigerer')) return;
            e.stopPropagation();
            betjent = true;
            boks.classList.add('betjent');
            aabnBetjening(boks, krop, projekter[f.p].url + '?flise=' + encodeURIComponent(f.f), luk);
        });
    } else if (antal > 1) {
        boks.classList.add('kan-bladres');
        visPrikker();
        boks.addEventListener('click', () => {
            if (document.body.classList.contains('redigerer')) return;
            trin = (trin + 1) % antal;
            visPrikker();
            hent();
            clearTimeout(tilbageTimer);
            if (trin) {
                tilbageTimer = setTimeout(() => { trin = 0; visPrikker(); hent(); }, (info.tilbage || 15) * 1000);
                timere.push(tilbageTimer);
            }
        });
    }
    await hent();
    timere.push(setInterval(hent, info.interval * 1000));
    timere.push(setInterval(() => {
        boks.classList.toggle('forældet', sidstOk > 0 && Date.now() - sidstOk > info.interval * 3000 + 60000);
    }, 30000));
}

/** Sender en handling til projektets dashboard.php (POST med X-Dashboard-headeren). */
async function sendHandling(url, navn, vaerdier) {
    const r = await fetch(url + '&handling=' + encodeURIComponent(navn), { method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'X-Dashboard': 'handling' }, body: JSON.stringify({ vaerdier }) });
    return r.json();
}

/** Knap med kun ikon (teksten som tooltip og til skærmlæsere); uden kendt ikon vises teksten. */
function ikonKnap(tekst, navn) {
    const b = el('button', 'bknap');
    const i = ikon(navn);
    if (i) { b.append(i); b.classList.add('kunikon'); b.title = tekst; b.setAttribute('aria-label', tekst); }
    else b.textContent = tekst;
    return b;
}

/** Betjeningssiden i en flise: valg sendes med det samme, knapper med bekræftelse kræver to tryk. */
async function aabnBetjening(boks, krop, url, luk) {
    let lukTimer = 0;
    const vent = (sek = 30) => { clearTimeout(lukTimer); lukTimer = setTimeout(slut, sek * 1000); };
    const slut = () => { clearTimeout(lukTimer); boks.removeEventListener('pointerdown', aktiv); luk(); };
    const aktiv = () => vent();
    boks.addEventListener('pointerdown', aktiv);
    timere.push(lukTimer);
    const besked = el('div', 'besked');
    const vis = (tekst, fejl) => { besked.textContent = tekst || ''; besked.classList.toggle('fejl', !!fejl); };
    const handling = async (navn, vaerdier) => {
        vis('Et øjeblik …');
        try {
            const j = await sendHandling(url, navn, vaerdier);
            if (!j.ok) { vis(j.fejl || 'Det lykkedes ikke.', true); return; }
            if (j.luk) { vis(j.besked || 'Udført.'); vent(3); return; }
            await tegn(j.besked || 'Gemt.');
        } catch (e) { vis('Ingen forbindelse. Prøv igen.', true); }
    };
    const tegn = async (beskedTekst) => {
        let d;
        try {
            const r = await fetch(url + '&betjening=1', { credentials: 'same-origin', cache: 'no-store' });
            const j = await r.json();
            if (!j.ok) throw new Error(j.fejl);
            d = j.data;
        } catch (e) { krop.replaceChildren(el('div', 'fejltekst', 'Betjeningen kan ikke hentes lige nu.')); vent(5); return; }
        const side = el('div', 'betjening');
        if (d.tekst) side.append(el('div', 'btekst' + (d.status !== 'neutral' ? ' s-' + d.status : ''), d.tekst));
        for (const v of d.valg) {
            const lab = el('label', 'bvalg', v.tekst);
            const sel = el('select');
            for (const m of v.muligheder) { const o = el('option', '', m.tekst); o.value = m.vaerdi; o.selected = m.vaerdi === v.valgt; sel.append(o); }
            sel.addEventListener('change', () => handling(v.handling, { [v.navn]: sel.value }));
            lab.append(sel); side.append(lab);
        }
        const knapper = el('div', 'bknapper');
        for (const k of d.knapper) {
            const b = ikonKnap(k.tekst, k.ikon);
            let klar = 0;
            b.addEventListener('click', () => {
                if (k.bekraeft && Date.now() - klar > 4000) {
                    klar = Date.now(); b.classList.add('bekraeft');
                    const tryk = el('span', 'tryk', 'Tryk igen'); b.append(tryk);
                    setTimeout(() => { b.classList.remove('bekraeft'); tryk.remove(); }, 4000);
                    return;
                }
                klar = 0;
                const vaerdier = {};
                side.querySelectorAll('select').forEach((s, i) => { vaerdier[d.valg[i].navn] = s.value; });
                handling(k.handling, vaerdier);
            });
            knapper.append(b);
        }
        const tilbage = ikonKnap('Tilbage', 'tilbage');
        tilbage.classList.add('tilbage');
        tilbage.addEventListener('click', e => { e.stopPropagation(); slut(); });
        knapper.append(tilbage);
        side.append(knapper, besked);
        vis(beskedTekst);
        krop.replaceChildren(side);
        vent();
    };
    krop.replaceChildren(el('div', 'under', 'Henter betjening …'));
    await tegn('');
}

/** Sidste opdatering, diskret i hjørnet efter projektnavnet: "Dagen · 10.52". */
function visTid(boks, tid) {
    const kilde = boks.querySelector('.hoved .kilde');
    if (!kilde) return;
    let t = kilde.querySelector('.tid');
    if (!t) { t = el('span', 'tid'); kilde.append(t); }
    const d = tid ? new Date(tid * 1000) : new Date();
    t.textContent = String(d.getHours()).padStart(2, '0') + '.' + String(d.getMinutes()).padStart(2, '0');
    t.title = 'Opdateret ' + d.toLocaleString('da-DK');
}

function tegnAlt() {
    timere.splice(0).forEach(clearInterval);
    gitter.replaceChildren();
    if (!fliser.length) {
        gitter.append(el('div', 'flise tom', 'Ingen fliser endnu. Tryk på ✎ nederst til højre for at vælge.'));
    }
    fliser.forEach((f, i) => {
        const boks = el('section', 'flise');
        boks.dataset.str = f.str;
        const hoved = el('div', 'hoved');
        const kilde = el('span', 'kilde');
        kilde.append(el('span', 'navn', f.p ? (projekter[f.p]?.titel || f.p) : ''));
        hoved.append(el('span', 'titel', f.titel || f.f), kilde);
        boks.append(hoved, el('div', 'krop'));
        boks.append(styr(i));
        gitter.append(boks);
        if (!f.p && f.f === 'ur') urFlise(boks);
        else if (!projekter[f.p]) boks.querySelector('.krop').append(el('div', 'fejltekst', 'Projektet har ikke længere fliser.'));
        else projektFlise(boks, f);
    });
}

/* ---------- Redigering ---------- */
let backup = null;
function styr(i) {
    const s = el('div', 'styr');
    const knap = (txt, titel, fn, cls) => { const b = el('button', cls || '', txt); b.type = 'button'; b.title = titel; b.onclick = fn; return b; };
    s.append(knap('◀', 'Flyt frem', () => flyt(i, -1)), knap('▶', 'Flyt tilbage', () => flyt(i, 1)));
    const sel = el('select');
    sel.title = 'Størrelse';
    STR.forEach(v => { const o = el('option', '', v.replace('x', '×')); o.value = v; o.selected = v === fliser[i].str; sel.append(o); });
    sel.onchange = () => { fliser[i].str = sel.value; tegnAlt(); };
    s.append(sel, knap('✕', 'Fjern', () => { fliser.splice(i, 1); tegnAlt(); }, 'fjern'));
    return s;
}
function flyt(i, d) {
    const j = i + d;
    if (j < 0 || j >= fliser.length) return;
    [fliser[i], fliser[j]] = [fliser[j], fliser[i]];
    tegnAlt();
}
/* Hentes forfra, hver gang der trykkes ✎: nye projekter, fliser og ikoner kommer med uden genindlæsning. */
async function fyldValg() {
    const sel = document.getElementById('nyFlise');
    sel.replaceChildren(el('option', '', 'Henter fliser …'));
    sel.disabled = true;
    try {
        const u = new URL(BOOT.gemUrl, location.href);
        u.searchParams.set('valg', '1');
        const r = await fetch(u, { credentials: 'same-origin', cache: 'no-store' });
        const j = await r.json();
        if (Array.isArray(j.projekter)) {
            BOOT.projekter = j.projekter;
            projekter = Object.fromEntries(j.projekter.map(p => [p.navn, p]));
        }
        if (j.ikoner) BOOT.ikoner = j.ikoner;
    } catch (e) { /* behold de kendte projekter */ }
    manifest = {};
    await Promise.all(BOOT.projekter.map(p => hentManifest(p.navn)));
    sel.disabled = false;
    sel.replaceChildren();
    const g0 = el('optgroup'); g0.label = 'Dashboard';
    const ur = el('option', '', 'Ur og dato'); ur.value = JSON.stringify({ p: '', f: 'ur', str: '2x1', titel: 'Ur' });
    g0.append(ur); sel.append(g0);
    for (const p of BOOT.projekter) {
        const m = await hentManifest(p.navn);
        const ids = Object.keys(m);
        if (!ids.length) continue;
        const g = el('optgroup'); g.label = p.titel;
        ids.forEach(id => {
            const f = m[id];
            const o = el('option', '', f.titel);
            o.value = JSON.stringify({ p: p.navn, f: id, str: f.str, titel: f.titel });
            g.append(o);
        });
        sel.append(g);
    }
}
function natFelter() {
    document.getElementById('natFra').value = nat?.fra || '';
    document.getElementById('natTil').value = nat?.til || '';
}
const redigerKnap = document.getElementById('rediger');
if (redigerKnap) redigerKnap.onclick = () => {
    backup = { fliser: JSON.parse(JSON.stringify(fliser)), nat };
    document.body.classList.add('redigerer');
    document.body.classList.remove('nat');
    natFelter();
    fyldValg();
};
document.getElementById('tilfoej').onclick = () => {
    const v = document.getElementById('nyFlise').value;
    if (!v) return;
    fliser.push(JSON.parse(v));
    tegnAlt();
    window.scrollTo(0, document.body.scrollHeight);
};
document.getElementById('annuller').onclick = () => {
    fliser = backup.fliser; nat = backup.nat;
    document.body.classList.remove('redigerer');
    tegnAlt(); tjekNat();
};
document.getElementById('gem').onclick = async () => {
    const fra = document.getElementById('natFra').value, til = document.getElementById('natTil').value;
    nat = fra && til && fra !== til ? { fra, til } : null;
    const besked = document.getElementById('besked');
    besked.textContent = 'Gemmer …';
    try {
        const r = await fetch(BOOT.gemUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf: BOOT.csrf, fliser, nat, laast: !!document.getElementById('laast')?.checked }) });
        const j = await r.json();
        if (!j.ok) throw new Error(j.fejl);
        location.reload();
    } catch (e) {
        besked.textContent = e.message || 'Kunne ikke gemme.';
    }
};
const enhedValg = document.getElementById('enhedValg');
if (enhedValg) enhedValg.onchange = () => {
    const u = new URL(location.href);
    u.searchParams.set('enhed', enhedValg.value);
    location.href = u.toString();
};

/* ---------- Nat, skærm og nye versioner ---------- */
function tjekNat() {
    if (!nat || document.body.classList.contains('redigerer')) { document.body.classList.remove('nat'); return; }
    const n = new Date();
    const nu = String(n.getHours()).padStart(2, '0') + ':' + String(n.getMinutes()).padStart(2, '0');
    const inde = nat.fra < nat.til ? (nu >= nat.fra && nu < nat.til) : (nu >= nat.fra || nu < nat.til);
    document.body.classList.toggle('nat', inde);
}
setInterval(tjekNat, 30000);

let wakeLock = null;
async function holdVaagen() {
    try { if ('wakeLock' in navigator && document.visibilityState === 'visible') wakeLock = await navigator.wakeLock.request('screen'); } catch (e) {}
}
document.addEventListener('visibilitychange', holdVaagen);

/* Nyt layout (gemt fra en anden enhed) eller en ny deploy: genindlæs. Tjekkes hvert 30. sekund og når siden bliver synlig igen. */
async function tjekVersion() {
    if (document.body.classList.contains('redigerer')) return;
    try {
        const u = new URL(BOOT.gemUrl, location.href);
        u.searchParams.set('version', '1');
        const j = await (await fetch(u, { credentials: 'same-origin', cache: 'no-store' })).json();
        if (j.version && j.version !== BOOT.version) location.reload();
    } catch (e) {}
}
setInterval(tjekVersion, 30000);
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') tjekVersion(); });
document.getElementById('opdater').onclick = () => location.reload();
// Genindlæs en gang i døgnet (kl. ca. 4) for at rydde op i hukommelsen.
setTimeout(() => location.reload(), ((28 - new Date().getHours()) % 24 || 24) * 3600000);

tilpasRaekker();
tegnAlt();
tjekNat();
holdVaagen();
</script>
</body>
</html>
