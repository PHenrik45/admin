<?php
declare(strict_types=1);

/*
 * Fælles dashboard til fx en tablet, der altid er tændt.
 * Projekterne leverer fliser med dashboard.php i deres rod (se dashboard_lib.php); denne side tegner dem.
 * Kræver en tilmeldt enhed. Valget af fliser gemmes pr. enhed i dashboard-data.php (ikke i databasen).
 * Admin kan redigere en anden enheds dashboard med ?enhed=<id>. ?miljo=test viser testmiljøets fliser.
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
$layout += ['fliser' => [['p' => '', 'f' => 'ur', 'str' => '2x1', 'titel' => 'Ur']], 'nat' => null, 'rev' => 0];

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

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in) || !hash_equals($csrf, (string)($in['csrf'] ?? ''))) {
        dashboard_json(400, ['ok' => false, 'fejl' => 'Siden er forældet. Genindlæs og prøv igen.']);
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
    $data['enheder'][$targetId] = ['fliser' => $fliser, 'nat' => $nat, 'rev' => $rev, 'gemt' => time()];
    if (!dashboard_data_write($data)) {
        dashboard_json(500, ['ok' => false, 'fejl' => 'Kunne ikke gemme (kan admin-mappen skrives?).']);
    }
    dashboard_json(200, ['ok' => true]);
}

$boot = [
    'projekter' => array_values($projects),
    'fliser'    => array_values($layout['fliser']),
    'nat'       => $layout['nat'],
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
  grid-auto-rows:max(160px, calc((100dvh - 4 * var(--gap)) / 3)); grid-auto-flow:dense; }
.flise { position:relative; background:var(--flise); border:1px solid var(--kant); border-radius:16px; padding:14px 16px 12px; overflow:hidden;
  display:flex; flex-direction:column; min-width:0; border-left:5px solid var(--kant); }
.flise[data-str="2x1"], .flise[data-str="2x2"] { grid-column:span min(2, var(--kol)); }
.flise[data-str="1x2"], .flise[data-str="2x2"] { grid-row:span 2; }
.flise.s-ok { border-left-color:var(--ok); } .flise.s-advarsel { border-left-color:var(--advarsel); } .flise.s-fejl { border-left-color:var(--fejl); }
.hoved { display:flex; justify-content:space-between; align-items:baseline; gap:8px; font-size:15px; color:var(--svag); min-width:0; }
.hoved .titel { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-weight:600; letter-spacing:.01em; }
.hoved .kilde { font-size:12px; white-space:nowrap; opacity:.7; }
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
.graf svg { flex:1; width:100%; min-height:0; margin-top:6px; overflow:visible; }
.graf .akse { display:flex; justify-content:space-between; font-size:12px; color:var(--svag); margin-top:2px; }
.ikon { width:1em; height:1em; flex:none; stroke:currentColor; fill:none; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
.vaerdi .ikon { width:.78em; height:.78em; margin-right:.18em; vertical-align:-.04em; color:var(--svag); }
.tekststor .ikon { width:1.15em; height:1.15em; margin-right:.3em; vertical-align:-.2em; color:var(--svag); }
.hoved .titel .ikon { width:16px; height:16px; margin-right:6px; vertical-align:-3px; }
.linjer .ikon { width:20px; height:20px; margin-right:8px; vertical-align:-4px; color:var(--svag); }
.ikon.s-ok { color:var(--ok); } .ikon.s-advarsel { color:var(--advarsel); } .ikon.s-fejl { color:var(--fejl); }
.fejltekst { color:var(--svag); font-size:15px; }
.ur .hoved { display:none; }
.ur .tid { font-size:clamp(56px, 9vw, 120px); font-weight:700; letter-spacing:-.03em; line-height:1; font-variant-numeric:tabular-nums; }
.ur .dato { font-size:clamp(18px, 2.2vw, 26px); color:var(--svag); margin-top:6px; text-transform:capitalize; }
.tom { grid-column:1 / -1; display:flex; align-items:center; justify-content:center; color:var(--svag); font-size:18px; text-align:center; }
/* Redigering */
.rediger-knap { position:fixed; right:10px; bottom:10px; width:44px; height:44px; border-radius:50%; border:1px solid var(--kant); background:var(--flise);
  color:var(--svag); opacity:.25; font-size:20px; cursor:pointer; z-index:5; }
.rediger-knap:hover, .rediger-knap:focus { opacity:1; }
.redigerer .rediger-knap { display:none; }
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
<button type="button" class="rediger-knap" id="rediger" title="Redigér dashboard" aria-label="Redigér dashboard">✎</button>

