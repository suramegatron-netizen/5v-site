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
  // Что было после заявки (кнопки в карточке): шаг 0–4, причина отказа, тариф и сумма в месяц. Без имён и телефонов.
  $db->exec('CREATE TABLE IF NOT EXISTS fun (id INTEGER PRIMARY KEY, fs INTEGER NOT NULL DEFAULT 0, fx INTEGER NOT NULL DEFAULT 0, fp TEXT NOT NULL DEFAULT \'\', fr INTEGER NOT NULL DEFAULT 0, at TEXT NOT NULL)');
  // Журнал нажатий: каждое нажатие — новая строчка (номер заявки, шаг, причина, тариф, сумма, когда). Ничего не стирается, кроме удаления самой заявки.
  $db->exec('CREATE TABLE IF NOT EXISTS fun_log (n INTEGER PRIMARY KEY AUTOINCREMENT, id INTEGER NOT NULL, fs INTEGER NOT NULL, fx INTEGER NOT NULL, fp TEXT NOT NULL, fr INTEGER NOT NULL, at TEXT NOT NULL)');
  $db->exec('CREATE INDEX IF NOT EXISTS fun_log_id ON fun_log(id, n)');
  // Один раз: отметки, сделанные до появления журнала, переносим в него с их датой.
  if (!(int)$db->query('SELECT COUNT(*) FROM fun_log')->fetchColumn())
    $db->exec('INSERT INTO fun_log (id, fs, fx, fp, fr, at) SELECT id, fs, fx, fp, fr, at FROM fun ORDER BY at, id');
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
  $db->prepare('DELETE FROM fun WHERE id = ?')->execute([(int)$id]);
  $db->prepare('DELETE FROM fun_log WHERE id = ?')->execute([(int)$id]);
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

