<?php
declare(strict_types=1);

require_once __DIR__ . '/config_lib.php';

/*
 * Smart redigering af et projekts config.php.
 *
 * Filen køres aldrig. Arrayet, som filen returnerer, læses med PHP's tokenizer og
 * foldes ud til definitioner med en sti, fx ['db', 'host'] eller ['tables', 'budget'].
 * Ændringer laves som tekst på de præcise positioner, så kommentarer og formatering
 * bevares, og resultatet kontrolleres for syntaksfejl, før det kan gemmes.
 */

/** Nøgler hvis værdi aldrig vises på siden (adgangskoder, tokens osv.). */
const CFG_SECRET_PATTERN = '/(pass|pwd|secret|token|api[_-]?key|private[_-]?key|salt|credential)/i';

/** Navne der må bruges i et selvskrevet PHP-udtryk. */
const CFG_SAFE_NAMES = ['true', 'false', 'null', 'php_eol', 'directory_separator', 'dirname', 'getenv'];

function cfg_path_key(array $path): string
{
    return json_encode(array_values(array_map('strval', $path)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Sti fra JSON (fra en formular). Null hvis ugyldig. */
function cfg_path_from_json(string $json): ?array
{
    $path = json_decode($json, true);
    if (!is_array($path) || !$path || count($path) > 8 || !array_is_list($path)) {
        return null;
    }
    foreach ($path as $seg) {
        if (!is_string($seg) || $seg === '' || strlen($seg) > 100 || preg_match('/[\x00-\x1F\x7F]/', $seg)) {
            return null;
        }
    }
    return $path;
}

/** Sti skrevet som tekst, fx "mail.emne". Null hvis ugyldig. */
function cfg_path_from_text(string $text): ?array
{
    $path = explode('.', trim($text));
    if (count($path) > 8) {
        return null;
    }
    foreach ($path as $seg) {
        if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $seg)) {
            return null;
        }
    }
    return $path;
}

function cfg_path_label(array $path): string
{
    return implode(' › ', $path);
}

function cfg_is_secret_path(array $path): bool
{
    foreach ($path as $seg) {
        if (preg_match(CFG_SECRET_PATTERN, (string)$seg)) {
            return true;
        }
    }
    return false;
}

/**
 * Elementerne i arrayet mellem åbner og lukker. Hvert element er
 * ['first' => token, 'last' => token, 'arrow' => token|null, 'comma' => token|null].
 */
function cfg_array_elements(array $tokens, int $open, int $close): array
{
    $elements = [];
    $depth = 0;
    $first = $last = $arrow = null;
    for ($i = $open + 1; $i < $close; $i++) {
        if (cfg_is_insignificant($tokens[$i])) {
            continue;
        }
        $type = $tokens[$i][0];
        if ($depth === 0 && $type === ',') {
            if ($first !== null) {
                $elements[] = ['first' => $first, 'last' => $last, 'arrow' => $arrow, 'comma' => $i];
            }
            $first = $last = $arrow = null;
            continue;
        }
        $first ??= $i;
        $last = $i;
        if (in_array($type, ['[', '(', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
            $depth++;
        } elseif (in_array($type, [']', ')', '}'], true)) {
            $depth--;
        } elseif ($depth === 0 && $type === T_DOUBLE_ARROW && $arrow === null) {
            $arrow = $i;
        }
    }
    if ($first !== null) {
        $elements[] = ['first' => $first, 'last' => $last, 'arrow' => $arrow, 'comma' => null];
    }
    return $elements;
}

function cfg_significant_between(array $tokens, int $first, int $last): array
{
    $out = [];
    for ($i = $first; $i <= $last; $i++) {
        if (!cfg_is_insignificant($tokens[$i])) {
            $out[] = $i;
        }
    }
    return $out;
}

/**
 * Værdien af en konstant (tekst, tal, true/false/null eller et array af dem).
 * $ok bliver false, hvis udtrykket er noget andet (fx __DIR__ . '/x').
 */
function cfg_literal_value(array $tokens, int $first, int $last, bool &$ok): mixed
{
    $ok = false;
    $sig = cfg_significant_between($tokens, $first, $last);
    if (!$sig) {
        return null;
    }
    $negative = false;
    if (count($sig) === 2 && $tokens[$sig[0]][0] === '-') {
        $negative = true;
        array_shift($sig);
    }
    if (count($sig) === 1) {
        [$type, $text] = $tokens[$sig[0]];
        if ($type === T_LNUMBER && preg_match('/^\d+$/', $text)) {
            $ok = true;
            return $negative ? -(int)$text : (int)$text;
        }
        if ($type === T_DNUMBER && preg_match('/^(\d+\.\d*|\.\d+)$/', $text)) {
            $ok = true;
            return $negative ? -(float)$text : (float)$text;
        }
        if ($negative) {
            return null;
        }
        if ($type === T_CONSTANT_ENCAPSED_STRING) {
            $value = cfg_string_value($tokens[$sig[0]]);
            $ok = $value !== null;
            return $value;
        }
        if ($type === T_STRING) {
            $lower = strtolower($text);
            if (in_array($lower, ['true', 'false', 'null'], true)) {
                $ok = true;
                return $lower === 'null' ? null : $lower === 'true';
            }
        }
        return null;
    }
    if ($negative) {
        return null;
    }
    $bounds = cfg_array_bounds($tokens, $sig[0]);
    if ($bounds === null || $bounds[1] !== $last) {
        return null;
    }
    $result = [];
    foreach (cfg_array_elements($tokens, $bounds[0], $bounds[1]) as $el) {
        $itemOk = false;
        if ($el['arrow'] !== null) {
            $key = cfg_literal_value($tokens, $el['first'], $el['arrow'] - 1, $itemOk);
            if (!$itemOk || !(is_string($key) || is_int($key))) {
                return null;
            }
            $value = cfg_literal_value($tokens, $el['arrow'] + 1, $el['last'], $itemOk);
            if (!$itemOk) {
                return null;
            }
            $result[$key] = $value;
        } else {
            $value = cfg_literal_value($tokens, $el['first'], $el['last'], $itemOk);
            if (!$itemOk) {
                return null;
            }
            $result[] = $value;
        }
    }
    $ok = true;
    return $result;
}

/** Tekstnøglen i et element, eller null hvis nøglen ikke er en simpel tekst. */
function cfg_element_key(array $tokens, array $el): ?string
{
    if ($el['arrow'] === null) {
        return null;
    }
    $sig = cfg_significant_between($tokens, $el['first'], $el['arrow'] - 1);
    return count($sig) === 1 ? cfg_string_value($tokens[$sig[0]]) : null;
}

/** Om et array er en "gruppe": ikke tomt, og alle elementer har en tekstnøgle. */
function cfg_is_group(array $tokens, int $open, int $close): bool
{
    $elements = cfg_array_elements($tokens, $open, $close);
    if (!$elements) {
        return false;
    }
    foreach ($elements as $el) {
        if (cfg_element_key($tokens, $el) === null) {
            return false;
        }
    }
    return true;
}

/**
 * Folder config-filens return-array ud.
 * Returnerer ['error' => '', 'leaves' => [stinøgle => definition], 'groups' => [stinøgle => gruppe]].
 * En definition: path, src (PHP-koden for værdien), literal, value, start/slut-offset og token-indeks.
 */
function cfg_parse_tree(string $code): array
{
    $result = ['error' => '', 'leaves' => [], 'groups' => [], 'tokens' => []];
    try {
        $tokens = cfg_tokens($code, true);
        $result['tokens'] = $tokens;
    } catch (ParseError $e) {
        $result['error'] = 'Filen har en syntaksfejl (linje ' . $e->getLine() . ').';
        return $result;
    }
    $bounds = cfg_find_return_array($tokens);
    if ($bounds === null) {
        $result['error'] = 'Der blev ikke fundet et return-array i filen.';
        return $result;
    }
    if (cfg_array_elements($tokens, $bounds[0], $bounds[1]) && !cfg_is_group($tokens, $bounds[0], $bounds[1])) {
        $result['error'] = 'Arrayet i filen har elementer uden tekstnøgle og kan ikke redigeres her.';
        return $result;
    }
    cfg_tree_walk($tokens, $code, $bounds[0], $bounds[1], [], $result);
    return $result;
}

function cfg_tree_walk(array $tokens, string $code, int $open, int $close, array $path, array &$result): void
{
    $result['groups'][cfg_path_key($path)] = ['path' => $path, 'open' => $open, 'close' => $close];
    foreach (cfg_array_elements($tokens, $open, $close) as $el) {
        $key = cfg_element_key($tokens, $el);
        if ($key === null) {
            continue;
        }
        $childPath = array_merge($path, [$key]);
        $valueFirst = cfg_next_significant($tokens, $el['arrow'] + 1);
        if ($valueFirst === null || $valueFirst > $el['last']) {
            continue;
        }
        $childBounds = cfg_array_bounds($tokens, $valueFirst);
        if ($childBounds !== null && $childBounds[1] === $el['last'] && cfg_is_group($tokens, $childBounds[0], $childBounds[1])) {
            cfg_tree_walk($tokens, $code, $childBounds[0], $childBounds[1], $childPath, $result);
            continue;
        }
        $ok = false;
        $value = cfg_literal_value($tokens, $valueFirst, $el['last'], $ok);
        $start = $tokens[$valueFirst][2];
        $end = $tokens[$el['last']][2] + strlen($tokens[$el['last']][1]);
        $result['leaves'][cfg_path_key($childPath)] = [
            'path'    => $childPath,
            'src'     => substr($code, $start, $end - $start),
            'literal' => $ok,
            'value'   => $ok ? $value : null,
            'start'   => $start,
            'end'     => $end,
            'first'   => $el['first'],
            'comma'   => $el['comma'],
            'lastTok' => $el['last'],
        ];
    }
}

/** Om to definitioner har samme værdi. */
function cfg_leaf_equal(array $a, array $b): bool
{
    if ($a['literal'] && $b['literal']) {
        return $a['value'] === $b['value'];
    }
    return preg_replace('/\s+/', '', $a['src']) === preg_replace('/\s+/', '', $b['src']);
}

/** PHP-koden for en tekstværdi. */
function cfg_string_source(string $value): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
}

/**
 * PHP-koden for en værdi skrevet i en formular.
 * $type: tekst, tal, sand, falsk, null eller php (et simpelt udtryk uden variabler og funktionskald
 * ud over dirname/getenv). Kaster ConfigEditException.
 */
function cfg_value_source(string $type, string $input): string
{
    switch ($type) {
        case 'tekst':
            return cfg_string_source($input);
        case 'tal':
            $input = trim($input);
            if (!preg_match('/^-?(\d+|\d+\.\d+)$/', $input)) {
                throw new ConfigEditException('Ugyldigt tal. Brug fx 25 eller 2.5.');
            }
            return $input;
        case 'sand':
            return 'true';
        case 'falsk':
            return 'false';
        case 'null':
            return 'null';
        case 'php':
            $input = trim($input);
            if ($input === '') {
                throw new ConfigEditException('Skriv et PHP-udtryk.');
            }
            try {
                $tokens = token_get_all("<?php return {$input};", TOKEN_PARSE);
            } catch (ParseError $e) {
                throw new ConfigEditException('PHP-udtrykket har en syntaksfejl.');
            }
            array_shift($tokens); // <?php
            foreach ($tokens as $i => $t) {
                $type2 = is_array($t) ? $t[0] : $t;
                $text = is_array($t) ? $t[1] : $t;
                if ($i === 0 && $type2 === T_RETURN) {
                    continue;
                }
                if ($i === count($tokens) - 1 && $type2 === ';') {
                    continue;
                }
                $allowed = in_array($type2, [T_WHITESPACE, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER,
                        T_ARRAY, T_DOUBLE_ARROW, T_DIR, T_FILE, '[', ']', '(', ')', ',', '.', '-', '+'], true)
                    || ($type2 === T_STRING && in_array(strtolower($text), CFG_SAFE_NAMES, true));
                if (!$allowed) {
                    throw new ConfigEditException('PHP-udtrykket må kun indeholde tekst, tal, true/false/null, arrays, . og __DIR__ (samt dirname og getenv). "'
                        . trim($text) . '" er ikke tilladt.');
                }
            }
            return $input;
        default:
            throw new ConfigEditException('Ukendt type.');
    }
}

/** Typen og formularværdien for en eksisterende definition (til "Ret"). */
function cfg_leaf_form_value(array $leaf): array
{
    if ($leaf['literal']) {
        $v = $leaf['value'];
        if (is_string($v)) {
            return ['tekst', $v];
        }
        if (is_int($v) || is_float($v)) {
            return ['tal', trim($leaf['src'])];
        }
        if (is_bool($v)) {
            return [$v ? 'sand' : 'falsk', ''];
        }
        if ($v === null) {
            return ['null', ''];
        }
    }
    return ['php', $leaf['src']];
}

/** Ny kode med en syntakskontrol. Kaster ConfigEditException. */
function cfg_check_syntax(string $code): void
{
    try {
        cfg_tokens($code, true);
    } catch (ParseError $e) {
        throw new ConfigEditException('Ændringen ville give en syntaksfejl i filen. Intet er gemt.');
    }
}

/** Et nyt element: 'a' => [ 'b' => værdi ] for de nøgler, der mangler. */
function cfg_build_entry(array $rest, string $valueSrc, string $indent): string
{
    $key = cfg_string_source((string)array_shift($rest));
    if (!$rest) {
        return "{$key} => {$valueSrc}";
    }
    return "{$key} => [\n{$indent}    " . cfg_build_entry($rest, $valueSrc, $indent . '    ') . ",\n{$indent}]";
}

/**
 * Sætter definitionen $path til PHP-koden $valueSrc. Findes den, erstattes værdien;
 * ellers tilføjes den i den nærmeste eksisterende gruppe. Kaster ConfigEditException.
 */
function cfg_tree_set(string $code, array $path, string $valueSrc): string
{
    $tree = cfg_parse_tree($code);
    if ($tree['error'] !== '') {
        throw new ConfigEditException($tree['error']);
    }
    $key = cfg_path_key($path);
    if (isset($tree['groups'][$key])) {
        throw new ConfigEditException(cfg_path_label($path) . ' er en gruppe og kan ikke få en værdi.');
    }
    if (isset($tree['leaves'][$key])) {
        $leaf = $tree['leaves'][$key];
        $new = substr($code, 0, $leaf['start']) . $valueSrc . substr($code, $leaf['end']);
    } else {
        $tokens = $tree['tokens'];
        $new = null;
        for ($i = count($path) - 1; $i >= 0; $i--) {
            $prefix = array_slice($path, 0, $i);
            $rest = array_slice($path, $i);
            $prefixKey = cfg_path_key($prefix);
            if (isset($tree['groups'][$prefixKey])) {
                $g = $tree['groups'][$prefixKey];
                $indent = cfg_entry_indent($code, $tokens, $g['open'], $g['close']);
                $new = cfg_insert_entry($code, $tokens, $g['open'], $g['close'], cfg_build_entry($rest, $valueSrc, $indent));
                break;
            }
            if (isset($tree['leaves'][$prefixKey])) {
                $leaf = $tree['leaves'][$prefixKey];
                if (!in_array(strtolower(preg_replace('/\s+/', '', $leaf['src'])), ['[]', 'array()'], true)) {
                    throw new ConfigEditException(cfg_path_label($prefix) . ' er en værdi, ikke en gruppe.');
                }
                $indent = cfg_line_indent($code, $leaf['start']);
                $new = substr($code, 0, $leaf['start'])
                    . "[\n{$indent}    " . cfg_build_entry($rest, $valueSrc, $indent . '    ') . ",\n{$indent}]"
                    . substr($code, $leaf['end']);
                break;
            }
        }
        if ($new === null) {
            throw new ConfigEditException('Der er ikke noget sted at tilføje ' . cfg_path_label($path) . '.');
        }
    }
    cfg_check_syntax($new);
    $check = cfg_parse_tree($new);
    $leaf = $check['leaves'][$key] ?? null;
    if ($leaf === null || trim($leaf['src']) !== trim($valueSrc)) {
        throw new ConfigEditException('Ændringen kunne ikke kontrolleres. Intet er gemt.');
    }
    return $new;
}

/** Fjerner definitionen $path. Kaster ConfigEditException. */
function cfg_tree_delete(string $code, array $path): string
{
    $tree = cfg_parse_tree($code);
    if ($tree['error'] !== '') {
        throw new ConfigEditException($tree['error']);
    }
    $key = cfg_path_key($path);
    $leaf = $tree['leaves'][$key] ?? null;
    if ($leaf === null) {
        throw new ConfigEditException(cfg_path_label($path) . ' findes ikke.');
    }
    $tokens = $tree['tokens'];
    $startOff = $tokens[$leaf['first']][2];
    $endTok = $leaf['comma'] ?? $leaf['lastTok'];
    $endOff = $tokens[$endTok][2] + strlen($tokens[$endTok][1]);

    $lineStart = strrpos(substr($code, 0, $startOff), "\n");
    $lineStart = $lineStart === false ? 0 : $lineStart + 1;
    $lineEnd = strpos($code, "\n", $endOff);
    $lineEnd = $lineEnd === false ? strlen($code) : $lineEnd;
    $before = substr($code, $lineStart, $startOff - $lineStart);
    $after = substr($code, $endOff, $lineEnd - $endOff);

    if (trim($before) === '' && preg_match('~^[ \t]*((//|#(?!\[))[^\n]*)?[ \t\r]*$~', $after)) {
        // Elementet står alene på sine linjer: fjern linjerne (inkl. en kommentar bagved).
        $new = substr($code, 0, $lineStart) . substr($code, min(strlen($code), $lineEnd + 1));
    } else {
        $tail = strlen($after) - strlen(ltrim($after, " \t"));
        $new = substr($code, 0, $startOff) . substr($code, $endOff + ($leaf['comma'] !== null ? $tail : 0));
    }
    cfg_check_syntax($new);
    $check = cfg_parse_tree($new);
    if ($check['error'] !== '' || isset($check['leaves'][$key])) {
        throw new ConfigEditException('Ændringen kunne ikke kontrolleres. Intet er gemt.');
    }
    return $new;
}

/**
 * Linjeforskellen mellem $old og $new med op til $context uændrede linjer omkring hver ændring.
 * Returnerer liste af [tegn, linjenummer, tekst], hvor tegn er ' ', '-', '+' eller '…' (udeladte linjer).
 */
function cfg_line_diff(string $old, string $new, int $context = 2): array
{
    $a = explode("\n", $old);
    $b = explode("\n", $new);
    $n = count($a);
    $m = count($b);
    $pre = 0;
    while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) {
        $pre++;
    }
    $suf = 0;
    while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) {
        $suf++;
    }
    $midA = array_slice($a, $pre, $n - $pre - $suf);
    $midB = array_slice($b, $pre, $m - $pre - $suf);
    $x = count($midA);
    $y = count($midB);

    // Fuld liste af operationer: [tegn, gammelt nr, nyt nr, tekst]
    $ops = [];
    for ($i = 0; $i < $pre; $i++) {
        $ops[] = [' ', $i + 1, $i + 1, $a[$i]];
    }
    if ($x * $y <= 4000000) {
        // Længste fælles delsekvens (LCS) for midten
        $lcs = array_fill(0, $x + 1, array_fill(0, $y + 1, 0));
        for ($i = $x - 1; $i >= 0; $i--) {
            for ($j = $y - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $midA[$i] === $midB[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        while ($i < $x || $j < $y) {
            if ($i < $x && $j < $y && $midA[$i] === $midB[$j]) {
                $ops[] = [' ', $pre + $i + 1, $pre + $j + 1, $midA[$i]];
                $i++;
                $j++;
            } elseif ($i < $x && ($j >= $y || $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                $ops[] = ['-', $pre + $i + 1, 0, $midA[$i]];
                $i++;
            } else {
                $ops[] = ['+', 0, $pre + $j + 1, $midB[$j]];
                $j++;
            }
        }
    } else {
        foreach ($midA as $i => $line) {
            $ops[] = ['-', $pre + $i + 1, 0, $line];
        }
        foreach ($midB as $j => $line) {
            $ops[] = ['+', 0, $pre + $j + 1, $line];
        }
    }
    for ($k = 0; $k < $suf; $k++) {
        $ops[] = [' ', $n - $suf + $k + 1, $m - $suf + $k + 1, $a[$n - $suf + $k]];
    }

    // Behold ændringer og $context linjer omkring dem.
    $keep = [];
    foreach ($ops as $k => $op) {
        if ($op[0] !== ' ') {
            for ($c = max(0, $k - $context); $c <= min(count($ops) - 1, $k + $context); $c++) {
                $keep[$c] = true;
            }
        }
    }
    $lines = [];
    $last = null;
    foreach ($ops as $k => $op) {
        if (!isset($keep[$k])) {
            continue;
        }
        if ($last !== null && $k > $last + 1) {
            $lines[] = ['…', 0, ''];
        }
        $lines[] = [$op[0], $op[0] === '-' ? $op[1] : $op[2], $op[3]];
        $last = $k;
    }
    return $lines;
}

/** Skjuler hemmelige værdier (fra begge versioner af filen) i en tekst. */
function cfg_mask_secrets(string $text, array $trees): string
{
    $secrets = [];
    foreach ($trees as $tree) {
        foreach ($tree['leaves'] ?? [] as $leaf) {
            if (!cfg_is_secret_path($leaf['path'])) {
                continue;
            }
            $src = trim($leaf['src']);
            if (strlen($src) >= 3) {
                $secrets[$src] = true;
            }
            if (is_string($leaf['value']) && strlen($leaf['value']) >= 3) {
                $secrets[$leaf['value']] = true;
            }
        }
    }
    $secrets = array_keys($secrets);
    usort($secrets, static fn(string $x, string $y): int => strlen($y) <=> strlen($x));
    foreach ($secrets as $secret) {
        $text = str_replace($secret, '••••••', $text);
    }
    return $text;
}
