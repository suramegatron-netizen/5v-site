<?php
// Приём заявки с формы сайта (POST, JSON). Ответ сразу, уведомление в таблицу/Telegram — после ответа.
define('V5', 1);
require __DIR__ . '/_lib.php';
header('X-Robots-Tag: noindex, nofollow');

// Самопроверка для выкладки: только да/нет, без данных.
if (($_GET['check'] ?? '') === '1') {
  $c = v5_config();
  $r = ['php' => PHP_VERSION, 'sqlite' => extension_loaded('pdo_sqlite'), 'curl' => function_exists('curl_init'),
    'config' => $c['admin_hash'] !== '', 'sheet' => $c['sheet_endpoint'] !== ''];
  try { v5_db(); $r['db'] = true; } catch (Throwable $e) { $r['db'] = false; }
  // Резервная копия: сделать, если пора, и показать только время и счётчики.
  try { v5_backup(); } catch (Throwable $e) {}
  $b = v5_backup_status();
  $r['backup'] = ['local_at' => $b['local_at'] ?? null, 'local_count' => $b['local_count'] ?? 0,
    'disk_set' => !empty($c['yadisk_pass']), 'disk_ok' => $b['disk_ok'] ?? null, 'disk_at' => $b['disk_at'] ?? null,
    'disk_code' => $b['disk_code'] ?? null];
  v5_json($r);
  exit;
}

// Для таблицы: удалена ли заявка №N у нас (да/нет, больше ничего).
if (isset($_GET['gone'])) {
  $n = (int)$_GET['gone'];
  $db = v5_db();
  $a = $db->prepare('SELECT 1 FROM deleted WHERE id = ?'); $a->execute([$n]);
  $b = $db->prepare('SELECT 1 FROM leads WHERE id = ?'); $b->execute([$n]);
  v5_json(['gone' => $n > 0 && (bool)$a->fetchColumn() && !$b->fetchColumn()]);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { v5_json(['ok' => false, 'error' => 'method'], 405); exit; }

try {
  $raw = file_get_contents('php://input', false, null, 0, 20000);
  $d = json_decode((string)$raw, true);
  if (!is_array($d)) { v5_json(['ok' => false, 'error' => 'bad'], 400); exit; }
  if (!empty($d['website'])) { v5_json(['ok' => true]); exit; } // ловушка для спам-ботов

  $name = v5_clip($d['name'] ?? '', 80);
  $contact = v5_clip($d['contact'] ?? '', 40);
  if ($name === '' || $contact === '') { v5_json(['ok' => false, 'error' => 'empty'], 400); exit; }
  // Не через форму (скрипт шлёт прямо на сервер, например «бомбер» с чужим номером): молча не принимаем.
  $why = v5_lead_check($d, $_SERVER['HTTP_ORIGIN'] ?? '');
  if ($why !== '') { v5_spam_log($why); v5_json(['ok' => true]); exit; }
  if (v5_hit('lead', 3600) >= 10) { v5_json(['ok' => false, 'error' => 'often'], 429); exit; }

  $how = ($d['how'] ?? '') === 'call' ? 'call' : '';
  $app = in_array($d['app'] ?? '', ['tg', 'wa', 'max'], true) ? $d['app'] : '';
  $L = [
    'created' => date('Y-m-d H:i:s'), 'name' => $name, 'contact' => $contact,
    'how' => $how ?: ($app ?: ''), 'app' => $app,
    'format' => in_array($d['format'] ?? '', ['group', 'ind', 'unknown'], true) ? $d['format'] : '',
    'grade' => v5_clip($d['grade'] ?? '', 4), 'mark' => v5_clip($d['mark'] ?? '', 10),
  ];
  foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $k) $L[$k] = v5_clip($d[$k] ?? '', 100);
  $L['ref'] = v5_clip($d['ref'] ?? '', 200);
  $L['page'] = v5_clip($d['page'] ?? '', 200);

  $db = v5_db();
  $cols = array_keys($L);
  $db->prepare('INSERT INTO leads (' . implode(',', $cols) . ') VALUES (' . rtrim(str_repeat('?,', count($cols)), ',') . ')')
     ->execute(array_values($L));
  $L['id'] = (int)$db->lastInsertId();

  v5_json(['ok' => true, 'id' => $L['id']]);
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  else { @ob_flush(); @flush(); }
  ignore_user_abort(true);

  $ok = v5_notify($L);
  $db->prepare('UPDATE leads SET notified = ?, tries = 1 WHERE id = ?')->execute([$ok ? 1 : 0, $L['id']]);
  v5_flush(3);
  v5_backup();
} catch (Throwable $e) {
  if (!headers_sent()) v5_json(['ok' => false, 'error' => 'server'], 500);
}
