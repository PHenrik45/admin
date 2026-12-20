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
 *   echo adgang_dropdown('<svg …>…</svg>');                   // den fælles dropdown-menu; projektet leverer kun ikonet
 *
 * Sider der også må ses uden adgang: brug $bruger = adgang_bruger(); i stedet (null hvis enheden ikke er tilmeldt,
 * ellers brugeren med 'har_adgang' => true/false). adgang_dropdown() viser kun et tilmeldingslink for en ikke-tilmeldt enhed.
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
 * Finder brugeren bag enheden uden at kræve noget. Returnerer ['status' => …, 'bruger' => …]:
 * status 'ok' (har adgang), 'ingen_adgang' (kendt bruger uden adgang til projektet), 'ingen_enhed' (ukendt enhed),
 * 'ikke_klar' (adgangssystemet kan ikke nås) eller 'ukendt_projekt'.
 */
function adgang_hent(?string $projekt = null): array
{
    static $result = [];
    $key = (string)$projekt;
    if (isset($result[$key])) {
        return $result[$key];
    }

    [$detected, $env] = adgang_detect_project();
    $projekt = $projekt ?? $detected;
    if ($projekt === '') {
        return $result[$key] = ['status' => 'ukendt_projekt', 'bruger' => null];
    }

    $config = auth_config();
    $pdo = auth_connect($config);
    $t = auth_tables($config);
    try {
        if (!$pdo instanceof PDO || !auth_tables_exist($pdo, $t)) {
            return $result[$key] = ['status' => 'ikke_klar', 'bruger' => null];
        }
        $token = $_COOKIE[AUTH_COOKIE] ?? null;
        $device = auth_device($pdo, $t, 'TokenHash', is_string($token) ? $token : null);
    } catch (Throwable $e) {
        return $result[$key] = ['status' => 'ikke_klar', 'bruger' => null];
    }
    if ($device === null) {
        return $result[$key] = ['status' => 'ingen_enhed', 'bruger' => null];
    }
    if (!headers_sent()) {
        auth_touch($pdo, $t, $device, AUTH_COOKIE, (string)$token, '/');
    }

    $stmt = $pdo->prepare('SELECT Nummer, Beskrivelse FROM ' . auth_qi($t['adgang']) . ' WHERE BrugerID = :b AND Projekt = :p ORDER BY Nummer');
    $stmt->execute([':b' => $device['BrugerID'], ':p' => $projekt]);
    $numre = array_map(static fn(array $r): array => ['nummer' => (int)$r['Nummer'], 'beskrivelse' => (string)$r['Beskrivelse']], $stmt->fetchAll());
    $harAdgang = $numre !== [] || $device['Admin'];
    $nummer = null;

    if ($harAdgang) {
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
        if (is_string($wanted) && preg_match('/^\d{1,9}$/', $wanted) && session_status() === PHP_SESSION_ACTIVE) {
            $wanted = (int)$wanted;
            if (in_array($wanted, $allowed, true) || ($device['Admin'] && $wanted > 0)) {
                $_SESSION[$sessionKey] = $wanted;
            }
        }
        $nummer = session_status() === PHP_SESSION_ACTIVE ? ($_SESSION[$sessionKey] ?? null) : null;
        if (!is_int($nummer) || (!in_array($nummer, $allowed, true) && !$device['Admin'])) {
            $nummer = $allowed[0] ?? null;
        }
        if ($nummer !== null && !in_array($nummer, $allowed, true)) {
            $numre[] = ['nummer' => $nummer, 'beskrivelse' => 'valgt af admin'];
        }
    }

    return $result[$key] = [
        'status' => $harAdgang ? 'ok' : 'ingen_adgang',
        'bruger' => [
            'id'         => $device['BrugerID'],
            'navn'       => (string)$device['Navn'],
            'email'      => (string)$device['Email'],
            'admin'      => $device['Admin'],
            'enhed'      => (string)$device['EnhedNavn'],
            'projekt'    => $projekt,
            'miljo'      => $env,
            'har_adgang' => $harAdgang,
            'nummer'     => $nummer,
            'numre'      => $numre,
        ],
    ];
}