// Шаги после заявки. До разговора отказ бывает только «не отвечает» или «другое»: остальные причины узнают в разговоре.
const V5_FUN_REASON = [1 => 'не отвечает', 2 => 'дорого', 3 => 'не подошло время', 4 => 'не тот класс', 5 => 'передумали', 6 => 'другое'];
const V5_FUN_STEP = [1 => 'Связались', 2 => 'Пробный назначен', 3 => 'Пробный прошёл', 4 => 'Оплатил'];
function v5_fun_price($fp) {
  if ($fp === 'g') return 10800;
  if (preg_match('/^i([2-7])$/', (string)$fp, $m)) { $n = (int)$m[1]; return [2 => 2000, 3 => 1800, 4 => 1700, 5 => 1650, 6 => 1600, 7 => 1550][$n] * $n * 4; }
  return 0;
}
// Записать шаг по заявке. Возвращает новое состояние или null, если так нельзя (нет заявки, неверные данные).
function v5_fun_set($id, $fs, $fx, $fp) {
  $id = (int)$id; $fs = (int)$fs; $fx = (int)$fx; $fp = (string)$fp;
  if ($fs < 0 || $fs > 4 || ($fx !== 0 && !isset(V5_FUN_REASON[$fx]))) return null;
  if ($fx !== 0 && $fs === 0 && $fx !== 1 && $fx !== 6) return null;
  if ($fs === 4) { if ($fx !== 0 || !v5_fun_price($fp)) return null; } else $fp = '';
  $fr = v5_fun_price($fp);
  $db = v5_db();
  $q = $db->prepare('SELECT 1 FROM leads WHERE id = ?'); $q->execute([$id]); $ok = (bool)$q->fetchColumn(); $q->closeCursor();
  if (!$ok) return null;
  $at = date('Y-m-d H:i:s');
  $db->beginTransaction();
  $db->prepare('INSERT OR REPLACE INTO fun (id, fs, fx, fp, fr, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $fs, $fx, $fp, $fr, $at]);
  $db->prepare('INSERT INTO fun_log (id, fs, fx, fp, fr, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $fs, $fx, $fp, $fr, $at]);
  $db->commit();
  return ['fs' => $fs, 'fx' => $fx, 'fp' => $fp, 'fr' => $fr];
}

// Заявка настоящая, только если пришла со страницы нашего сайта и заполнена так, как это делает форма.
// Возвращает '' если всё в порядке, иначе короткую причину (без личных данных).
function v5_lead_check($d, $origin) {
  if (!preg_match('~^https://(www\.)?5vkvadrate\.ru$~', (string)$origin)) return 'origin';
  $how = $d['how'] ?? ''; $app = $d['app'] ?? '';
  if ($how !== 'call' && !in_array($app, ['tg', 'wa', 'max'], true)) return 'how';
  $c = trim((string)($d['contact'] ?? ''));
  if (!preg_match('/^@[A-Za-z0-9_]{5,32}$/', $c) && strlen(preg_replace('/\D/', '', $c)) !== 11) return 'contact';
  return '';
}

// Отклонённые заявки: только время и причина, без имени и телефона; храним 90 дней.
function v5_spam_log($why) {
  try {
    $db = v5_db();
    $db->exec('CREATE TABLE IF NOT EXISTS spam (t INTEGER NOT NULL, why TEXT NOT NULL)');
    $db->prepare('INSERT INTO spam (t, why) VALUES (?, ?)')->execute([time(), $why]);
    $db->prepare('DELETE FROM spam WHERE t < ?')->execute([time() - 90 * 86400]);
  } catch (Throwable $e) {}
}

function v5_json($a, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($a, JSON_UNESCAPED_UNICODE);
}

// Резервные копии базы заявок (политика, п. 9.1).
// 1) Раз в сутки копия в ~/5v-private/backups/ (вне сайта), хранятся 14 последних.
// 2) Если задан пароль приложения Яндекса (секрет YADISK_PASSWORD), та же копия уходит на Яндекс Диск
//    ящика info@ в папку 5v-backups: 28 файлов по кругу (leads-01 … leads-28), каждый перезаписывается ровно через 28 дней.
//    Так удалённая заявка гарантированно исчезает из всех копий не позже чем через 28 дней (152-ФЗ: 30 дней).
// Запускается попутно (проверка выкладки, новая заявка, страница заявок) и раз в сутки по расписанию GitHub.
function v5_backup_dir() { return v5_private_dir() . '/backups'; }

function v5_backup_status() {
  $f = v5_backup_dir() . '/status.json';
  $s = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  return is_array($s) ? $s : [];
}

function v5_backup($force = false, $disk = true) {
  $dir = v5_backup_dir();
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  $lock = @fopen($dir . '/.lock', 'c');
  if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return false;
  try {
    $st = v5_backup_status();
    $files = glob($dir . '/leads-*.sqlite*') ?: [];
    sort($files);
    $last = $files ? filemtime(end($files)) : 0;
    if ($force || time() - $last >= 20 * 3600) {
      $tmp = $dir . '/.tmp-' . getmypid() . '.sqlite';
      @unlink($tmp);
      try { v5_db()->exec('VACUUM INTO ' . v5_db()->quote($tmp)); }
      catch (Throwable $e) { @copy(v5_private_dir() . '/leads.sqlite', $tmp); }
      if (!is_file($tmp) || filesize($tmp) === 0) { @unlink($tmp); return false; }
      $raw = file_get_contents($tmp);
      @unlink($tmp);
      $gz = function_exists('gzencode');
      $data = $gz ? gzencode($raw, 9) : $raw;
      $name = 'leads-' . date('Y-m-d_His') . ($gz ? '.sqlite.gz' : '.sqlite');
      file_put_contents($dir . '/' . $name, $data);
      @chmod($dir . '/' . $name, 0600);
      $files = glob($dir . '/leads-*.sqlite*') ?: [];
      sort($files);
      while (count($files) > 14) @unlink(array_shift($files));
      $st['local_at'] = date('Y-m-d H:i:s');
      $st['local_count'] = count($files);
      $st['disk_ok'] = null; // эту копию на Диск ещё не отправляли
    }
    // Диск: отправляем свежую копию; если не вышло, пробуем снова не чаще раза в час.
    $cfg = v5_config();
    if ($disk && !empty($cfg['yadisk_pass']) && empty($st['disk_ok'])
        && (empty($st['disk_try']) || time() - strtotime($st['disk_try']) >= 3600 || $st['disk_ok'] === null)) {
      $files = glob($dir . '/leads-*.sqlite*') ?: [];
      sort($files);
      if ($files) {
        $f = end($files);
        $ext = substr($f, -3) === '.gz' ? '.sqlite.gz' : '.sqlite';
        $slot = intdiv(time() + 3 * 3600, 86400) % 28 + 1; // номер дня по кругу 1…28, по московскому времени
        $code = v5_disk_put(sprintf('leads-%02d', $slot) . $ext, (string)file_get_contents($f));
        $st['disk_try'] = date('Y-m-d H:i:s');
        $st['disk_code'] = $code;
        $st['disk_ok'] = $code >= 200 && $code < 300;
        if ($st['disk_ok']) $st['disk_at'] = $st['disk_try'];
      }
    }
    file_put_contents($dir . '/status.json', json_encode($st, JSON_UNESCAPED_UNICODE));
    return true;
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
}

// Кладём файл на Яндекс Диск по WebDAV. Возвращает HTTP-код (0 — нет связи).
function v5_disk_put($name, $data) {
  $cfg = v5_config();
  if (empty($cfg['yadisk_pass']) || !function_exists('curl_init')) return 0;
  $user = $cfg['yadisk_user'] ?: 'info@5vkvadrate.ru';
  $base = rtrim($cfg['yadisk_url'] ?? 'https://webdav.yandex.ru', '/') . '/5v-backups/';
  $req = function ($method, $url, $body = null) use ($user, $cfg) {
    $ch = curl_init($url);
    $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERPWD => $user . ':' . $cfg['yadisk_pass'],
      CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10];
    if ($body !== null) { $o[CURLOPT_POSTFIELDS] = $body; $o[CURLOPT_HTTPHEADER] = ['Content-Type: application/octet-stream']; }
    curl_setopt_array($ch, $o);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
  };
  $req('MKCOL', $base); // папка уже есть — Диск ответит 405, это нормально
  return $req('PUT', $base . rawurlencode($name), $data);
}
