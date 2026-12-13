<?php
declare(strict_types=1);

/*
 * Læser og redigerer 'tables' => [ 'Synonym' => 'tabelnavn', ... ] i et projekts config.php.
 * Filen køres aldrig: den læses med PHP's tokenizer, og nye linjer indsættes som tekst,
 * så kommentarer og formatering bevares.
 */

final class ConfigEditException extends RuntimeException
{
}

/** Gyldigt synonym eller tabelnavn. */
function cfg_valid_name(string $name): bool
{
    return (bool)preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name);
}

/** Tokens som [type, tekst, byte-offset]. Kaster ParseError ved syntaksfejl hvis $strict. */
function cfg_tokens(string $code, bool $strict = false): array
{
    $raw = $strict ? token_get_all($code, TOKEN_PARSE) : token_get_all($code);
    $tokens = [];
    $offset = 0;
    foreach ($raw as $t) {
        if (is_array($t)) {
            $tokens[] = [$t[0], $t[1], $offset];
            $offset += strlen($t[1]);
        } else {
            $tokens[] = [$t, $t, $offset];
            $offset += strlen($t);
        }
    }
    return $tokens;
}

function cfg_is_insignificant(array $token): bool
{
    return in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
}

function cfg_next_significant(array $tokens, int $i): ?int
{
    for ($n = count($tokens); $i < $n; $i++) {
        if (!cfg_is_insignificant($tokens[$i])) {
            return $i;
        }
    }
    return null;
}

/** Værdien af en simpel tekstkonstant ('x' eller "x"), ellers null. */
function cfg_string_value(array $token): ?string
{
    if ($token[0] !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }
    $quote = $token[1][0];
    $inner = substr($token[1], 1, -1);
    if ($quote === "'") {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
    }
    return str_contains($inner, '$') ? null : stripcslashes($inner);
}

/**
 * Finder et array der åbner ved token $i ('[' eller array( ).
 * Returnerer [indeks for åbner, indeks for lukker] eller null.
 */
function cfg_array_bounds(array $tokens, int $i): ?array
{
    $open = null;
    if ($tokens[$i][0] === '[') {
        $open = $i;
    } elseif ($tokens[$i][0] === T_ARRAY) {
        $paren = cfg_next_significant($tokens, $i + 1);
        if ($paren !== null && $tokens[$paren][0] === '(') {
            $open = $paren;
        }
    }
    if ($open === null) {
        return null;
    }
    $depth = 0;
    for ($j = $open, $n = count($tokens); $j < $n; $j++) {
        $type = $tokens[$j][0];
        if ($type === '[' || $type === '(' || $type === '{' || $type === T_CURLY_OPEN || $type === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
        } elseif ($type === ']' || $type === ')' || $type === '}') {
            $depth--;
            if ($depth === 0) {
                return [$open, $j];
            }
        }
    }
    return null;
}

/** Finder 'tables' => [ ... ]. Returnerer [åbner, lukker] eller null. */
function cfg_find_tables_array(array $tokens): ?array
{
    foreach ($tokens as $i => $token) {
        if (cfg_string_value($token) !== 'tables') {
            continue;
        }
        $arrow = cfg_next_significant($tokens, $i + 1);
        if ($arrow === null || $tokens[$arrow][0] !== T_DOUBLE_ARROW) {
            continue;
        }
        $start = cfg_next_significant($tokens, $arrow + 1);
        if ($start !== null && ($bounds = cfg_array_bounds($tokens, $start)) !== null) {
            return $bounds;
        }
    }
    return null;
}

/** Finder det array, filen returnerer (return [ ... ];). */
function cfg_find_return_array(array $tokens): ?array
{
    foreach ($tokens as $i => $token) {
        if ($token[0] === T_RETURN) {
            $start = cfg_next_significant($tokens, $i + 1);
            if ($start !== null) {
                return cfg_array_bounds($tokens, $start);
            }
        }
    }
    return null;
}

/**
 * Synonymer og tabelnavne i 'tables'. Værdier der ikke er simpel tekst, gives som null.
 * Returnerer ['found' => bool, 'entries' => [synonym => tabel|null]].
 */
