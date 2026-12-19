<?php
declare(strict_types=1);

/*
 * Black-box API integration checks for a disposable TiDB Cloud database.
 * Required: PHP >= 8.2, Composer dependencies, ext-pdo_mysql, ext-curl,
 * ext-mbstring, ext-mongodb, and TEST_DB_* environment variables.
 * This script refuses databases whose name does not end in "_test" and
 * refuses to start unless RUN_TIDB_INTEGRATION_TESTS=YES.
 */

function failTest(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function checkTest(bool $condition, string $message): void
{
    if (!$condition) failTest($message);
    echo "PASS: {$message}\n";
}

function requireTestEnvironment(string $key): string
{
    $value = getenv($key);
    if (!is_string($value) || $value === '') failTest("Set {$key} for the disposable TiDB test database.");
    return $value;
}

function httpTestRequest(string $baseUrl, string $cookieFile, string $method, string $path, array|string|null $body = null, array $headers = []): array
{
    $curl = curl_init($baseUrl . $path);
    if ($curl === false) failTest('Could not initialize the local HTTP test client.');

    $requestHeaders = ['Accept: application/json', ...$headers];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if (is_array($body)) {
        // Curl encodes form arrays as multipart/form-data, matching the browser publish form.
        $options[CURLOPT_POSTFIELDS] = $body;
    } elseif (is_string($body)) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if ($responseBody === false) failTest('Local API request failed: ' . $curlError);

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) failTest("API {$method} {$path} returned non-JSON content (HTTP {$status}).");
    return [$status, $decoded];
}

function assertHttpSuccess(array $response, string $message, array $expectedStatuses = [200]): array
{
    [$status, $body] = $response;
    if (!in_array($status, $expectedStatuses, true)) {
        failTest($message . " (HTTP {$status}; API returned: " . (string)($body['error'] ?? 'unknown error') . ')');
    }
    echo "PASS: {$message}\n";
    return $body;
}

if (PHP_VERSION_ID < 80200) failTest('Use PHP 8.2 or newer; composer.json requires ^8.2.');
foreach (['pdo_mysql', 'curl', 'mbstring', 'mongodb'] as $extension) {
    if (!extension_loaded($extension)) failTest("Required PHP extension is missing: {$extension}.");
}
if (!is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
    failTest('Composer dependencies are missing; run composer install with PHP 8.2 or newer first.');
}
if (getenv('RUN_TIDB_INTEGRATION_TESTS') !== 'YES') {
    failTest('Set RUN_TIDB_INTEGRATION_TESTS=YES to explicitly enable disposable-database writes.');
}

$dbHost = requireTestEnvironment('TEST_DB_HOST');
$dbPort = requireTestEnvironment('TEST_DB_PORT');
$dbName = requireTestEnvironment('TEST_DB_NAME');
$dbUser = requireTestEnvironment('TEST_DB_USER');
$dbPassword = requireTestEnvironment('TEST_DB_PASSWORD');
if (!preg_match('/^[A-Za-z0-9_]+_test$/iD', $dbName)) {
    failTest('TEST_DB_NAME must end with _test; refusing to run against a non-disposable database.');
}
$caPath = getenv('TEST_DB_CA') ?: dirname(__DIR__) . '/ca.pem';
if (!is_file($caPath)) failTest('TiDB CA certificate was not found at TEST_DB_CA or the project root.');
if (!defined('PDO::MYSQL_ATTR_SSL_CA') || !defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
    failTest('pdo_mysql with CA and server-certificate verification support is required.');
}

$database = new PDO(
    "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
    $dbUser,
    $dbPassword,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_SSL_CA => $caPath,
        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
    ]
);
checkTest((string)$database->query('SELECT DATABASE()')->fetchColumn() === $dbName, 'PDO connects with verified TLS to the named test database');

