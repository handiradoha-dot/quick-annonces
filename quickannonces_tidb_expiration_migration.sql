-- TiDB Cloud alternative to quickannonces_expiration_functions.sql.
-- Review the preflight output and target database before applying.
-- This script does not drop data or database objects and does not create routines.
-- Runtime expiration logic is implemented in the PHP application.

-- Select the intended database in TiDB Cloud before running this migration.

-- TiDB supports ADD COLUMN IF NOT EXISTS. Keep each DDL operation separate.
ALTER TABLE annonce
    ADD COLUMN IF NOT EXISTS date_publication DATE NULL AFTER created_at;

ALTER TABLE annonce
    ADD COLUMN IF NOT EXISTS date_expiration DATE NULL AFTER date_publication;

-- Preflight: inspect existing status values/type before applying the enum change.
SHOW COLUMNS FROM annonce LIKE 'status';
SELECT DISTINCT status FROM annonce ORDER BY status;

-- Retain the original status values and append expired. Review custom enum values first.
ALTER TABLE annonce
    MODIFY COLUMN status
    ENUM('pending', 'approved', 'rejected', 'sold', 'archived', 'expired')
    NOT NULL DEFAULT 'pending';

-- Backfill missing dates without replacing existing publication or expiration dates.
UPDATE annonce
SET date_publication = COALESCE(date_publication, DATE(created_at)),
    date_expiration = COALESCE(
        date_expiration,
        DATE_ADD(COALESCE(date_publication, DATE(created_at)), INTERVAL 30 DAY)
    )
WHERE date_publication IS NULL OR date_expiration IS NULL;

SELECT id, title, date_publication, date_expiration, status
FROM annonce
ORDER BY id;
