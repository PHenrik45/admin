<?php
declare(strict_types=1);

/*
 * Fliser til det fælles dashboard (admin/dashboard.php). Et projekt leverer fliser med én fil,
 * dashboard.php i projektets rod:
 *
 *   <?php
 *   require dirname(__DIR__, 2) . '/Web/admin/dashboard_lib.php';
 *   dashboard_fliser([
 *       'nu' => [
 *           'titel'    => 'Strøm nu',
 *           'type'     => 'tal',          // tal | liste | graf | tekst
 *           'str'      => '1x1',          // 1x1 | 2x1 | 1x2 | 2x2 (bredde x højde)
 *           'interval' => 60,             // sekunder mellem opdateringer (min. 15)
 *           'ikon'     => 'lyn',          // valgfrit ikon foran titlen (navn fra det fælles ikonsæt)
 *           'trin'     => 7,              // valgfrit: tryk på flisen bladrer trin 0 … trin-1 (og rundt igen)
 *           'tilbage'  => 15,             // sekunder efter sidste tryk, før flisen går tilbage til trin 0
 *           // data-funktionen får trinnet som 2. argument: function (?array $bruger, int $trin): array
 *           'adgang'   => true,           // kræver adgang til projektet (standard: false)
 *           'data'     => fn(?array $bruger): array => ['vaerdi' => '1,8', 'enhed' => 'kW'],
 *           // valgfrit: tryk på flisen åbner en betjeningsside (se "Betjening" herunder)
 *           'betjening' => fn(?array $bruger): array => [...],
 *           'handling'  => fn(?array $bruger, string $handling, array $vaerdier): array => [...],
 *       ],
 *   ]);
 *
 * Betjening (kræver altid adgang til projektet, også hvis flisen ikke gør):
 *   betjening returnerer: tekst, status, valg => [[navn*, tekst*, valgt, muligheder* => [[vaerdi*, tekst*], …], handling*], …],
 *                         knapper => [[handling*, tekst*, ikon, bekraeft (true = kræver et ekstra tryk)], …]
 *   Et valg sender sin handling med det samme, når det ændres: handling($bruger, 'scenarie', ['scenarie' => '3']).
 *   En knap sender sin handling med alle valgenes værdier.
 *   handling returnerer ['besked' => 'Gemt.', 'luk' => true] (luk = gå tilbage til flisen). Kast DashboardFejl('…')
 *   for en fejl, brugeren skal se. Andre fejl vises som "Det lykkedes ikke".
 *   Flisen går selv tilbage efter 30 sekunder uden tryk.
 *   'knap' => ['handling' => 'opdater', 'tekst' => 'Opdatér status', 'ikon' => 'opdater'] giver en lille ikonknap nederst til højre
 *   på flisens forside, der udfører handlingen (uden værdier) og derefter henter flisens data igen.
 *
 * Data pr. type (alle felter er valgfri, undtagen dem der er markeret med *):
 *   tal:   vaerdi*, enhed, tekst, status, ikon, detaljer => [['tekst'* => '08:36', 'ikon' => 'solopgang', 'status' => …], …] (højst 4, vises nederst; status farver ikonet)
 *   liste: linjer* => [[tekst*, vaerdi, status, ikon], …]  (højst 16 linjer; det, der ikke er plads til i flisen, skæres fra forneden)
 *   Data må have 'type' => 'liste' osv., så et trin vises som en anden type end flisens egen.
 *   graf:  ikoner => [ikon, …] (valgfrit, ét pr. x-værdi; vises i en række over grafen, fx vejrsymboler)
 *   graf:  én serie:      punkter* => [[x* (etiket), y* (tal)], …], form ('linje' | 'soejler'), min, max
 *          flere serier:  x* => [etiket, …], serier* => [[
 *                             'navn' => 'Temperatur', 'enhed' => '°C', 'form' => 'linje' | 'soejler',
 *                             'akse' => 'venstre' | 'hoejre', 'vaerdier'* => [tal eller null, …],
 *                             'farve' => 'blaa' | 'orange' | 'groen' | 'gul' | 'roed' | 'lilla' | 'cyan' | 'graa',
 *                             'vaerdi' => tekst i forklaringen (ellers værdien ved markering), 'min', 'max'], …]  (højst 4 serier)
 *          fælles: markering (index for "nu"), akser (true: tal og enhed på y-akserne; standard ved serier),
 *          xenhed (fx 'kl.'), vaerdi, enhed, tekst, status, ikon
 *   tekst: tekst*, undertekst, status, ikon
 * ikon: et navn fra det fælles ikonsæt (dashboard_ikoner.php), fx 'regn' eller 'alarm'. Ukendte navne vises ikke.
 * Et vejrikon med '-nat' (fx 'regn-nat') falder tilbage til dagikonet, hvis der ikke findes et natikon.
 * Mangler et ikon i sættet, kan projektet foreslå det i dashboard-ikoner.json (se dashboard_ikoner.php).
 * status: 'ok' (grøn), 'advarsel' (gul), 'fejl' (rød) eller 'neutral' (standard).
 * $bruger er adgang_bruger() for enheden (null hvis den ikke er tilmeldt).
 *
 * Svar: ?liste giver fliserne (dem enheden må se), ?flise=<id> giver data som JSON.
 * Dashboardet tegner fliserne; projektet bestemmer kun indholdet.
 */

