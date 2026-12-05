<?php
// Guestbook API (PHP + MySQL). Tabel dibuat otomatis saat pertama kali dipanggil.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($data, $code = 200) {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}

$cfg = @include __DIR__ . '/config.php';
if (!is_array($cfg)) out(['error' => 'Guestbook is not configured.'], 500);
if (empty($cfg['dsn']) && (strpos($cfg['db_name'] ?? '', 'XXXX') !== false || ($cfg['db_pass'] ?? '') === 'ISI_PASSWORD_DATABASE'))
  out(['error' => 'Guestbook database is not configured yet.'], 500);

try {
  // 'dsn' hanya dipakai untuk pengujian lokal; di hosting selalu MySQL.
  $pdo = !empty($cfg['dsn'])
    ? new PDO($cfg['dsn'])
    : new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4", $cfg['db_user'], $cfg['db_pass']);
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

  $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  $pdo->exec($mysql
    ? "CREATE TABLE IF NOT EXISTS gb_messages (
         id INT AUTO_INCREMENT PRIMARY KEY,
         name VARCHAR(40) NOT NULL,
         message VARCHAR(600) NOT NULL,
         created_at INT NOT NULL,
         likes INT NOT NULL DEFAULT 0,
         reply TEXT NULL,
         replied_at INT NULL,
         ip_hash CHAR(64) NOT NULL,
         INDEX (created_at)
       ) DEFAULT CHARSET=utf8mb4"
    : "CREATE TABLE IF NOT EXISTS gb_messages (
         id INTEGER PRIMARY KEY AUTOINCREMENT,
         name TEXT NOT NULL, message TEXT NOT NULL, created_at INTEGER NOT NULL,
         likes INTEGER NOT NULL DEFAULT 0, reply TEXT NULL, replied_at INTEGER NULL, ip_hash TEXT NOT NULL)");
  $pdo->exec("CREATE TABLE IF NOT EXISTS gb_likes (
      message_id INT NOT NULL, ip_hash CHAR(64) NOT NULL, PRIMARY KEY (message_id, ip_hash))"
    . ($mysql ? " DEFAULT CHARSET=utf8mb4" : ""));
} catch (Throwable $e) {
  out(['error' => 'Database connection failed.'], 500);
}

function visitor($cfg) {
  $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
  $ip = trim(explode(',', $ip)[0]);
  return hash('sha256', ($cfg['salt'] ?? '') . $ip);
}

function clean($s, $max) {
  $s = (string)$s;
  if (!mb_check_encoding($s, 'UTF-8')) return '';
  $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
  return mb_substr(trim($s), 0, $max);
}

function is_admin($cfg, $pw) {
  $a = (string)($cfg['admin_password'] ?? '');
  return $a !== '' && $a !== 'change-me' && is_string($pw) && hash_equals($a, $pw);
}

function item($r, $liked) {
  return [
    'id' => (int)$r['id'],
    'name' => $r['name'],
    'message' => $r['message'],
    'ts' => (int)$r['created_at'],
    'likes' => (int)$r['likes'],
    'liked' => (bool)$liked,
    'reply' => ($r['reply'] !== null && $r['reply'] !== '')
      ? ['text' => $r['reply'], 'ts' => (int)($r['replied_at'] ?: $r['created_at'])] : null,
  ];
}

$me = visitor($cfg);

