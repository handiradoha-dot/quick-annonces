<?php
declare(strict_types=1);

// Sprint 5 – copy announcements already approved in MySQL (before this sprint)
// into MongoDB Atlas. Safe to rerun: annonce_id upserts prevent duplicates.
// Usage: php scripts/mongodb_sync_existing.php
require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/mongodb_sync.php';

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (!mongoIsConfigured()) {
    fwrite(STDERR, "MONGODB_URI is empty or the PHP mongodb extension is not loaded.\n");
    exit(1);
}

mongoEnsureIndexes();
$ids = db()->query("SELECT id FROM annonce WHERE status = 'approved' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$ok = 0;
foreach ($ids as $id) {
    if (syncAnnonceValideeToMongo(db(), (int)$id)) $ok++;
}
printf("%d / %d approved announcement(s) copied to MongoDB Atlas.\n", $ok, count($ids));
exit($ok === count($ids) ? 0 : 1);