if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/adgang.php';
require_once __DIR__ . '/dashboard_ikoner.php';

const DASHBOARD_TYPER = ['tal', 'liste', 'graf', 'tekst'];
const DASHBOARD_FARVER = ['blaa', 'orange', 'groen', 'gul', 'roed', 'lilla', 'cyan', 'graa'];
const DASHBOARD_STR = ['1x1', '2x1', '1x2', '2x2'];
const DASHBOARD_STATUS = ['ok', 'advarsel', 'fejl', 'neutral'];

/** En fejl i en handling, hvis tekst vises for brugeren på dashboardet. */
class DashboardFejl extends RuntimeException {}

function dashboard_json(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Tekst til visning: tal formateres med dansk komma, andet laves til tekst. */
function dashboard_tekst(mixed $v): string
{
    if (is_int($v)) {
        return number_format($v, 0, ',', '.');
    }
    if (is_float($v)) {
        $dec = abs($v) >= 100 ? 0 : (abs($v) >= 10 ? 1 : 2);
        $txt = number_format($v, $dec, ',', '.');
        return $dec > 0 ? rtrim(rtrim($txt, '0'), ',') : $txt;   // 7,50 -> 7,5 og 10,0 -> 10
    }
    return is_scalar($v) ? trim((string)$v) : '';
}

/** Højst $n tegn (UTF-8, uden at kræve mbstring). */
function dashboard_kort(string $s, int $n): string
{
    return preg_match('/^.{0,' . $n . '}/us', $s, $m) ? $m[0] : substr($s, 0, $n);
}

/** Ikonnavn eller '' (navnet tjekkes kun for form; findes det ikke i sættet, vises intet). */
function dashboard_ikon(mixed $v): string
{
    return is_string($v) && dashboard_ikon_navn_ok($v) ? $v : '';
}

function dashboard_status(mixed $v): string
{
    return is_string($v) && in_array($v, DASHBOARD_STATUS, true) ? $v : 'neutral';
}

/** Ensretter projektets data efter flisens type. Kaster en undtagelse, hvis et krævet felt mangler. */
function dashboard_normaliser(string $type, array $d): array
{
    $tekstfelt = static fn(string $k): string => dashboard_kort(dashboard_tekst($d[$k] ?? ''), 200);
    switch ($type) {
        case 'tal':
            if (!array_key_exists('vaerdi', $d)) {
                throw new InvalidArgumentException('tal kræver vaerdi');
            }
            $detaljer = [];
            foreach (array_slice(array_values(is_array($d['detaljer'] ?? null) ? $d['detaljer'] : []), 0, 4) as $dt) {
                if (is_array($dt) && trim(dashboard_tekst($dt['tekst'] ?? '')) !== '') {
                    $detaljer[] = ['tekst' => dashboard_kort(dashboard_tekst($dt['tekst']), 40), 'ikon' => dashboard_ikon($dt['ikon'] ?? null), 'status' => dashboard_status($dt['status'] ?? null)];
                }
            }
            return ['vaerdi' => $tekstfelt('vaerdi'), 'enhed' => $tekstfelt('enhed'), 'tekst' => $tekstfelt('tekst'), 'status' => dashboard_status($d['status'] ?? null), 'ikon' => dashboard_ikon($d['ikon'] ?? null), 'detaljer' => $detaljer];
        case 'liste':
            if (!is_array($d['linjer'] ?? null)) {
                throw new InvalidArgumentException('liste kræver linjer');
            }
            $linjer = [];
            foreach (array_slice(array_values($d['linjer']), 0, 16) as $l) {
                $l = is_array($l) ? $l : ['tekst' => $l];
                $linjer[] = [
                    'tekst'  => dashboard_kort(dashboard_tekst($l['tekst'] ?? ''), 120),
                    'vaerdi' => dashboard_kort(dashboard_tekst($l['vaerdi'] ?? ''), 40),
                    'status' => dashboard_status($l['status'] ?? null),
                    'ikon'   => dashboard_ikon($l['ikon'] ?? null),
                ];
            }
            return ['linjer' => $linjer, 'status' => dashboard_status($d['status'] ?? null)];
        case 'graf':
            $tal = static fn(mixed $v): ?float => is_numeric($v) && is_finite((float)$v) ? (float)$v : null;
            $graenser = static function (array $kilde, array $maal) use ($tal): array {
                foreach (['min', 'max'] as $k) {
                    if (($v = $tal($kilde[$k] ?? null)) !== null) {
                        $maal[$k] = $v;
                    }
                }
                return $maal;
            };
            if (is_array($d['serier'] ?? null)) {
                // Flere serier på fælles x-akse
                if (!is_array($d['x'] ?? null)) {
                    throw new InvalidArgumentException('graf med serier kræver x');
                }
                $x = array_map(static fn($v) => dashboard_kort(dashboard_tekst($v), 20), array_slice(array_values($d['x']), 0, 200));
                $serier = [];
                foreach (array_slice(array_values($d['serier']), 0, 4) as $sr) {
                    if (!is_array($sr) || !is_array($sr['vaerdier'] ?? null)) {
                        continue;
                    }
                    $v = array_map($tal, array_slice(array_values($sr['vaerdier']), 0, count($x)));
                    $serier[] = $graenser($sr, [
                        'navn'     => dashboard_kort(dashboard_tekst($sr['navn'] ?? ''), 40),
                        'enhed'    => dashboard_kort(dashboard_tekst($sr['enhed'] ?? ''), 12),
                        'form'     => ($sr['form'] ?? '') === 'soejler' ? 'soejler' : 'linje',
                        'akse'     => ($sr['akse'] ?? '') === 'hoejre' ? 'hoejre' : 'venstre',
                        'farve'    => in_array($sr['farve'] ?? null, DASHBOARD_FARVER, true) ? $sr['farve'] : '',
                        'vaerdi'   => array_key_exists('vaerdi', $sr) ? dashboard_kort(dashboard_tekst($sr['vaerdi']), 40) : null,
                        'vaerdier' => array_pad($v, count($x), null),
                    ]);
                }
                $akser = ($d['akser'] ?? true) !== false;
            } else {
                // Én serie som [x, y]-punkter (den oprindelige form)
                if (!is_array($d['punkter'] ?? null)) {
                    throw new InvalidArgumentException('graf kræver punkter eller serier');
                }
                $x = $v = [];
                foreach (array_slice(array_values($d['punkter']), 0, 200) as $p) {
                    if (is_array($p) && ($y = $tal($p['y'] ?? null)) !== null) {
                        $x[] = dashboard_kort(dashboard_tekst($p['x'] ?? ''), 20);
                        $v[] = $y;
                    }
                }
                $serier = [$graenser($d, [
                    'navn' => '', 'enhed' => dashboard_kort(dashboard_tekst($d['enhed'] ?? ''), 12),
                    'form' => ($d['form'] ?? '') === 'soejler' ? 'soejler' : 'linje', 'akse' => 'venstre',
                    'farve' => '', 'vaerdi' => null, 'vaerdier' => $v,
                ])];
                $akser = ($d['akser'] ?? false) === true;
            }
            $ud = [
                'x'       => $x,
                'serier'  => $serier,
                'akser'   => $akser,
                'xenhed'  => $tekstfelt('xenhed'),
                'vaerdi'  => $tekstfelt('vaerdi'),
                'enhed'   => $tekstfelt('enhed'),
                'tekst'   => $tekstfelt('tekst'),
                'status'  => dashboard_status($d['status'] ?? null),
                'ikon'    => dashboard_ikon($d['ikon'] ?? null),
            ];
            // Valgfri ikoner over grafen, ét pr. x-værdi (fx vejrsymboler pr. time); tomme springes over
            if (is_array($d['ikoner'] ?? null)) {
                $ikoner = array_map(static fn($v) => dashboard_ikon($v), array_pad(array_slice(array_values($d['ikoner']), 0, count($x)), count($x), ''));
                if (array_filter($ikoner)) {
                    $ud['ikoner'] = $ikoner;
                }
            }
            if (is_int($d['markering'] ?? null) && $d['markering'] >= 0 && $d['markering'] < count($x)) {
                $ud['markering'] = $d['markering'];
            }
            return $ud;
        default: // tekst
            if (!array_key_exists('tekst', $d)) {
                throw new InvalidArgumentException('tekst kræver tekst');
            }
            return ['tekst' => dashboard_kort(dashboard_tekst($d['tekst']), 500), 'undertekst' => $tekstfelt('undertekst'), 'status' => dashboard_status($d['status'] ?? null), 'ikon' => dashboard_ikon($d['ikon'] ?? null)];
    }
}

/** Projektets fliser: svarer på ?liste og ?flise=<id> og stopper scriptet. */
/** Betjeningssiden (GET ?flise=id&betjening) og handlinger (POST ?flise=id&handling=navn). */
function dashboard_betjening(string $id, array $f, ?array $bruger, bool $harAdgang): never
{
    if (!$harAdgang || !is_callable($f['betjening'] ?? null) || !is_callable($f['handling'] ?? null)) {
        dashboard_json(403, ['ok' => false, 'fejl' => 'Ingen adgang']);
    }
    $handling = $_GET['handling'] ?? null;
    try {
        if ($handling === null) {
            dashboard_json(200, ['ok' => true, 'data' => dashboard_betjening_normaliser(($f['betjening'])($bruger))]);
        }
        // Kun dashboardet på samme side må udføre handlinger: POST med egen header (kræver CORS fra andre sider).
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['HTTP_X_DASHBOARD'] ?? '') !== 'handling'
            || $site !== 'same-origin' || ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== explode(':', $host)[0])
            || !is_string($handling) || !preg_match('/^[a-z0-9_-]{1,40}$/i', $handling)) {
            dashboard_json(400, ['ok' => false, 'fejl' => 'Ugyldig handling']);
        }
        $krop = json_decode((string)file_get_contents('php://input'), true);
        $vaerdier = [];
        foreach ((array)($krop['vaerdier'] ?? []) as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z0-9_-]{1,40}$/i', $k) && is_scalar($v)) {
                $vaerdier[$k] = dashboard_kort((string)$v, 200);
            }
        }
        $svar = ($f['handling'])($bruger, $handling, $vaerdier);
        dashboard_json(200, ['ok' => true, 'besked' => dashboard_kort(dashboard_tekst($svar['besked'] ?? ''), 200), 'luk' => !empty($svar['luk'])]);
    } catch (DashboardFejl $e) {
        dashboard_json(200, ['ok' => false, 'fejl' => dashboard_kort($e->getMessage(), 300)]);
    } catch (Throwable $e) {
        error_log('dashboard ' . $id . ' betjening: ' . $e->getMessage());
        dashboard_json(500, ['ok' => false, 'fejl' => 'Det lykkedes ikke.']);
    }
}

