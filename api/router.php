<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/security.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/functions.php';
require_once dirname(__DIR__) . '/includes/mongodb_sync.php';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = trim((string)($_GET['route'] ?? parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)), '/');
$parts = explode('/', preg_replace('#^api/?#', '', $path));
$resource = $parts[0] ?? '';
if ($resource === 'admin') {
    $sub = $parts[1] ?? '';
    $id = isset($parts[2]) && ctype_digit($parts[2]) ? (int)$parts[2] : null;
} elseif (isset($parts[1]) && ctype_digit($parts[1])) {
    $id = (int)$parts[1];
    $sub = $parts[2] ?? '';
} else {
    $id = null;
    $sub = $parts[1] ?? '';
}
if ($method === 'OPTIONS') { header('Allow: GET, POST, PATCH, DELETE, OPTIONS'); exit; }

if ($resource === 'maintenance' && $sub === 'expiration') {
    if ($method !== 'GET') respond(['error' => 'Method not allowed.'], 405);
    $secret = envValue('CRON_SECRET');
    if (!$secret) respond(['error' => 'Scheduled maintenance is not configured.'], 503);
    if (!hash_equals('Bearer ' . $secret, trim($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
        respond(['error' => 'Unauthorized.'], 401);
    }
}

try {
    $pdo = db();
    if ($resource === 'health' && $method === 'GET') { $pdo->query('SELECT 1'); respond(['ok' => true]); }
    if ($resource === 'maintenance' && $sub === 'expiration' && $method === 'GET') {
        $stmt = $pdo->query("UPDATE annonce SET status='expired' WHERE date_expiration < CURDATE() AND status <> 'expired'");
        $updated = $stmt->rowCount();
        respond(['ok' => true, 'updated' => $updated]);
    }
    if ($resource === 'categories' && $method === 'GET') respond(['categories' => $pdo->query('SELECT id, name, slug FROM categories ORDER BY id')->fetchAll()]);

    if ($resource === 'reports' && $method === 'GET') {
        $current = requireUser();
        requireAdmin($current);

        if ($sub === 'vtt') {
            $stmt = $pdo->query("SELECT a.id FROM annonce a JOIN categories c ON c.id=a.category_id WHERE LOWER(c.name)='vélo' AND (LOWER(a.title) LIKE '%vtt%' OR LOWER(a.description) LIKE '%vtt%')");
            respond(['listings' => listingsForReport($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC))]);
        }
        if ($sub === 'cheapest-pc') {
            $stmt = $pdo->query("SELECT id FROM annonce WHERE LOWER(title) LIKE '%pc%' OR LOWER(description) LIKE '%pc%' ORDER BY price ASC LIMIT 1");
            $items = listingsForReport($pdo, $stmt->fetchAll(PDO::FETCH_ASSOC));
            respond(['listing' => $items[0] ?? null]);
        }
        if ($sub === 'count-by-date') {
            $date = trim((string)($_GET['date'] ?? ''));
            $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) respond(['error' => 'Choose a valid date.'], 422);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM annonce WHERE COALESCE(date_publication, DATE(created_at)) = ?');
            $stmt->execute([$date]);
            $count = (int)$stmt->fetchColumn();
            $stmt->closeCursor();
            respond(['date' => $date, 'count' => $count]);
        }
        if ($sub === 'by-city') {
            $stmt = $pdo->query('SELECT city, COUNT(*) AS total_annonces FROM annonce GROUP BY city ORDER BY total_annonces DESC, city ASC');
            respond(['cities' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }
        if ($sub === 'tanger') {
            $stmt = $pdo->query("SELECT id FROM annonce WHERE LOWER(city)='tanger' ORDER BY created_at DESC, id DESC LIMIT 100");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            respond(['listings' => listingsForReport($pdo, $rows)]);
        }
        if ($sub === 'recent-rabat') {
            $stmt = $pdo->prepare("SELECT id FROM annonce WHERE city=? AND COALESCE(date_publication, DATE(created_at)) BETWEEN DATE_SUB(CURDATE(), INTERVAL 2 DAY) AND CURDATE() ORDER BY COALESCE(date_publication, DATE(created_at)) DESC, id DESC LIMIT 100");
            $stmt->execute(['Rabat']);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            respond(['listings' => listingsForReport($pdo, $rows)]);
        }
        if ($sub === 'audi-after-2016') {
            $stmt = $pdo->prepare("SELECT id FROM annonce WHERE LOWER(CONCAT(title, ' ', description)) LIKE ? AND CAST(REGEXP_SUBSTR(CONCAT(title, ' ', description), '(19|20)[0-9]{2}') AS UNSIGNED) > ? ORDER BY CAST(REGEXP_SUBSTR(CONCAT(title, ' ', description), '(19|20)[0-9]{2}') AS UNSIGNED) DESC, created_at DESC LIMIT 100");
            $stmt->execute(['%audi a4 diesel%', 2016]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            respond(['listings' => listingsForReport($pdo, $rows)]);
        }
        respond(['error' => 'Report not found.'], 404);
    }

    if ($resource === 'auth' && $sub === 'register' && $method === 'POST') {
        $data = input();
        $name = trim((string)($data['name'] ?? ''));
        $email = strtolower(trim((string)($data['email'] ?? '')));
        $phone = trim((string)($data['phone'] ?? ''));
        $password = (string)($data['password'] ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) respond(['error' => 'Enter a name, valid email, and password of at least 10 characters.'], 422);
        if (!preg_match('/^(05|06)[0-9]{8}$/D', $phone)) respond(['error' => 'Enter a 10-digit phone number starting with 05 or 06.'], 422);
        $q = $pdo->prepare('INSERT INTO users (full_name,email,password_hash,phone) VALUES (?,?,?,?)');
        try { $q->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $phone]); }
        catch (PDOException $e) { if ($e->getCode() === '23000') respond(['error' => 'An account with that email already exists.'], 409); throw $e; }
        $_SESSION['user'] = ['id' => (int)$pdo->lastInsertId(), 'full_name' => $name, 'email' => $email, 'role' => 'user'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        persistAuthCookie();
        respond(['user' => $_SESSION['user'], 'csrf' => $_SESSION['csrf']], 201);
    }
    if ($resource === 'auth' && $sub === 'login' && $method === 'POST') {
        $data = input(); $email = strtolower(trim((string)($data['email'] ?? ''))); $password = (string)($data['password'] ?? '');
        $q = $pdo->prepare('SELECT id,full_name,email,password_hash,role FROM users WHERE email=?'); $q->execute([$email]); $found = $q->fetch();
        if (!$found || !password_verify($password, $found['password_hash'])) respond(['error' => 'Email or password is incorrect.'], 401);
        unset($found['password_hash']); $_SESSION['user'] = $found; $_SESSION['csrf'] = bin2hex(random_bytes(32));
        persistAuthCookie();
        respond(['user' => $found, 'csrf' => $_SESSION['csrf']]);
    }
    if ($resource === 'auth' && $sub === 'logout' && $method === 'POST') { requireUser(); requireCsrf(); $_SESSION = []; clearAuthCookie(); respond(['ok' => true]); }
    if ($resource === 'auth' && $sub === 'me' && $method === 'GET') respond(['user' => user(), 'csrf' => $_SESSION['csrf'] ?? null]);
    if ($resource === 'auth' && $sub === 'forgot' && $method === 'POST') {
        $data = input(); $email = strtolower(trim((string)($data['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['error' => 'Enter a valid email address.'], 422);
        $appUrl = appUrl();
        if (!mailConfigured() || !$appUrl) respond(['error' => 'Password reset email is not configured yet.'], 503);
        $q = $pdo->prepare('SELECT id,full_name,email FROM users WHERE email=?'); $q->execute([$email]); $found = $q->fetch();
        if ($found) {
            $token = bin2hex(random_bytes(32));
            $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id=? AND used_at IS NULL')->execute([$found['id']]);
            $pdo->prepare('INSERT INTO password_reset_tokens (user_id,token_hash,expires_at) VALUES (?,?,?)')->execute([$found['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600)]);
            $link = $appUrl . '/login.html#/reset/' . $token;
            sendMail($found['email'], 'Réinitialisation de votre mot de passe QuickAnnonces',
                "Bonjour {$found['full_name']},\n\nPour choisir un nouveau mot de passe, ouvrez ce lien (valable 1 heure) :\n{$link}\n\nSi vous n'avez pas demandé cette réinitialisation, ignorez cet e-mail.\n\nQuickAnnonces");
        }
        // Same answer whether or not the account exists, so emails cannot be enumerated.
        respond(['ok' => true]);
    }
    if ($resource === 'auth' && $sub === 'reset' && $method === 'POST') {
        $data = input(); $token = (string)($data['token'] ?? ''); $password = (string)($data['password'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) respond(['error' => 'This reset link is invalid or has expired.'], 400);
        if (strlen($password) < 10) respond(['error' => 'Password must contain at least 10 characters.'], 422);
        $q = $pdo->prepare('SELECT id,user_id,expires_at FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL'); $q->execute([hash('sha256', $token)]); $row = $q->fetch();
        if (!$row || strtotime($row['expires_at'] . ' UTC') < time()) respond(['error' => 'This reset link is invalid or has expired.'], 400);
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $row['user_id']]);
        $pdo->prepare('UPDATE password_reset_tokens SET used_at=? WHERE user_id=? AND used_at IS NULL')->execute([gmdate('Y-m-d H:i:s'), $row['user_id']]);
        $pdo->commit();
        respond(['ok' => true]);
    }

    if ($resource === 'listings' && $method === 'GET' && !$id) {
        $where = ["a.status='approved'", '(a.date_expiration IS NULL OR a.date_expiration >= CURDATE())']; $params = [];
        $qText = trim((string)($_GET['q'] ?? '')); $category = trim((string)($_GET['category'] ?? '')); $city = trim((string)($_GET['city'] ?? '')); $type = trim((string)($_GET['type'] ?? ''));
        if ($qText !== '') { $where[] = '(a.title LIKE ? OR a.description LIKE ? OR a.city LIKE ?)'; $params[] = '%'.$qText.'%'; $params[] = '%'.$qText.'%'; $params[] = '%'.$qText.'%'; }
        if ($category !== '') { $where[] = 'c.slug=?'; $params[] = $category; }
        if ($city !== '') { $where[] = 'a.city=?'; $params[] = $city; }
        if ($type === 'sale' || $type === 'wanted') { $where[] = 'a.annonce_type=?'; $params[] = $type; }
        $sort = match ($_GET['sort'] ?? '') {
            'price_asc' => 'a.price ASC, a.created_at DESC',
            'price_desc' => 'a.price DESC, a.created_at DESC',
            'date_asc' => 'a.created_at ASC',
            default => 'a.created_at DESC',
        };
        $sql = "SELECT a.id,a.user_id,a.category_id,a.annonce_type,a.title,a.description,a.price,a.currency,a.city,a.item_condition,CASE WHEN a.status='approved' AND a.date_expiration < CURDATE() THEN 'expired' ELSE a.status END AS status,a.created_at,a.date_publication,a.date_expiration,c.name AS category,c.slug AS category_slug,u.full_name AS seller FROM annonce a JOIN categories c ON c.id=a.category_id JOIN users u ON u.id=a.user_id WHERE ".implode(' AND ',$where).' ORDER BY '.$sort.' LIMIT 100';
        $stmt=$pdo->prepare($sql); $stmt->execute($params); $items=$stmt->fetchAll();
        $items=attachListingImages($pdo,$items);
        respond(['listings'=>$items]);
    }
    if ($resource === 'listings' && $method === 'GET' && $id && $sub === '') {
        $item=listing($pdo,$id); if (!$item || ($item['status']!=='approved' && (int)(user()['id'] ?? 0)!==(int)$item['user_id'] && (user()['role'] ?? '')!=='admin')) respond(['error'=>'Listing not found.'],404);
        respond(['listing'=>$item]);
    }
    if ($resource === 'listings' && $method === 'POST' && !$id) {
        $current=requireUser(); requireCsrf(); $data=input();
        $title=trim((string)($data['title'] ?? '')); $description=trim((string)($data['description'] ?? '')); $category=trim((string)($data['category'] ?? '')); $city=trim((string)($data['city'] ?? '')); $price=filter_var($data['price'] ?? null,FILTER_VALIDATE_FLOAT); $type=($data['type'] ?? 'sale')==='wanted'?'wanted':'sale';
        if ($title===''||mb_strlen($title)>180||$description===''||$city===''||$price===false||$price<0||$category==='') respond(['error'=>'Complete all required listing fields with a valid price.'],422);
        $q=$pdo->prepare('SELECT id FROM categories WHERE name=? OR slug=?'); $q->execute([$category,$category]); $categoryId=$q->fetchColumn(); if (!$categoryId) respond(['error'=>'Choose a valid category.'],422);
        $condition=trim((string)($data['condition'] ?? '')) ?: null;
        $files=$_FILES['images'] ?? $_FILES['photo'] ?? null;
        $uploads=is_array($files) ? normalizeUploadedFiles($files) : [];
        if (count(array_filter($uploads, static fn(array $file): bool => (int)$file['error'] !== UPLOAD_ERR_NO_FILE)) > 5) throw new UploadValidationException('You can upload up to 5 images per announcement.');
        $imageCount=count(array_filter($uploads, static fn(array $file): bool => (int)$file['error'] !== UPLOAD_ERR_NO_FILE));
        // Serialize identical submissions and reuse the original row on retries.
        // The lock is per account + listing content + number of selected photos.
        $submissionParts=[(int)$current['id'],(int)$categoryId,$type,$title,$description,number_format((float)$price,2,'.',''),$city,$condition,$imageCount];
        $fingerprint=hash('sha256',json_encode($submissionParts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE));
        $listingSubmissionLock='qa_ad_'.substr($fingerprint,0,58);
        $lockStmt=$pdo->prepare('SELECT GET_LOCK(?, 60)');
        $lockStmt->execute([$listingSubmissionLock]);
        $lockAcquired=(int)$lockStmt->fetchColumn()===1;
        $lockStmt->closeCursor();
        if (!$lockAcquired) { $listingSubmissionLock=null; respond(['error'=>'A matching announcement is still being submitted. Please wait a moment and check My Ads before trying again.'],409); }
        $duplicateStmt=$pdo->prepare("SELECT a.id FROM annonce a WHERE a.user_id=? AND a.category_id=? AND a.annonce_type=? AND a.title=? AND a.description=? AND a.price=? AND a.city=? AND a.item_condition <=> ? AND a.status IN ('pending','approved') AND a.created_at>=DATE_SUB(NOW(),INTERVAL 10 MINUTE) AND (SELECT COUNT(*) FROM annonce_images ai WHERE ai.annonce_id=a.id)=? ORDER BY a.id DESC LIMIT 1");
        $duplicateStmt->execute([(int)$current['id'],(int)$categoryId,$type,$title,$description,$price,$city,$condition,$imageCount]);
        $duplicateId=$duplicateStmt->fetchColumn();
        $duplicateStmt->closeCursor();
        if ($duplicateId) {
            $releaseStmt=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $releaseStmt->execute([$listingSubmissionLock]); $releaseStmt->closeCursor(); $listingSubmissionLock=null;
            respond(['listing'=>listing($pdo,(int)$duplicateId),'duplicate'=>true],200);
        }
        $uploadedPublicIds = [];
        $imageRows = [];
        $uploadTransactionOpen = true;
        foreach ($uploads as $position => $file) {
            $imageRow = saveImage($file, $position, $uploadedPublicIds);
            if ($imageRow !== null) $imageRows[] = $imageRow;
        }
        $pdo->beginTransaction();
        $q=$pdo->prepare('INSERT INTO annonce (user_id,category_id,annonce_type,title,description,price,city,item_condition,date_publication,date_expiration) VALUES (?,?,?,?,?,?,?,?,CURDATE(),DATE_ADD(CURDATE(), INTERVAL 30 DAY))');
        $q->execute([$current['id'],$categoryId,$type,$title,$description,$price,$city,$condition]); $newId=(int)$pdo->lastInsertId();
        copyAnnouncementToArchive($pdo, $newId);
        if ($imageRows) {
            $imageValues = [];
            $imageParams = [];
            foreach ($imageRows as $imageRow) {
                $imageValues[] = '(?,?,?,?)';
                array_push($imageParams, $newId, $imageRow['cloudinary_public_id'], $imageRow['image_url'], $imageRow['position']);
            }
            $imageInsert = $pdo->prepare('INSERT INTO annonce_images (annonce_id,cloudinary_public_id,image_url,position) VALUES ' . implode(',', $imageValues));
            $imageInsert->execute($imageParams);
        }
        $pdo->commit();
        $uploadTransactionOpen = false;
        $releaseStmt=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $releaseStmt->execute([$listingSubmissionLock]); $releaseStmt->closeCursor(); $listingSubmissionLock=null;
        respond(['listing'=>listing($pdo,$newId),'duplicate'=>false],201);
    }
    if ($resource === 'listings' && $id && $sub === '' && in_array($method,['PATCH','DELETE'],true)) {
        $current=requireUser(); requireCsrf(); $item=listing($pdo,$id);
        if (!$item) respond(['error'=>'Listing not found.'],404);
        if ((int)$item['user_id']!==(int)$current['id'] && $current['role']!=='admin') respond(['error'=>'You cannot change this listing.'],403);
        if ($method==='DELETE') { $q=$pdo->prepare('DELETE FROM annonce WHERE id=?'); $q->execute([$id]); respond(['ok'=>true]); }
        if ($current['role']==='admin') respond(['error'=>'Moderate listings through the moderation endpoint.'],400);
        $data=input(); $set=[];$values=[];
        if (array_key_exists('title', $data)) {
            $title = trim((string)$data['title']);
            if ($title === '' || mb_strlen($title) > 180) respond(['error' => 'Title must contain 1 to 180 characters.'], 422);
            $set[] = 'title=?'; $values[] = $title;
        }
        if (array_key_exists('description', $data)) {
            $description = trim((string)$data['description']);
            if ($description === '' || mb_strlen($description) > 20000) respond(['error' => 'Description must contain 1 to 20000 characters.'], 422);
            $set[] = 'description=?'; $values[] = $description;
        }
        if (array_key_exists('price', $data)) {
            $price = filter_var($data['price'], FILTER_VALIDATE_FLOAT);
            if ($price === false || $price < 0) respond(['error' => 'Enter a valid non-negative price.'], 422);
            $set[] = 'price=?'; $values[] = $price;
        }
        if (array_key_exists('city', $data)) {
            $city = trim((string)$data['city']);
            if ($city === '' || mb_strlen($city) > 100) respond(['error' => 'City must contain 1 to 100 characters.'], 422);
            $set[] = 'city=?'; $values[] = $city;
        }
        if (array_key_exists('item_condition', $data)) {
            $condition = trim((string)$data['item_condition']);
            if (mb_strlen($condition) > 50) respond(['error' => 'Condition must be at most 50 characters.'], 422);
            $set[] = 'item_condition=?'; $values[] = $condition !== '' ? $condition : null;
        }
        if(!$set) respond(['error'=>'No editable fields were provided.'],422);
        $values[]=$id; $q=$pdo->prepare('UPDATE annonce SET '.implode(',',$set).", status='pending' WHERE id=?"); $q->execute($values); respond(['listing'=>listing($pdo,$id)]);
    }
    if ($resource === 'me' && $sub === 'listings' && $method === 'GET') {
        $current=requireUser(); $stmt=$pdo->prepare('SELECT id FROM annonce WHERE user_id=? ORDER BY created_at DESC'); $stmt->execute([$current['id']]);
        respond(['listings'=>listingsByIds($pdo,$stmt->fetchAll(PDO::FETCH_COLUMN))]);
    }
    if ($resource === 'favorites' && $method === 'GET') {
        $current=requireUser(); $stmt=$pdo->prepare('SELECT annonce_id FROM favorites WHERE user_id=? ORDER BY created_at DESC'); $stmt->execute([$current['id']]);
        respond(['listings'=>listingsByIds($pdo,$stmt->fetchAll(PDO::FETCH_COLUMN))]);
    }
    if ($resource === 'favorites' && $id && $method === 'POST') { $current=requireUser(); requireCsrf(); $stmt=$pdo->prepare('INSERT IGNORE INTO favorites (user_id,annonce_id) SELECT ?,id FROM annonce WHERE id=? AND status=\'approved\' AND (date_expiration IS NULL OR date_expiration>=CURDATE())'); $stmt->execute([$current['id'],$id]); respond(['ok'=>true],201); }
    if ($resource === 'favorites' && $id && $method === 'DELETE') { $current=requireUser(); requireCsrf(); $stmt=$pdo->prepare('DELETE FROM favorites WHERE user_id=? AND annonce_id=?'); $stmt->execute([$current['id'],$id]); respond(['ok'=>true]); }

    if ($resource === 'listings' && $id && $sub === 'comments' && $method === 'GET') { $stmt=$pdo->prepare('SELECT c.id,c.user_id,c.parent_comment_id,c.comment_text,c.created_at,u.full_name AS user FROM annonce_comments c JOIN users u ON u.id=c.user_id WHERE c.annonce_id=? ORDER BY c.created_at'); $stmt->execute([$id]); respond(['comments'=>$stmt->fetchAll()]); }
    if ($resource === 'listings' && $id && $sub === 'comments' && $method === 'POST') { $current=requireUser(); requireCsrf(); $data=input(); $text=trim((string)($data['comment']??'')); if($text===''||mb_strlen($text)>3000) respond(['error'=>'Comment must contain 1 to 3000 characters.'],422); $parent=$data['parent_comment_id']??null; $stmt=$pdo->prepare('INSERT INTO annonce_comments (annonce_id,user_id,parent_comment_id,comment_text) VALUES (?,?,?,?)'); $stmt->execute([$id,$current['id'],$parent,$text]); respond(['id'=>(int)$pdo->lastInsertId()],201); }

    if ($resource === 'conversations' && $method === 'GET' && !$id) { $current=requireUser(); $stmt=$pdo->prepare('SELECT c.id,c.annonce_id,c.buyer_id,c.seller_id,c.updated_at,a.title,bu.full_name AS buyer, su.full_name AS seller FROM conversations c JOIN annonce a ON a.id=c.annonce_id JOIN users bu ON bu.id=c.buyer_id JOIN users su ON su.id=c.seller_id WHERE c.buyer_id=? OR c.seller_id=? ORDER BY c.updated_at DESC'); $stmt->execute([$current['id'],$current['id']]); respond(['conversations'=>$stmt->fetchAll()]); }
    if ($resource === 'conversations' && $method === 'POST' && !$id) { $current=requireUser(); requireCsrf(); $data=input(); $adId=(int)($data['annonce_id']??0); $item=listing($pdo,$adId); if(!$item||$item['status']!=='approved') respond(['error'=>'Listing is not available.'],404); if((int)$item['user_id']===(int)$current['id']) respond(['error'=>'You cannot contact yourself.'],422); $stmt=$pdo->prepare('INSERT INTO conversations (annonce_id,buyer_id,seller_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)'); $stmt->execute([$adId,$current['id'],$item['user_id']]); respond(['conversation_id'=>(int)$pdo->lastInsertId()],201); }
    if ($resource === 'conversations' && $id && $sub === 'messages' && $method === 'GET') {
        $current=requireUser();
        $stmt=$pdo->prepare('SELECT c.id AS conversation_exists,m.id,m.sender_id,m.message_text,m.is_read,m.created_at,u.full_name AS sender FROM conversations c LEFT JOIN messages m ON m.conversation_id=c.id LEFT JOIN users u ON u.id=m.sender_id WHERE c.id=? AND (c.buyer_id=? OR c.seller_id=?) ORDER BY m.created_at,m.id');
        $stmt->execute([$id,$current['id'],$current['id']]); $rows=$stmt->fetchAll(); $stmt->closeCursor();
        if(!$rows) respond(['error'=>'Conversation not found.'],404);
        $messages=[];
        foreach($rows as $row) if($row['id']!==null) { unset($row['conversation_exists']); $messages[]=$row; }
        respond(['messages'=>$messages]);
    }
    if ($resource === 'conversations' && $id && $sub === 'messages' && $method === 'POST') {
        $current=requireUser(); requireCsrf(); $data=input(); $text=trim((string)($data['message']??''));
        if($text===''||mb_strlen($text)>5000) respond(['error'=>'Message must contain 1 to 5000 characters.'],422);
        $stmt=$pdo->prepare('INSERT INTO messages (conversation_id,sender_id,message_text) SELECT c.id,?,? FROM conversations c WHERE c.id=? AND (c.buyer_id=? OR c.seller_id=?)');
        $stmt->execute([$current['id'],$text,$id,$current['id'],$current['id']]);
        if($stmt->rowCount()===0) respond(['error'=>'Conversation not found.'],404);
        respond(['id'=>(int)$pdo->lastInsertId(),'sender_id'=>(int)$current['id'],'message_text'=>$text],201);
    }

    if ($resource === 'alerts' && $method === 'GET') { $current=requireUser(); $stmt=$pdo->prepare('SELECT id,search_query,city,max_price,category_id,is_active,created_at FROM search_alerts WHERE user_id=? ORDER BY created_at DESC'); $stmt->execute([$current['id']]); respond(['alerts'=>$stmt->fetchAll()]); }
    if ($resource === 'alerts' && $method === 'POST') { $current=requireUser(); requireCsrf(); $data=input(); $query=trim((string)($data['query']??'')); if($query===''||mb_strlen($query)>255) respond(['error'=>'Enter a search up to 255 characters.'],422); $stmt=$pdo->prepare('INSERT INTO search_alerts (user_id,search_query,city,max_price,category_id) VALUES (?,?,?,?,?)'); $stmt->execute([$current['id'],$query,trim((string)($data['city']??''))?:null,$data['max_price']??null,$data['category_id']??null]); respond(['id'=>(int)$pdo->lastInsertId()],201); }

    if ($resource === 'admin' && $sub === 'mongodb' && $method === 'POST') {
        // Sprint 5: admin-only retry of the MongoDB copy for all approved announcements.
        $current=requireUser(); requireAdmin($current); requireCsrf();
        if (!mongoIsConfigured()) respond(['ok'=>false,'error'=>'MONGODB_URI or the PHP mongodb extension is missing.'],503);
        $report=syncAllApprovedToMongo($pdo);
        $ok=$report['synced']===$report['total'];
        respond(['ok'=>$ok]+$report,$ok?200:503);
    }
    if ($resource === 'admin' && $sub === 'mongodb' && $method === 'GET') {
        // Sprint 5: admin-only connection test for MongoDB Atlas.
        $current=requireUser(); requireAdmin($current);
        if (!mongoIsConfigured()) respond(['ok'=>false,'error'=>'MONGODB_URI or the PHP mongodb extension is missing.'],503);
        try { mongoPing(); mongoEnsureIndexes(); $count=annoncesValideesCollection()->countDocuments(); }
        catch (Throwable $mongoError) { error_log('QuickAnnonces MongoDB ping failed: '.get_class($mongoError).': '.$mongoError->getMessage()); respond(['ok'=>false,'error'=>'MongoDB Atlas connection failed.'],503); }
        respond(['ok'=>true,'database'=>mongoDatabaseName(),'collection'=>MONGODB_COLLECTION_ANNONCES,'documents'=>$count]);
    }
    if ($resource === 'admin' && $sub === 'listings' && $method === 'GET') { $current=requireUser(); requireAdmin($current); $status=$_GET['status']??'pending'; if($status==='all') { $stmt=$pdo->query('SELECT id FROM annonce ORDER BY created_at DESC LIMIT 100'); } else { if(!in_array($status,['pending','approved','rejected','sold','archived','expired'],true)) respond(['error'=>'Invalid status filter.'],422); if($status==='expired') { $stmt=$pdo->query("SELECT id FROM annonce WHERE status='expired' OR (status='approved' AND date_expiration<CURDATE()) ORDER BY created_at DESC LIMIT 100"); } elseif($status==='approved') { $stmt=$pdo->query("SELECT id FROM annonce WHERE status='approved' AND (date_expiration IS NULL OR date_expiration>=CURDATE()) ORDER BY created_at DESC LIMIT 100"); } else { $stmt=$pdo->prepare('SELECT id FROM annonce WHERE status=? ORDER BY created_at DESC LIMIT 100'); $stmt->execute([$status]); } } respond(['listings'=>listingsByIds($pdo,$stmt->fetchAll(PDO::FETCH_COLUMN))]); }
    if ($resource === 'admin' && $sub === 'listings' && $id && $method === 'PATCH') {
        $current=requireUser(); requireAdmin($current); requireCsrf(); $data=input(); $status=$data['status']??'';
        if(!in_array($status,['approved','rejected'],true)) respond(['error'=>'Status must be approved or rejected.'],422);
        if(!listing($pdo,$id)) respond(['error'=>'Listing not found.'],404);
        $pdo->beginTransaction();
        $stmt=$pdo->prepare('UPDATE annonce SET status=?,moderation_note=?,moderated_by=?,moderated_at=NOW() WHERE id=?');
        $stmt->execute([$status,trim((string)($data['moderation_note']??''))?:null,$current['id'],$id]);
        if($status==='approved') setPublicationDates($pdo,$id);
        $pdo->commit();
        // Sprint 5: copy the validated announcement into MongoDB Atlas.
        $result=['listing'=>null];
        if($status==='approved') $result['mongodb_synced']=syncAnnonceValideeToMongo($pdo,$id);
        $result['listing']=listing($pdo,$id);
        respond($result);
    }

    respond(['error'=>'Route not found.'],404);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if (!empty($uploadTransactionOpen)) {
        foreach (($uploadedPublicIds ?? []) as $publicId) {
            try { cloudinary()->uploadApi()->destroy($publicId, ['resource_type' => 'image']); }
            catch (Throwable $cleanupError) {
                error_log('QuickAnnonces Cloudinary cleanup failed: ' . get_class($cleanupError) . ': ' . $cleanupError->getMessage());
            }
        }
    }
    if (!empty($listingSubmissionLock) && isset($pdo) && $pdo instanceof PDO) {
    if ($resource === 'admin' && $sub === 'users' && $id && $method === 'GET') {
        $current = requireUser();
        requireAdmin($current);
        $userStmt = $pdo->prepare('SELECT id, full_name, email, city, role, created_at FROM users WHERE id=?');
        $userStmt->execute([$id]);
        $member = $userStmt->fetch(PDO::FETCH_ASSOC);
        $userStmt->closeCursor();
        if (!$member) respond(['error' => 'Member not found.'], 404);

        $listingStmt = $pdo->prepare('SELECT id FROM annonce WHERE user_id=? ORDER BY created_at DESC, id DESC LIMIT 100');
        $listingStmt->execute([$id]);
        $listingIds = $listingStmt->fetchAll(PDO::FETCH_COLUMN);
        $listingStmt->closeCursor();
        respond(['user' => $member, 'listings' => listingsByIds($pdo, $listingIds)]);
    }
        try { $releaseStmt=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $releaseStmt->execute([$listingSubmissionLock]); $releaseStmt->closeCursor(); }
        catch (Throwable $lockError) { error_log('QuickAnnonces submission lock release failed: ' . get_class($lockError)); }
    }
    error_log(sprintf(
        'QuickAnnonces request failed: %s: %s in %s:%d',
        get_class($e),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine()
    ));
    if ($e instanceof UploadValidationException) respond(['error' => $e->getMessage()], 422);
    respond(['error'=>'The request could not be completed. Check server configuration and try again.'],500);
}