function cfg_parse_tables(string $code): array
{
    $tokens = cfg_tokens($code);
    $bounds = cfg_find_tables_array($tokens);
    if ($bounds === null) {
        return ['found' => false, 'entries' => []];
    }
    [$open, $close] = $bounds;
    $entries = [];
    $depth = 0;
    for ($i = $open + 1; $i < $close; $i++) {
        $type = $tokens[$i][0];
        if (in_array($type, ['[', '(', '{'], true)) {
            $depth++;
            continue;
        }
        if (in_array($type, [']', ')', '}'], true)) {
            $depth--;
            continue;
        }
        if ($depth !== 0 || cfg_is_insignificant($tokens[$i])) {
            continue;
        }
        $key = cfg_string_value($tokens[$i]);
        $arrow = cfg_next_significant($tokens, $i + 1);
        if ($key === null || $arrow === null || $arrow >= $close || $tokens[$arrow][0] !== T_DOUBLE_ARROW) {
            continue;
        }
        $valueIndex = cfg_next_significant($tokens, $arrow + 1);
        $after = $valueIndex === null ? null : cfg_next_significant($tokens, $valueIndex + 1);
        $isSimple = $valueIndex !== null && $after !== null && ($tokens[$after][0] === ',' || $after === $close);
        $entries[$key] = $isSimple ? cfg_string_value($tokens[$valueIndex]) : null;
        $i = $valueIndex ?? $i;
    }
    return ['found' => true, 'entries' => $entries];
}

/** Læser en config-fil. Returnerer ['exists', 'found', 'entries', 'error']. */
function cfg_read_tables(string $file): array
{
    if (!is_file($file)) {
        return ['exists' => false, 'found' => false, 'entries' => [], 'error' => ''];
    }
    $code = @file_get_contents($file);
    if ($code === false) {
        return ['exists' => true, 'found' => false, 'entries' => [], 'error' => 'Filen kunne ikke læses.'];
    }
    return ['exists' => true, 'error' => ''] + cfg_parse_tables($code);
}

/** Indrykning af den linje, offset ligger på. */
function cfg_line_indent(string $code, int $offset): string
{
    $lineStart = strrpos(substr($code, 0, $offset), "\n");
    $lineStart = $lineStart === false ? 0 : $lineStart + 1;
    preg_match('/^[ \t]*/', substr($code, $lineStart), $m);
    return $m[0];
}

/** Sidste betydende token før arrayets lukker (null hvis arrayet er tomt). */
function cfg_last_element_token(array $tokens, int $open, int $close): ?int
{
    for ($i = $close - 1; $i > $open; $i--) {
        if (!cfg_is_insignificant($tokens[$i])) {
            return $i;
        }
    }
    return null;
}

/** Indrykningen et nyt element i arrayet [åbner, lukker] skal have. */
function cfg_entry_indent(string $code, array $tokens, int $open, int $close): string
{
    $hasElements = cfg_last_element_token($tokens, $open, $close) !== null;
    $firstElement = cfg_next_significant($tokens, $open + 1);
    $entryIndent = $hasElements && $firstElement !== null && $firstElement < $close
        ? cfg_line_indent($code, $tokens[$firstElement][2])
        : cfg_line_indent($code, $tokens[$close][2]) . '    ';
    if ($hasElements && $entryIndent === cfg_line_indent($code, $tokens[$open][2])) {
        $entryIndent .= '    '; // elementer på samme linje som åbneren
    }
    return $entryIndent;
}

/**
 * Indsætter $entry som sidste element i arrayet [åbner, lukker] og tilføjer komma efter
 * det forrige element om nødvendigt.
 */
function cfg_insert_entry(string $code, array $tokens, int $open, int $close, string $entry): string
{
    $closeOffset = $tokens[$close][2];
    $last = cfg_last_element_token($tokens, $open, $close);
    $hasElements = $last !== null;
    $closerIndent = cfg_line_indent($code, $closeOffset);
    $entryIndent = cfg_entry_indent($code, $tokens, $open, $close);

    $lineStart = strrpos(substr($code, 0, $closeOffset), "\n");
    $lineStart = $lineStart === false ? 0 : $lineStart + 1;
    $closerOnOwnLine = trim(substr($code, $lineStart, $closeOffset - $lineStart)) === '';

    if ($closerOnOwnLine && $lineStart > $tokens[$open][2]) {
        $insertAt = $lineStart;
        $insertText = $entryIndent . $entry . ",\n";
    } else {
        $insertAt = $closeOffset;
        $insertText = "\n" . $entryIndent . $entry . ",\n" . $closerIndent;
    }
    $code = substr($code, 0, $insertAt) . $insertText . substr($code, $insertAt);

    if ($hasElements && $tokens[$last][0] !== ',') {
        $commaAt = $tokens[$last][2] + strlen($tokens[$last][1]);
        $code = substr($code, 0, $commaAt) . ',' . substr($code, $commaAt);
    }
    return $code;
}