/** Knap på flisens forside (fx "opdatér"): ['handling' => 'opdater', 'tekst' => 'Opdatér status', 'ikon' => 'opdater']. */
function dashboard_hurtigknap(mixed $k): ?array
{
    if (!is_array($k) || !is_string($k['handling'] ?? null) || !preg_match('/^[a-z0-9_-]{1,40}$/i', $k['handling'])) {
        return null;
    }
    return ['handling' => $k['handling'], 'tekst' => dashboard_kort(dashboard_tekst($k['tekst'] ?? $k['handling']), 40), 'ikon' => dashboard_ikon($k['ikon'] ?? null)];
}

function dashboard_betjening_normaliser(array $d): array
{
    $navn = static fn($v): bool => is_string($v) && (bool)preg_match('/^[a-z0-9_-]{1,40}$/i', $v);
    $valg = [];
    foreach (array_slice(array_values((array)($d['valg'] ?? [])), 0, 4) as $v) {
        if (!is_array($v) || !$navn($v['navn'] ?? null) || !$navn($v['handling'] ?? null)) {
            continue;
        }
        $mul = [];
        foreach (array_slice(array_values((array)($v['muligheder'] ?? [])), 0, 40) as $m) {
            if (is_array($m) && isset($m['vaerdi'])) {
                $mul[] = ['vaerdi' => dashboard_kort((string)$m['vaerdi'], 100), 'tekst' => dashboard_kort(dashboard_tekst($m['tekst'] ?? $m['vaerdi']), 60)];
            }
        }
        $valg[] = ['navn' => $v['navn'], 'handling' => $v['handling'], 'tekst' => dashboard_kort(dashboard_tekst($v['tekst'] ?? ''), 40),
            'valgt' => dashboard_kort((string)($v['valgt'] ?? ''), 100), 'muligheder' => $mul];
    }
    $knapper = [];
    foreach (array_slice(array_values((array)($d['knapper'] ?? [])), 0, 4) as $k) {
        if (is_array($k) && $navn($k['handling'] ?? null)) {
            $knapper[] = ['handling' => $k['handling'], 'tekst' => dashboard_kort(dashboard_tekst($k['tekst'] ?? $k['handling']), 40),
                'ikon' => dashboard_ikon($k['ikon'] ?? null), 'bekraeft' => !empty($k['bekraeft'])];
        }
    }
    return ['tekst' => dashboard_kort(dashboard_tekst($d['tekst'] ?? ''), 200), 'status' => dashboard_status($d['status'] ?? null),
        'valg' => $valg, 'knapper' => $knapper];
}

