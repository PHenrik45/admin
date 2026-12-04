<?php
declare(strict_types=1);

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* config.php returnerer et array (se config_eksempel.txt). */
$config = @include __DIR__ . '/config.php';
if (!is_array($config)) {
    $config = [];
}

/* Opret PDO-forbindelse ud fra $config['db']. Ved fejl: $pdo = null (fail closed). */
$pdo = null;
$db = $config['db'] ?? null;
if (is_array($db) && isset($db['host'], $db['user'], $db['database'])) {
    try {
        $dsn = sprintf(
            'mysql:host=%s;dbname=%s;charset=%s',
            $db['host'],
            $db['database'],
            $db['charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, (string)$db['user'], (string)($db['password'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (Throwable $e) {
        $pdo = null;
    }
}

/* Faktisk tabelnavn for IP-allowlisten slås op via synonymet 'IP'. */
$ipTableName = $config['tables']['IP'] ?? 'BudgetIP';

/*
 * Siden ligger nu i undermappen /admin, så oversigten laves over
 * forældremappen (fx /Web) i stedet for siden egen mappe.
 */
$adminFolder = basename(__DIR__);
$webRoot = dirname(__DIR__);

$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/index.php'));
$webUrl = rtrim(str_replace('\\', '/', dirname($scriptDir)), '/');
if ($webUrl === '') {
    $webUrl = '/';
}

$websites = [];
$entries = @scandir($webRoot);
if ($entries !== false) {
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        $fullPath = $webRoot . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($fullPath) && $entry !== 'vendor' && $entry !== $adminFolder) {
            $websites[] = $entry;
        }
    }
}
natcasesort($websites);
$websites = array_values($websites);

/*
 * IP allowlist: only IP addresses present in the table mapped as
 * $config['tables']['IP'] can access database/table information.
 * On any DB/check error, fail closed and keep website shortcuts visible only.
 */
$isAuthorized = false;
$visitorIp = $_SERVER['REMOTE_ADDR'] ?? '';

if ($pdo instanceof PDO && is_string($ipTableName) && $ipTableName !== '' && filter_var($visitorIp, FILTER_VALIDATE_IP)) {
    try {
        $ipTable = '`' . str_replace('`', '``', $ipTableName) . '`';
        $ipCheck = $pdo->prepare("SELECT 1 FROM {$ipTable} WHERE IP = :ip LIMIT 1");
        $ipCheck->execute([':ip' => $visitorIp]);
        $isAuthorized = (bool)$ipCheck->fetchColumn();
    } catch (Throwable $e) {
        $isAuthorized = false;
    }
}

$allTables = [];
if ($isAuthorized) {
    try {
        $tableQuery = $pdo->query(
            "SELECT TABLE_NAME
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_TYPE = 'BASE TABLE'
             ORDER BY TABLE_NAME"
        );
        $allTables = $tableQuery->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $isAuthorized = false;
        $allTables = [];
    }
}

$selectedTables = $_POST['tables'] ?? [];
if (!is_array($selectedTables)) {
    $selectedTables = [];
}
$selectedTables = array_values(array_unique(array_filter(
    $selectedTables,
    static fn($name): bool => is_string($name) && in_array($name, $allTables, true)
)));

$prefixToRemove = isset($_POST['prefix']) && is_string($_POST['prefix'])
    ? trim($_POST['prefix'])
    : 'tbl_';

$output = '';
$errorMessage = '';

