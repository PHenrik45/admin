<?php
declare(strict_types=1);

/*
 * Det fælles ikonsæt til dashboardets fliser. Projekterne angiver kun et navn ('ikon' => 'regn');
 * dashboardet tegner ikonet, så alle fliser har samme stil: 24×24, streg i flisens farve, ingen fyld.
 *
 * Projekter kan foreslå nye ikoner i filen dashboard-ikoner.json i deres rod:
 *   {"varmepumpe": {"beskrivelse": "Varmepumpe set forfra", "svg": "<rect x=\"3\" y=\"4\" width=\"18\" height=\"16\" rx=\"2\"/>…"}}
 * Admin godkender forslag i projektets Dashboard-fane. Godkendte ikoner gemmes i dashboard-ikoner-ekstra.php.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

const DASHBOARD_IKON_FIL_EKSTRA = __DIR__ . '/dashboard-ikoner-ekstra.php';
const DASHBOARD_IKON_FORSLAG = 'dashboard-ikoner.json';

/** Skyen, der bruges i flere vejrikoner. */
const DASHBOARD_SKY = '<path d="M4 14.9A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.24"/>';

/** [navn => [beskrivelse, svg-indhold]] – grundsættet. */
function dashboard_ikoner_grund(): array
{
    $solstraaler = '<path d="M12 2v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="M20 12h2"/><path d="m19.07 4.93-1.41 1.41"/>';
    $skySol = $solstraaler . '<path d="M15.95 12.65a4 4 0 0 0-5.93-4.13"/>';
    $skyMaane = '<path d="M10.1 9A6 6 0 0 1 16 4a4.24 4.24 0 0 0 6 6 6 6 0 0 1-3 5.2"/>';
    $lilleSky = '<path d="M13 22H7a5 5 0 1 1 4.9-6H13a3 3 0 0 1 0 6Z"/>';
    return [
        // Vejr (samme navne som Dagens vejrsymboler; "-nat" findes for de vigtigste)
        'klart'           => ['Klart vejr / sol', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>'],
        'klart-nat'       => ['Klart vejr om natten', '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/>'],
        'letskyet'        => ['Let skyet', $skySol . $lilleSky],
        'letskyet-nat'    => ['Let skyet om natten', $skyMaane . $lilleSky],
        'delvisskyet'     => ['Delvis skyet', $skySol . $lilleSky],
        'delvisskyet-nat' => ['Delvis skyet om natten', $skyMaane . $lilleSky],
        'overskyet'       => ['Overskyet', '<path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/>'],
        'taage'           => ['Tåge', DASHBOARD_SKY . '<path d="M16 17H7"/><path d="M17 21H9"/>'],
        'letregn'         => ['Let regn / støvregn', DASHBOARD_SKY . '<path d="M8 19v1M8 14v1M16 19v1M16 14v1M12 21v1M12 16v1"/>'],
        'regn'            => ['Regn', DASHBOARD_SKY . '<path d="M16 14v6M8 14v6M12 16v6"/>'],
        'kraftigregn'     => ['Kraftig regn', DASHBOARD_SKY . '<path d="m9.2 22 3-7M9 13l-3 7M17 13l-3 7"/>'],
        'regnbyger'       => ['Regnbyger', $skySol . '<path d="M3 20a5 5 0 1 1 8.9-4H13a3 3 0 0 1 2 5.24"/><path d="M11 20v2M7 19v2"/>'],
        'regnbyger-nat'   => ['Regnbyger om natten', $skyMaane . '<path d="M3 20a5 5 0 1 1 8.9-4H13a3 3 0 0 1 2 5.24"/><path d="M11 20v2M7 19v2"/>'],
        'slud'            => ['Slud', DASHBOARD_SKY . '<path d="M8 15v3M16 15v3"/><path d="M12 19h.01M8 21h.01M16 21h.01"/>'],
        'sne'             => ['Sne', DASHBOARD_SKY . '<path d="M8 15h.01M8 19h.01M12 17h.01M12 21h.01M16 15h.01M16 19h.01"/>'],
        'snebyger'        => ['Snebyger', DASHBOARD_SKY . '<path d="M8 15h.01M8 19h.01M12 17h.01M12 21h.01M16 15h.01M16 19h.01"/>'],
        'torden'          => ['Torden', '<path d="M6 16.33A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 .5 8.97"/><path d="m13 12-3 5h4l-3 5"/>'],
        'vind'            => ['Vind', '<path d="M12.8 19.6A2 2 0 1 0 14 16H2"/><path d="M17.5 8a2.5 2.5 0 1 1 2 4H2"/><path d="M9.8 4.4A2 2 0 1 1 11 8H2"/>'],
        'temperatur'      => ['Temperatur / termometer', '<path d="M14 4v10.54a4 4 0 1 1-4 0V4a2 2 0 0 1 4 0Z"/>'],
        'draabe'          => ['Vand, nedbør eller fugt', '<path d="M12 22a7 7 0 0 0 7-7c0-2-1-3.9-3-5.5s-3.5-4-4-6.5c-.5 2.5-2 4.9-4 6.5C6 11.1 5 13 5 15a7 7 0 0 0 7 7z"/>'],
        'solopgang'       => ['Solopgang', '<path d="M12 2v8M4.93 10.93l1.41 1.41M2 18h2M20 18h2M19.07 10.93l-1.41 1.41M22 22H2M8 6l4-4 4 4M16 18a4 4 0 0 0-8 0"/>'],
        'solnedgang'      => ['Solnedgang', '<path d="M12 10V2M4.93 10.93l1.41 1.41M2 18h2M20 18h2M19.07 10.93l-1.41 1.41M22 22H2M16 6l-4 4-4-4M16 18a4 4 0 0 0-8 0"/>'],
        'pollen'          => ['Pollen / blomst', '<circle cx="12" cy="12" r="3"/><path d="M12 16.5A4.5 4.5 0 1 1 7.5 12 4.5 4.5 0 1 1 12 7.5a4.5 4.5 0 1 1 4.5 4.5 4.5 4.5 0 1 1-4.5 4.5"/>'],
        // Energi og hjem
        'lyn'             => ['Strøm / effekt', '<path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/>'],
        'stik'            => ['Elstik / elforbrug', '<path d="M12 22v-5M9 8V2M15 8V2M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"/>'],
        'flamme'          => ['Varme', '<path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.07-2.14-.22-4.05 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.43-2.29 1-3a2.5 2.5 0 0 0 2.5 2.5z"/>'],
        'hus'             => ['Hus / husstand', '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .71-1.53l7-6a2 2 0 0 1 2.58 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>'],
        'blaeser'         => ['Ventilation / blæser', '<path d="M10.83 16.38a6.08 6.08 0 0 1-8.62-7l5.41 1.45a6.08 6.08 0 0 1 7-8.62l-1.45 5.41a6.08 6.08 0 0 1 8.62 7l-5.41-1.45a6.08 6.08 0 0 1-7 8.62l1.45-5.41Z"/><path d="M12 12v.01"/>'],
        'maskine'         => ['Hvidevare (vaske-/opvaskemaskine)', '<rect x="3" y="2" width="18" height="20" rx="2"/><path d="M3 6h18M7 4h.01M10 4h.01"/><circle cx="12" cy="14" r="4"/>'],
        'penge'           => ['Penge / pris', '<circle cx="8" cy="8" r="6"/><path d="M18.09 10.37A6 6 0 1 1 10.34 18M7 6h1v4M16.71 13.88l.7.71-2.82 2.82"/>'],
        // Status og tid
        'alarm'           => ['Alarm / advarsel', '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>'],
        'ok'              => ['OK / i orden', '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>'],
        'fejl'            => ['Fejl / stop', '<circle cx="12" cy="12" r="10"/><path d="m15 9-6 6M9 9l6 6"/>'],
        'info'            => ['Information', '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>'],
        'klokke'          => ['Påmindelse / besked', '<path d="M10.27 21a2 2 0 0 0 3.46 0"/><path d="M3.26 15.33A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.67C19.41 13.96 18 12.5 18 8A6 6 0 0 0 6 8c0 4.5-1.41 5.96-2.74 7.33"/>'],
        'taendt'          => ['Tændt (tænd/sluk-symbol)', '<path d="M12 2v10"/><path d="M18.4 6.6a9 9 0 1 1-12.8 0"/>'],
        'slukket'         => ['Slukket (tænd/sluk-symbol med streg over)', '<path d="M12 2v6"/><path d="M18.4 6.6a9 9 0 0 1 1.8 9.9M16 19.9A9 9 0 0 1 5.6 6.6"/><path d="m2 2 20 20"/>'],
        'timeglas'        => ['Venter / planlagt start', '<path d="M5 2h14M5 22h14"/><path d="M17 2v4.2a2 2 0 0 1-.6 1.4L12 12l-4.4-4.4A2 2 0 0 1 7 6.2V2"/><path d="M7 22v-4.2a2 2 0 0 1 .6-1.4L12 12l4.4 4.4a2 2 0 0 1 .6 1.4V22"/>'],
        'afspil'          => ['Kører / i gang', '<path d="M7 4v16l13-8Z"/>'],
        'opdater'         => ['Opdatér / hent igen', '<path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/><path d="M8 16H3v5"/>'],
        'tilbage'         => ['Tilbage', '<path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>'],
        'ur'              => ['Tid / varighed', '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>'],
        'kalender'        => ['Dato / kalender', '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>'],
        'opgave'          => ['Opgave / afkrydset', '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="m9 12 2 2 4-4"/>'],
        'op'              => ['Stigende', '<path d="M22 7 13.5 15.5 8.5 10.5 2 17"/><path d="M16 7h6v6"/>'],
        'ned'             => ['Faldende', '<path d="M22 17 13.5 8.5 8.5 13.5 2 7"/><path d="M16 17h6v-6"/>'],
    ];
}

/** Godkendte ekstra ikoner: [navn => [beskrivelse, svg, projekt, tid]]. */
function dashboard_ikoner_ekstra(): array
{
    $data = @include DASHBOARD_IKON_FIL_EKSTRA;
    return is_array($data) ? $data : [];
}

function dashboard_ikoner_ekstra_gem(array $ekstra): bool
{
    ksort($ekstra);
    $tmp = DASHBOARD_IKON_FIL_EKSTRA . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, "<?php\nreturn " . var_export($ekstra, true) . ";\n") === false || !@rename($tmp, DASHBOARD_IKON_FIL_EKSTRA)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(DASHBOARD_IKON_FIL_EKSTRA, true);
    }
    return true;
}