/** Antal trin, man kan bladre i ved at trykke på flisen (1 = ingen bladring). */
function dashboard_trin_antal(array $f): int
{
    return max(1, min(31, (int)($f['trin'] ?? 1)));
}

function dashboard_fliser(array $fliser): never
{
    $bruger = adgang_bruger();
    $harAdgang = $bruger !== null && $bruger['har_adgang'];

    $synlige = [];
    foreach ($fliser as $id => $f) {
        if (!is_string($id) || !preg_match('/^[a-z0-9_-]{1,40}$/i', $id) || !is_array($f) || !is_callable($f['data'] ?? null)) {
            continue;
        }
        if (!empty($f['adgang']) && !$harAdgang) {
            continue;
        }
        $synlige[$id] = $f;
    }

    $id = $_GET['flise'] ?? null;
    if (!is_string($id)) {
        $liste = [];
        foreach ($synlige as $fid => $f) {
            $type = in_array($f['type'] ?? '', DASHBOARD_TYPER, true) ? $f['type'] : 'tekst';
            $liste[] = [
                'id'       => $fid,
                'titel'    => dashboard_kort(dashboard_tekst($f['titel'] ?? $fid), 60),
                'type'     => $type,
                'str'      => in_array($f['str'] ?? '', DASHBOARD_STR, true) ? $f['str'] : '1x1',
                'interval' => max(15, (int)($f['interval'] ?? 300)),
                'ikon'     => dashboard_ikon($f['ikon'] ?? null),
                'trin'     => dashboard_trin_antal($f),
                'tilbage'  => max(3, min(600, (int)($f['tilbage'] ?? 15))),
                'betjening' => $harAdgang && is_callable($f['betjening'] ?? null) && is_callable($f['handling'] ?? null),
                'knap'      => $harAdgang && is_callable($f['handling'] ?? null) ? dashboard_hurtigknap($f['knap'] ?? null) : null,
            ];
        }
        [$projekt] = adgang_detect_project();
        dashboard_json(200, ['version' => 1, 'projekt' => $projekt, 'fliser' => $liste]);
    }

    if (!isset($synlige[$id])) {
        dashboard_json(isset($fliser[$id]) ? 403 : 404, ['ok' => false, 'fejl' => isset($fliser[$id]) ? 'Ingen adgang' : 'Ukendt flise']);
    }
    $f = $synlige[$id];
    if (isset($_GET['betjening']) || isset($_GET['handling'])) {
        dashboard_betjening($id, $f, $bruger, $harAdgang);
    }
    $type = in_array($f['type'] ?? '', DASHBOARD_TYPER, true) ? $f['type'] : 'tekst';
    try {
        $trin = filter_var($_GET['trin'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => dashboard_trin_antal($f) - 1]]);
        $data = ($f['data'])($bruger, $trin === false ? 0 : $trin);
        if (!is_array($data)) {
            throw new UnexpectedValueException('data skal returnere et array');
        }
        // Et trin må vises som en anden type end flisens egen (fx graf på forsiden og liste ved tryk)
        if (in_array($data['type'] ?? null, DASHBOARD_TYPER, true)) {
            $type = $data['type'];
        }
        // type med i svaret, så et åbent dashboard tegner rigtigt, hvis projektet har skiftet flisens type
        dashboard_json(200, ['ok' => true, 'tid' => time(), 'type' => $type, 'data' => dashboard_normaliser($type, $data)]);
    } catch (Throwable $e) {
        error_log('dashboard ' . $id . ': ' . $e->getMessage());
        dashboard_json(500, ['ok' => false, 'fejl' => 'Kunne ikke hente data']);
    }
}