if ($isAuthorized && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate'])) {
    if (!$selectedTables) {
        $errorMessage = 'Vælg mindst én tabel.';
    } else {
        $sections = [];

        foreach ($selectedTables as $tableName) {
            // The original name is used internally for DESCRIBE only.
            $safeIdentifier = '`' . str_replace('`', '``', $tableName) . '`';

            try {
                $statement = $pdo->query("DESCRIBE {$safeIdentifier}");
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

                $displayName = $tableName;
                if ($prefixToRemove !== '' && str_starts_with($displayName, $prefixToRemove)) {
                    $displayName = substr($displayName, strlen($prefixToRemove));
                }

                $lines = [];
                // Exact requested heading text. Do not expose the original table name.
                $lines[] = 'Table symbol: ' . $displayName;
                $lines[] = str_repeat('-', 100);

                if ($rows) {
                    $columns = ['Field', 'Type', 'Null', 'Key', 'Default', 'Extra'];
                    $widths = [];
                    foreach ($columns as $column) {
                        $widths[$column] = strlen($column);
                    }

                    foreach ($rows as $row) {
                        foreach ($columns as $column) {
                            $value = $row[$column] ?? 'NULL';
                            $value = $value === null ? 'NULL' : (string)$value;
                            $widths[$column] = max($widths[$column], strlen($value));
                        }
                    }

                    $header = [];
                    foreach ($columns as $column) {
                        $header[] = str_pad($column, $widths[$column]);
                    }
                    $lines[] = implode(' | ', $header);
                    $lines[] = implode('-+-', array_map(
                        static fn($column) => str_repeat('-', $widths[$column]),
                        $columns
                    ));

                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($columns as $column) {
                            $value = $row[$column] ?? 'NULL';
                            $value = $value === null ? 'NULL' : (string)$value;
                            $values[] = str_pad($value, $widths[$column]);
                        }
                        $lines[] = implode(' | ', $values);
                    }
                } else {
                    $lines[] = '(No columns returned.)';
                }

                $sections[] = implode("\n", $lines);
            } catch (Throwable $e) {
                // Do not reveal the underlying table name in generated text.
                $displayName = $tableName;
                if ($prefixToRemove !== '' && str_starts_with($displayName, $prefixToRemove)) {
                    $displayName = substr($displayName, strlen($prefixToRemove));
                }
                $sections[] = 'Table symbol: ' . $displayName . "\nERROR: Could not describe this table.";
            }
        }

        $output = implode("\n\n\n", $sections);
    }
}
?>
<!doctype html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Maybe – Weboversigt</title>
    <style>
        :root { color-scheme: light; --bg:#f4f6f8; --card:#fff; --text:#17202a; --muted:#667085; --line:#d9e0e7; --accent:#2457c5; }
        * { box-sizing: border-box; }
        body { margin:0; padding:24px; background:var(--bg); color:var(--text); font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; }
        main { max-width:1100px; margin:0 auto; }
        h1 { margin:0 0 6px; font-size:28px; }
        h2 { margin:0 0 14px; font-size:20px; }
        .intro { margin:0 0 22px; color:var(--muted); }
        .card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:20px; margin:0 0 20px; }
        .sites { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:10px; }
        .site { display:block; padding:12px 14px; border:1px solid var(--line); border-radius:9px; color:var(--accent); text-decoration:none; overflow-wrap:anywhere; }
        .site:hover { background:#f2f6ff; border-color:#a9bce9; }
        .muted { color:var(--muted); font-size:13px; }
        .table-list { display:grid; grid-template-columns:repeat(auto-fill,minmax(220px,1fr)); gap:8px 14px; max-height:380px; overflow:auto; padding:2px; }
        .table-option { display:flex; align-items:center; gap:9px; padding:7px 8px; border-radius:7px; overflow-wrap:anywhere; }
        .table-option:hover { background:#f5f7fa; }
        input[type="text"] { width:100%; max-width:420px; padding:10px 12px; border:1px solid var(--line); border-radius:8px; font:inherit; }
        input[type="checkbox"] { width:17px; height:17px; flex:0 0 auto; }
        button { border:0; border-radius:8px; padding:10px 16px; background:var(--accent); color:#fff; font:inherit; font-weight:600; cursor:pointer; }
        button.secondary { background:#e9edf3; color:var(--text); }
        .actions { display:flex; flex-wrap:wrap; gap:9px; margin:14px 0; }
        textarea { width:100%; min-height:360px; padding:14px; border:1px solid var(--line); border-radius:8px; background:#101820; color:#e7edf5; font:13px/1.5 ui-monospace,SFMono-Regular,Consolas,monospace; white-space:pre; }
        .error { padding:10px 12px; margin:12px 0; background:#fff1f0; border:1px solid #ffc9c4; border-radius:8px; color:#9d241b; }
        @media (max-width:600px) { body { padding:14px; } .card { padding:15px; } h1 { font-size:23px; } }
    </style>
</head>
<body>
<main>
    <h1>Maybe – Weboversigt</h1>
    <p class="intro">Genveje til websites og udtræk af MySQL-tabelstrukturer.</p>

    <section class="card">
        <h2>Websites</h2>
        <?php if ($websites): ?>
            <div class="sites">
                <?php foreach ($websites as $website): ?>
                    <?php $url = rtrim($webUrl, '/') . '/' . rawurlencode($website) . '/'; ?>
                    <a class="site" href="<?= h($url) ?>" target="_blank" rel="noopener">
                        <strong><?= h($website) ?></strong><br>
                        <span class="muted"><?= h($url) ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted">Der blev ikke fundet nogen undermapper.</p>
        <?php endif; ?>
    </section>

    <?php if ($isAuthorized): ?>
    <form method="post" class="card">
        <h2>MySQL – vælg tabeller</h2>
        <p class="muted">Vælg de tabeller, som Claude skal arbejde med.</p>

        <div class="actions">
            <button type="button" class="secondary" id="selectAll">Vælg alle</button>
            <button type="button" class="secondary" id="selectNone">Fravælg alle</button>
            <span class="muted" id="selectedCount"><?= count($selectedTables) ?> valgt</span>
        </div>

        <div class="table-list">
            <?php foreach ($allTables as $table): ?>
                <label class="table-option">
                    <input type="checkbox" name="tables[]" value="<?= h((string)$table) ?>"
                        <?= in_array($table, $selectedTables, true) ? 'checked' : '' ?>>
                    <span><?= h((string)$table) ?></span>
                </label>
            <?php endforeach; ?>
        </div>

        <p style="margin:20px 0 6px"><label for="prefix"><strong>Tekst der skal fjernes fra starten af tabelnavnet</strong></label></p>
        <input type="text" id="prefix" name="prefix" value="<?= h($prefixToRemove) ?>" placeholder="Fx tbl_">
        <p class="muted">Eksempel: tbl_budget_items bliver vist som budget_items. Det oprindelige tabelnavn bruges kun internt til SQL-forespørgslen.</p>

        <div class="actions">
            <button type="submit" name="generate" value="1">Vis tabelstrukturer</button>
        </div>

        <?php if ($errorMessage !== ''): ?>
            <div class="error"><?= h($errorMessage) ?></div>
        <?php endif; ?>

        <?php if ($output !== ''): ?>
            <h2 style="margin-top:24px">Resultat – ren tekst</h2>
            <div class="actions">
                <button type="button" id="copyOutput">Kopiér til Claude</button>
            </div>
            <textarea id="result" readonly spellcheck="false"><?= h($output) ?></textarea>
            <p class="muted">Kopier hele teksten og indsæt den i Claude.</p>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</main>
<script>
    const checkboxes = () => Array.from(document.querySelectorAll('input[name="tables[]"]'));
    const updateCount = () => {
        const count = checkboxes().filter(cb => cb.checked).length;
        const el = document.getElementById('selectedCount');
        if (el) el.textContent = count + ' valgt';
    };

    document.getElementById('selectAll')?.addEventListener('click', () => {
        checkboxes().forEach(cb => cb.checked = true);
        updateCount();
    });
    document.getElementById('selectNone')?.addEventListener('click', () => {
        checkboxes().forEach(cb => cb.checked = false);
        updateCount();
    });
    checkboxes().forEach(cb => cb.addEventListener('change', updateCount));

    document.getElementById('copyOutput')?.addEventListener('click', async () => {
        const result = document.getElementById('result');
        try {
            await navigator.clipboard.writeText(result.value);
            document.getElementById('copyOutput').textContent = 'Kopieret!';
        } catch (e) {
            result.focus();
            result.select();
            document.execCommand('copy');
            document.getElementById('copyOutput').textContent = 'Kopieret!';
        }
    });
</script>
</body>
</html>