<script>
'use strict';
const BOOT = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const projekter = Object.fromEntries(BOOT.projekter.map(p => [p.navn, p]));
const manifest = {};          // projekt -> { id -> flise }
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
function tegnGraf(krop, d) {
    const g = el('div', 'graf');
    if (d.vaerdi || d.tekst) {
        const top = el('div', 'top');
        if (d.vaerdi) { const v = medIkon(el('div', 'vaerdi', d.vaerdi), d.ikon, d.status); if (d.enhed) v.append(el('span', 'enhed', d.enhed)); top.append(v); }
        if (d.tekst) top.append(el('div', 'under', d.tekst));
        g.append(top);
    }
    const pts = d.punkter;
    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 100 40');
    svg.setAttribute('preserveAspectRatio', 'none');
    if (pts.length) {
        const ys = pts.map(p => p.y);
        // Søjler starter ved 0; en kurve følger sine egne værdier (med lidt luft), så udsving kan ses.
        let min, max;
        if (d.form === 'soejler') {
            min = d.min ?? Math.min(...ys, 0); max = d.max ?? Math.max(...ys);
        } else {
            const luft = Math.max((Math.max(...ys) - Math.min(...ys)) * 0.15, 0.5);
            min = d.min ?? Math.min(...ys) - luft; max = d.max ?? Math.max(...ys) + luft;
        }
        if (max === min) max = min + 1;
        const Y = y => 38 - (y - min) / (max - min) * 36;
        const farve = getComputedStyle(document.documentElement).getPropertyValue('--' + (d.status === 'neutral' ? 'neutral' : d.status)).trim();
        if (d.form === 'soejler') {
            const w = 100 / pts.length;
            pts.forEach((p, i) => {
                const r = document.createElementNS(NS, 'rect');
                const y = Y(Math.max(p.y, min)), y0 = Y(Math.max(min, 0));
                r.setAttribute('x', (i * w + w * .12).toFixed(2)); r.setAttribute('width', (w * .76).toFixed(2));
                r.setAttribute('y', Math.min(y, y0).toFixed(2)); r.setAttribute('height', Math.max(.4, Math.abs(y0 - y)).toFixed(2));
                r.setAttribute('fill', farve); r.setAttribute('opacity', i === d.markering ? '1' : (d.markering !== undefined ? '.45' : '.85'));
                r.setAttribute('rx', '.6');
                svg.append(r);
            });
        } else {
            const X = i => pts.length === 1 ? 50 : i / (pts.length - 1) * 100;
            const linje = pts.map((p, i) => X(i).toFixed(2) + ',' + Y(p.y).toFixed(2)).join(' ');
            const flade = document.createElementNS(NS, 'polygon');
            flade.setAttribute('points', '0,38 ' + linje + ' 100,38'); flade.setAttribute('fill', farve); flade.setAttribute('opacity', '.15');
            const pl = document.createElementNS(NS, 'polyline');
            pl.setAttribute('points', linje); pl.setAttribute('fill', 'none'); pl.setAttribute('stroke', farve);
            pl.setAttribute('stroke-width', '2'); pl.setAttribute('vector-effect', 'non-scaling-stroke'); pl.setAttribute('stroke-linejoin', 'round');
            svg.append(flade, pl);
            if (d.markering !== undefined && pts[d.markering]) {
                const m = document.createElementNS(NS, 'line');
                const x = X(d.markering).toFixed(2);
                m.setAttribute('x1', x); m.setAttribute('x2', x); m.setAttribute('y1', '0'); m.setAttribute('y2', '40');
                m.setAttribute('stroke', '#e9ecf2'); m.setAttribute('stroke-opacity', '.5'); m.setAttribute('stroke-width', '1'); m.setAttribute('vector-effect', 'non-scaling-stroke');
                m.setAttribute('stroke-dasharray', '3 3');
                svg.append(m);
            }
        }
    }
    g.append(svg);
    if (pts.length > 1) {
        const akse = el('div', 'akse');
        const midt = pts[Math.floor((pts.length - 1) / 2)];
        akse.append(el('span', '', pts[0].x), el('span', '', midt.x), el('span', '', pts[pts.length - 1].x));
        g.append(akse);
    }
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
    const hent = async () => {
        try {
            const r = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
            const j = await r.json();
            if (!j.ok) throw new Error(j.fejl || 'fejl');
            krop.replaceChildren();
            boks.classList.remove('s-ok', 's-advarsel', 's-fejl', 'forældet');
            if (j.data.status && j.data.status !== 'neutral') boks.classList.add('s-' + j.data.status);
            (TEGN[info.type] || tegnTekst)(krop, j.data);
            sidstOk = Date.now();
        } catch (e) {
            if (!sidstOk) { krop.replaceChildren(el('div', 'fejltekst', 'Ingen data lige nu.')); }
        }
    };
    await hent();
    timere.push(setInterval(hent, info.interval * 1000));
    timere.push(setInterval(() => {
        boks.classList.toggle('forældet', sidstOk > 0 && Date.now() - sidstOk > info.interval * 3000 + 60000);
    }, 30000));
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
        hoved.append(el('span', 'titel', f.titel || f.f), el('span', 'kilde', f.p ? (projekter[f.p]?.titel || f.p) : ''));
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
async function fyldValg() {
    const sel = document.getElementById('nyFlise');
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
document.getElementById('rediger').onclick = () => {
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
            body: JSON.stringify({ csrf: BOOT.csrf, fliser, nat }) });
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

setInterval(async () => {
    if (document.body.classList.contains('redigerer')) return;
    try {
        const u = new URL(BOOT.gemUrl, location.href);
        u.searchParams.set('version', '1');
        const j = await (await fetch(u, { credentials: 'same-origin', cache: 'no-store' })).json();
        if (j.version && j.version !== BOOT.version) location.reload();
    } catch (e) {}
}, 60000);
// Genindlæs en gang i døgnet (kl. ca. 4) for at rydde op i hukommelsen.
setTimeout(() => location.reload(), ((28 - new Date().getHours()) % 24 || 24) * 3600000);

tegnAlt();
tjekNat();
holdVaagen();
</script>
</body>
</html>
