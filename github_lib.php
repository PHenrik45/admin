<?php
declare(strict_types=1);

/*
 * Opretter et GitHub-repository ud fra en skabelon, sætter FTP-secrets og
 * retter server-dir i deploy-workflowet til det nye projekts mappe.
 *
 * Kræver $config['github'] og $config['ftp'] i config.php (se config_eksempel.txt).
 */

final class GithubException extends RuntimeException
{
}

/** Er GitHub-integrationen sat op i config.php? */
function github_is_configured(array $config): bool
{
    $gh = $config['github'] ?? null;
    return is_array($gh)
        && trim((string)($gh['token'] ?? '')) !== ''
        && trim((string)($gh['owner'] ?? '')) !== ''
        && trim((string)($gh['template'] ?? '')) !== '';
}

/** Udfylder standardværdier. */
function github_settings(array $config): array
{
    $gh = (array)($config['github'] ?? []);
    return [
        'token'       => trim((string)($gh['token'] ?? '')),
        'owner'       => trim((string)($gh['owner'] ?? '')),
        'template'    => trim((string)($gh['template'] ?? '')),
        'environment' => trim((string)($gh['environment'] ?? 'Maybe')),
        'workflow'    => trim((string)($gh['workflow'] ?? '.github/workflows/deploy.yml'), '/'),
        'server_dir'  => (string)($gh['server_dir'] ?? 'public_html/Web/{navn}/'),
        'api'         => rtrim((string)($gh['api'] ?? 'https://api.github.com'), '/'),
    ];
}

/**
 * Kalder GitHub's REST API. Returnerer [statuskode, json-svar].
 * Kaster GithubException ved netværksfejl.
 */
