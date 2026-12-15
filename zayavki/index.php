<?php
// Закрытая страница заявок: имя и телефон видны только после входа по паролю.
define('V5', 1);
require __DIR__ . '/../api/_lib.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$sess = v5_private_dir() . '/sessions';
if (!is_dir($sess)) @mkdir($sess, 0700, true);
if (is_dir($sess)) session_save_path($sess);
ini_set('session.gc_maxlifetime', (string)(30 * 86400));
session_name('v5z');
session_set_cookie_params(['lifetime' => 30 * 86400, 'path' => '/zayavki/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

$cfg = v5_config();
$err = '';
$id = (int)($_GET['id'] ?? 0);
$self = '/zayavki/' . ($id ? '?id=' . $id : '');

if (isset($_GET['out'])) { $_SESSION = []; session_destroy(); header('Location: /zayavki/'); exit; }

if (empty($_SESSION['ok']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (v5_hit('login', 900, false) >= 5) $err = 'Слишком много попыток. Подождите 15 минут.';
  elseif ($cfg['admin_hash'] !== '' && password_verify((string)($_POST['p'] ?? ''), $cfg['admin_hash'])) {
    session_regenerate_id(true); $_SESSION['ok'] = 1; header('Location: ' . $self); exit;
  } else { v5_hit('login', 900, true); $err = $cfg['admin_hash'] === '' ? 'Пароль ещё не настроен.' : 'Неверный пароль.'; }
}

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$HOW = ['tg' => 'Telegram', 'wa' => 'WhatsApp', 'max' => 'MAX', 'call' => 'Позвонить'];
$FMT = ['group' => 'Мини-группа', 'ind' => 'Индивидуально', 'unknown' => 'Пока не знаю'];

function src($L) {
  if ($L['utm_source']) return $L['utm_source'] . ($L['utm_campaign'] ? ' / ' . $L['utm_campaign'] : '');
  $r = strtolower($L['ref'] ?? '');
  if ($r === '') return 'Прямой заход';
  foreach (['yandex' => 'Яндекс поиск', 'ya.ru' => 'Яндекс поиск', 'google' => 'Google поиск', 't.me' => 'Telegram', 'telegram' => 'Telegram',
    'vk.com' => 'ВКонтакте', 'vk.ru' => 'ВКонтакте', 'whatsapp' => 'WhatsApp', 'wa.me' => 'WhatsApp', 'avito' => 'Авито'] as $k => $v)
    if (strpos($r, $k) !== false) return $v;
  return explode('/', preg_replace('~^https?://~', '', $r))[0];
}

function actions($L) {
  $c = $L['contact']; $out = [];
  if ($c !== '' && $c[0] === '@') return '<a class="b" href="https://t.me/' . h(rawurlencode(substr($c, 1))) . '" target="_blank" rel="noopener">Написать в Telegram</a>';
  $dg = preg_replace('/\D/', '', $c);
  if (strlen($dg) === 11) {
    $out[] = '<a class="b" href="tel:+' . $dg . '">Позвонить</a>';
    $out[] = '<a class="b" href="https://wa.me/' . $dg . '" target="_blank" rel="noopener">WhatsApp</a>';
    $out[] = '<a class="b" href="https://t.me/+' . $dg . '" target="_blank" rel="noopener">Telegram</a>';
  }
  return implode('', $out);
}

$rows = []; $one = null;
if (!empty($_SESSION['ok'])) {
  $db = v5_db();
  v5_flush(3);
  if ($id) { $q = $db->prepare('SELECT * FROM leads WHERE id = ?'); $q->execute([$id]); $one = $q->fetch() ?: null; }
  $rows = $db->query('SELECT * FROM leads ORDER BY id DESC LIMIT 100')->fetchAll();
}

function card($L, $hl, $HOW, $FMT) {
  $when = date('d.m.Y H:i', strtotime($L['created']));
  return '<article class="c' . ($hl ? ' hl' : '') . '" id="z' . (int)$L['id'] . '">'
    . '<div class="top"><b>№' . (int)$L['id'] . '</b><span>' . h($when) . '</span></div>'
    . '<div class="nm">' . h($L['name']) . '</div>'
    . '<div class="ct">' . h($L['contact']) . '</div>'
    . '<div class="act">' . actions($L) . '</div>'
    . '<dl><dt>Как связаться</dt><dd>' . h($HOW[$L['how']] ?? '—') . '</dd>'
    . '<dt>Формат</dt><dd>' . h($FMT[$L['format']] ?? '—') . ($L['grade'] ? ', ' . h($L['grade']) . ' класс' : '') . '</dd>'
    . '<dt>Оценка сейчас</dt><dd>' . h($L['mark'] ?: '—') . '</dd>'
    . '<dt>Откуда</dt><dd>' . h(src($L)) . '</dd>'
    . (!$L['notified'] ? '<dt>Таблица</dt><dd class="warn">ещё не дошла, пробуем снова</dd>' : '')
    . '</dl></article>';
}
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Заявки · 5 в квадрате</title>
<link rel="icon" href="/favicon-tech.ico" sizes="32x32"><link rel="icon" type="image/svg+xml" href="/favicon-tech.svg"><link rel="icon" type="image/png" sizes="192x192" href="/favicon-tech-192.png"><link rel="stylesheet" href="/fonts/manrope.css">
<style>
:root{--ink:#0F1E45;--soft:#4A5472;--mute:#666E8A;--line:#E4E7EE;--y:#FFD028;--bg:#EEF0F4}
*{box-sizing:border-box;margin:0}
body{background:var(--bg);color:var(--ink);font:500 16px/1.45 Manrope,system-ui,sans-serif;padding:16px}
.w{max-width:720px;margin:0 auto}
header{display:flex;align-items:center;justify-content:space-between;margin:4px 0 16px}
h1{font-size:22px;font-weight:800}
a{color:inherit}
.out{color:var(--mute);font-size:14px}
.c{background:#fff;border-radius:20px;padding:18px;margin-bottom:12px;box-shadow:0 1px 2px rgba(15,30,69,.06)}
.c.hl{outline:3px solid var(--y)}
.top{display:flex;justify-content:space-between;color:var(--mute);font-size:14px}
.top b{color:var(--ink)}
.nm{font-size:20px;font-weight:800;margin-top:6px}
.ct{font-size:18px;font-weight:700;margin-top:2px;word-break:break-all}
.act{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
.b{display:inline-flex;align-items:center;height:40px;padding:0 16px;border-radius:999px;background:var(--ink);color:#fff;text-decoration:none;font-weight:700;font-size:15px}
.b:first-child{background:var(--y);color:var(--ink)}
dl{display:grid;grid-template-columns:auto 1fr;gap:4px 14px;font-size:15px}
dt{color:var(--mute)}
.warn{color:#B4451C}
.sub{color:var(--mute);font-size:14px;margin:20px 0 10px}
form{background:#fff;border-radius:20px;padding:24px;max-width:380px;margin:12vh auto 0}
form h1{margin-bottom:14px}
input{width:100%;height:48px;border:1px solid #CCD2DE;border-radius:14px;padding:0 14px;font:inherit}
button{margin-top:12px;width:100%;height:48px;border:0;border-radius:999px;background:var(--ink);color:#fff;font:700 16px Manrope,system-ui,sans-serif;cursor:pointer}
.e{color:#B4451C;margin-top:10px;font-size:15px}
.empty{color:var(--mute);text-align:center;padding:40px 0}
</style></head><body><div class="w">
<?php if (empty($_SESSION['ok'])): ?>
<form method="post" action="<?= h($self) ?>"><h1>Заявки</h1>
<input type="password" name="p" placeholder="Пароль" autocomplete="current-password" autofocus required>
<button type="submit">Войти</button><?= $err ? '<p class="e">' . h($err) . '</p>' : '' ?></form>
<?php else: ?>
<header><h1>Заявки</h1><a class="out" href="/zayavki/?out=1">Выйти</a></header>
<?php
if ($id && $one) echo card($one, true, $HOW, $FMT) . '<p class="sub">Все заявки</p>';
elseif ($id) echo '<p class="e">Заявки №' . $id . ' нет.</p>';
if (!$rows) echo '<p class="empty">Пока заявок нет.</p>';
foreach ($rows as $L) if (!$one || $L['id'] != $one['id']) echo card($L, false, $HOW, $FMT);
?>
<?php endif; ?>
</div></body></html>
