<?php
declare(strict_types=1);

/*
 * Adgang til webprojekterne. Bruges øverst i et projekts sider:
 *
 *   require dirname(__DIR__, 2) . '/Web/admin/adgang.php';   // virker fra både Web/<projekt> og Prod/<projekt>
 *   $bruger = adgang_kraev();
 *   $nummer = $bruger['nummer'];                              // fx budgettets nummer, bruges i SQL
 *   echo adgang_vaelger();                                    // valg af nummer, hvis brugeren har flere
 *   echo adgang_menu();                                       // links til de andre projekter, brugeren har adgang til
 *   foreach (adgang_projekter() as $p) { … }                  // eller tegn menuen selv
 *
 * Er enheden ikke tilmeldt, sendes brugeren til tilmeldingen og tilbage igen bagefter.
 * Har brugeren ikke adgang til projektet, vises en side om det, og scriptet stopper.
 * Nummeret kommer altid fra serveren og kan ikke ændres via adressen til et nummer,
 * brugeren ikke har adgang til.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/auth_lib.php';

/** Projektets navn og miljø ud fra det script, der kører. */
function adgang_detect_project(): array
{
    $config = auth_config();
    $webRoot = (string)($config['paths']['test'] ?? dirname(__DIR__));
    $prodRoot = (string)($config['paths']['prod'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Prod');
    $script = str_replace('\\', '/', (string)realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')));
    foreach (['test' => $webRoot, 'prod' => $prodRoot] as $env => $root) {
        $root = str_replace('\\', '/', (string)realpath($root));
        if ($root !== '' && str_starts_with($script, $root . '/')) {
            $rest = substr($script, strlen($root) + 1);
            $project = explode('/', $rest)[0];
            if ($project !== '' && str_contains($rest, '/')) {
                return [$project, $env];
            }
        }
    }
    return ['', ''];
}

function adgang_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Viser en kort side og stopper scriptet. */
function adgang_stop(int $status, string $title, string $text, string $linkUrl = '', string $linkText = ''): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="da"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . adgang_h($title) . '</title><style>body{margin:0;padding:24px;background:#f4f6f8;color:#17202a;font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}'
        . 'main{max-width:440px;margin:8vh auto 0;background:#fff;border:1px solid #d9e0e7;border-radius:14px;padding:26px}h1{margin:0 0 8px;font-size:22px}a{color:#2457c5}</style></head><body><main>'
        . '<h1>' . adgang_h($title) . '</h1><p>' . adgang_h($text) . '</p>'
        . ($linkUrl !== '' ? '<p><a href="' . adgang_h($linkUrl) . '">' . adgang_h($linkText) . '</a></p>' : '')
        . '</main></body></html>';
    exit;
}

/**
 * Kræver en tilmeldt enhed med adgang til projektet og returnerer brugeren:
 * ['id', 'navn', 'email', 'admin', 'enhed', 'projekt', 'miljo', 'nummer', 'numre' => [['nummer', 'beskrivelse'], …]].
 * 'nummer' er det valgte nummer (null for admin uden numre i projektet).
 */
function adgang_kraev(?string $projekt = null): array
{
    static $result = [];
    $key = (string)$projekt;
    if (isset($result[$key])) {
        return $result[$key];
    }

    [$detected, $env] = adgang_detect_project();
    $projekt = $projekt ?? $detected;
    $tilmeld = auth_admin_url() . 'tilmeld.php';
    if ($projekt === '') {
        adgang_stop(500, 'Ukendt projekt', 'adgang.php kunne ikke finde projektets navn. Angiv det: adgang_kraev(\'Navn\').');
    }

    $config = auth_config();
    $pdo = auth_connect($config);
    $t = auth_tables($config);
    if (!$pdo instanceof PDO || !auth_tables_exist($pdo, $t)) {
        adgang_stop(503, 'Ikke tilgængelig', 'Adgangssystemet er ikke sat op eller kan ikke nås lige nu.');
    }

    $token = $_COOKIE[AUTH_COOKIE] ?? null;
    $device = auth_device($pdo, $t, 'TokenHash', is_string($token) ? $token : null);
    if ($device === null) {
        $retur = auth_safe_return((string)($_SERVER['REQUEST_URI'] ?? ''));
        header('Cache-Control: no-store');
        header('Location: ' . $tilmeld . ($retur !== '' ? '?retur=' . rawurlencode($retur) : ''), true, 303);
        exit;
    }
    auth_touch($pdo, $t, $device, AUTH_COOKIE, (string)$token, '/');

    $stmt = $pdo->prepare('SELECT Nummer, Beskrivelse FROM ' . auth_qi($t['adgang']) . ' WHERE BrugerID = :b AND Projekt = :p ORDER BY Nummer');
    $stmt->execute([':b' => $device['BrugerID'], ':p' => $projekt]);
    $numre = array_map(static fn(array $r): array => ['nummer' => (int)$r['Nummer'], 'beskrivelse' => (string)$r['Beskrivelse']], $stmt->fetchAll());
    if (!$numre && !$device['Admin']) {
        adgang_stop(403, 'Ingen adgang', "Du ({$device['Navn']}) har ikke adgang til {$projekt}. Kontakt administratoren.", $tilmeld, 'Se hvordan enheden er tilmeldt');
    }
    // Admin kan se alle numre, der er givet adgang til i projektet.
    if ($device['Admin']) {
        $all = $pdo->prepare('SELECT DISTINCT a.Nummer, MIN(CONCAT(b.Navn, IF(a.Beskrivelse = \'\', \'\', CONCAT(\' – \', a.Beskrivelse)))) AS Beskrivelse
            FROM ' . auth_qi($t['adgang']) . ' a JOIN ' . auth_qi($t['bruger']) . ' b ON b.ID = a.BrugerID
            WHERE a.Projekt = :p GROUP BY a.Nummer ORDER BY a.Nummer');
        $all->execute([':p' => $projekt]);
        $own = array_column($numre, 'nummer');
        foreach ($all->fetchAll() as $r) {
            if (!in_array((int)$r['Nummer'], $own, true)) {
                $numre[] = ['nummer' => (int)$r['Nummer'], 'beskrivelse' => (string)$r['Beskrivelse']];
            }
        }
    }

    // Valgt nummer: fra ?adgang_nummer=, ellers det sidst valgte, ellers det første.
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start();
    }
    $allowed = array_column($numre, 'nummer');
    $sessionKey = 'adgang_nummer_' . strtolower($projekt) . '_' . $device['BrugerID'];
    $wanted = $_GET['adgang_nummer'] ?? $_POST['adgang_nummer'] ?? null;
    if (is_string($wanted) && preg_match('/^\d{1,9}$/', $wanted)) {
        $wanted = (int)$wanted;
        if (in_array($wanted, $allowed, true) || ($device['Admin'] && $wanted > 0)) {
            $_SESSION[$sessionKey] = $wanted;
        }
    }
    $nummer = $_SESSION[$sessionKey] ?? null;
    if (!is_int($nummer) || (!in_array($nummer, $allowed, true) && !$device['Admin'])) {
        $nummer = $allowed[0] ?? null;
    }
    if ($nummer !== null && !in_array($nummer, $allowed, true)) {
        $numre[] = ['nummer' => $nummer, 'beskrivelse' => 'valgt af admin'];
    }

    return $result[$key] = [
        'id'      => $device['BrugerID'],
        'navn'    => (string)$device['Navn'],
        'email'   => (string)$device['Email'],
        'admin'   => $device['Admin'],
        'enhed'   => (string)$device['EnhedNavn'],
        'projekt' => $projekt,
        'miljo'   => $env,
        'nummer'  => $nummer,
        'numre'   => $numre,
    ];
}

/**
 * HTML til at skifte nummer, når brugeren har flere (admin kan også skrive et nummer).
 * Returnerer en tom tekst, hvis der ikke er noget at vælge.
 */
function adgang_vaelger(?string $projekt = null): string
{
    $b = adgang_kraev($projekt);
    if (count($b['numre']) < 2 && !$b['admin']) {
        return '';
    }
    $options = '';
    foreach ($b['numre'] as $n) {
        $label = $n['nummer'] . ($n['beskrivelse'] !== '' ? ' – ' . $n['beskrivelse'] : '');
        $options .= '<option value="' . $n['nummer'] . '"' . ($n['nummer'] === $b['nummer'] ? ' selected' : '') . '>' . adgang_h($label) . '</option>';
    }
    $html = '<form method="get" class="adgang-vaelger" style="display:inline-flex;gap:6px;align-items:center;margin:0">'
        . '<label style="font-size:14px">' . ($b['admin'] ? 'Vis som nummer' : 'Vis') . '</label>';
    if ($options !== '') {
        $html .= '<select name="adgang_nummer" onchange="this.form.submit()">' . $options . '</select>';
    }
    if ($b['admin']) {
        $html .= '<input type="number" min="1" name="adgang_nummer" placeholder="Andet nr." style="width:90px" '
            . 'oninput="var s=this.form.querySelector(\'select\'); if(s) s.disabled=this.value!==\'\'">'
            . '<button type="submit">Vis</button>';
    }
    return $html . '</form>';
}

/**
 * Projekter brugeren har adgang til, i det miljø siden kører i (test → Web, prod → Prod).
 * Admin får alle projekter. Kun projekter, hvis mappe findes i miljøet, kommer med.
 * Hvert element: ['projekt' => mappenavn, 'titel' => beskrivelsen fra admin (eller mappenavnet),
 * 'beskrivelse' => beskrivelsen (kan være tom), 'url' => '/Web/Budget/', 'aktiv' => true for det aktuelle projekt,
 * 'type' => 'projekt'].
 * Er brugeren admin, kommer der derefter et element med 'type' => 'admin' og link til admin-siden.
 * Allersidst kommer altid et element med 'type' => 'enhed' og link til siden, hvor enheden ses og kan afmeldes.
 * Brug den til at tegne en menu i projektets eget layout.
 */
function adgang_projekter(?string $projekt = null): array
{
    static $cache = [];
    $key = (string)$projekt;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $b = adgang_kraev($projekt);
    $config = auth_config();
    $pdo = auth_connect($config);
    if (!$pdo instanceof PDO) {
        return [];
    }
    $t = auth_tables($config);
    $env = $b['miljo'] === 'prod' ? 'prod' : 'test';

    $root = $env === 'prod'
        ? (string)($config['paths']['prod'] ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Prod')
        : (string)($config['paths']['test'] ?? dirname(__DIR__));
    $webBase = rtrim(str_replace('\\', '/', dirname(rtrim(auth_admin_url(), '/'))), '/') . '/';
    $base = $env === 'prod' ? rtrim(str_replace('\\', '/', dirname(rtrim($webBase, '/'))), '/') . '/Prod/' : $webBase;

    $hidden = array_map('strtolower', array_merge(
        ['vendor', basename(__DIR__), 'GitPHPTemplate', 'GitTemplateWorkflowTarget'],
        array_filter((array)($config['skjulte_sites'] ?? []), 'is_string')
    ));
    $dirs = [];
    foreach (@scandir($root) ?: [] as $entry) {
        if ($entry[0] !== '.' && !in_array(strtolower($entry), $hidden, true)
            && is_dir($root . DIRECTORY_SEPARATOR . $entry) && !is_link($root . DIRECTORY_SEPARATOR . $entry)) {
            $dirs[strtolower($entry)] = $entry;
        }
    }

    if ($b['admin']) {
        $names = array_values($dirs);
    } else {
        $stmt = $pdo->prepare('SELECT DISTINCT Projekt FROM ' . auth_qi($t['adgang']) . ' WHERE BrugerID = :b');
        $stmt->execute([':b' => $b['id']]);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (isset($dirs[strtolower((string)$name)])) {
                $names[] = $dirs[strtolower((string)$name)];
            }
        }
    }

    $descriptions = [];
    try {
        $deployTable = (string)($config['tables']['Deploy'] ?? 'Deploy');
        foreach ($pdo->query('SELECT Projektnavn, Beskrivelse FROM ' . auth_qi($deployTable))->fetchAll() as $row) {
            $descriptions[strtolower((string)$row['Projektnavn'])] = trim((string)$row['Beskrivelse']);
        }
    } catch (Throwable $e) {
        // Uden Deploy-tabellen bruges mappenavnene.
    }

    $list = [];
    foreach (array_unique($names) as $name) {
        $description = $descriptions[strtolower($name)] ?? '';
        $list[] = [
            'projekt'     => $name,
            'titel'       => $description !== '' ? $description : $name,
            'beskrivelse' => $description,
            'url'         => $base . rawurlencode($name) . '/',
            'aktiv'       => strcasecmp($name, $b['projekt']) === 0,
            'type'        => 'projekt',
        ];
    }
    usort($list, static fn(array $x, array $y): int => strnatcasecmp($x['titel'], $y['titel']));
    // Kun admin: link til admin-siden som sidste element.
    if ($b['admin']) {
        $list[] = [
            'projekt'     => '',
            'titel'       => 'Admin',
            'beskrivelse' => 'Administration af projekter og brugere',
            'url'         => auth_admin_url(),
            'aktiv'       => false,
            'type'        => 'admin',
        ];
    }
    // Altid til sidst: link til enhedens side (se eller afmeld enheden), med vej tilbage hertil.
    $retur = auth_safe_return((string)($_SERVER['REQUEST_URI'] ?? ''));
    $list[] = [
        'projekt'     => '',
        'titel'       => 'Enhed',
        'beskrivelse' => 'Denne enhed: ' . $b['enhed'],
        'url'         => auth_admin_url() . 'tilmeld.php' . ($retur !== '' ? '?retur=' . rawurlencode($retur) : ''),
        'aktiv'       => false,
        'type'        => 'enhed',
    ];
    return $cache[$key] = $list;
}

/**
 * En enkel menu uden eget design: <nav class="adgang-menu"><ul><li class="aktiv"><a …>Titel</a></li>…</ul></nav>.
 * Til sidst kommer <li class="admin"> (kun admin) og <li class="enhed">.
 * Projektet styler den selv med CSS (eller tegner sin egen menu ud fra adgang_projekter()).
 * $klasse ændrer nav-elementets class.
 */
function adgang_menu(?string $projekt = null, string $klasse = 'adgang-menu'): string
{
    $items = '';
    foreach (adgang_projekter($projekt) as $p) {
        $class = trim(($p['aktiv'] ? 'aktiv' : '') . ($p['type'] !== 'projekt' ? ' ' . $p['type'] : ''));
        $items .= '<li' . ($class !== '' ? ' class="' . $class . '"' : '') . '><a href="' . adgang_h($p['url']) . '"'
            . ($p['aktiv'] ? ' aria-current="page"' : '') . '>' . adgang_h($p['titel']) . '</a></li>';
    }
    return $items === '' ? '' : '<nav class="' . adgang_h($klasse) . '"><ul>' . $items . '</ul></nav>';
}