/**
 * Returnerer ny kode med 'synonym' => 'tabel' tilføjet i 'tables'.
 * Findes 'tables' ikke, oprettes blokken. Kaster ConfigEditException.
 */
function cfg_add_table(string $code, string $synonym, string $table): string
{
    if (!cfg_valid_name($synonym) || !cfg_valid_name($table)) {
        throw new ConfigEditException('Ugyldigt synonym eller tabelnavn.');
    }
    $current = cfg_parse_tables($code);
    if (array_key_exists($synonym, $current['entries'])) {
        throw new ConfigEditException("Synonymet {$synonym} findes allerede.");
    }

    $tokens = cfg_tokens($code);
    $entry = "'{$synonym}' => '{$table}'";
    if (($bounds = cfg_find_tables_array($tokens)) !== null) {
        $new = cfg_insert_entry($code, $tokens, $bounds[0], $bounds[1], $entry);
    } elseif (($bounds = cfg_find_return_array($tokens)) !== null) {
        $block = "'tables' => [\n" . cfg_line_indent($code, $tokens[$bounds[1]][2]) . "        {$entry},\n"
            . cfg_line_indent($code, $tokens[$bounds[1]][2]) . '    ]';
        $new = cfg_insert_entry($code, $tokens, $bounds[0], $bounds[1], $block);
    } else {
        throw new ConfigEditException("Der blev ikke fundet hverken 'tables' eller et return-array i filen.");
    }

    // Kontrollér at resultatet er gyldig PHP og indeholder den nye linje.
    try {
        cfg_tokens($new, true);
    } catch (ParseError $e) {
        throw new ConfigEditException('Ændringen ville give en syntaksfejl i filen. Intet er gemt.');
    }
    $check = cfg_parse_tables($new);
    if (($check['entries'][$synonym] ?? null) !== $table) {
        throw new ConfigEditException('Ændringen kunne ikke kontrolleres. Intet er gemt.');
    }
    return $new;
}

/**
 * Tilføjer 'synonym' => 'tabel' i filen. Gemmer en sikkerhedskopi i $backupDir (som .php,
 * så den ikke kan læses som tekst i browseren) og skriver atomisk.
 */
function cfg_add_table_to_file(string $file, string $synonym, string $table, string $backupDir, string $label): void
{
    if (!is_file($file)) {
        throw new ConfigEditException('Filen findes ikke: ' . $file);
    }
    if (!is_writable($file) || !is_writable(dirname($file))) {
        throw new ConfigEditException('Der er ikke skriveadgang til ' . $file);
    }
    $code = file_get_contents($file);
    if ($code === false) {
        throw new ConfigEditException('Filen kunne ikke læses: ' . $file);
    }
    cfg_write_file($file, $code, cfg_add_table($code, $synonym, $table), $backupDir, $label);
}

/**
 * Skriver $new til $file, hvis filen stadig har indholdet $old. Gemmer først en sikkerhedskopi
 * af $old i $backupDir (som .php, så den ikke kan læses i browseren) og skriver atomisk.
 */
function cfg_write_file(string $file, string $old, string $new, string $backupDir, string $label): void
{
    if (!is_file($file)) {
        throw new ConfigEditException('Filen findes ikke: ' . $file);
    }
    if (!is_writable($file) || !is_writable(dirname($file))) {
        throw new ConfigEditException('Der er ikke skriveadgang til ' . $file);
    }
    if (@file_get_contents($file) !== $old) {
        throw new ConfigEditException('Filen er ændret i mellemtiden. Intet er gemt.');
    }
    $code = $old;

    if (!is_dir($backupDir) && !@mkdir($backupDir, 0750, true) && !is_dir($backupDir)) {
        throw new ConfigEditException('Mappen til sikkerhedskopier kunne ikke oprettes.');
    }
    $backup = rtrim($backupDir, '/\\') . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $label) . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.php';
    if (@file_put_contents($backup, $code) === false) {
        throw new ConfigEditException('Sikkerhedskopien kunne ikke gemmes. Intet er ændret.');
    }

    $tmp = dirname($file) . '/.config-' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, $new) === false) {
        @unlink($tmp);
        throw new ConfigEditException('Den nye fil kunne ikke skrives. Intet er ændret.');
    }
    $perms = @fileperms($file);
    if ($perms !== false) {
        @chmod($tmp, $perms & 0777);
    }
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new ConfigEditException('Filen kunne ikke erstattes. Intet er ændret.');
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
}