/** Hele sættet: [navn => ['beskrivelse', 'svg', 'ekstra' => bool]]. Grundsættet vinder ved navnesammenfald. */
function dashboard_ikoner(): array
{
    $alle = [];
    foreach (dashboard_ikoner_ekstra() as $navn => $i) {
        $svg = dashboard_svg_rens((string)($i[1] ?? ''));
        if (dashboard_ikon_navn_ok((string)$navn) && $svg !== '') {
            $alle[$navn] = ['beskrivelse' => (string)($i[0] ?? ''), 'svg' => $svg, 'ekstra' => true];
        }
    }
    foreach (dashboard_ikoner_grund() as $navn => [$beskrivelse, $svg]) {
        $alle[$navn] = ['beskrivelse' => $beskrivelse, 'svg' => $svg, 'ekstra' => false];
    }
    ksort($alle);
    return $alle;
}

function dashboard_ikon_navn_ok(string $navn): bool
{
    return (bool)preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $navn) && strlen($navn) <= 40;
}

/**
 * Renser et foreslået ikon: kun simple former (path, circle, rect, line, polyline, polygon, ellipse)
 * med geometri-attributter og talværdier. Alt andet (scripts, links, styles, fyld, farver) fjernes.
 * Returnerer '' hvis intet er tilbage.
 */
