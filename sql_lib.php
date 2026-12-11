<?php
declare(strict_types=1);

/*
 * SQL-værktøjer pr. projekt:
 *  - omskriv Claudes tabelprefix til produktionsprefix og del SQL op i sætninger
 *  - plan for fuld kopi af produktionstabeller til testtabeller
 *  - udførelse af en liste sætninger
 */

/** Gyldigt tabelprefix: bogstaver, tal og _ (tomt er tilladt). */
function sql_valid_prefix(string $prefix): bool
{
    return $prefix === '' || (bool)preg_match('/^[A-Za-z0-9_]{1,64}$/', $prefix);
}

function sql_quote_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function sql_is_word_char(string $c): bool
{
    return ctype_alnum($c) || $c === '_' || $c === '$';
}

/**
 * Gennemløber SQL'en. Navne (med eller uden backticks) der starter med $from
 * omdøbes til $to + resten. Tekst i '...', "..." og kommentarer røres ikke.
 * Deler samtidig op i sætninger ved ; uden for tekst og kommentarer.
 *
 * Returnerer ['statements' => string[], 'tables' => string[] (omdøbte navne)].
 */
function sql_process(string $sql, string $from = '', string $to = ''): array
{
    $len = strlen($sql);
    $i = 0;
    $stmt = '';
    $hasCode = false;
    $statements = [];
    $tables = [];

    $emit = static function (string $s, bool $code) use (&$stmt, &$hasCode): void {
        $stmt .= $s;
        if ($code) {
            $hasCode = true;
        }
    };
    $flush = static function () use (&$stmt, &$hasCode, &$statements): void {
        if ($hasCode) {
            $statements[] = trim($stmt);
        }
        $stmt = '';
        $hasCode = false;
    };
    $rename = static function (string $name) use ($from, $to, &$tables): string {
        $n = strlen($from);
        if ($from !== '' && strlen($name) > $n && strncasecmp($name, $from, $n) === 0) {
            $new = $to . substr($name, $n);
            $tables[$new] = true;
            return $new;
        }
        return $name;
    };

    while ($i < $len) {
        $c = $sql[$i];

        // Kommentarer: # ..., -- ... (kræver mellemrum efter --), /* ... */
        if ($c === '#' || ($c === '-' && ($sql[$i + 1] ?? '') === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2])))) {
            $end = strpos($sql, "\n", $i);
            $end = $end === false ? $len : $end;
            $emit(substr($sql, $i, $end - $i), false);
            $i = $end;
            continue;
        }
        if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $end = $end === false ? $len : $end + 2;
            // /*! ... */ er MySQL-kode, ikke en kommentar.
            $emit(substr($sql, $i, $end - $i), ($sql[$i + 2] ?? '') === '!');
            $i = $end;
            continue;
        }

        // Tekst i '...' eller "..." kopieres uændret.
        if ($c === "'" || $c === '"') {
            $j = $i + 1;
            while ($j < $len) {
                if ($sql[$j] === '\\') {
                    $j += 2;
                    continue;
                }
                if ($sql[$j] === $c) {
                    if (($sql[$j + 1] ?? '') === $c) {
                        $j += 2;
                        continue;
                    }
                    $j++;
                    break;
                }
                $j++;
            }
            $j = min($j, $len);
            $emit(substr($sql, $i, $j - $i), true);
            $i = $j;
            continue;
        }

        // `navn`
        if ($c === '`') {
            $j = $i + 1;
            $name = '';
            while ($j < $len) {
                if ($sql[$j] === '`') {
                    if (($sql[$j + 1] ?? '') === '`') {
                        $name .= '`';
                        $j += 2;
                        continue;
                    }
                    break;
                }
                $name .= $sql[$j];
                $j++;
            }
            $emit(sql_quote_ident($rename($name)), true);
            $i = $j + 1;
            continue;
        }

        // Ord uden backticks
        if (sql_is_word_char($c)) {
            $j = $i;
            while ($j < $len && sql_is_word_char($sql[$j])) {
                $j++;
            }
            $emit($rename(substr($sql, $i, $j - $i)), true);
            $i = $j;
            continue;
        }

        if ($c === ';') {
            $flush();
            $i++;
            continue;
        }

        $emit($c, !ctype_space($c));
        $i++;
    }
    $flush();

    $tableList = array_keys($tables);
    natcasesort($tableList);
    return ['statements' => $statements, 'tables' => array_values($tableList)];
}