function github_request(array $s, string $method, string $path, ?array $body = null): array
{
    $ch = curl_init($s['api'] . $path);
    $headers = [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $s['token'],
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: maybe-admin',
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        // Et tomt PHP-array skal sendes som JSON-objektet {} – GitHub afviser [].
        $json = $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new GithubException('Kunne ikke kontakte GitHub: ' . $error);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = json_decode((string)$response, true);
    return [$status, is_array($data) ? $data : []];
}

/** Som github_request, men kaster en fejl med GitHub's besked hvis status ikke er forventet. */
function github_expect(array $s, string $step, string $method, string $path, ?array $body, array $okStatus): array
{
    [$status, $data] = github_request($s, $method, $path, $body);
    if (!in_array($status, $okStatus, true)) {
        $message = (string)($data['message'] ?? 'ukendt fejl');
        $hint = match ($status) {
            401     => ' (tokenet er ugyldigt eller udløbet)',
            403     => ' (tokenet mangler rettigheder)',
            404     => ' (findes ikke, eller tokenet har ikke adgang)',
            422     => ' (GitHub afviste data)',
            default => '',
        };
        throw new GithubException("{$step}: HTTP {$status} – {$message}{$hint}");
    }
    return $data;
}

function github_repo_path(string $owner, string $repo): string
{
    return '/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo);
}

function github_contents_path(string $owner, string $repo, string $file): string
{
    return github_repo_path($owner, $repo) . '/contents/'
        . implode('/', array_map('rawurlencode', explode('/', $file)));
}

/** Findes repository'et allerede? */
function github_repo_exists(array $s, string $name): bool
{
    [$status, $data] = github_request($s, 'GET', github_repo_path($s['owner'], $name));
    if ($status === 200) {
        return true;
    }
    if ($status === 404) {
        return false;
    }
    throw new GithubException('Tjek af repository: HTTP ' . $status . ' – ' . ($data['message'] ?? 'ukendt fejl'));
}

/** Krypterer en secret med repository'ets offentlige nøgle (libsodium sealed box). */
function github_encrypt_secret(string $publicKeyBase64, string $value): string
{
    if (!function_exists('sodium_crypto_box_seal')) {
        throw new GithubException('PHP-udvidelsen sodium mangler på serveren, så secrets kan ikke krypteres.');
    }
    $key = base64_decode($publicKeyBase64, true);
    if ($key === false) {
        throw new GithubException('Ugyldig offentlig nøgle fra GitHub.');
    }
    return base64_encode(sodium_crypto_box_seal($value, $key));
}

/**
 * Retter "server-dir:" i workflowet. Returnerer null hvis linjen ikke findes.
 */
function github_set_server_dir(string $yaml, string $serverDir): ?string
{
    $count = 0;
    $result = preg_replace(
        '/^([ \t]*server-dir:[ \t]*).*$/m',
        '${1}' . str_replace(['\\', '$'], ['\\\\', '\\$'], $serverDir),
        $yaml,
        -1,
        $count
    );
    return $count > 0 ? $result : null;
}

/** Fjerner "environment: ..." fra jobbet (bruges hvis miljøet ikke kan oprettes). */
function github_remove_environment(string $yaml): string
{
    return (string)preg_replace('/^[ \t]*environment:[^\n]*\n/m', '', $yaml);
}

/**
 * Opretter repository'et og sætter det op. Returnerer en liste af udførte trin.
 * Ved fejl kastes GithubException; beskeden fortæller hvilket trin der fejlede.
 */
function github_create_project_repo(array $config, string $name, string $description, bool $private): array
{
    $s = github_settings($config);
    $ftp = (array)($config['ftp'] ?? []);
    $secrets = [
        'FTP_SERVER'   => (string)($ftp['server'] ?? ''),
        'FTP_USERNAME' => (string)($ftp['username'] ?? ''),
        'FTP_PASSWORD' => (string)($ftp['password'] ?? ''),
        'FTP_PORT'     => (string)($ftp['port'] ?? '21'),
    ];
    foreach ($secrets as $key => $value) {
        if (trim($value) === '') {
            throw new GithubException("FTP-oplysningen for {$key} mangler under 'ftp' i config.php.");
        }
    }

    $repoPath = github_repo_path($s['owner'], $name);
    $steps = [];

    // 1. Opret fra skabelon.
    $created = github_expect($s, 'Opret repository fra skabelon', 'POST',
        github_repo_path($s['owner'], $s['template']) . '/generate',
        [
            'owner'                => $s['owner'],
            'name'                 => $name,
            'description'          => $description,
            'private'              => $private,
            'include_all_branches' => false,
        ],
        [201]
    );
    $repoUrl = (string)($created['html_url'] ?? "https://github.com/{$s['owner']}/{$name}");
    $steps[] = 'Repository oprettet: ' . $repoUrl . ($private ? ' (privat)' : ' (offentligt)');

    // 2. Vent på at skabelonens filer er kopieret (GitHub gør det asynkront).
    $workflowPath = github_contents_path($s['owner'], $name, $s['workflow']);
    $file = null;
    for ($i = 0; $i < 15; $i++) {
        [$status, $data] = github_request($s, 'GET', $workflowPath);
        if ($status === 200 && isset($data['content'], $data['sha'])) {
            $file = $data;
            break;
        }
        sleep(2);
    }
    if ($file === null) {
        throw new GithubException("Workflowfilen {$s['workflow']} blev ikke fundet i det nye repository.");
    }

    // 3. Miljø (environment). Er det ikke tilgængeligt (fx privat repo på gratis plan),
    //    bruges repository-secrets og environment-linjen fjernes fra workflowet.
    $useEnvironment = false;
    $envReason = '';
    if ($s['environment'] !== '') {
        [$status, $data] = github_request($s, 'PUT', $repoPath . '/environments/' . rawurlencode($s['environment']), []);
        $useEnvironment = $status === 200;
        $envReason = " (HTTP {$status}: " . ($data['message'] ?? 'ukendt fejl') . ')';
    }
    $steps[] = $useEnvironment
        ? "Miljøet {$s['environment']} er oprettet"
        : 'Miljø blev ikke oprettet' . $envReason . ' – secrets lægges på repository-niveau';

    // 4. Secrets (krypteret med repository'ets offentlige nøgle).
    $keyPath = $useEnvironment
        ? $repoPath . '/environments/' . rawurlencode($s['environment']) . '/secrets'
        : $repoPath . '/actions/secrets';
    $publicKey = github_expect($s, 'Hent nøgle til secrets', 'GET', $keyPath . '/public-key', null, [200]);
    foreach ($secrets as $secretName => $value) {
        github_expect($s, "Gem secret {$secretName}", 'PUT', $keyPath . '/' . $secretName, [
            'encrypted_value' => github_encrypt_secret((string)$publicKey['key'], $value),
            'key_id'          => (string)$publicKey['key_id'],
        ], [201, 204]);
    }
    $steps[] = 'FTP-secrets er gemt (' . implode(', ', array_keys($secrets)) . ')';

    // 5. Ret server-dir i workflowet. Dette commit starter det første deploy.
    $yaml = base64_decode(str_replace(["\n", "\r"], '', (string)$file['content']), true);
    if ($yaml === false) {
        throw new GithubException('Workflowfilen kunne ikke læses.');
    }
    $serverDir = str_replace('{navn}', $name, $s['server_dir']);
    $newYaml = github_set_server_dir($yaml, $serverDir);
    if ($newYaml === null) {
        throw new GithubException("Linjen 'server-dir:' blev ikke fundet i {$s['workflow']}.");
    }
    if (!$useEnvironment) {
        $newYaml = github_remove_environment($newYaml);
    }
    github_expect($s, 'Ret workflowfilen', 'PUT', $workflowPath, [
        'message' => "Deploy til {$serverDir}",
        'content' => base64_encode($newYaml),
        'sha'     => (string)$file['sha'],
    ], [200, 201]);
    $steps[] = "server-dir i {$s['workflow']} er sat til {$serverDir}";

    return ['url' => $repoUrl, 'steps' => $steps];
}

/**
 * Sletter repository'et owner/<navn> permanent. Skabelon-repo'et kan aldrig slettes.
 * Kaster GithubException ved fejl (også hvis repo'et ikke findes).
 */
function github_delete_repo(array $config, string $name): void
{
    $s = github_settings($config);
    if (strcasecmp($name, $s['template']) === 0) {
        throw new GithubException('Skabelon-repository\'et kan ikke slettes.');
    }
    github_expect($s, 'Slet repository', 'DELETE', github_repo_path($s['owner'], $name), null, [204]);
}