function dashboard_svg_rens(string $svg): string
{
    $tilladt = [
        'path' => ['d'], 'circle' => ['cx', 'cy', 'r'], 'ellipse' => ['cx', 'cy', 'rx', 'ry'],
        'rect' => ['x', 'y', 'width', 'height', 'rx', 'ry'], 'line' => ['x1', 'y1', 'x2', 'y2'],
        'polyline' => ['points'], 'polygon' => ['points'],
    ];
    if (strlen($svg) > 4000 || !preg_match_all('/<(path|circle|ellipse|rect|line|polyline|polygon)\b([^<>]*?)\/?>/i', $svg, $m, PREG_SET_ORDER)) {
        return '';
    }
    $ud = '';
    foreach ($m as [, $tag, $attrs]) {
        $tag = strtolower($tag);
        preg_match_all('/\b([a-z0-9]+)\s*=\s*"([^"]*)"/i', $attrs, $am, PREG_SET_ORDER);
        $dele = [];
        foreach ($am as [, $navn, $vaerdi]) {
            $navn = strtolower($navn);
            if (in_array($navn, $tilladt[$tag], true) && preg_match('/^[0-9a-zA-Z.,\-\s]{1,2000}$/', $vaerdi)
                && ($navn === 'd' ? preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9.,\-\s]+$/', $vaerdi) : preg_match('/^[0-9.,\-\s]+$/', $vaerdi))) {
                $dele[] = $navn . '="' . $vaerdi . '"';
            }
        }
        if ($dele) {
            $ud .= '<' . $tag . ' ' . implode(' ', $dele) . '/>';
        }
    }
    return $ud;
}

/** Et færdigt <svg>-element til visning (fx i admin). */
function dashboard_ikon_svg(string $indhold, int $str = 24): string
{
    return '<svg viewBox="0 0 24 24" width="' . $str . '" height="' . $str . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . $indhold . '</svg>';
}

/** Et projekts forslag fra dashboard-ikoner.json i Web og Prod: [navn => ['beskrivelse', 'svg', 'miljoer' => [...]]]. */
function dashboard_ikon_forslag(array $mapper): array
{
    $ud = [];
    foreach ($mapper as $miljo => $mappe) {
        $fil = rtrim((string)$mappe, '/\\') . '/' . DASHBOARD_IKON_FORSLAG;
        if (!is_file($fil) || filesize($fil) > 100000) {
            continue;
        }
        $data = json_decode((string)file_get_contents($fil), true);
        if (!is_array($data)) {
            continue;
        }
        foreach ($data as $navn => $f) {
            $navn = (string)$navn;
            $svg = dashboard_svg_rens(is_array($f) ? (string)($f['svg'] ?? '') : '');
            if (!dashboard_ikon_navn_ok($navn) || $svg === '') {
                continue;
            }
            $ud[$navn] ??= ['beskrivelse' => is_array($f) ? substr(trim((string)($f['beskrivelse'] ?? '')), 0, 200) : '', 'svg' => $svg, 'miljoer' => []];
            $ud[$navn]['miljoer'][] = $miljo;
        }
    }
    ksort($ud);
    return $ud;
}