/**
 * Den tilmeldte bruger, eller null hvis enheden ikke er tilmeldt. Kræver IKKE adgang til projektet
 * og sender ikke brugeren videre. 'har_adgang' siger, om brugeren har adgang (så er 'nummer'/'numre' udfyldt).
 * Bruges på sider, der også kan ses uden adgang.
 */
function adgang_bruger(?string $projekt = null): ?array
{
    return adgang_hent($projekt)['bruger'];
}

/**
 * Kræver en tilmeldt enhed med adgang til projektet og returnerer brugeren:
 * ['id', 'navn', 'email', 'admin', 'enhed', 'projekt', 'miljo', 'har_adgang', 'nummer', 'numre' => [['nummer', 'beskrivelse'], …]].
 * 'nummer' er det valgte nummer (null for admin uden numre i projektet).
 * Ukendt enhed sendes til tilmeldingen, og uden adgang vises en 403-side.
 */
function adgang_kraev(?string $projekt = null): array
{
    $r = adgang_hent($projekt);
    $tilmeld = auth_admin_url() . 'tilmeld.php';
    switch ($r['status']) {
        case 'ok':
            return $r['bruger'];
        case 'ukendt_projekt':
            adgang_stop(500, 'Ukendt projekt', 'adgang.php kunne ikke finde projektets navn. Angiv det: adgang_kraev(\'Navn\').');
        case 'ikke_klar':
            adgang_stop(503, 'Ikke tilgængelig', 'Adgangssystemet er ikke sat op eller kan ikke nås lige nu.');
        case 'ingen_enhed':
            $retur = auth_safe_return((string)($_SERVER['REQUEST_URI'] ?? ''));
            header('Cache-Control: no-store');
            header('Location: ' . $tilmeld . ($retur !== '' ? '?retur=' . rawurlencode($retur) : ''), true, 303);
            exit;
        default:
            adgang_stop(403, 'Ingen adgang', "Du ({$r['bruger']['navn']}) har ikke adgang til {$r['bruger']['projekt']}. Kontakt administratoren.", $tilmeld, 'Se hvordan enheden er tilmeldt');
    }
}

/**
 * HTML til at skifte nummer, når brugeren har flere (admin kan også skrive et nummer).
 * Returnerer en tom tekst, hvis der ikke er noget at vælge.
 */
