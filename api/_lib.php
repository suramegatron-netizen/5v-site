<?php
// «5 в квадрате»: общий код приёма заявок. Личные данные хранятся только здесь, на сервере в России.
// Настройки и база лежат ВНЕ папки сайта: ~/5v-private/ (config.php кладёт выкладка с GitHub, пароль там только в виде хеша).
if (!defined('V5')) { http_response_code(404); exit; }

date_default_timezone_set('Europe/Moscow');

function v5_private_dir() { return dirname(__DIR__, 3) . '/5v-private'; }

function v5_config() {
  static $c = null;
  if ($c !== null) return $c;
  $f = v5_private_dir() . '/config.php';
  $c = is_file($f) ? (include $f) : [];
  if (!is_array($c)) $c = [];
  $c += ['admin_hash' => '', 'sheet_endpoint' => '', 'site' => 'https://5vkvadrate.ru'];
  return $c;
}

function v5_db() {
  static $db = null;
  if ($db) return $db;
  $dir = v5_private_dir();
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  $db = new PDO('sqlite:' . $dir . '/leads.sqlite');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $db->exec('PRAGMA busy_timeout=5000');
  $db->exec('CREATE TABLE IF NOT EXISTS leads (
    id INTEGER PRIMARY KEY AUTOINCREMENT, created TEXT NOT NULL,
    name TEXT, contact TEXT, how TEXT, app TEXT, format TEXT, grade TEXT, mark TEXT,
    utm_source TEXT, utm_medium TEXT, utm_campaign TEXT, utm_content TEXT, utm_term TEXT,
    ref TEXT, page TEXT, notified INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0)');
  $db->exec('CREATE TABLE IF NOT EXISTS deleted (id INTEGER PRIMARY KEY, at TEXT NOT NULL, synced INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0)');
  $db->exec('CREATE TABLE IF NOT EXISTS hits (k TEXT NOT NULL, t INTEGER NOT NULL)');
  $db->exec('CREATE INDEX IF NOT EXISTS hits_k ON hits(k, t)');
  return $db;
}

function v5_clip($v, $n) { return mb_substr(trim((string)($v ?? '')), 0, $n); }

// Сколько раз ключ встречался за последние $sec секунд (и запоминаем этот раз). IP храним только в виде хеша.
function v5_hit($kind, $sec, $remember = true) {
  $db = v5_db();
  $k = $kind . ':' . substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|5v'), 0, 20);
  $now = time();
  $db->prepare('DELETE FROM hits WHERE t < ?')->execute([$now - 86400]);
  $q = $db->prepare('SELECT COUNT(*) FROM hits WHERE k = ? AND t > ?');
  $q->execute([$k, $now - $sec]);
  $n = (int)$q->fetchColumn();
  if ($remember) $db->prepare('INSERT INTO hits(k, t) VALUES(?, ?)')->execute([$k, $now]);
  return $n;
}

function v5_link($id) { return rtrim(v5_config()['site'], '/') . '/zayavki/?id=' . (int)$id; }

function v5_post_sheet(array $d) {
  $ep = v5_config()['sheet_endpoint'];
  if (!$ep || !function_exists('curl_init')) return null;
  $ch = curl_init($ep);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($d, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER => ['Content-Type: text/plain;charset=utf-8'], CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 6]);
  $r = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $j = json_decode((string)$r, true);
  return ($code === 200 && is_array($j)) ? $j : null;
}

// Удаление заявки: стираем у себя и просим таблицу убрать строку и сообщение в Telegram.
// Таблица перед удалением сама спрашивает у нас (/api/lead.php?gone=N), что заявка действительно удалена.
function v5_delete($id) {
  $db = v5_db();
  $db->prepare('DELETE FROM leads WHERE id = ?')->execute([(int)$id]);
  $db->prepare('INSERT OR IGNORE INTO deleted(id, at) VALUES(?, ?)')->execute([(int)$id, date('Y-m-d H:i:s')]);
  return v5_sync_delete($id);
}
function v5_sync_delete($id) {
  $j = v5_post_sheet(['v' => 3, 'action' => 'delete', 'lead_id' => (int)$id]);
  $ok = is_array($j) && !empty($j['ok']);
  v5_db()->prepare('UPDATE deleted SET synced = ?, tries = tries + 1 WHERE id = ?')->execute([$ok ? 1 : 0, (int)$id]);
  return $ok;
}

// В таблицу и в Telegram уходит заявка БЕЗ имени и телефона: номер, ссылка, формат, класс, источник.
function v5_notify(array $L) {
  $ep = v5_config()['sheet_endpoint'];
  if (!$ep || !function_exists('curl_init')) return false;
  $d = [
    'v' => 2, 'lead_id' => (int)$L['id'], 'link' => v5_link($L['id']), 'when' => date('d.m.Y H:i', strtotime($L['created'])),
    'how' => $L['how'], 'app' => $L['app'], 'format' => $L['format'], 'grade' => $L['grade'], 'mark' => $L['mark'],
    'utm_source' => $L['utm_source'], 'utm_medium' => $L['utm_medium'], 'utm_campaign' => $L['utm_campaign'],
    'utm_content' => $L['utm_content'], 'utm_term' => $L['utm_term'], 'ref' => $L['ref'], 'page' => $L['page'],
  ];
  $ch = curl_init($ep);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($d, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER => ['Content-Type: text/plain;charset=utf-8'], CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6]);
  $r = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $j = json_decode((string)$r, true);
  return $code === 200 && is_array($j) && !empty($j['ok']);
}

// Досылаем то, что не ушло в таблицу/Telegram (не чаще 10 попыток, только свежие заявки).
function v5_flush($limit = 5) {
  $db = v5_db();
  $q = $db->prepare("SELECT * FROM leads WHERE notified = 0 AND tries < 10 AND created > ? ORDER BY id LIMIT " . (int)$limit);
  $q->execute([date('Y-m-d H:i:s', time() - 7 * 86400)]);
  foreach ($q->fetchAll() as $L) {
    $ok = v5_notify($L);
    $db->prepare('UPDATE leads SET notified = ?, tries = tries + 1 WHERE id = ?')->execute([$ok ? 1 : 0, $L['id']]);
  }
  // и удаления, которые не дошли до таблицы/Telegram
  $q = $db->query('SELECT id FROM deleted WHERE synced = 0 AND tries < 40 ORDER BY id LIMIT 3');
  foreach ($q->fetchAll() as $D) v5_sync_delete($D['id']);
}

function v5_json($a, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($a, JSON_UNESCAPED_UNICODE);
}
