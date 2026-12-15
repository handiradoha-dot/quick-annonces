<?php
declare(strict_types=1);

// Run after composer install: php tests/mongodb_document_test.php
require_once dirname(__DIR__) . '/includes/mongodb_sync.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    echo "PASS: {$message}\n";
}

$at = new DateTimeImmutable('2026-12-11T10:00:00Z');
$doc = buildAnnonceValideeDocument([
    'id' => '125', 'title' => 'PC Portable HP', 'categorie' => 'Informatique',
    'city' => ' Tanger ', 'price' => '4500.00', 'vendeur' => 'Ali',
], $at);

check(array_keys($doc) === ['annonce_id','titre','description','categorie','ville','prix','devise','vendeur','date_validation','statut'], 'document has the sprint fields in order');
check($doc['annonce_id'] === 125, 'annonce_id is an integer');
check($doc['ville'] === 'Tanger', 'ville is trimmed');
check($doc['prix'] === 4500, 'whole prices are stored as integers');
check($doc['statut'] === 'validee', 'statut is validee');
check($doc['devise'] === 'MAD', 'devise defaults to MAD');
check($doc['date_validation'] === $at, 'date_validation is the validation time');

$doc = buildAnnonceValideeDocument(['id'=>1,'title'=>'x','categorie'=>'y','city'=>'Rabat','price'=>'99.50','vendeur'=>'z'], $at);
check($doc['prix'] === 99.5, 'decimal prices stay decimal');