try {
  // ---------- LIST ----------
  if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 10)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $st = $pdo->prepare("SELECT id,name,message,created_at,likes,reply,replied_at FROM gb_messages
                         ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset");
    $st->execute();
    $rows = $st->fetchAll();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM gb_messages")->fetchColumn();
    $liked = [];
    if ($rows) {
      $ids = array_map(fn($r) => (int)$r['id'], $rows);
      $q = $pdo->prepare("SELECT message_id FROM gb_likes WHERE ip_hash = ? AND message_id IN (" . implode(',', $ids) . ")");
      $q->execute([$me]);
      $liked = array_flip(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
    }
    out(['items' => array_map(fn($r) => item($r, isset($liked[(int)$r['id']])), $rows), 'total' => $total]);
  }

  if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'Method not allowed.'], 405);

  $raw = file_get_contents('php://input');
  if (strlen($raw) > 10000) out(['error' => 'Request too large.'], 413);
  $in = json_decode($raw, true);
  if (!is_array($in)) out(['error' => 'Invalid request.'], 400);
  $action = $in['action'] ?? '';

  // ---------- ADD ----------
  if ($action === 'add') {
    if (!empty($in['website'])) out(['ok' => true, 'item' => null]); // honeypot: bot
    $name = clean($in['name'] ?? '', 40);
    $msg = clean($in['message'] ?? '', 500);
    if (!preg_match('/^[\p{L}\p{N} ._\-\']{2,40}$/u', $name)) out(['error' => 'Please enter a valid name (2–40 characters, letters and numbers only).'], 400);
    if (mb_strlen($msg) < 2) out(['error' => 'Please write a message.'], 400);
    if (in_array(mb_strtolower($name), ['belva', 'belva dhia haqqina', 'belva dhia', 'admin', 'owner'], true))
      out(['error' => 'That name is reserved. Please use another name.'], 400);
    if (preg_match_all('/https?:\/\/|www\./i', $msg) > 1) out(['error' => 'Please do not include multiple links.'], 400);

    $now = time();
    $c = $pdo->prepare("SELECT COUNT(*) FROM gb_messages WHERE ip_hash = ? AND created_at > ?");
    $c->execute([$me, $now - 3600]);
    if ((int)$c->fetchColumn() >= 5) out(['error' => 'You are posting too fast. Please try again later.'], 429);
    $d = $pdo->prepare("SELECT COUNT(*) FROM gb_messages WHERE ip_hash = ? AND message = ? AND created_at > ?");
    $d->execute([$me, $msg, $now - 86400]);
    if ((int)$d->fetchColumn() > 0) out(['error' => 'You already posted this message.'], 400);

    $pdo->prepare("INSERT INTO gb_messages (name,message,created_at,ip_hash) VALUES (?,?,?,?)")->execute([$name, $msg, $now, $me]);
    $id = (int)$pdo->lastInsertId();
    out(['ok' => true, 'item' => item(['id' => $id, 'name' => $name, 'message' => $msg, 'created_at' => $now,
                                       'likes' => 0, 'reply' => null, 'replied_at' => null], false)]);
  }

  // ---------- LIKE / UNLIKE ----------
  if ($action === 'like') {
    $id = (int)($in['id'] ?? 0);
    $on = !empty($in['on']);
    $e = $pdo->prepare("SELECT likes FROM gb_messages WHERE id = ?");
    $e->execute([$id]);
    if ($e->fetchColumn() === false) out(['error' => 'Message not found.'], 404);
    if ($on) {
      try {
        $pdo->prepare("INSERT INTO gb_likes (message_id, ip_hash) VALUES (?,?)")->execute([$id, $me]);
        $pdo->prepare("UPDATE gb_messages SET likes = likes + 1 WHERE id = ?")->execute([$id]);
      } catch (PDOException $x) { /* sudah pernah like */ }
    } else {
      $del = $pdo->prepare("DELETE FROM gb_likes WHERE message_id = ? AND ip_hash = ?");
      $del->execute([$id, $me]);
      if ($del->rowCount() > 0)
        $pdo->prepare("UPDATE gb_messages SET likes = CASE WHEN likes > 0 THEN likes - 1 ELSE 0 END WHERE id = ?")->execute([$id]);
    }
    $g = $pdo->prepare("SELECT likes FROM gb_messages WHERE id = ?");
    $g->execute([$id]);
    out(['ok' => true, 'likes' => (int)$g->fetchColumn()]);
  }

  // ---------- OWNER ACTIONS ----------
  if (in_array($action, ['login', 'reply', 'delete'], true)) {
    if (!is_admin($cfg, $in['pw'] ?? null)) { sleep(1); out(['error' => 'Wrong password.'], 401); }
    if ($action === 'login') out(['ok' => true]);

    $id = (int)($in['id'] ?? 0);
    if ($action === 'reply') {
      $text = clean($in['text'] ?? '', 500);
      $now = time();
      $pdo->prepare("UPDATE gb_messages SET reply = ?, replied_at = ? WHERE id = ?")
          ->execute([$text === '' ? null : $text, $text === '' ? null : $now, $id]);
      out(['ok' => true, 'reply' => $text === '' ? null : ['text' => $text, 'ts' => $now]]);
    }
    $pdo->prepare("DELETE FROM gb_likes WHERE message_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM gb_messages WHERE id = ?")->execute([$id]);
    out(['ok' => true]);
  }

  out(['error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
  out(['error' => 'Something went wrong. Please try again.'], 500);
}
