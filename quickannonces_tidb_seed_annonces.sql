-- TiDB Cloud-compatible version of quickannonces_seed_annonces.sql.
-- Safe to re-run for these four sample titles. Requires the sample accounts
-- and categories to already exist. Dates and snapshots are supplied directly
-- because TiDB Cloud does not provide the original triggers.
-- Select the intended disposable/target database in TiDB Cloud before running.

INSERT INTO annonce (
    user_id, category_id, annonce_type, title, description,
    price, currency, city, item_condition, status, date_publication, date_expiration
)
SELECT u.id, c.id, 'sale',
       'Audi A4 Diesel 2019 très propre',
       'Audi A4 Diesel année 2019, faible kilométrage, entretien à jour.',
       215000.00, 'MAD', 'Rabat', 'Très bon état', 'approved',
       CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY)
FROM users u
JOIN categories c ON c.slug = 'vehicules'
WHERE u.email = 'youssef.benali@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM annonce a
      WHERE a.user_id = u.id AND a.title = 'Audi A4 Diesel 2019 très propre'
  )
LIMIT 1;

INSERT INTO annonce (
    user_id, category_id, annonce_type, title, description,
    price, currency, city, item_condition, status, date_publication, date_expiration
)
SELECT u.id, c.id, 'sale',
       'VTT Rockrider 27.5 pouces',
       'Vélo VTT tout terrain idéal montagne et balade.',
       2400.00, 'MAD', 'Tanger', 'Bon état', 'approved',
       CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY)
FROM users u
JOIN categories c ON c.slug = 'velo'
WHERE u.email = 'salma.elidrissi@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM annonce a
      WHERE a.user_id = u.id AND a.title = 'VTT Rockrider 27.5 pouces'
  )
LIMIT 1;

INSERT INTO annonce (
    user_id, category_id, annonce_type, title, description,
    price, currency, city, item_condition, status, date_publication, date_expiration
)
SELECT u.id, c.id, 'sale',
       'PC Portable HP ProBook i5',
       'PC portable bureau et études, SSD 512Go, 16Go RAM.',
       3200.00, 'MAD', 'Rabat', 'Bon état', 'approved',
       DATE_SUB(CURDATE(), INTERVAL 1 DAY),
       DATE_ADD(DATE_SUB(CURDATE(), INTERVAL 1 DAY), INTERVAL 30 DAY)
FROM users u
JOIN categories c ON c.slug = 'informatique-pc'
WHERE u.email = 'youssef.benali@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM annonce a
      WHERE a.user_id = u.id AND a.title = 'PC Portable HP ProBook i5'
  )
LIMIT 1;

INSERT INTO annonce (
    user_id, category_id, annonce_type, title, description,
    price, currency, city, item_condition, status, date_publication, date_expiration
)
SELECT u.id, c.id, 'sale',
       'PC Gamer RTX 3060',
       'PC fixe gaming complet.',
       7800.00, 'MAD', 'Tanger', 'Comme neuf', 'approved',
       CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY)
FROM users u
JOIN categories c ON c.slug = 'informatique-pc'
WHERE u.email = 'salma.elidrissi@gmail.com'
  AND NOT EXISTS (
      SELECT 1 FROM annonce a
      WHERE a.user_id = u.id AND a.title = 'PC Gamer RTX 3060'
  )
LIMIT 1;

-- Recreate the former AFTER INSERT trigger snapshots, idempotently.
INSERT INTO CopieAnnonce (
    original_annonce_id, user_id, category_id, annonce_type, title,
    description, price, currency, city, item_condition, status
)
SELECT a.id, a.user_id, a.category_id, a.annonce_type, a.title,
       a.description, a.price, a.currency, a.city, a.item_condition, a.status
FROM annonce a
JOIN users u ON u.id = a.user_id
WHERE (
    (u.email = 'youssef.benali@gmail.com' AND a.title IN (
        'Audi A4 Diesel 2019 très propre',
        'PC Portable HP ProBook i5'
    ))
    OR (u.email = 'salma.elidrissi@gmail.com' AND a.title IN (
        'VTT Rockrider 27.5 pouces',
        'PC Gamer RTX 3060'
    ))
)
  AND NOT EXISTS (
      SELECT 1 FROM CopieAnnonce ca WHERE ca.original_annonce_id = a.id
  );

SELECT id, title, city, status
FROM annonce
WHERE title IN (
    'Audi A4 Diesel 2019 très propre',
    'VTT Rockrider 27.5 pouces',
    'PC Portable HP ProBook i5',
    'PC Gamer RTX 3060'
)
ORDER BY id;
