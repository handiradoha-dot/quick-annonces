<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once dirname(__DIR__, 2) . '/includes/security.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

$memberId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!is_int($memberId) || $memberId < 1) respond(['error' => 'Member not found.'], 404);

try {
    $pdo = db();
    $current = requireUser();
    requireAdmin($current);

    $userStmt = $pdo->prepare('SELECT id, full_name, email, city, role, created_at FROM users WHERE id=?');
    $userStmt->execute([$memberId]);
    $member = $userStmt->fetch(PDO::FETCH_ASSOC);
    $userStmt->closeCursor();
    if (!$member) respond(['error' => 'Member not found.'], 404);

    $listingStmt = $pdo->prepare('SELECT id FROM annonce WHERE user_id=? ORDER BY created_at DESC, id DESC LIMIT 100');
    $listingStmt->execute([$memberId]);
    $listingIds = $listingStmt->fetchAll(PDO::FETCH_COLUMN);
    $listingStmt->closeCursor();
    respond(['user' => $member, 'listings' => listingsByIds($pdo, $listingIds)]);
} catch (Throwable $error) {
    error_log('QuickAnnonces admin member lookup failed: ' . get_class($error) . ': ' . $error->getMessage());
    respond(['error' => 'Unable to load this member account.'], 500);
}