$requiredTables = ['users', 'categories', 'annonce', 'CopieAnnonce', 'annonce_images'];
foreach ($requiredTables as $table) {
    $stmt = $database->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    if ((int)$stmt->fetchColumn() !== 1) failTest("Test schema is missing table {$table}; initialize the disposable database first.");
}
foreach (['users', 'annonce', 'CopieAnnonce'] as $table) {
    if ((int)$database->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() !== 0) {
        failTest("The disposable database must start empty; {$table} contains rows.");
    }
}
$categoryRows = $database->query('SELECT slug FROM categories')->fetchAll(PDO::FETCH_COLUMN);
$categorySlugs = array_fill_keys($categoryRows, true);
foreach (['velo', 'informatique-pc', 'vehicules'] as $slug) {
    if (!isset($categorySlugs[$slug])) failTest("Test schema is missing category {$slug}.");
}

$secret = bin2hex(random_bytes(32));
$cronSecret = bin2hex(random_bytes(32));
$cookieFile = tempnam(sys_get_temp_dir(), 'qa-tidb-cookie-');
$serverLog = tempnam(sys_get_temp_dir(), 'qa-tidb-server-');
if ($cookieFile === false || $serverLog === false) failTest('Could not create temporary test files.');
$socket = stream_socket_server('tcp://127.0.0.1:0', $socketError, $socketMessage);
if ($socket === false) failTest('Could not reserve a local test port.');
$socketName = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr((string)$socketName, strrpos((string)$socketName, ':') + 1);
$baseUrl = "http://127.0.0.1:{$port}";