function adgang_vaelger(?string $projekt = null): string
{
    $b = adgang_bruger($projekt);
    if ($b === null || !$b['har_adgang'] || (count($b['numre']) < 2 && !$b['admin'])) {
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
    $b = adgang_bruger($projekt);
    if ($b === null) {
        return $cache[$key] = [];
    }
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

/**
 * Den fælles dropdown-menu (samme design i alle projekter). Projektet leverer kun ikonet og placerer menuen:
 *
 *   echo adgang_dropdown('<svg …>…</svg>', 'min-menu');   // ikon-HTML (tom = standardikon) og evt. class til placering
 *
 * Menuen viser hvem der er logget ind, valg af nummer, projekterne, Admin (kun admin) og Enhed.
 * Er enheden ikke tilmeldt, vises menuen stadig, men kun med et link til tilmelding.
 * Indholdet ligger i en shadow root, så projektets CSS ikke kan ændre dropdownens udseende.
 * Ikonet ligger uden for shadow root og styles af projektet. Det må ikke selv være en knap eller et link.
 */
function adgang_dropdown(string $ikon = '', string $klasse = '', ?string $projekt = null): string
{
    static $scriptSent = false;
    $b = adgang_bruger($projekt);
    $links = adgang_projekter($projekt);
    $projects = array_values(array_filter($links, static fn(array $p): bool => $p['type'] === 'projekt'));
    $system = array_values(array_filter($links, static fn(array $p): bool => $p['type'] !== 'projekt'));

    if (trim($ikon) === '') {
        $ikon = '<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">'
            . '<path d="M4 6h16M4 12h16M4 18h16"/></svg>';
    }

    // Ikoner til Admin, Enhed og tilmelding.
    $icons = [
        'admin' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></svg>',
        'enhed' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/></svg>',
    ];

    if ($b === null) {
        // Ikke tilmeldt: menuen viser kun et link til tilmelding (med vej tilbage til siden).
        $retur = auth_safe_return((string)($_SERVER['REQUEST_URI'] ?? ''));
        $tilmeld = auth_admin_url() . 'tilmeld.php' . ($retur !== '' ? '?retur=' . rawurlencode($retur) : '');
        $html = '<div class="who"><div class="eyebrow">Ikke tilmeldt</div>'
            . '<div class="meta">Denne enhed er ikke tilmeldt som bruger.</div></div>'
            . '<div class="section system"><ul class="links"><li><a href="' . adgang_h($tilmeld) . '">'
            . '<span class="icon">' . $icons['enhed'] . '</span>'
            . '<span><span class="title">Tilmeld denne enhed</span><span class="sub">Du får en kode på mail</span></span></a></li></ul></div>';
        $label = 'Menu – ikke tilmeldt';
    } else {
        // Hvem er logget ind.
        $html = '<div class="who"><div class="eyebrow">Logget ind som</div>'
            . '<div class="name">' . adgang_h($b['navn']) . ($b['admin'] ? ' <span class="badge">Admin</span>' : '') . '</div>'
            . '<div class="meta">' . adgang_h($b['email']) . ($b['enhed'] !== '' ? ' · ' . adgang_h($b['enhed']) : '') . '</div></div>';

        // Nummer.
        $current = null;
        foreach ($b['numre'] as $n) {
            if ($n['nummer'] === $b['nummer']) {
                $current = $n;
            }
        }
        if ($b['har_adgang'] && ($b['nummer'] !== null || $b['admin'])) {
            $html .= '<div class="section"><div class="eyebrow">Viser</div>';
            if (count($b['numre']) > 1 || $b['admin']) {
                $hidden = '';
                foreach ($_GET as $k => $v) {
                    if ($k !== 'adgang_nummer' && is_string($k) && is_string($v)) {
                        $hidden .= '<input type="hidden" name="' . adgang_h($k) . '" value="' . adgang_h($v) . '">';
                    }
                }
                $html .= '<form method="get" class="pick">' . $hidden;
                if ($b['numre']) {
                    $html .= '<select name="adgang_nummer" aria-label="Vælg nummer" onchange="this.form.submit()">';
                    if ($b['nummer'] === null) {
                        $html .= '<option value="" selected disabled>Vælg nummer</option>';
                    }
                    foreach ($b['numre'] as $n) {
                        $html .= '<option value="' . $n['nummer'] . '"' . ($n['nummer'] === $b['nummer'] ? ' selected' : '') . '>'
                            . 'Nr. ' . $n['nummer'] . ($n['beskrivelse'] !== '' ? ' – ' . adgang_h($n['beskrivelse']) : '') . '</option>';
                    }
                    $html .= '</select>';
                }
                if ($b['admin']) {
                    $html .= '<div class="other"><input type="number" min="1" name="adgang_nummer" placeholder="Andet nr." aria-label="Andet nummer"'
                        . ' oninput="var s=this.form.querySelector(\'select\'); if(s) s.disabled=this.value!==\'\'">'
                        . '<button type="submit">Vis</button></div>';
                }
                $html .= '</form>';
            } elseif ($current !== null) {
                $html .= '<div class="value">Nr. ' . $current['nummer'] . ($current['beskrivelse'] !== '' ? ' – ' . adgang_h($current['beskrivelse']) : '') . '</div>';
            }
            $html .= '</div>';
        }

        // Projekter (kun når der er andre at skifte til).
        $onlyCurrent = count($projects) === 1 && $projects[0]['aktiv'];
        if ($projects !== [] && !$onlyCurrent) {
            $html .= '<div class="section"><div class="eyebrow">Projekter</div><ul class="links">';
            foreach ($projects as $p) {
                $html .= '<li><a href="' . adgang_h($p['url']) . '"' . ($p['aktiv'] ? ' class="active" aria-current="page"' : '') . '>'
                    . '<span class="check" aria-hidden="true">' . ($p['aktiv'] ? '✓' : '') . '</span>'
                    . '<span>' . adgang_h($p['titel']) . '</span></a></li>';
            }
            $html .= '</ul></div>';
        }

        if ($system) {
            $html .= '<div class="section system"><ul class="links">';
            foreach ($system as $p) {
                $html .= '<li><a href="' . adgang_h($p['url']) . '"><span class="icon">' . ($icons[$p['type']] ?? '') . '</span>'
                    . '<span><span class="title">' . adgang_h($p['titel']) . '</span>'
                    . ($p['type'] === 'enhed' && $p['beskrivelse'] !== '' ? '<span class="sub">' . adgang_h($p['beskrivelse']) . '</span>' : '')
                    . '</span></a></li>';
            }
            $html .= '</ul></div>';
        }
        $label = 'Menu – logget ind som ' . $b['navn'];
    }

    $css = <<<'CSS'
:host { display:inline-block; position:relative; }
details { position:relative; }
summary { list-style:none; display:flex; align-items:center; justify-content:center; min-width:44px; min-height:44px; cursor:pointer; border-radius:10px; -webkit-tap-highlight-color:transparent; }
summary::-webkit-details-marker { display:none; }
summary:focus-visible { outline:2px solid #2457c5; outline-offset:2px; }
.panel { position:absolute; top:calc(100% + 6px); right:0; z-index:2147483000; width:300px; max-height:calc(100vh - 90px); overflow:auto;
  background:#fff; color:#17202a; border:1px solid #dfe4ea; border-radius:14px; box-shadow:0 12px 32px rgba(16,24,40,.16), 0 2px 6px rgba(16,24,40,.06);
  font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; text-align:left; letter-spacing:normal; text-transform:none; }
.panel * { box-sizing:border-box; }
.who { padding:14px 16px 12px; background:#f6f8fb; border-bottom:1px solid #e8ecf1; }
.eyebrow { font-size:11px; font-weight:600; letter-spacing:.05em; text-transform:uppercase; color:#6b7685; margin:0 0 4px; }
.name { font-size:16px; font-weight:700; color:#17202a; overflow-wrap:anywhere; }
.badge { display:inline-block; vertical-align:2px; margin-left:4px; padding:1px 7px; border-radius:999px; background:#fff1dc; color:#9a5a00; font-size:11px; font-weight:600; }
.meta { margin-top:2px; font-size:12px; color:#6b7685; overflow-wrap:anywhere; }
.section { padding:12px 16px; border-bottom:1px solid #eef1f5; }
.section:last-child { border-bottom:0; }
.value { font-weight:600; }
.pick { margin:0; display:grid; gap:8px; }
select, input, button { font:inherit; color:inherit; margin:0; }
select, input { width:100%; padding:8px 10px; border:1px solid #d5dbe3; border-radius:8px; background:#fff; }
select:focus, input:focus, button:focus-visible { outline:2px solid #2457c5; outline-offset:1px; }
.other { display:flex; gap:6px; }
.other input { flex:1 1 auto; min-width:0; }
button { padding:8px 14px; border:0; border-radius:8px; background:#2457c5; color:#fff; font-weight:600; cursor:pointer; }
ul.links { list-style:none; margin:0 -8px; padding:0; }
ul.links li { margin:0; padding:0; }
ul.links a { display:flex; align-items:center; gap:8px; padding:8px; border-radius:8px; color:#17202a; text-decoration:none; }
ul.links a:hover { background:#f1f4f8; }
ul.links a:focus-visible { outline:2px solid #2457c5; outline-offset:-2px; }
ul.links a.active { font-weight:700; }
.check { width:16px; flex:0 0 16px; color:#2457c5; font-weight:700; text-align:center; }
.system { background:#fbfcfd; }
.icon { width:18px; height:18px; flex:0 0 18px; color:#6b7685; }
.icon svg { width:18px; height:18px; fill:none; stroke:currentColor; stroke-width:1.8; stroke-linecap:round; stroke-linejoin:round; }
.title { display:block; }
.sub { display:block; font-size:12px; color:#6b7685; }
@media (max-width:560px) {
  .panel { position:fixed; top:var(--adgang-top, 64px); left:8px; right:8px; width:auto; max-height:calc(100vh - var(--adgang-top, 64px) - 12px); }
}
@media (prefers-color-scheme: dark) {
  .panel { background:#1b2129; color:#e8ecf1; border-color:#313a46; box-shadow:0 12px 32px rgba(0,0,0,.5); }
  .who { background:#222a34; border-color:#313a46; } .section { border-color:#2a323d; } .system { background:#1e252e; }
  .name, ul.links a { color:#e8ecf1; } .eyebrow, .meta, .sub, .icon { color:#9aa6b5; }
  ul.links a:hover { background:#28313c; } select, input { background:#141a21; border-color:#3a4452; }
  .badge { background:#4a3412; color:#ffcf8a; } .check { color:#7ea6ff; }
}
CSS;

    $out = '<adgang-menu' . ($klasse !== '' ? ' class="' . adgang_h($klasse) . '"' : '') . '>'
        . '<template shadowrootmode="open"><style>' . $css . '</style>'
        . '<details><summary aria-label="' . adgang_h($label) . '" title="' . adgang_h($label) . '"><slot name="ikon"></slot></summary>'
        . '<div class="panel">' . $html . '</div></details></template>'
        . '<span slot="ikon" class="adgang-ikon">' . $ikon . '</span></adgang-menu>';

    if (!$scriptSent) {
        $scriptSent = true;
        $out .= <<<'JS'
<script>
(function () {
  function setup() {
    var hosts = document.querySelectorAll('adgang-menu');
    hosts.forEach(function (host) {
      if (!host.shadowRoot) {
        var t = host.querySelector(':scope > template[shadowrootmode]');
        if (t && host.attachShadow) { host.attachShadow({ mode: 'open' }).appendChild(t.content); t.remove(); }
      }
      var root = host.shadowRoot, d = root && root.querySelector('details');
      if (!d || d.dataset.ready) return;
      d.dataset.ready = '1';
      d.addEventListener('toggle', function () {
        if (d.open) {
          host.style.setProperty('--adgang-top', Math.round(host.getBoundingClientRect().bottom + 6) + 'px');
          document.querySelectorAll('adgang-menu').forEach(function (h) {
            var o = h !== host && h.shadowRoot && h.shadowRoot.querySelector('details'); if (o) o.open = false;
          });
        }
      });
      root.querySelectorAll('a').forEach(function (a) { a.addEventListener('click', function () { d.open = false; }); });
    });
  }
  document.addEventListener('click', function (e) {
    var path = e.composedPath ? e.composedPath() : [];
    document.querySelectorAll('adgang-menu').forEach(function (host) {
      var d = host.shadowRoot && host.shadowRoot.querySelector('details');
      if (d && d.open && path.indexOf(host) === -1) d.open = false;
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    document.querySelectorAll('adgang-menu').forEach(function (host) {
      var d = host.shadowRoot && host.shadowRoot.querySelector('details');
      if (d && d.open) { d.open = false; d.querySelector('summary').focus(); }
    });
  });
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setup); else setup();
  setup();
})();
</script>
JS;
    }
    return $out;
}
