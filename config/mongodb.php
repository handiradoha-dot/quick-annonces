<?php
declare(strict_types=1);

/*
 * Sprint 5 – MongoDB Atlas connection.
 *
 * MONGODB_URI comes from the Vercel environment (or the local .env file).
 * Database: quickannonces, collection: annonces_validees.
 * Requires the PHP "mongodb" extension and the mongodb/mongodb Composer package.
 */

require_once __DIR__ . '/env.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

use MongoDB\Client;
use MongoDB\Collection;

const MONGODB_DEFAULT_DATABASE = 'quickannonces';
const MONGODB_COLLECTION_ANNONCES = 'annonces_validees';

function mongoIsConfigured(): bool
{
    return envValue('MONGODB_URI') !== null
        && extension_loaded('mongodb')
        && class_exists(Client::class);
}

function mongoClient(): Client
{
    static $client;
    if ($client instanceof Client) return $client;

    $uri = envValue('MONGODB_URI');
    if (!$uri) throw new RuntimeException('MONGODB_URI is not configured.');
    if (!extension_loaded('mongodb') || !class_exists(Client::class)) {
        throw new RuntimeException('The PHP mongodb extension and mongodb/mongodb package are required.');
    }

    $client = new Client($uri, [
        'appname' => 'QuickAnnonces',
        'serverSelectionTimeoutMS' => 5000,
        'connectTimeoutMS' => 5000,
    ]);
    return $client;
}

function mongoDatabaseName(): string
{
    return envValue('MONGODB_DB', MONGODB_DEFAULT_DATABASE);
}

function annoncesValideesCollection(): Collection
{
    return mongoClient()->selectCollection(mongoDatabaseName(), MONGODB_COLLECTION_ANNONCES);
}

/** Ping the cluster; throws on failure. */
function mongoPing(): bool
{
    mongoClient()->selectDatabase(mongoDatabaseName())->command(['ping' => 1]);
    return true;
}

/** Create the unique index on annonce_id (idempotent). */
function mongoEnsureIndexes(): void
{
    $collection = annoncesValideesCollection();
    $collection->createIndex(['annonce_id' => 1], ['unique' => true, 'name' => 'uniq_annonce_id']);
    $collection->createIndex(['ville' => 1], ['name' => 'idx_ville']);
    $collection->createIndex(['categorie' => 1], ['name' => 'idx_categorie']);
}