$serverEnvironment = array_merge(getenv(), [
    'DB_HOST' => $dbHost,
    'DB_PORT' => $dbPort,
    'DB_NAME' => $dbName,
    'DB_USER' => $dbUser,
    'DB_PASSWORD' => $dbPassword,
    'AUTH_SECRET' => $secret,
    'CRON_SECRET' => $cronSecret,
    'MONGODB_URI' => '',
    'MONGODB_DB' => '',
]);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", 'dev-router.php'],
    [0 => ['file', 'NUL', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
    $serverPipes,
    dirname(__DIR__),
    $serverEnvironment
);
if (!is_resource($server)) failTest('Could not start the local PHP API server.');

$testEmail = 'qa_tidb_' . bin2hex(random_bytes(6)) . '@example.invalid';
$testPassword = bin2hex(random_bytes(12));
$testUserId = null;
$titlePrefix = 'qa_tidb_' . bin2hex(random_bytes(5)) . '_';
$listingIds = [];
$cleaned = false;

$cleanup = static function () use (&$database, &$dbName, &$testEmail, &$testUserId, &$titlePrefix, &$listingIds, &$cleaned): void {
    if ($cleaned) return;
    try {
        if ($testUserId !== null) {
            $stmt = $database->prepare('SELECT id FROM annonce WHERE user_id = ? AND title LIKE ?');
            $stmt->execute([$testUserId, $titlePrefix . '%']);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            foreach (array_unique(array_merge($listingIds, $ids)) as $id) {
                $database->prepare('DELETE FROM CopieAnnonce WHERE original_annonce_id = ?')->execute([$id]);
                $database->prepare('DELETE FROM annonce WHERE id = ? AND user_id = ?')->execute([$id, $testUserId]);
            }
            $database->prepare('DELETE FROM users WHERE id = ? AND email = ?')->execute([$testUserId, $testEmail]);
        }
        $cleaned = true;
    } catch (Throwable $error) {
        fwrite(STDERR, "CLEANUP ERROR: test-only rows may remain in {$dbName}: " . $error->getMessage() . "\n");
    }
};
register_shutdown_function(static function () use (&$cleanup, &$server, &$cookieFile, &$serverLog): void {
    $cleanup();
    if (isset($server) && is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (isset($cookieFile) && is_string($cookieFile)) @unlink($cookieFile);
    if (isset($serverLog) && is_string($serverLog)) @unlink($serverLog);
});

try {
    $deadline = microtime(true) + 12;
    do {
        $health = curl_init($baseUrl . '/api/health');
        curl_setopt_array($health, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 1, CURLOPT_TIMEOUT => 2]);
        $healthBody = curl_exec($health);
        $healthStatus = (int)curl_getinfo($health, CURLINFO_RESPONSE_CODE);
        curl_close($health);
        if ($healthStatus === 200 && is_string($healthBody)) break;
        usleep(200000);
    } while (microtime(true) < $deadline);
    checkTest($healthStatus === 200, 'local PHP API server starts and reaches TiDB');

    $register = httpTestRequest($baseUrl, $cookieFile, 'POST', '/api/auth/register', json_encode([
        'name' => 'TiDB Integration Test',
        'email' => $testEmail,
        'phone' => '06' . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'password' => $testPassword,
    ], JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
    $registered = assertHttpSuccess($register, 'registers a test user', [201]);
    $testUserId = (int)$registered['user']['id'];
    checkTest($testUserId > 0, 'registration returns the new user ID');

    $me = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/auth/me'), 'authenticates the registered user')['user'] ?? null;
    checkTest((int)($me['id'] ?? 0) === $testUserId, 'returns the authenticated user identity');
    $wrongPassword = httpTestRequest($baseUrl, $cookieFile, 'POST', '/api/auth/login', json_encode([
        'email' => $testEmail,
        'password' => 'incorrect-password',
    ], JSON_THROW_ON_ERROR), ['Content-Type: application/json']);
    checkTest($wrongPassword[0] === 401, 'rejects an incorrect password');

    $database->prepare("UPDATE users SET role='admin' WHERE id=? AND email=?")->execute([$testUserId, $testEmail]);
    $login = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'POST', '/api/auth/login', json_encode([
        'email' => $testEmail,
        'password' => $testPassword,
    ], JSON_THROW_ON_ERROR), ['Content-Type: application/json']), 'logs in with the test account');
    $csrf = (string)($login['csrf'] ?? '');
    checkTest($csrf !== '' && ($login['user']['role'] ?? '') === 'admin', 'refreshes admin role and CSRF token after login');

    $categories = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/categories'), 'loads TiDB categories')['categories'] ?? [];
    $categoryBySlug = [];
    foreach ($categories as $category) $categoryBySlug[$category['slug']] = $category['name'];
    checkTest(($categoryBySlug['velo'] ?? '') === 'Vélo', 'category API returns the expected VTT category');

    $createListing = static function (string $suffix, string $slug, string $city, string $price, string $type = 'sale') use ($baseUrl, $cookieFile, $csrf, $titlePrefix, &$listingIds): int {
        $title = $titlePrefix . $suffix;
        $response = httpTestRequest($baseUrl, $cookieFile, 'POST', '/api/listings', [
            'type' => $type,
            'title' => $title,
            'description' => "Disposable TiDB integration test {$suffix}",
            'category' => $slug,
            'price' => $price,
            'city' => $city,
            'condition' => 'Bon état',
        ], ['X-CSRF-Token: ' . $csrf]);
        $body = assertHttpSuccess($response, "creates test announcement {$suffix}", [201]);
        $listing = $body['listing'] ?? [];
        $id = (int)($listing['id'] ?? 0);
        if ($id <= 0 || ($listing['status'] ?? '') !== 'pending') failTest("New announcement {$suffix} was not returned as pending.");
        $listingIds[] = $id;
        return $id;
    };

    $vttId = $createListing('vtt', 'velo', 'Tanger', '10.00');
    $pcId = $createListing('pc', 'informatique-pc', 'Rabat', '0.01');
    $rejectId = $createListing('reject', 'vehicules', 'Casablanca', '30.00');
    $audiId = $createListing('audi_a4_diesel_2027', 'vehicules', 'Rabat', '20.00');

    foreach ($listingIds as $id) {
        $stmt = $database->prepare('SELECT date_publication, date_expiration, DATE_ADD(date_publication, INTERVAL 30 DAY) AS expected_expiration FROM annonce WHERE id=?');
        $stmt->execute([$id]);
        $dates = $stmt->fetch();
        checkTest($dates !== false && $dates['date_expiration'] === $dates['expected_expiration'], "announcement {$id} expires exactly 30 days after publication");
        $snapshot = $database->prepare('SELECT original_annonce_id, user_id, category_id, annonce_type, title, description, price, currency, city, item_condition, status FROM CopieAnnonce WHERE original_annonce_id=?');
        $snapshot->execute([$id]);
        $copy = $snapshot->fetch();
        checkTest($copy !== false && (int)$copy['original_annonce_id'] === $id && $copy['status'] === 'pending', "announcement {$id} receives the former trigger snapshot");
    }

    $approve = httpTestRequest($baseUrl, $cookieFile, 'PATCH', "/api/admin/listings/{$vttId}", json_encode([
        'status' => 'approved',
        'moderation_note' => 'TiDB integration test',
    ], JSON_THROW_ON_ERROR), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]);
    assertHttpSuccess($approve, 'approves a test announcement');
    $reject = httpTestRequest($baseUrl, $cookieFile, 'PATCH', "/api/admin/listings/{$rejectId}", json_encode([
        'status' => 'rejected',
        'moderation_note' => 'TiDB integration test',
    ], JSON_THROW_ON_ERROR), ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrf]);
    assertHttpSuccess($reject, 'rejects a test announcement');
    $statuses = $database->prepare('SELECT id, status FROM annonce WHERE id IN (?, ?)');
    $statuses->execute([$vttId, $rejectId]);
    $statusById = [];
    foreach ($statuses->fetchAll() as $row) $statusById[(int)$row['id']] = $row['status'];
    checkTest(($statusById[$vttId] ?? '') === 'approved' && ($statusById[$rejectId] ?? '') === 'rejected', 'persists approved and rejected states');

    $database->prepare('UPDATE annonce SET date_expiration=DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?')->execute([$vttId]);
    $maintenance = httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/maintenance/expiration', null, ['Authorization: Bearer ' . $cronSecret]);
    $maintenanceBody = assertHttpSuccess($maintenance, 'runs scheduled expiration maintenance');
    $expired = $database->prepare('SELECT status FROM annonce WHERE id=?');
    $expired->execute([$vttId]);
    checkTest($expired->fetchColumn() === 'expired' && (int)($maintenanceBody['updated'] ?? 0) >= 1, 'marks the expired test announcement and reports an update');

    $reportVtt = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/vtt'), 'runs the VTT report')['listings'] ?? [];
    checkTest(in_array($vttId, array_map(static fn(array $row): int => (int)$row['id'], $reportVtt), true), 'VTT report includes its matching test announcement');
    $reportPc = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/cheapest-pc'), 'runs the cheapest-PC report')['listing'] ?? null;
    checkTest((int)($reportPc['id'] ?? 0) === $pcId, 'cheapest-PC report returns the test PC in the empty disposable database');
    $reportDate = (string)$database->query("SELECT DATE_FORMAT(CURDATE(), '%Y-%m-%d')")->fetchColumn();
    $reportCount = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/count-by-date?date=' . rawurlencode($reportDate)), 'runs the count-by-date report');
    checkTest((int)($reportCount['count'] ?? 0) >= count($listingIds), 'count-by-date includes all test announcements published today');
    $reportCities = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/by-city'), 'runs the by-city report')['cities'] ?? [];
    checkTest(in_array('Tanger', array_column($reportCities, 'city'), true), 'by-city report includes Tanger');
    $reportTanger = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/tanger'), 'runs the Tanger report')['listings'] ?? [];
    checkTest(in_array($vttId, array_map(static fn(array $row): int => (int)$row['id'], $reportTanger), true), 'Tanger report includes its matching test announcement');
    $reportRabat = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/recent-rabat'), 'runs the recent-Rabat report')['listings'] ?? [];
    checkTest(in_array($audiId, array_map(static fn(array $row): int => (int)$row['id'], $reportRabat), true), 'recent-Rabat report includes its matching test announcement');
    $reportAudi = assertHttpSuccess(httpTestRequest($baseUrl, $cookieFile, 'GET', '/api/reports/audi-after-2016'), 'runs the Audi-after-2016 report')['listings'] ?? [];
    checkTest(in_array($audiId, array_map(static fn(array $row): int => (int)$row['id'], $reportAudi), true), 'Audi-after-2016 report includes its matching test announcement');
} finally {
    $cleanup();
    if (isset($server) && is_resource($server)) proc_terminate($server);
    if (isset($server) && is_resource($server)) proc_close($server);
    if (isset($cookieFile) && is_string($cookieFile)) @unlink($cookieFile);
    if (isset($serverLog) && is_string($serverLog)) @unlink($serverLog);
}

echo "All TiDB API integration checks passed.\n";
