<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$base = rtrim((string)($argv[1] ?? ''), '/');
if (!filter_var($base,FILTER_VALIDATE_URL) || parse_url($base,PHP_URL_SCHEME) !== 'https') {
    fwrite(STDERR,"Supply the public HTTPS base URL of your PHP application.\n"); exit(1);
}
function deployment_probe(string $url, bool $post = false): array {
    $curl = curl_init($url);
    curl_setopt_array($curl,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>20,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Accept: application/json'],
    ]);
    if ($post) curl_setopt($curl,CURLOPT_POST,true);
    $body = curl_exec($curl);
    $code = (int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
    curl_close($curl);
    return [$code,is_string($body) ? json_decode($body,true) : null];
}
try {
    [$status,$health] = deployment_probe($base . '/health.php');
    if ($status !== 200 || ($health['runtime'] ?? '') !== 'php'
        || ($health['database'] ?? false) !== true) {
        throw new RuntimeException('The public PHP/MySQL health check did not pass.');
    }
    [$status,$hook] = deployment_probe($base . '/paymongo-webhook.php',true);
    if (!in_array($status,[400,503],true) || !is_array($hook) || ($hook['ok'] ?? null) !== false) {
        throw new RuntimeException('The webhook did not reject an unsigned server-to-server request as expected.');
    }
    $cardConfigured = $status === 400;
    foreach (['config.local.php','database/schema.sql','storage/private/'] as $path) {
        [$status] = deployment_probe($base . '/' . $path);
        if (!in_array($status,[403,404],true)) {
            throw new RuntimeException('A private application path is not blocked: ' . $path);
        }
    }
    echo "Public HTTPS PHP/MySQL health, webhook reachability and private-path checks passed.\n";
    echo $cardConfigured ? "Webhook secret is configured; a signed provider sandbox payment still needs verification.\n"
        : "Webhook route is reachable; card activation still needs provider configuration.\n";
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage() . "\n"); exit(1);
}