/** Alle almindelige tabeller i den aktuelle database. */
function sql_base_tables(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY TABLE_NAME"
    );
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Plan for fuld kopi af produktionstabeller til testtabeller.
 * Returnerer ['error' => string, 'pairs' => [[prod, test, findesTest]], 'skipped' => string[], 'statements' => string[]].
 */
function sql_copy_plan(array $allTables, string $prodPrefix, string $testPrefix): array
{
    $plan = ['error' => '', 'pairs' => [], 'skipped' => [], 'statements' => []];
    if ($prodPrefix === '' || $testPrefix === '') {
        $plan['error'] = 'Både produktions- og testprefix skal være udfyldt.';
        return $plan;
    }
    if ($prodPrefix === $testPrefix) {
        $plan['error'] = 'Produktions- og testprefix må ikke være ens.';
        return $plan;
    }

    // Er testprefixet en forlængelse af produktionsprefixet (fx hnp_ og hnp_test_),
    // starter testtabellerne også med produktionsprefixet og skal sorteres fra.
    $testInsideProd = strlen($testPrefix) > strlen($prodPrefix) && str_starts_with($testPrefix, $prodPrefix);

    $prodTables = array_values(array_filter(
        $allTables,
        static fn(string $t): bool => str_starts_with($t, $prodPrefix)
            && strlen($t) > strlen($prodPrefix)
            && !($testInsideProd && str_starts_with($t, $testPrefix))
    ));
    $existing = array_flip($allTables);
    $prodSet = array_flip($prodTables);

    foreach ($prodTables as $prod) {
        $test = $testPrefix . substr($prod, strlen($prodPrefix));
        if (isset($prodSet[$test])) {
            // Ville overskrive en produktionstabel.
            $plan['skipped'][] = "{$prod} (testnavnet {$test} er selv en produktionstabel)";
            continue;
        }
        if (strlen($test) > 64) {
            $plan['skipped'][] = "{$prod} (testnavnet {$test} er længere end 64 tegn)";
            continue;
        }
        $plan['pairs'][] = [$prod, $test, isset($existing[$test])];
    }

    if ($plan['pairs']) {
        $plan['statements'][] = 'SET FOREIGN_KEY_CHECKS = 0';
        foreach ($plan['pairs'] as [$prod, $test]) {
            $p = sql_quote_ident($prod);
            $t = sql_quote_ident($test);
            $plan['statements'][] = "DROP TABLE IF EXISTS {$t}";
            $plan['statements'][] = "CREATE TABLE {$t} LIKE {$p}";
            $plan['statements'][] = "INSERT INTO {$t} SELECT * FROM {$p}";
        }
        $plan['statements'][] = 'SET FOREIGN_KEY_CHECKS = 1';
    }
    return $plan;
}

/** Fingeraftryk af en liste sætninger, så det udførte er præcis det, der blev vist. */
function sql_fingerprint(array $statements): string
{
    return hash('sha256', implode("\n;\n", $statements));
}

/**
 * Udfører sætningerne i rækkefølge og stopper ved første fejl.
 * Returnerer ['done' => int, 'error' => null|string].
 */
function sql_execute(PDO $pdo, array $statements): array
{
    $done = 0;
    foreach ($statements as $index => $statement) {
        try {
            if (preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH)\b/i', $statement)) {
                $result = $pdo->query($statement);
                $result->fetchAll();
                $result->closeCursor();
            } else {
                $pdo->exec($statement);
            }
            $done++;
        } catch (Throwable $e) {
            $short = strlen($statement) > 300 ? substr($statement, 0, 300) . ' …' : $statement;
            return [
                'done'  => $done,
                'error' => 'Sætning ' . ($index + 1) . " fejlede: {$e->getMessage()}\n{$short}",
            ];
        }
    }
    return ['done' => $done, 'error' => null];
}
