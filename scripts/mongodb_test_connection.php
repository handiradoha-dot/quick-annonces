<?php
declare(strict_types=1);

// Sprint 5 – Étape 2.6: test the PHP ↔ MongoDB Atlas connection.
// Usage: php scripts/mongodb_test_connection.php
require_once dirname(__DIR__) . '/config/mongodb.php';

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

try {
    if (!mongoIsConfigured()) {
        fwrite(STDERR, "MONGODB_URI is empty or the PHP mongodb extension is not loaded.\n");
        exit(1);
    }
    mongoPing();
    mongoEnsureIndexes();
    $count = annoncesValideesCollection()->countDocuments();
    printf("OK: connected to MongoDB Atlas, %s.%s contains %d document(s).\n", mongoDatabaseName(), MONGODB_COLLECTION_ANNONCES, $count);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
}
