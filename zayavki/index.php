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

if (!empty($_SESSION['ok']) && empty($_SESSION['t'])) $_SESSION['t'] = bin2hex(random_bytes(16));

// Удаление заявки (только после входа, с защитным ключом формы)
if (!empty($_SESSION['ok']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['del'])) {
  $d = (int)$_POST['del'];
  if ($d > 0 && hash_equals((string)($_SESSION['t'] ?? ''), (string)($_POST['t'] ?? ''))) {
    $ok = v5_delete($d);
    header('Location: /zayavki/?deleted=' . $d . '&s=' . ($ok ? 1 : 0)); exit;
  }
  header('Location: /zayavki/'); exit;
}

// Шаг после заявки: кнопка в карточке, ответ — новое состояние (страница не перезагружается).
if (!empty($_SESSION['ok']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fun'])) {
  $r = null;
  if (hash_equals((string)($_SESSION['t'] ?? ''), (string)($_POST['t'] ?? '')))
    try { $r = v5_fun_set((int)$_POST['fun'], $_POST['fs'] ?? -1, $_POST['fx'] ?? 0, $_POST['fp'] ?? ''); } catch (Throwable $e) { $r = null; }
  v5_json($r ? ['ok' => true] + $r : ['ok' => false], $r ? 200 : 400); exit;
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

$rows = []; $one = null; $FN = [];
if (!empty($_SESSION['ok'])) {
  $db = v5_db();
  v5_flush(3);
  try { v5_backup(false, false); } catch (Throwable $e) {} // только копия на хостинге, без Диска, чтобы страница не ждала
  if ($id) { $q = $db->prepare('SELECT * FROM leads WHERE id = ?'); $q->execute([$id]); $one = $q->fetch() ?: null; }
  $rows = $db->query('SELECT * FROM leads ORDER BY id DESC LIMIT 100')->fetchAll();
  $ids = array_merge(array_column($rows, 'id'), $one ? [(int)$one['id']] : []);
  if ($ids) { $q = $db->query('SELECT id, fs, fx, fp, fr FROM fun WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    foreach ($q->fetchAll() as $r) $FN[(int)$r['id']] = $r; $q->closeCursor(); }
}

function fun_label($f) {
  $fs = (int)$f['fs']; $fx = (int)$f['fx'];
  if ($fx) return 'Отказ · ' . (V5_FUN_REASON[$fx] ?? '');
  if ($fs === 4) return 'Оплатил · ' . ($f['fp'] === 'g' ? 'группа' : 'индивидуально');
  return $fs ? V5_FUN_STEP[$fs] : 'не отмечено';
}
function fun_block($L) {
  global $FN;
  $f = $FN[(int)$L['id']] ?? ['fs' => 0, 'fx' => 0, 'fp' => '', 'fr' => 0];
  return '<details class="fun" data-id="' . (int)$L['id'] . '" data-fs="' . (int)$f['fs'] . '" data-fx="' . (int)$f['fx'] . '" data-fp="' . h($f['fp']) . '" data-fr="' . (int)$f['fr'] . '">'
    . '<summary><span class="ar" aria-hidden="true"></span>Что дальше<span class="st' . ((int)$f['fx'] ? ' rx' : ((int)$f['fs'] === 4 ? ' pd' : '')) . '">' . h(fun_label($f)) . '</span></summary><div class="fb"></div></details>';
}
function card($L, $hl, $HOW, $FMT) {
  $del = '<form class="del" method="post" action="/zayavki/"><input type="hidden" name="del" value="' . (int)$L['id'] . '">'
    . '<input type="hidden" name="t" value="' . h($_SESSION['t'] ?? '') . '">'
    . '<button type="button" class="dl" data-id="' . (int)$L['id'] . '">Удалить заявку</button></form>';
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
    . '</dl>' . fun_block($L) . $del . '</article>';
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
form.del{display:flex;justify-content:flex-end;background:none;padding:0;max-width:none;margin:8px 0 -6px;border-radius:0}
.dl{all:unset;cursor:pointer;color:#9AA1B5;font-size:13px;font-weight:600;padding:4px 2px}
.dl:hover{color:#B4451C;text-decoration:underline;text-underline-offset:3px}
.dl:focus-visible{outline:2px solid var(--ink);outline-offset:2px;border-radius:4px}
.ok{background:#fff;border-radius:16px;padding:12px 16px;margin-bottom:12px;font-size:15px;border-left:4px solid var(--y)}
dialog{margin:auto;border:0;border-radius:22px;padding:24px;max-width:380px;width:calc(100% - 32px);color:var(--ink);box-shadow:0 20px 60px rgba(15,30,69,.3)}
dialog::backdrop{background:rgba(15,30,69,.45)}
dialog h2{font-size:20px;font-weight:800;margin-bottom:8px}
dialog p{color:var(--soft);font-size:15px}
dialog .bt{display:flex;gap:10px;margin-top:20px}
dialog .bt button{margin:0;flex:1}
dialog .no{background:#EEF0F4;color:var(--ink)}
dialog .yes{background:#D64545}
dialog .yes[disabled]{opacity:.7;cursor:default}
.fun{margin-top:14px;border-top:1px dashed #D5DAE4;padding-top:10px}
.fun summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:800;font-size:15px;padding:4px 0;-webkit-tap-highlight-color:transparent}
.fun summary::-webkit-details-marker{display:none}
.fun summary:focus-visible{outline:2px solid var(--ink);outline-offset:3px;border-radius:6px}
.fun .ar{width:18px;height:18px;flex:none;display:grid;place-items:center;transition:transform .18s}
.fun .ar::before{content:"";width:6px;height:6px;border-right:2px solid var(--ink);border-bottom:2px solid var(--ink);transform:rotate(-45deg);margin-left:-3px}
.fun[open] .ar{transform:rotate(90deg)}
.fun .st{margin-left:auto;font-size:13px;font-weight:700;color:var(--soft);background:#EEF0F4;border-radius:999px;padding:3px 10px}
.fun .st.pd{background:var(--y);color:var(--ink)}.fun .st.rx{background:#FBE3E2;color:#A3221F}
.fb{padding:8px 0 2px}
.steps{list-style:none;padding:0;margin:0}
.steps li{position:relative;padding:0 0 14px 40px;min-height:44px}
.steps li:not(:last-child)::before{content:"";position:absolute;left:13px;top:30px;bottom:2px;border-left:2px dashed #C9CFDB}
.steps li.ln::before{border-left-style:solid;border-color:var(--ink)}
.sb{all:unset;cursor:pointer;display:flex;align-items:center;min-height:30px;font-weight:700;font-size:15px;-webkit-tap-highlight-color:transparent}
.sb:focus-visible{outline:2px solid var(--ink);outline-offset:3px;border-radius:6px}
.sb i{position:absolute;left:0;top:0;width:28px;height:28px;border-radius:50%;border:2px solid #C9CFDB;background:#fff;box-sizing:border-box;display:grid;place-items:center;font-style:normal;font-size:13px;font-weight:800;color:var(--mute)}
.dn .sb i{background:var(--ink);border-color:var(--ink);color:#fff}
.dn.pay .sb i{background:var(--y);border-color:var(--y);color:var(--ink)}
.sb small{display:block;font-size:13px;font-weight:600;color:var(--soft)}
.off .sb{cursor:default;color:#A6ACBD}
.hint{font-size:12.5px;color:var(--mute);margin-top:2px}
.ch{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
.chip{all:unset;cursor:pointer;height:36px;padding:0 14px;border-radius:999px;background:#EEF0F4;font-size:14px;font-weight:700;display:inline-flex;align-items:center;-webkit-tap-highlight-color:transparent}
.chip.on{background:var(--ink);color:#fff}
.chip:focus-visible{outline:2px solid var(--ink);outline-offset:2px}
.sum{margin-top:10px;font-size:15px;font-weight:800}
.go{all:unset;cursor:pointer;margin-top:10px;height:40px;padding:0 18px;border-radius:999px;background:var(--y);color:var(--ink);font-weight:800;font-size:15px;display:inline-flex;align-items:center}
.go[disabled]{opacity:.45;cursor:default}
.rxrow{border-top:1px solid var(--line);padding-top:12px;margin-top:2px}
.rxb{all:unset;cursor:pointer;font-size:14px;font-weight:700;color:#B4451C;padding:4px 0}
.rxb:focus-visible{outline:2px solid var(--ink);outline-offset:2px;border-radius:4px}
.rxon{display:flex;align-items:center;justify-content:space-between;gap:10px;font-size:15px;font-weight:700;color:#A3221F}
.rxon .rxb{color:var(--soft);font-weight:600;white-space:nowrap;flex:none}
.fb.busy{opacity:.55;pointer-events:none}
.fmsg{font-size:13px;color:#B4451C;margin-top:8px}
</style></head><body><div class="w">
<?php if (empty($_SESSION['ok'])): ?>
<form method="post" action="<?= h($self) ?>"><h1>Заявки</h1>
<input type="password" name="p" placeholder="Пароль" autocomplete="current-password" autofocus required>
<button type="submit">Войти</button><?= $err ? '<p class="e">' . h($err) . '</p>' : '' ?></form>
<?php else: ?>
<header><h1>Заявки</h1><a class="out" href="/zayavki/?out=1">Выйти</a></header>
<?php
$dn = (int)($_GET['deleted'] ?? 0);
if ($dn) echo '<p class="ok">' . (($_GET['s'] ?? '') === '1'
  ? 'Заявка №' . $dn . ' удалена здесь, в таблице и в Telegram.'
  : 'Заявка №' . $dn . ' удалена здесь. Из таблицы и Telegram она удалится автоматически чуть позже.') . '</p>';
if ($id && $one) echo card($one, true, $HOW, $FMT) . '<p class="sub">Все заявки</p>';
elseif ($id) echo '<p class="e">Заявки №' . $id . ' нет.</p>';
if (!$rows) echo '<p class="empty">Пока заявок нет.</p>';
foreach ($rows as $L) if (!$one || $L['id'] != $one['id']) echo card($L, false, $HOW, $FMT);
?>
<dialog id="dlg" aria-labelledby="dlg-h"><h2 id="dlg-h">Удалить заявку?</h2>
<p>Она исчезнет отсюда, из таблицы и из Telegram. Вернуть её будет нельзя.</p>
<div class="bt"><button type="button" class="no" autofocus>Отмена</button><button type="button" class="yes">Удалить</button></div></dialog>
<script>(function(){var d=document.getElementById('dlg'),f=null;if(!d||!d.showModal)return;
document.addEventListener('click',function(e){var b=e.target.closest('.dl');if(!b)return;f=b.form;
 d.querySelector('h2').textContent='Удалить заявку №'+b.dataset.id+'?';var y=d.querySelector('.yes');y.disabled=false;y.textContent='Удалить';d.showModal()});
d.querySelector('.no').addEventListener('click',function(){d.close()});
d.addEventListener('click',function(e){if(e.target===d)d.close()});
d.querySelector('.yes').addEventListener('click',function(){if(!f)return;this.disabled=true;this.textContent='Удаляем…';f.submit()});
})();</script>
<script>(function(){
var T=<?= json_encode((string)($_SESSION['t'] ?? '')) ?>;
var STEP=['','Связались','Пробный назначен','Пробный прошёл','Оплатил'];
var WHY=['','не отвечает','дорого','не подошло время','не тот класс','передумали','другое'];
var PER={2:2000,3:1800,4:1700,5:1650,6:1600,7:1550};
function price(fp){if(fp==='g')return 10800;var m=/^i([2-7])$/.exec(fp||'');return m?PER[+m[1]]*(+m[1])*4:0}
function rub(x){return x.toLocaleString('ru-RU')+'\u00A0₽'}
function mk(t,c,x){var e=document.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e}
function plan(fp){return fp==='g'?'Мини-группа':'Индивидуально, '+fp.slice(1)+' '+(fp.slice(1)==='2'||fp.slice(1)==='3'||fp.slice(1)==='4'?'урока':'уроков')+' в неделю'}
function label(d){var fs=+d.dataset.fs,fx=+d.dataset.fx;if(fx)return ['Отказ · '+WHY[fx],'rx'];if(fs===4)return ['Оплатил · '+(d.dataset.fp==='g'?'группа':'индивидуально'),'pd'];return [fs?STEP[fs]:'не отмечено','']}
function save(d,fs,fx,fp){var b=d.querySelector('.fb');b.classList.add('busy');
 var body=new URLSearchParams({fun:d.dataset.id,t:T,fs:fs,fx:fx,fp:fp||''});
 fetch('/zayavki/',{method:'POST',body:body,credentials:'same-origin',headers:{'Accept':'application/json'}}).then(function(r){return r.json()}).then(function(j){
  if(!j||!j.ok)throw 0;d.dataset.fs=j.fs;d.dataset.fx=j.fx;d.dataset.fp=j.fp;d.dataset.fr=j.fr;d._ui=null;draw(d)
 }).catch(function(){draw(d,'Не сохранилось. Проверьте интернет и нажмите ещё раз.')})}
function draw(d,err){var fs=+d.dataset.fs,fx=+d.dataset.fx,fp=d.dataset.fp||'',ui=d._ui||{},b=d.querySelector('.fb');b.textContent='';b.classList.remove('busy');
 var l=label(d),st=d.querySelector('.st');st.textContent=l[0];st.className='st'+(l[1]?' '+l[1]:'');
 var ol=mk('ol','steps');
 for(var k=1;k<=4;k++)(function(k){var li=mk('li',(k<=fs?'dn':'')+(k<fs?' ln':'')+(k===4?' pay':'')+(fx?' off':'')),bt=mk('button','sb');bt.type='button';
  var i=mk('i',null,k<=fs?'✓':String(k)),tx=mk('span',null,STEP[k]);bt.appendChild(i);bt.appendChild(tx);
  if(k===4&&fs===4)tx.appendChild(mk('small',null,plan(fp)+' · '+rub(+d.dataset.fr)+' в месяц'));
  if(k===fs&&!fx)bt.title='Нажмите ещё раз, чтобы снять отметку';
  if(fx)bt.disabled=true;else bt.onclick=function(){
   if(k===fs){d._ui=null;save(d,k-1,0,'');return}
   if(k===4){d._ui={pay:1,fp:ui.fp||''};draw(d);return}
   d._ui=null;save(d,k,0,'')};
  li.appendChild(bt);
  if(k===fs&&!fx&&k<4)li.appendChild(mk('div','hint','Нажмите на шаг ещё раз, чтобы снять отметку'));
  if(k===4&&ui.pay&&fs<4&&!fx){var ch=mk('div','ch');
   [['g','Мини-группа'],['i','Индивидуально']].forEach(function(o){var c=mk('button','chip'+((o[0]==='g'?ui.fp==='g':ui.fp.charAt(0)==='i')?' on':''),o[1]);c.type='button';c.onclick=function(){ui.fp=o[0]==='g'?'g':(ui.fp.charAt(0)==='i'?ui.fp:'i');d._ui=ui;draw(d)};ch.appendChild(c)});
   li.appendChild(ch);
   if(ui.fp.charAt(0)==='i'){var c2=mk('div','ch');c2.appendChild(mk('span','hint','Уроков в неделю:'));c2.firstChild.style.width='100%';
    for(var n=2;n<=7;n++)(function(n){var c=mk('button','chip'+(ui.fp==='i'+n?' on':''),String(n));c.type='button';c.onclick=function(){ui.fp='i'+n;d._ui=ui;draw(d)};c2.appendChild(c)})(n);li.appendChild(c2)}
   var pr=price(ui.fp);li.appendChild(mk('div','sum',pr?rub(pr)+' в месяц':'Выберите формат'));
   var go=mk('button','go','Сохранить оплату');go.type='button';go.disabled=!pr;go.onclick=function(){save(d,4,0,ui.fp)};li.appendChild(go)}
  ol.appendChild(li)})(k);
 b.appendChild(ol);
 if(fs<4||fx){var rr=mk('div','rxrow');
  if(fx){var on=mk('div','rxon');on.appendChild(mk('span',null,'Отказ: '+WHY[fx]+(fs?' (после шага «'+STEP[fs]+'»)':'')));var un=mk('button','rxb','Снять отказ');un.type='button';un.onclick=function(){save(d,fs,0,'')};on.appendChild(un);rr.appendChild(on)}
  else if(ui.rx){rr.appendChild(mk('div','hint','Почему отказ?'));var ch2=mk('div','ch');for(var r=1;r<=6;r++)(function(r){if(!fs&&r!==1&&r!==6)return;var c=mk('button','chip',WHY[r]);c.type='button';c.onclick=function(){d._ui=null;save(d,fs,r,'')};ch2.appendChild(c)})(r);
   var cn=mk('button','chip','Отмена');cn.type='button';cn.style.background='none';cn.style.color='var(--mute)';cn.onclick=function(){d._ui=null;draw(d)};ch2.appendChild(cn);rr.appendChild(ch2)}
  else{var rb=mk('button','rxb','Отказ');rb.type='button';rb.onclick=function(){d._ui={rx:1};draw(d)};rr.appendChild(rb)}
  b.appendChild(rr)}
 if(err)b.appendChild(mk('p','fmsg',err))}
document.querySelectorAll('details.fun').forEach(function(d){draw(d);d.addEventListener('toggle',function(){if(!d.open){d._ui=null;draw(d)}})});
})();</script>
<?php endif; ?>
</div></body></html>
