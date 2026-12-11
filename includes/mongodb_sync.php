<?php
declare(strict_types=1);

/*
 * Sprint 5 – copy announcements validated by the administrator from MySQL
 * into the MongoDB Atlas collection quickannonces.annonces_validees.
 */

require_once dirname(__DIR__) . '/config/mongodb.php';

/** Read the fields MongoDB needs for one announcement from MySQL. */
function fetchAnnonceForMongo(PDO $pdo, int $annonceId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.id, a.title, a.price, a.currency, a.city, a.annonce_type, a.item_condition,
                a.date_publication, a.date_expiration, c.name AS categorie, u.full_name AS vendeur
         FROM annonce a
         JOIN categories c ON c.id = a.category_id
         JOIN users u ON u.id = a.user_id
         WHERE a.id = ?'
    );
    $stmt->execute([$annonceId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    return $row ?: null;
}

/**
 * Build the annonces_validees document (pure function, no I/O):
 * { annonce_id, titre, categorie, ville, prix, vendeur, date_validation, statut }
 */
function buildAnnonceValideeDocument(array $row, DateTimeInterface $validatedAt): array
{
    $prix = (float)($row['price'] ?? 0);
    return [
        'annonce_id' => (int)$row['id'],
        'titre' => (string)$row['title'],
        'categorie' => (string)$row['categorie'],
        'ville' => trim((string)$row['city']),
        'prix' => floor($prix) === $prix ? (int)$prix : $prix,
        'vendeur' => (string)$row['vendeur'],
        'date_validation' => $validatedAt,
        'statut' => 'validee',
    ];
}

/**
 * Insert the validated announcement into MongoDB. annonce_id is the key:
 * an upsert means validating the same announcement twice never creates a
 * duplicate document. Returns true when the document is stored.
 */
function syncAnnonceValideeToMongo(PDO $pdo, int $annonceId): bool
{
    if (!mongoIsConfigured()) {
        error_log('QuickAnnonces MongoDB sync skipped: MONGODB_URI or the mongodb extension is missing.');
        return false;
    }

    $row = fetchAnnonceForMongo($pdo, $annonceId);
    if (!$row) return false;

    try {
        $document = buildAnnonceValideeDocument($row, new DateTimeImmutable('now'));
        $document['date_validation'] = new MongoDB\BSON\UTCDateTime($document['date_validation']);
        annoncesValideesCollection()->updateOne(
            ['annonce_id' => $document['annonce_id']],
            ['$set' => $document],
            ['upsert' => true]
        );
        return true;
    } catch (Throwable $error) {
        error_log(sprintf(
            'QuickAnnonces MongoDB sync failed: annonce_id=%d %s: %s',
            $annonceId,
            get_class($error),
            $error->getMessage()
        ));
        return false;
    }
}

/** Remove an announcement from annonces_validees (rejected or deleted later). */
function removeAnnonceFromMongo(int $annonceId): void
{
    if (!mongoIsConfigured()) return;
    try {
        annoncesValideesCollection()->deleteOne(['annonce_id' => $annonceId]);
    } catch (Throwable $error) {
        error_log(sprintf('QuickAnnonces MongoDB removal failed: annonce_id=%d %s', $annonceId, get_class($error)));
    }
}
