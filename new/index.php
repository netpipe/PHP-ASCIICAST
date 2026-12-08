<?php
declare(strict_types=1);
/* ════════════════════════════════════════════════════════════════
   ASCIICAST — single-file WebRTC-camera → ASCII telecast + room chat
   ────────────────────────────────────────────────────────────────
     index.php           → audience (screen + chat)
     index.php?admin     → broadcaster console (+ chat, ★ admin tag)
     index.php?a=...     → internal JSON API

   Requires PHP 8.1+ · pdo_sqlite for chat (optional, degrades nicely)
   Camera capture needs HTTPS or localhost.
   ════════════════════════════════════════════════════════════════ */

/* ── CONFIG ─────────────────────────────────────────────────────── */
define('STREAM_KEY',     'CHANGE-ME-pick-a-long-random-string!!');
define('STORAGE_DIR',    __DIR__ . '/.asciicast-data');
define('STATION_NAME',   'TTY-1');
define('STATION_TAGLINE','PHOSPHOR TELECAST NETWORK');
define('MAX_COLS',       160);
define('MAX_ROWS',       140);
define('FRAME_TTL',      6);     // seconds until a stream counts as offline
define('POLL_MIN_MS',    90);   // fastest audience poll interval
define('CHAT_KEEP',      6000); // max stored chat messages
define('CHAT_TIMEOUT',   40);   // seconds until a chatter counts as "left"

/* ── STORAGE HELPERS ────────────────────────────────────────────── */
function storage_init(): void {
    if (!is_dir(STORAGE_DIR)) {
        @mkdir(STORAGE_DIR, 0775, true);
        @file_put_contents(STORAGE_DIR . '/.htaccess', "Require all denied\n");
    }
}
function frame_path(): string   { return STORAGE_DIR . '/frame.json'; }
function viewers_path(): string { return STORAGE_DIR . '/viewers.json'; }

function frame_write(array $f): void {
    $f['ts'] = microtime(true);
    $tmp = frame_path() . '.' . getmypid() . '.tmp';
    file_put_contents($tmp, json_encode($f, JSON_UNESCAPED_UNICODE));
    rename($tmp, frame_path());
}
function frame_read(): ?array {
    $raw = @file_get_contents(frame_path());
    if ($raw === false || $raw === '') return null;
    $f = json_decode($raw, true);
    return is_array($f) ? $f : null;
}
function viewers_touch(string $id): int {
    $fp = fopen(viewers_path(), 'c+');
    if (!$fp) return 0;
    flock($fp, LOCK_EX);
    $v = json_decode(stream_get_contents($fp) ?: '{}', true) ?: [];
    $now = time();
    foreach ($v as $k => $t) if ($now - $t > 25) unset($v[$k]);
    if ($id !== '') $v[substr($id, 0, 40)] = $now;
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($v));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    return count($v);
}
function read_json_body(): array {
    $d = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($d) ? $d : [];
}
function str_param(string $k, int $max = 64): string {
    $v = $_GET[$k] ?? '';
    return is_string($v) ? substr($v, 0, $max) : '';
}
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }
function json_out($data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── CHAT / SQLITE ──────────────────────────────────────────────── */
function chat_db(): ?PDO {
    static $db = null, $tried = false;
    if ($tried) return $db;
    $tried = true;
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) return null;
    try {
        $db = new PDO('sqlite:' . STORAGE_DIR . '/chat.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA busy_timeout=3000');
        $db->exec('CREATE TABLE IF NOT EXISTS messages(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ts INTEGER NOT NULL,
            kind TEXT NOT NULL DEFAULT \'msg\',
            name TEXT NOT NULL,
            body TEXT NOT NULL DEFAULT \'\',
            cid  TEXT NOT NULL DEFAULT \'\',
            is_admin INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS presence(
            token TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            ip TEXT NOT NULL,
            is_admin INTEGER NOT NULL DEFAULT 0,
            last_seen INTEGER NOT NULL,
            last_msg INTEGER NOT NULL DEFAULT 0)');
    } catch (Throwable) { $db = null; }
    return $db;
}
function clean_name(string $n): string {
    $n = trim((string)preg_replace('/[^\p{L}\p{N} _\-\.]/u', '', $n));
    $n = (string)preg_replace('/\s+/', ' ', $n);
    return mb_substr($n, 0, 24);
}
function ip_name(string $ip, string $token): string {
    static $A = ['AMBER','COBALT','PHOSPHOR','STATIC','LASER','CHROME','NEON','VECTOR',
                 'SIGNAL','GHOST','MAGNETIC','CRYSTAL','QUARTZ','ION','PLASMA','RETRO','DELTA','LUNAR'];
    static $N = ['OWL','FOX','HAWK','WOLF','LYNX','RAVEN','VIPER','MOTH','ORCA','HERON',
                 'BISON','KOI','NEWT','GECKO','BADGER','FALCON','MANTIS','IBEX'];
    $h = crc32($ip . '|' . $token);
    return $A[$h % count($A)] . '-' . $N[(int)($h / 97) % count($N)] . '-' . ((($h >> 16) % 89) + 10);
}
function chat_sys(PDO $db, string $kind, string $name, string $body = ''): void {
    $db->prepare('INSERT INTO messages (ts,kind,name,body) VALUES (?,?,?,?)')
       ->execute([time(), $kind, $name, $body]);
}

/* ── API ────────────────────────────────────────────────────────── */
function api(string $a): never {
    switch ($a) {

        case 'auth': {
            $in = read_json_body();
            $ok = hash_equals(STREAM_KEY, (string)($in['key'] ?? ''));
            json_out(['ok' => $ok], $ok ? 200 : 401);
        }

        case 'push': {
            $in  = read_json_body();
            $key = (string)($_SERVER['HTTP_X_STREAM_KEY'] ?? $in['key'] ?? '');
            if (!hash_equals(STREAM_KEY, $key)) json_out(['error' => 'unauthorized'], 401);

            $cols = (int)($in['cols'] ?? 0);
            $rows = (int)($in['rows'] ?? 0);
            if ($cols < 8 || $rows < 4 || $cols > MAX_COLS || $rows > MAX_ROWS)
                json_out(['error' => 'bad dimensions'], 400);

            $data = (string)($in['data'] ?? '');
            if ($data === '' || strlen($data) > ($cols + 1) * $rows * 4)
                json_out(['error' => 'bad payload'], 400);

            $color = !empty($in['color']);
            $pal   = $color ? substr((string)($in['pal'] ?? ''), 0, $cols * $rows) : '';

            $cur = frame_read();
            $now = microtime(true);
            $started = ($cur && isset($cur['started']) && ($now - ($cur['ts'] ?? 0)) < FRAME_TTL * 2)
                ? $cur['started'] : $now;

            frame_write([
                'seq'     => (int)($cur['seq'] ?? 0) + 1,
                'started' => $started,
                'cols'    => $cols, 'rows' => $rows,
                'fps'     => max(1, min(30, (int)($in['fps'] ?? 10))),
                'color'   => $color, 'data' => $data, 'pal' => $pal,
            ]);
            json_out(['ok' => true]);
        }

        case 'frame': {
            $since = (int)($_GET['since'] ?? 0);
            $f     = frame_read();
            $live  = $f && (microtime(true) - ($f['ts'] ?? 0)) < FRAME_TTL;

            if ($f && $live && (int)$f['seq'] > $since) {
                json_out([
                    'new'   => true, 'seq' => $f['seq'],
                    'cols'  => $f['cols'], 'rows' => $f['rows'],
                    'fps'   => $f['fps'] ?? 10, 'color' => !empty($f['color']),
                    'data'  => $f['data'], 'pal' => $f['pal'] ?? '',
                    'up'    => max(0, (int)(($f['ts'] ?? 0) - ($f['started'] ?? $f['ts']))),
                ]);
            }
            json_out(['new' => false, 'live' => $live]);
        }

        case 'meta': {
            $f    = frame_read();
            $live = $f && (microtime(true) - ($f['ts'] ?? 0)) < FRAME_TTL;
            json_out(['live' => $live, 'seq' => $f['seq'] ?? 0, 'viewers' => viewers_touch('')]);
        }

        case 'heartbeat': {
            $in = read_json_body();
            json_out(['viewers' => viewers_touch((string)($in['id'] ?? ''))]);
        }

        /* ── chat: poll + presence heartbeat (join/part tracking) ── */
        case 'chat': {
            $db = chat_db();
            if (!$db) json_out(['disabled' => true]);

            $token    = str_param('token');
            if ($token === '') json_out(['error' => 'no token'], 400);
            $since    = max(0, (int)($_GET['since'] ?? 0));
            $wantName = clean_name(str_param('name', 64));
            $isAdmin  = hash_equals(STREAM_KEY, (string)($_SERVER['HTTP_X_STREAM_KEY'] ?? ''));
            $ip       = client_ip();
            $now      = time();

            try {
                $db->beginTransaction();

                // prune stale presence → part messages
                $st = $db->prepare('SELECT name FROM presence WHERE last_seen < ?');
                $st->execute([$now - CHAT_TIMEOUT]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g)
                    chat_sys($db, 'part', $g['name']);
                $db->prepare('DELETE FROM presence WHERE last_seen < ?')->execute([$now - CHAT_TIMEOUT]);

                // upsert self
                $st = $db->prepare('SELECT name FROM presence WHERE token = ?');
                $st->execute([$token]);
                $row  = $st->fetch(PDO::FETCH_ASSOC);
                $name = $wantName !== '' ? $wantName : ($row['name'] ?? ip_name($ip, $token));

                if (!$row) {
                    $db->prepare('INSERT INTO presence (token,name,ip,is_admin,last_seen) VALUES (?,?,?,?,?)')
                       ->execute([$token, $name, $ip, $isAdmin ? 1 : 0, $now]);
                    chat_sys($db, 'join', $name);
                } else {
                    if ($name !== $row['name']) chat_sys($db, 'nick', $row['name'], $name);
                    $db->prepare('UPDATE presence SET name=?, ip=?, is_admin=?, last_seen=? WHERE token=?')
                       ->execute([$name, $ip, $isAdmin ? 1 : 0, $now, $token]);
                }

                // fetch new (or recent) messages
                if ($since === 0) {
                    $rows = $db->query('SELECT * FROM (SELECT id,ts,kind,name,body,cid,is_admin
                                        FROM messages ORDER BY id DESC LIMIT 60) ORDER BY id ASC')
                               ->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $st = $db->prepare('SELECT id,ts,kind,name,body,cid,is_admin FROM messages
                                        WHERE id > ? ORDER BY id ASC LIMIT 80');
                    $st->execute([$since]);
                    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                }
                $online = (int)$db->query('SELECT COUNT(*) FROM presence')->fetchColumn();
                $db->commit();
            } catch (Throwable) {
                if ($db->inTransaction()) $db->rollBack();
                json_out(['error' => 'db'], 500);
            }

            $msgs = array_map(fn($r) => [
                'id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'kind' => $r['kind'],
                'name' => $r['name'], 'body' => $r['body'], 'cid' => $r['cid'],
                'admin' => (int)$r['is_admin'] === 1,
            ], $rows);

            json_out([
                'msgs'   => $msgs,
                'lastId' => $msgs ? end($msgs)['id'] : $since,
                'online' => $online,
                'you'    => ['name' => $name, 'admin' => $isAdmin],
            ]);
        }

        /* ── chat: send a message ───────────────────────────────── */
        case 'chat_send': {
            $db = chat_db();
            if (!$db) json_out(['disabled' => true]);

            $in    = read_json_body();
            $token = substr((string)($in['token'] ?? ''), 0, 64);
            $body  = mb_substr(trim((string)($in['body'] ?? '')), 0, 500);
            $cid   = substr((string)($in['cid'] ?? ''), 0, 32);
            if ($token === '' || $body === '') json_out(['error' => 'bad'], 400);

            $isAdmin = hash_equals(STREAM_KEY, (string)($_SERVER['HTTP_X_STREAM_KEY'] ?? ''));
            $name    = clean_name((string)($in['name'] ?? ''));
            $ip      = client_ip();
            $now     = time();

            $st = $db->prepare('SELECT name,last_msg FROM presence WHERE token = ?');
            $st->execute([$token]);
            $row = $st->fetch(PDO::FETCH_ASSOC);

            if ($row && $now - (int)$row['last_msg'] < 1)
                json_out(['error' => 'slow down'], 429);

            if ($name === '') $name = $row['name'] ?? ip_name($ip, $token);

            if (!$row) {
                $db->prepare('INSERT INTO presence (token,name,ip,is_admin,last_seen,last_msg) VALUES (?,?,?,?,?,?)')
                   ->execute([$token, $name, $ip, $isAdmin ? 1 : 0, $now, $now]);
            } else {
                $db->prepare('UPDATE presence SET last_msg=?, last_seen=?, name=?, is_admin=? WHERE token=?')
                   ->execute([$now, $now, $name, $isAdmin ? 1 : 0, $token]);
            }

            $db->prepare('INSERT INTO messages (ts,kind,name,body,cid,is_admin) VALUES (?,?,?,?,?,?)')
               ->execute([$now, 'msg', $name, $body, $cid, $isAdmin ? 1 : 0]);
            $db->exec('DELETE FROM messages WHERE id <= (SELECT MAX(id) FROM messages) - ' . CHAT_KEEP);

            json_out(['ok' => true]);
        }

        /* ── chat: admin wipes the log ──────────────────────────── */
        case 'chat_wipe': {
            $db = chat_db();
            if (!$db) json_out(['disabled' => true]);
            if (!hash_equals(STREAM_KEY, (string)($_SERVER['HTTP_X_STREAM_KEY'] ?? '')))
                json_out(['error' => 'unauthorized'], 401);
            $db->exec('DELETE FROM messages');
            chat_sys($db, 'sys', 'OPERATOR', 'chat log cleared');
            json_out(['ok' => true]);
        }
    }
    json_out(['error' => 'unknown action'], 404);
}

/* ── SHARED STYLESHEET ──────────────────────────────────────────── */
const APP_CSS = <<<'ASCIICAST_CSS'
*{box-sizing:border-box}
html,body{margin:0;min-height:100%}
:root{
  --bg:#070a08; --panel:rgba(13,18,14,.6); --line:#223026;
  --ink:#8affb0; --ink-dim:#4e7a5c; --glow:rgba(96,255,150,.42);
  --amber:#ffb347; --red:#ff5346; --cyan:#79e7ff;
}
body[data-theme="amber"]{--ink:#ffc773;--ink-dim:#8a6a3a;--glow:rgba(255,180,80,.4)}
body[data-theme="ice"]  {--ink:#d6ecff;--ink-dim:#6b8aa5;--glow:rgba(140,210,255,.38)}
body[data-theme="color"]{--ink:#e6f0e6;--ink-dim:#7a8a7a;--glow:rgba(200,255,220,.3)}
body{
  background:var(--bg);color:var(--ink);
  font-family:'IBM Plex Mono',ui-monospace,monospace;font-size:15px;
  background-image:
    radial-gradient(1100px 560px at 50% -8%, rgba(84,255,120,.07), transparent 60%),
    radial-gradient(900px 480px at 88% 108%, rgba(255,179,71,.05), transparent 60%),
    repeating-linear-gradient(0deg, transparent 0 2px, rgba(140,255,170,.022) 2px 3px),
    repeating-linear-gradient(90deg, transparent 0 2px, rgba(140,255,170,.016) 2px 3px);
}
::selection{background:var(--ink);color:#04120a}
a{color:var(--cyan)}
.noise{
  position:fixed;inset:-40px;pointer-events:none;z-index:60;opacity:.05;
  background-image:url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='120' height='120'><filter id='n'><feTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='2'/></filter><rect width='120' height='120' filter='url(%23n)'/></svg>");
  animation:grain .9s steps(3) infinite;
}
@keyframes grain{0%{transform:translate(0,0)}33%{transform:translate(-14px,9px)}66%{transform:translate(11px,-7px)}100%{transform:translate(0,0)}}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:1rem;
  padding:.7rem clamp(1rem,3vw,2rem);border-bottom:1px solid var(--line);background:rgba(7,10,8,.7)}
.brand{font-family:'VT323',monospace;font-size:clamp(1.15rem,2.4vw,1.6rem);letter-spacing:.08em;
  display:flex;align-items:center;gap:.6rem;text-shadow:0 0 10px var(--glow)}
.led{width:9px;height:9px;border-radius:50%;background:var(--ink);box-shadow:0 0 9px var(--glow);
  animation:blink 1.6s steps(2,start) infinite}
@keyframes blink{50%{opacity:.15}}
.top-right{display:flex;align-items:center;gap:.9rem}
.clock{font-family:'VT323',monospace;font-size:1.2rem;color:var(--ink-dim);letter-spacing:.1em}
.badge{font-size:.66rem;letter-spacing:.22em;border:1px solid var(--ink-dim);color:var(--ink-dim);
  padding:.25em .7em;transition:.25s}
.badge.live{color:var(--red);border-color:var(--red);text-shadow:0 0 9px rgba(255,83,70,.8);
  animation:pulse 1.3s ease-in-out infinite}
@keyframes pulse{50%{opacity:.55}}

/* layout: main column + chat sidebar */
.layout{max-width:1500px;margin:0 auto;padding:0 16px;display:grid;
  grid-template-columns:minmax(0,1fr) 350px;gap:16px;align-items:start}
.main-col{min-width:0}
.layout .monitor{max-width:none;margin:clamp(14px,3vh,30px) 0 8px;padding:0}
.layout .deck{max-width:none;margin:18px 0 30px;padding:0}
.layout .console{margin:20px 0 40px;padding:0}

.monitor{max-width:1120px;margin:clamp(14px,3vh,30px) auto 8px;padding:0 16px}
.bezel{background:linear-gradient(#1b1f1c,#101210);border:1px solid #2c332d;border-radius:14px;
  padding:clamp(10px,2vw,22px);
  box-shadow:0 24px 70px rgba(0,0,0,.65), inset 0 1px 0 rgba(255,255,255,.06);transition:box-shadow .5s}
.bezel:has(.screen.live){box-shadow:0 24px 70px rgba(0,0,0,.65), 0 0 55px -8px var(--glow),
  inset 0 1px 0 rgba(255,255,255,.06)}
.screen{position:relative;overflow:hidden;border-radius:10px/16px;height:min(62vh,560px);
  background:radial-gradient(ellipse at center,#0c130d 0%,#050806 100%);
  box-shadow:inset 0 0 70px rgba(0,0,0,.85)}
.screen.small{height:340px;border-radius:6px/10px}
#ascii{position:absolute;inset:0;margin:auto;width:max-content;height:max-content;max-width:100%;
  max-height:100%;font-family:'IBM Plex Mono',monospace;font-size:12px;line-height:1;white-space:pre;
  color:var(--ink);text-shadow:0 0 7px var(--glow)}
#ascii[hidden],#asciiCanvas[hidden],#pvCanvas[hidden]{display:none}
#asciiCanvas{position:absolute;inset:0;margin:auto;filter:drop-shadow(0 0 5px var(--glow))}
.screen.live #ascii{animation:flick 4s infinite}
.screen.standby #ascii{opacity:.5;text-shadow:none}
@keyframes flick{0%,91%,94%,100%{opacity:1}92%{opacity:.93}}
.osd{position:absolute;left:14px;bottom:10px;z-index:5;pointer-events:none;
  font-family:'VT323',monospace;font-size:clamp(1.1rem,2vw,1.5rem);letter-spacing:.1em;
  color:var(--ink);text-shadow:0 0 10px var(--glow);opacity:0;transition:opacity .35s}
.osd.show{opacity:1}
.scanlines{position:absolute;inset:0;pointer-events:none;z-index:3;
  background:repeating-linear-gradient(0deg, rgba(0,0,0,.22) 0 1px, transparent 1px 3px)}
.rollbar{position:absolute;left:0;right:0;height:90px;z-index:4;pointer-events:none;
  background:linear-gradient(transparent, rgba(190,255,210,.055), transparent);
  animation:roll 6.5s linear infinite}
@keyframes roll{from{top:-22%}to{top:112%}}
.glass{position:absolute;inset:0;z-index:4;pointer-events:none;
  background:linear-gradient(115deg, rgba(255,255,255,.07) 0%, transparent 32%)}
.bezel-foot{display:flex;align-items:center;gap:14px;padding:12px 6px 0}
.knob{width:22px;height:22px;border-radius:50%;position:relative;
  background:radial-gradient(circle at 35% 30%,#3c433d,#161a17);
  border:1px solid #000;box-shadow:inset 0 1px 2px rgba(255,255,255,.12)}
.knob::after{content:'';position:absolute;left:50%;top:2px;width:2px;height:7px;background:#6d7a70;
  transform:translateX(-50%)}
.knob-tilt::after{transform:translateX(-50%) rotate(40deg)}
.plate{font-family:'VT323',monospace;letter-spacing:.3em;color:#5a655c;font-size:1rem}
.foot-right{margin-left:auto;font-family:'VT323',monospace;color:#49544b;letter-spacing:.15em}
.pwr-led{width:8px;height:8px;border-radius:50%;background:var(--amber);box-shadow:0 0 8px var(--amber);
  animation:blink 2.8s steps(2,start) infinite}
.deck{max-width:1120px;margin:18px auto 30px;padding:0 16px;display:grid;gap:14px}
.readouts{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px}
.cell{border:1px solid var(--line);background:var(--panel);padding:.7rem .9rem;display:flex;
  flex-direction:column;gap:.25rem;transition:transform .18s, border-color .18s, box-shadow .18s}
.cell:hover{border-color:var(--ink-dim);transform:translateY(-2px);box-shadow:0 8px 20px rgba(0,0,0,.35)}
.lbl{font-size:.6rem;letter-spacing:.24em;color:var(--ink-dim)}
.val{font-family:'VT323',monospace;font-size:clamp(1.4rem,2.4vw,1.9rem);line-height:1;
  text-shadow:0 0 10px var(--glow)}
.val.hot{color:var(--red);text-shadow:0 0 10px rgba(255,83,70,.7)}
.controls{display:flex;align-items:center;flex-wrap:wrap;gap:10px;border:1px solid var(--line);
  background:var(--panel);padding:.8rem 1rem}
.spacer{flex:1}
.btn{font:inherit;font-size:.68rem;letter-spacing:.16em;text-transform:uppercase;padding:.55em 1em;
  background:transparent;color:var(--ink);border:1px solid var(--ink-dim);cursor:pointer;transition:.15s}
.btn:hover{background:var(--ink);color:#05130b;border-color:var(--ink);box-shadow:0 0 16px var(--glow)}
.btn:focus-visible,input:focus-visible,select:focus-visible{outline:2px solid var(--amber);outline-offset:2px}
.btn[aria-pressed="true"]{background:var(--ink);color:#04120a}
input[type=range]{accent-color:var(--ink);width:120px}
.ticker{border-top:1px solid var(--line);overflow:hidden;padding:.45rem 0;position:relative}
.ticker::before,.ticker::after{content:'';position:absolute;top:0;bottom:0;width:70px;z-index:1;pointer-events:none}
.ticker::before{left:0;background:linear-gradient(90deg,var(--bg),transparent)}
.ticker::after{right:0;background:linear-gradient(-90deg,var(--bg),transparent)}
.ticker-track{display:inline-flex;white-space:nowrap;font-family:'VT323',monospace;font-size:1.25rem;
  letter-spacing:.06em;color:var(--ink-dim);animation:tick 32s linear infinite}
.ticker-track span{padding-right:3.5rem}
.ticker:hover .ticker-track{animation-play-state:paused}
@keyframes tick{to{transform:translateX(-50%)}}

/* admin console */
.console{max-width:1200px;margin:20px auto 46px;padding:0 16px;display:grid;
  grid-template-columns:1.1fr 1fr;gap:16px}
.pane{border:1px solid var(--line);background:var(--panel);padding:16px}
.pane-title{font-family:'VT323',monospace;font-weight:400;font-size:1.35rem;margin:0 0 14px;
  letter-spacing:.1em;border-bottom:1px dashed var(--line);padding-bottom:8px;text-shadow:0 0 8px var(--glow)}
.pane-title .dim{color:var(--ink-dim);font-size:1rem;letter-spacing:.05em}
.transmit{grid-column:1/-1}
.video-wrap{position:relative;border:1px solid var(--line);background:#000}
#cam{width:100%;aspect-ratio:4/3;object-fit:cover;display:block;transform:scaleX(-1)}
.video-tag{position:absolute;left:8px;top:6px;font-size:.62rem;letter-spacing:.2em;color:var(--cyan);
  text-shadow:0 0 6px rgba(121,231,255,.6)}
.field-row{display:flex;gap:14px;margin-top:12px;flex-wrap:wrap}
.field{display:flex;flex-direction:column;gap:5px;font-size:.62rem;letter-spacing:.2em;color:var(--ink-dim)}
.field output{color:var(--ink);letter-spacing:.05em}
.field.grow{flex:1}
select,input[type=password],input[type=text]{background:#0a0f0b;border:1px solid var(--line);
  color:var(--ink);font:inherit;font-size:.8rem;padding:.5em .6em;transition:border-color .15s}
select:hover,input[type=password]:hover,input[type=text]:hover{border-color:var(--ink-dim)}
.field-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px 18px;margin-top:14px}
.check{display:flex;align-items:center;gap:.5em;font-size:.66rem;letter-spacing:.18em;
  color:var(--ink-dim);cursor:pointer}
.check input{accent-color:var(--ink)}
.tx-row{display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap}
.go-live{font-family:'VT323',monospace;font-size:1.55rem;letter-spacing:.12em;padding:.45em 1.4em;
  background:transparent;color:var(--ink);border:2px solid var(--ink-dim);cursor:pointer;transition:.2s}
.go-live:hover:not(:disabled){border-color:var(--ink);text-shadow:0 0 10px var(--glow)}
.go-live:disabled{opacity:.35;cursor:not-allowed}
.go-live.live{color:#fff;background:var(--red);border-color:var(--red);
  box-shadow:0 0 26px rgba(255,83,70,.55);animation:pulse 1.25s infinite}
.tx-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:10px;margin-top:16px}
.warn{margin-top:12px;border:1px solid var(--amber);color:var(--amber);font-size:.72rem;
  letter-spacing:.08em;padding:.6em .8em;background:rgba(255,179,71,.06)}

/* chat */
.chat{position:sticky;top:12px;height:min(80vh,720px);min-height:340px;border:1px solid var(--line);
  background:var(--panel);display:flex;flex-direction:column}
.chat-head{display:flex;align-items:center;justify-content:space-between;gap:8px;
  padding:.55rem .8rem;border-bottom:1px solid var(--line)}
.chat-head .title{font-family:'VT323',monospace;font-size:1.3rem;letter-spacing:.12em;
  text-shadow:0 0 8px var(--glow)}
.chat-head .right{display:flex;align-items:center;gap:10px}
.online{font-size:.58rem;letter-spacing:.2em;color:var(--cyan);text-shadow:0 0 6px rgba(121,231,255,.5)}
.chat-log{flex:1;overflow-y:auto;padding:.6rem .5rem;font-size:.74rem;line-height:1.55;
  scrollbar-width:thin;scrollbar-color:var(--ink-dim) transparent}
.chat-log::-webkit-scrollbar{width:6px}
.chat-log::-webkit-scrollbar-thumb{background:var(--ink-dim)}
.line{display:flex;gap:.55em;padding:.1em .35em;word-break:break-word;animation:lineIn .18s ease-out}
@keyframes lineIn{from{opacity:0;transform:translateY(3px)}to{opacity:1;transform:none}}
.line .t{color:var(--ink-dim);flex:none;font-size:.9em;padding-top:.15em}
.line .n{color:var(--cyan);flex:none;max-width:12em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.line .n.admin{color:var(--amber);text-shadow:0 0 6px rgba(255,179,71,.5)}
.line .sep{color:var(--ink-dim)}
.line .b{min-width:0;white-space:pre-wrap}
.line.own{background:rgba(138,255,176,.05);box-shadow:inset 2px 0 0 var(--ink)}
.line.own .n{color:var(--ink)}
.line.pending{opacity:.55}
.line.failed{opacity:.4}
.line.failed .b::after{content:' ⚠';color:var(--red)}
.line.sys{color:var(--ink-dim);font-style:italic}
.line.sys .b{color:var(--ink-dim)}
.chat-log.hide-jp .line.jp{display:none}
.chat-meta{display:flex;gap:12px;align-items:center;flex-wrap:wrap;
  padding:.5rem .7rem;border-top:1px dashed var(--line)}
.chat-meta .field{flex-direction:row;align-items:center;gap:8px;flex:1;letter-spacing:.15em}
.chat-meta .field input{flex:1;min-width:80px;padding:.4em .6em}
.chat-form{display:flex;gap:8px;padding:.6rem}
.chat-form input{flex:1;background:#0a0f0b;border:1px solid var(--line);color:var(--ink);
  font:inherit;font-size:.8rem;padding:.55em .7em}
.chat-form input:focus{border-color:var(--ink-dim);outline:none}
.jump{position:absolute;left:50%;transform:translateX(-50%);bottom:110px;z-index:5;
  border:1px solid var(--cyan);color:var(--cyan);background:#06131a;font:inherit;font-size:.58rem;
  letter-spacing:.18em;padding:.45em .9em;cursor:pointer;transition:.15s}
.jump:hover{background:var(--cyan);color:#03131a;box-shadow:0 0 14px rgba(121,231,255,.5)}

@media (max-width:1300px){.layout .console{grid-template-columns:1fr}}
@media (max-width:1020px){
  .layout{grid-template-columns:1fr}
  .chat{position:static;height:420px}
}
@media (max-width:860px){
  .console{grid-template-columns:1fr}
  .screen{height:52vh}
  .screen.small{height:260px}
}
@media (prefers-reduced-motion:reduce){
  .noise,.rollbar{display:none}
  *{animation:none!important;transition:none!important}
}
ASCIICAST_CSS;

/* ── AUDIENCE SCRIPT ────────────────────────────────────────────── */
const AUDIENCE_JS = <<<'ASCIICAST_AUD_JS'
(() => {
'use strict';
const $  = s => document.querySelector(s);
const S  = window.STATION;
const pre = $('#ascii'), canvas = $('#asciiCanvas'), ctx2d = canvas.getContext('2d');
const screen = $('#screen'), osd = $('#osd'), onair = $('#onair');
const meas = document.createElement('canvas').getContext('2d');
const FONT = '"IBM Plex Mono", monospace';
const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;

const PAL = ['#000000','#c22727','#27c227','#c27427','#2740c2','#c227c2','#27c2c2','#c2c2c2',
             '#6e6e6e','#ff5c5c','#5cff5c','#ffff5c','#6a8cff','#ff5cff','#5cffff','#ffffff'];

const state = {
  theme: localStorage.getItem('tty-theme') || 'green',
  seq: 0, live: false, frozen: false, zoom: 1,
  cols: 0, rows: 0, fps: 10, lastFrame: null,
  up: 0, upStamp: 0, viewers: 0, fontPx: 12,
};
const idle = { running: false, cols: 0, rows: 0 };
const NOISE = ' .:;+*x%#@';
const viewerId = Math.random().toString(36).slice(2, 10) + Date.now().toString(36);

function applyTheme(t) {
  state.theme = t;
  document.body.dataset.theme = t;
  localStorage.setItem('tty-theme', t);
  document.querySelectorAll('.theme-btn').forEach(b =>
    b.setAttribute('aria-pressed', String(b.dataset.setTheme === t)));
  osdSay('PHOSPHOR: ' + t.toUpperCase());
  if (state.lastFrame) renderFrame(state.lastFrame);
}
document.querySelectorAll('.theme-btn').forEach(b =>
  b.addEventListener('click', () => applyTheme(b.dataset.setTheme)));

let osdT;
function osdSay(t, ms = 2200) {
  osd.textContent = t; osd.classList.add('show');
  clearTimeout(osdT); osdT = setTimeout(() => osd.classList.remove('show'), ms);
}

function fitFont(cols, rows) {
  const w = screen.clientWidth - 20, h = screen.clientHeight - 16;
  let fs = Math.min(w / (cols * 0.602), h / rows) * state.zoom;
  fs = Math.max(4, Math.min(fs, 46));
  meas.font = fs + 'px ' + FONT;
  const cw = meas.measureText('M').width || fs * 0.6;
  if (cw * cols > w) fs *= w / (cw * cols);
  state.fontPx = fs;
  pre.style.fontSize = fs + 'px';
}

function renderFrame(j) {
  fitFont(j.cols, j.rows);
  const useCanvas = state.theme === 'color' && j.color;
  pre.hidden = useCanvas; canvas.hidden = !useCanvas;
  if (!useCanvas) { pre.textContent = j.data; return; }
  meas.font = state.fontPx + 'px ' + FONT;
  const cw = meas.measureText('M').width || state.fontPx * 0.6;
  const rh = state.fontPx, dpr = window.devicePixelRatio || 1;
  const W = Math.ceil(cw * j.cols), H = Math.ceil(rh * j.rows);
  if (canvas.width !== W * dpr || canvas.height !== H * dpr) {
    canvas.width = W * dpr; canvas.height = H * dpr;
    canvas.style.width = W + 'px'; canvas.style.height = H + 'px';
  }
  ctx2d.setTransform(dpr, 0, 0, dpr, 0, 0);
  ctx2d.fillStyle = '#050806'; ctx2d.fillRect(0, 0, W, H);
  ctx2d.font = state.fontPx + 'px ' + FONT; ctx2d.textBaseline = 'top';
  const rows = j.data.split('\n'), pal = j.pal || '';
  const buckets = PAL.map(() => []);
  for (let r = 0; r < j.rows && r < rows.length; r++) {
    const line = rows[r];
    for (let c = 0; c < j.cols && c < line.length; c++) {
      const ch = line[c]; if (ch === ' ') continue;
      const p = parseInt(pal[r * j.cols + c] || '7', 16);
      (buckets[p] || buckets[7]).push(c, r);
    }
  }
  for (let p = 0; p < 16; p++) {
    const b = buckets[p]; if (!b.length) continue;
    ctx2d.fillStyle = PAL[p];
    for (let i = 0; i < b.length; i += 2)
      ctx2d.fillText(rows[b[i + 1]][b[i]], b[i] * cw, b[i + 1] * rh);
  }
}

function startIdle(msg) {
  screen.classList.remove('live'); screen.classList.add('standby');
  onair.textContent = 'STANDBY'; onair.classList.remove('live');
  pre.hidden = false; canvas.hidden = true;
  idle.cols = Math.max(56, Math.min(120, Math.floor(screen.clientWidth / 9)));
  idle.rows = Math.max(16, Math.min(40, Math.floor(screen.clientHeight / 12)));
  fitFont(idle.cols, idle.rows);
  osdSay(msg || 'NO SIGNAL', 4000);
  if (idle.running) return;
  idle.running = true;
  (function tick() {
    if (state.live || !idle.running) return;
    if (!state.frozen) {
      let s = '';
      for (let r = 0; r < idle.rows; r++) {
        for (let c = 0; c < idle.cols; c++) s += NOISE[(Math.random() * NOISE.length) | 0];
        s += '\n';
      }
      pre.textContent = s;
    }
    setTimeout(tick, 90);
  })();
}
function stopIdle() { idle.running = false; screen.classList.remove('standby'); screen.classList.add('live'); }

const BOOT = [
  S.name + ' BIOS 3.2.86 — ' + S.tag, '',
  'RAM .................... 640K OK', 'PHOSPHOR DRIVER ........ OK',
  'MODEM .................. 9600 BAUD', 'TUNER .................. CH 03', '',
  'SCANNING FOR SIGNAL _',
];
let booting = true;
function boot() {
  if (reduceMotion) { booting = false; startIdle(); return; }
  pre.hidden = false; canvas.hidden = true;
  idle.cols = 64; idle.rows = BOOT.length + 2;
  fitFont(idle.cols, idle.rows);
  let i = 0, out = '';
  (function next() {
    if (!booting) return;
    if (i >= BOOT.length) { booting = false; startIdle(); return; }
    out += BOOT[i++] + '\n'; pre.textContent = out;
    setTimeout(next, 170);
  })();
}

function goLive() {
  if (state.live) return;
  booting = false; state.live = true; stopIdle();
  onair.textContent = 'LIVE'; onair.classList.add('live');
  osdSay('● LIVE — ' + S.name); updateStats();
}
function goStandby(msg) {
  if (!state.live) return;
  state.live = false; updateStats(); startIdle(msg);
}
async function poll() {
  let delay = state.live ? Math.max(S.pollMin, 1000 / (state.fps || 10)) : 900;
  try {
    const r = await fetch('?a=frame&since=' + state.seq, { cache: 'no-store' });
    const j = await r.json();
    if (j.new) {
      state.seq = j.seq; state.cols = j.cols; state.rows = j.rows; state.fps = j.fps;
      state.up = j.up || 0; state.upStamp = performance.now();
      state.lastFrame = j; goLive();
      if (!state.frozen) renderFrame(j);
    } else if (state.live && j.live === false) goStandby('SIGNAL LOST');
  } catch { delay = 1200; }
  setTimeout(poll, delay);
}

function fmtUp(sec) {
  sec = Math.max(0, sec | 0);
  const h = (sec / 3600) | 0, m = ((sec % 3600) / 60) | 0, s = sec % 60;
  return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
}
function updateStats() {
  $('#rSignal').textContent = state.live ? 'LIVE' : 'STANDBY';
  $('#rSignal').classList.toggle('hot', state.live);
  $('#rRes').textContent   = state.live ? state.cols + '×' + state.rows : '—';
  $('#rRate').textContent  = state.live ? state.fps + ' FPS' : '—';
  $('#rViewers').textContent = state.viewers;
  $('#rUp').textContent = state.live
    ? fmtUp(state.up + (performance.now() - state.upStamp) / 1000) : '—';
}
setInterval(updateStats, 1000);
setInterval(() => {
  const d = new Date();
  $('#clock').textContent = [d.getHours(), d.getMinutes(), d.getSeconds()]
    .map(n => String(n).padStart(2, '0')).join(':');
}, 1000);
function heartbeat() {
  fetch('?a=heartbeat', {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ id: viewerId })
  }).then(r => r.json()).then(j => { state.viewers = j.viewers; updateStats(); }).catch(() => {});
}
heartbeat(); setInterval(heartbeat, 10000);

$('#zoom').addEventListener('input', e => {
  state.zoom = e.target.value / 100;
  if (state.lastFrame) renderFrame(state.lastFrame);
  else if (!state.live) fitFont(idle.cols, idle.rows);
});
const freezeBtn = $('#freezeBtn');
function toggleFreeze() {
  state.frozen = !state.frozen;
  freezeBtn.setAttribute('aria-pressed', String(state.frozen));
  osdSay(state.frozen ? '▮▮ FRAME HELD' : '▶ RESUMED');
  if (!state.frozen && state.lastFrame && state.live) renderFrame(state.lastFrame);
}
freezeBtn.addEventListener('click', toggleFreeze);
function toggleFs() {
  if (document.fullscreenElement) document.exitFullscreen();
  else $('#monitor').requestFullscreen?.();
}
$('#fsBtn').addEventListener('click', toggleFs);
screen.addEventListener('dblclick', toggleFs);
addEventListener('keydown', e => {
  if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) return;
  if (e.code === 'Space') { e.preventDefault(); toggleFreeze(); }
  if (e.key === 'f' || e.key === 'F') toggleFs();
  if (e.key >= '1' && e.key <= '4')
    applyTheme(['green', 'amber', 'ice', 'color'][+e.key - 1]);
});
addEventListener('resize', () => {
  if (state.live && state.lastFrame) renderFrame(state.lastFrame);
  else if (idle.running) fitFont(idle.cols, idle.rows);
});

const items = [
  S.name + ' · ' + S.tag,
  'BROADCASTING IN GLORIOUS 7-BIT',
  'NO PIXELS — ONLY CHARACTERS',
  'PRESS F FOR FULLSCREEN · SPACE TO FREEZE · KEYS 1-4 CHANGE PHOSPHOR',
  'ROOM CHAT IS ON THE RIGHT — SAY HELLO',
  'GOT A CAMERA? OPEN INDEX.PHP?ADMIN AND GO LIVE',
  'EST. 1979 · STILL WARMING UP',
].map(t => t + '  ◈  ');
$('#tickerTrack').innerHTML = '<span>' + items.join('') + '</span><span>' + items.join('') + '</span>';

applyTheme(state.theme);
boot();
poll();
if (document.fonts?.ready) document.fonts.ready.then(() => {
  if (state.live && state.lastFrame) renderFrame(state.lastFrame);
});
})();
ASCIICAST_AUD_JS;

/* ── ADMIN SCRIPT ───────────────────────────────────────────────── */
const ADMIN_JS = <<<'ASCIICAST_ADM_JS'
(() => {
'use strict';
const $ = s => document.querySelector(s);
const video = $('#cam'), camTag = $('#camTag');
const pvScreen = $('#pvScreen'), pvPre = $('#pvAscii'), pvCanvas = $('#pvCanvas');
const pvCtx = pvCanvas.getContext('2d');
const sample = document.createElement('canvas');
const sctx = sample.getContext('2d', { willReadFrequently: true });
const meas = document.createElement('canvas').getContext('2d');
const FONT = '"IBM Plex Mono", monospace';

const CHARSETS = {
  standard: ' .:-=+*#%@',
  detailed: " .'`^\",:;Il!i~+_-?|1)(}{][tfjrxnuvczXYUJCLQ0OZmwqpdbkhao*#MW&8%B@$",
  blocks:   ' ░▒▓█',
  minimal:  ' .oO@',
  binary:   ' 01',
};
const PAL_HEX = ['#000000','#c22727','#27c227','#c27427','#2740c2','#c227c2','#27c2c2','#c2c2c2',
                 '#6e6e6e','#ff5c5c','#5cff5c','#ffff5c','#6a8cff','#ff5cff','#5cffff','#ffffff'];
const PAL_RGB = PAL_HEX.map(h => [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16)));
const PAL_CHAR = PAL_HEX.map((_, i) => i.toString(16));
function nearest(R, G, B) {
  let bi = 7, bd = 1e9;
  for (let i = 1; i < 16; i++) {
    const p = PAL_RGB[i];
    const d = (p[0] - R) ** 2 + (p[1] - G) ** 2 + (p[2] - B) ** 2;
    if (d < bd) { bd = d; bi = i; }
  }
  return PAL_CHAR[bi];
}

const state = {
  key: '', linked: false, live: false, stream: null, camOn: false,
  cols: 110, rows: 26, fps: 12, gamma: 1, charset: 'standard',
  invert: false, color: false, timer: null, inflight: false,
  framesSent: 0, seq: 0, sendTimes: [],
};
// let the shared chat module sign messages as ★ admin once linked
window.CHAT_ADMIN_KEY_FN = () => state.key;

let errT;
function showErr(t) {
  const b = $('#errBox'); b.textContent = '⚠ ' + t; b.hidden = false;
  clearTimeout(errT); errT = setTimeout(() => b.hidden = true, 6000);
}
if (!window.isSecureContext) $('#httpsWarn').hidden = false;
if (!navigator.mediaDevices?.getUserMedia)
  showErr('This browser cannot capture cameras (need HTTPS + modern browser).');

const csSel = $('#charsetSel');
for (const k of Object.keys(CHARSETS)) csSel.add(new Option(k.toUpperCase(), k));
$('#colsIn').addEventListener('input', e => {
  state.cols = +e.target.value; $('#colsOut').textContent = state.cols; recomputeRows();
});
$('#fpsIn').addEventListener('input', e => {
  state.fps = +e.target.value; $('#fpsOut').textContent = state.fps + ' fps';
});
$('#gammaIn').addEventListener('input', e => {
  state.gamma = +e.target.value; $('#gammaOut').textContent = state.gamma.toFixed(2);
});
csSel.addEventListener('change', e => state.charset = e.target.value);
$('#invertChk').addEventListener('change', e => state.invert = e.target.checked);
$('#colorChk').addEventListener('change', e => state.color = e.target.checked);
$('#resSel').addEventListener('change', () => state.camOn && startCamera($('#deviceSel').value));
$('#deviceSel').addEventListener('change', e => startCamera(e.target.value));

function stopCamera() {
  clearTimeout(state.timer); state.camOn = false;
  state.stream?.getTracks().forEach(t => t.stop());
  state.stream = null; video.srcObject = null; camTag.textContent = 'NO CAMERA';
}
function recomputeRows() {
  const vw = video.videoWidth, vh = video.videoHeight;
  if (!vw || !vh) return;
  state.rows = Math.max(8, Math.min(120, Math.round(state.cols * (vh / vw) * 0.5)));
  sample.width = state.cols; sample.height = state.rows * 2;
  $('#pvRes').textContent = state.cols + '×' + state.rows;
}
async function startCamera(deviceId) {
  stopCamera();
  const c = { video: { width: { ideal: +$('#resSel').value }, height: { ideal: 720 } }, audio: false };
  if (deviceId) c.video.deviceId = { exact: deviceId };
  try { state.stream = await navigator.mediaDevices.getUserMedia(c); }
  catch (e) {
    showErr(e.name === 'NotAllowedError' ? 'Camera permission denied.' : 'Camera unavailable: ' + e.name);
    return false;
  }
  video.srcObject = state.stream; state.camOn = true;
  camTag.textContent = 'CAMERA OK';
  video.onloadedmetadata = recomputeRows;
  await refreshDevices();
  loop();
  return true;
}
async function refreshDevices() {
  try {
    const devs = await navigator.mediaDevices.enumerateDevices();
    const sel = $('#deviceSel'); sel.innerHTML = '';
    devs.filter(d => d.kind === 'videoinput').forEach((d, i) =>
      sel.add(new Option(d.label || ('CAMERA ' + (i + 1)), d.deviceId)));
    const cur = state.stream?.getVideoTracks()[0]?.getSettings().deviceId;
    if (cur) sel.value = cur;
  } catch {}
}

function buildFrame() {
  if (!state.camOn || !video.videoWidth) return null;
  if (sample.width !== state.cols) recomputeRows();
  const { cols, rows } = state;
  sctx.drawImage(video, 0, 0, cols, rows * 2);
  const img = sctx.getImageData(0, 0, cols, rows * 2).data;
  const ramp = CHARSETS[state.charset], g = state.gamma, inv = state.invert, col = state.color;
  const n = ramp.length - 1;
  let data = '', pal = '';
  for (let r = 0; r < rows; r++) {
    const y0 = r * 2 * cols, y1 = (r * 2 + 1) * cols;
    for (let c = 0; c < cols; c++) {
      const a = (y0 + c) * 4, b = (y1 + c) * 4;
      const R = (img[a] + img[b]) / 2, G = (img[a + 1] + img[b + 1]) / 2, B = (img[a + 2] + img[b + 2]) / 2;
      let L = 0.2126 * R + 0.7152 * G + 0.0722 * B;
      L = 255 * Math.pow(L / 255, g);
      let idx = Math.round((L / 255) * n); if (inv) idx = n - idx;
      data += ramp[idx];
      if (col) pal += nearest(R, G, B);
    }
    data += '\n';
  }
  return { cols, rows, fps: state.fps, color: col, data, pal };
}

function renderPreview(f) {
  const w = pvScreen.clientWidth - 16, h = pvScreen.clientHeight - 12;
  let fs = Math.max(3, Math.min(w / (f.cols * 0.602), h / f.rows, 34));
  meas.font = fs + 'px ' + FONT;
  const cw = meas.measureText('M').width || fs * 0.6;
  if (cw * f.cols > w) fs *= w / (cw * f.cols);
  pvPre.style.fontSize = fs + 'px';
  if (f.color) {
    pvPre.hidden = true; pvCanvas.hidden = false;
    meas.font = fs + 'px ' + FONT;
    const cw2 = meas.measureText('M').width || fs * 0.6, dpr = window.devicePixelRatio || 1;
    const W = Math.ceil(cw2 * f.cols), H = Math.ceil(fs * f.rows);
    if (pvCanvas.width !== W * dpr) { pvCanvas.width = W * dpr; pvCanvas.height = H * dpr;
      pvCanvas.style.width = W + 'px'; pvCanvas.style.height = H + 'px'; }
    pvCtx.setTransform(dpr, 0, 0, dpr, 0, 0);
    pvCtx.fillStyle = '#050806'; pvCtx.fillRect(0, 0, W, H);
    pvCtx.font = fs + 'px ' + FONT; pvCtx.textBaseline = 'top';
    const lines = f.data.split('\n');
    for (let r = 0; r < f.rows; r++) for (let c = 0; c < f.cols; c++) {
      const ch = lines[r][c]; if (ch === ' ') continue;
      pvCtx.fillStyle = PAL_HEX[parseInt(f.pal[r * f.cols + c] || '7', 16)];
      pvCtx.fillText(ch, c * cw2, r * fs);
    }
  } else {
    pvCanvas.hidden = true; pvPre.hidden = false;
    pvPre.textContent = f.data;
  }
}

async function sendFrame(f) {
  state.inflight = true;
  try {
    const r = await fetch('?a=push', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Stream-Key': state.key },
      body: JSON.stringify(f),
    });
    if (r.status === 401) { stopLive(); showErr('STREAM KEY REJECTED BY SERVER'); state.linked = false; linkUI(); return; }
    const j = await r.json();
    state.framesSent++; state.seq = j.seq || 0;
    state.sendTimes.push(performance.now());
  } catch { /* dropped frame — live video moves on */ }
  finally { state.inflight = false; }
}
function loop() {
  if (!state.camOn) return;
  const t0 = performance.now();
  const f = buildFrame();
  if (f) {
    renderPreview(f);
    if (state.live && !state.inflight) sendFrame(f);
  }
  state.timer = setTimeout(loop, Math.max(20, 1000 / state.fps - (performance.now() - t0)));
}
function linkUI() {
  $('#sLink').textContent = state.linked ? 'LINKED' : '—';
  $('#sLink').classList.toggle('hot', state.linked);
  $('#goLiveBtn').disabled = !state.linked;
}
$('#linkBtn').addEventListener('click', async () => {
  const key = $('#keyInput').value.trim();
  if (!key) return showErr('Enter the stream key from the top of index.php');
  try {
    const r = await fetch('?a=auth', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ key }),
    });
    const j = await r.json();
    state.linked = !!j.ok; state.key = key;
    if (!j.ok) showErr('STREAM KEY REJECTED');
    else { camTag.textContent = 'LINKED · ' + location.host; if (!state.camOn) startCamera(); }
  } catch { showErr('Cannot reach server'); }
  linkUI();
});

const goBtn = $('#goLiveBtn'), onair = $('#onair');
goBtn.addEventListener('click', async () => {
  if (state.live) return stopLive();
  if (!state.camOn) { const ok = await startCamera($('#deviceSel').value); if (!ok) return; }
  state.live = true;
  goBtn.textContent = '■ END TRANSMISSION'; goBtn.classList.add('live');
  onair.textContent = 'ON AIR'; onair.classList.add('live');
});
function stopLive() {
  state.live = false;
  goBtn.textContent = '◉ GO LIVE'; goBtn.classList.remove('live');
  onair.textContent = 'OFF AIR'; onair.classList.remove('live');
}

setInterval(() => {
  const now = performance.now();
  state.sendTimes = state.sendTimes.filter(t => now - t < 2500);
  $('#sSent').textContent = state.framesSent;
  $('#sSeq').textContent = state.seq;
  $('#sFps').textContent = state.live ? (state.sendTimes.length / 2.5).toFixed(1) + ' fps' : '—';
  const d = new Date();
  $('#clock').textContent = [d.getHours(), d.getMinutes(), d.getSeconds()]
    .map(n => String(n).padStart(2, '0')).join(':');
}, 500);
setInterval(() => {
  fetch('?a=meta').then(r => r.json())
    .then(j => $('#sViewers').textContent = j.viewers ?? 0).catch(() => {});
}, 2500);

if (window.BOOT?.key) $('#linkBtn').click();
})();
ASCIICAST_ADM_JS;

/* ── CHAT SCRIPT (shared by audience + admin) ───────────────────── */
const CHAT_JS = <<<'ASCIICAST_CHAT_JS'
(() => {
'use strict';
const $ = s => document.querySelector(s);
const log = $('#chatLog'), form = $('#chatForm'), input = $('#chatInput');
const nameInput = $('#nameInput'), jp = $('#jpToggle'), online = $('#onlineCount');
const pill = $('#jumpPill');
const CFG = window.CHAT_CFG || {};

const token = (() => {
  let t = localStorage.getItem('tty-token');
  if (!t) {
    t = (crypto.randomUUID ? crypto.randomUUID()
        : Math.random().toString(36).slice(2) + Date.now().toString(36)).replace(/-/g, '').slice(0, 24);
    localStorage.setItem('tty-token', t);
  }
  return t;
})();

let lastId = 0, unread = 0, first = true, dead = false;
const seen = new Set();
const pendingEls = new Map();

jp.checked = localStorage.getItem('tty-jp') !== '0';
log.classList.toggle('hide-jp', !jp.checked);
jp.addEventListener('change', () => {
  localStorage.setItem('tty-jp', jp.checked ? '1' : '0');
  log.classList.toggle('hide-jp', !jp.checked);
});
nameInput.value = localStorage.getItem('tty-name') || '';
nameInput.addEventListener('change', () => {
  localStorage.setItem('tty-name', nameInput.value.trim());
  nameInput.value = nameInput.value.trim();
});

const myName  = () => nameInput.value.trim();
const adminKey = () => (CFG.admin && window.CHAT_ADMIN_KEY_FN) ? window.CHAT_ADMIN_KEY_FN() : '';

function fmtTs(ts) {
  const d = new Date(ts * 1000);
  return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
}
const nearBottom = () => log.scrollHeight - log.scrollTop - log.clientHeight < 60;
function scrollBottom() { log.scrollTop = log.scrollHeight; unread = 0; pill.hidden = true; }
log.addEventListener('scroll', () => { if (nearBottom()) { unread = 0; pill.hidden = true; } });
pill.addEventListener('click', scrollBottom);

function addLine(m, own = false) {
  if (m.cid) { if (seen.has(m.cid)) return null; seen.add(m.cid); }
  const el = document.createElement('div');
  el.className = 'line ' + (m.kind === 'msg' ? 'msg' : 'sys')
    + ((m.kind === 'join' || m.kind === 'part') ? ' jp' : '') + (own ? ' own pending' : '');
  const t = document.createElement('span'); t.className = 't'; t.textContent = fmtTs(m.ts);
  el.appendChild(t);
  if (m.kind === 'msg') {
    const n = document.createElement('span');
    n.className = 'n' + (m.admin ? ' admin' : '');
    n.textContent = (m.admin ? '★ ' : '') + m.name;
    const sep = document.createElement('span'); sep.className = 'sep'; sep.textContent = '▸';
    const b = document.createElement('span'); b.className = 'b'; b.textContent = m.body;
    el.append(n, sep, b);
  } else {
    const b = document.createElement('span'); b.className = 'b';
    b.textContent =
      m.kind === 'join' ? '→ ' + m.name + ' joined the room' :
      m.kind === 'part' ? '← ' + m.name + ' left the room' :
      m.kind === 'nick' ? '~ ' + m.name + ' is now ' + m.body :
      '◆ ' + m.name + (m.body ? ': ' + m.body : '');
    el.appendChild(b);
  }
  log.appendChild(el);
  while (log.children.length > 400) log.removeChild(log.firstChild);
  return el;
}

function setChatDisabled() {
  dead = true;
  online.textContent = 'CHAT OFFLINE';
  input.disabled = true;
  input.placeholder = 'chat offline (pdo_sqlite unavailable)';
  form.querySelector('button').disabled = true;
}

async function pollChat() {
  if (dead) return;
  try {
    const headers = {};
    const k = adminKey(); if (k) headers['X-Stream-Key'] = k;
    const url = '?a=chat&since=' + lastId + '&token=' + encodeURIComponent(token)
              + '&name=' + encodeURIComponent(myName());
    const r = await fetch(url, { headers, cache: 'no-store' });
    const j = await r.json();
    if (j.disabled) return setChatDisabled();
    if (Array.isArray(j.msgs)) {
      const stick = first || nearBottom();
      for (const m of j.msgs) {
        if (m.cid && pendingEls.has(m.cid)) {
          pendingEls.get(m.cid).classList.remove('pending');
          pendingEls.delete(m.cid);
          continue;
        }
        const el = addLine(m);
        if (el && !stick) { unread++; pill.hidden = false; pill.textContent = '▼ ' + unread + ' NEW'; }
      }
      if (stick) scrollBottom();
      first = false;
      lastId = j.lastId || lastId;
    }
    if (typeof j.online === 'number') online.textContent = j.online + ' IN ROOM';
    if (j.you?.name && !myName()) nameInput.placeholder = j.you.name;
  } catch {}
  setTimeout(pollChat, 2000);
}

form.addEventListener('submit', async e => {
  e.preventDefault();
  if (dead) return;
  const body = input.value.trim();
  if (!body) return;
  input.value = '';
  const cid = Math.random().toString(36).slice(2, 12);
  const el = addLine({ ts: Math.floor(Date.now() / 1000), kind: 'msg',
                       name: myName() || 'YOU', body, cid }, true);
  if (el) { pendingEls.set(cid, el); scrollBottom(); }
  try {
    const headers = { 'Content-Type': 'application/json' };
    const k = adminKey(); if (k) headers['X-Stream-Key'] = k;
    const r = await fetch('?a=chat_send', {
      method: 'POST', headers,
      body: JSON.stringify({ token, name: myName(), body, cid }),
    });
    if (!r.ok && el) el.classList.add('failed');
  } catch { if (el) el.classList.add('failed'); }
});

$('#wipeBtn')?.addEventListener('click', async () => {
  const k = adminKey();
  if (!k) return alert('LINK with your stream key first.');
  if (!confirm('Wipe the entire chat log for everyone?')) return;
  try {
    const r = await fetch('?a=chat_wipe', { method: 'POST', headers: { 'X-Stream-Key': k } });
    if (r.ok) { log.innerHTML = ''; seen.clear(); pendingEls.clear(); first = true; lastId = 0; pollChat(); }
    else alert('Wipe rejected (key not accepted by server).');
  } catch { alert('Wipe failed.'); }
});

pollChat();
})();
ASCIICAST_CHAT_JS;

/* ── PAGE SHELLS ────────────────────────────────────────────────── */
function html_head(string $title): void { ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title) ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><rect width='16' height='16' fill='%23070a08'/><text x='2' y='13' font-size='12' fill='%238affb0' font-family='monospace'>#</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;600&family=VT323&display=swap" rel="stylesheet">
<style><?= APP_CSS ?></style>
</head>
<?php }

function chat_panel(bool $admin): void { ?>
<aside class="chat" aria-label="Room chat">
  <div class="chat-head">
    <span class="title">ROOM CHAT</span>
    <span class="right">
      <?php if ($admin) { ?><button class="btn" id="wipeBtn" title="clear the log for everyone (needs linked key)">WIPE</button><?php } ?>
      <span class="online" id="onlineCount">— IN ROOM</span>
    </span>
  </div>
  <div class="chat-log" id="chatLog" aria-live="polite"></div>
  <div class="chat-meta">
    <label class="check"><input type="checkbox" id="jpToggle" checked> JOIN/PART</label>
    <label class="field">HANDLE
      <input id="nameInput" maxlength="24" placeholder="auto-assigned" autocomplete="off"></label>
  </div>
  <form class="chat-form" id="chatForm">
    <input id="chatInput" maxlength="500" placeholder="say something…" autocomplete="off">
    <button class="btn" type="submit">TX</button>
  </form>
  <button class="jump" id="jumpPill" hidden>▼ NEW</button>
</aside>
<?php }

function page_audience(): void {
    html_head(STATION_NAME . ' — live ASCII telecast');
    $station = json_encode([
        'name' => STATION_NAME, 'tag' => STATION_TAGLINE,
        'ttl' => FRAME_TTL, 'pollMin' => POLL_MIN_MS,
    ], JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
<body data-theme="green">
<div class="noise" aria-hidden="true"></div>
<header class="topbar">
  <div class="brand"><span class="led" aria-hidden="true"></span><?= htmlspecialchars(STATION_NAME) ?> · <?= htmlspecialchars(STATION_TAGLINE) ?></div>
  <div class="top-right">
    <span id="onair" class="badge">STANDBY</span>
    <span id="clock" class="clock">--:--:--</span>
  </div>
</header>
<main class="layout">
  <div class="main-col">
    <section class="monitor" id="monitor" aria-label="ASCII telecast screen">
      <div class="bezel">
        <div class="screen standby" id="screen">
          <pre id="ascii" aria-hidden="true"></pre>
          <canvas id="asciiCanvas" hidden></canvas>
          <div class="osd" id="osd"></div>
          <div class="scanlines" aria-hidden="true"></div>
          <div class="rollbar" aria-hidden="true"></div>
          <div class="glass" aria-hidden="true"></div>
        </div>
        <div class="bezel-foot" aria-hidden="true">
          <span class="knob"></span><span class="knob knob-tilt"></span>
          <span class="plate">PHOSPHOR-9000</span>
          <span class="foot-right">CH 03 · VHF</span>
          <span class="pwr-led"></span>
        </div>
      </div>
    </section>
    <section class="deck" aria-label="Receiver controls">
      <div class="readouts">
        <div class="cell"><span class="lbl">SIGNAL</span><span class="val" id="rSignal">—</span></div>
        <div class="cell"><span class="lbl">MATRIX</span><span class="val" id="rRes">—</span></div>
        <div class="cell"><span class="lbl">RATE</span><span class="val" id="rRate">—</span></div>
        <div class="cell"><span class="lbl">VIEWERS</span><span class="val" id="rViewers">0</span></div>
        <div class="cell"><span class="lbl">UPTIME</span><span class="val" id="rUp">—</span></div>
      </div>
      <div class="controls">
        <span class="lbl">PHOSPHOR</span>
        <button class="btn theme-btn" data-set-theme="green">GRN</button>
        <button class="btn theme-btn" data-set-theme="amber">AMB</button>
        <button class="btn theme-btn" data-set-theme="ice">ICE</button>
        <button class="btn theme-btn" data-set-theme="color">RGB</button>
        <span class="spacer"></span>
        <label class="lbl" for="zoom">ZOOM</label>
        <input type="range" id="zoom" min="60" max="170" value="100">
        <button class="btn" id="freezeBtn" aria-pressed="false">FREEZE</button>
        <button class="btn" id="fsBtn">FULLSCR</button>
      </div>
    </section>
  </div>
  <?php chat_panel(false); ?>
</main>
<footer class="ticker" aria-hidden="true"><div class="ticker-track" id="tickerTrack"></div></footer>
<script>window.STATION = <?= $station ?>; window.CHAT_CFG = { admin: false };</script>
<script><?= AUDIENCE_JS ?></script>
<script><?= CHAT_JS ?></script>
<noscript><p style="padding:2rem;font-family:monospace">This telecast requires JavaScript.</p></noscript>
</body>
</html>
<?php }

function page_admin(): void {
    html_head(STATION_NAME . ' — broadcast console');
    $prefillKey = (string)($_GET['key'] ?? '');
    $boot = json_encode(['key' => $prefillKey], JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
<body class="admin" data-theme="green">
<div class="noise" aria-hidden="true"></div>
<header class="topbar">
  <div class="brand"><span class="led" aria-hidden="true"></span><?= htmlspecialchars(STATION_NAME) ?> · BROADCAST CONSOLE</div>
  <div class="top-right">
    <span id="onair" class="badge">OFF AIR</span>
    <span id="clock" class="clock">--:--:--</span>
  </div>
</header>
<main class="layout admin-layout">
  <div class="main-col">
    <div class="console">
      <section class="pane">
        <h2 class="pane-title">CAMERA FEED</h2>
        <div id="httpsWarn" class="warn" hidden>⚠ getUserMedia needs HTTPS (or localhost). Serve this file over TLS.</div>
        <div class="video-wrap">
          <video id="cam" autoplay muted playsinline></video>
          <div class="video-tag" id="camTag">NO CAMERA</div>
        </div>
        <div class="field-row">
          <label class="field">CAMERA<select id="deviceSel"><option>—</option></select></label>
          <label class="field">SOURCE SIZE
            <select id="resSel">
              <option value="320">320 px</option>
              <option value="480">480 px</option>
              <option value="640" selected>640 px</option>
              <option value="960">960 px</option>
            </select>
          </label>
        </div>
      </section>
      <section class="pane">
        <h2 class="pane-title">OUTPUT PREVIEW <span class="dim" id="pvRes"></span></h2>
        <div class="screen small" id="pvScreen">
          <pre id="pvAscii"></pre>
          <canvas id="pvCanvas" hidden></canvas>
          <div class="scanlines" aria-hidden="true"></div>
        </div>
        <div class="field-grid">
          <label class="field">COLUMNS <output id="colsOut">110</output>
            <input type="range" id="colsIn" min="48" max="<?= MAX_COLS ?>" value="110"></label>
          <label class="field">FRAMERATE <output id="fpsOut">12 fps</output>
            <input type="range" id="fpsIn" min="2" max="20" value="12"></label>
          <label class="field">GAMMA <output id="gammaOut">1.00</output>
            <input type="range" id="gammaIn" min="0.4" max="2.2" step="0.05" value="1"></label>
          <label class="field">CHARSET<select id="charsetSel"></select></label>
          <label class="check"><input type="checkbox" id="invertChk"> INVERT</label>
          <label class="check"><input type="checkbox" id="colorChk"> 16-COLOR MODE</label>
        </div>
      </section>
      <section class="pane transmit">
        <h2 class="pane-title">TRANSMIT</h2>
        <div class="tx-row">
          <label class="field grow">STREAM KEY
            <input type="password" id="keyInput" value="<?= htmlspecialchars($prefillKey, ENT_QUOTES) ?>" placeholder="from the top of index.php" autocomplete="off">
          </label>
          <button class="btn" id="linkBtn">LINK</button>
          <button class="go-live" id="goLiveBtn" disabled>◉ GO LIVE</button>
        </div>
        <div class="tx-stats">
          <div class="cell"><span class="lbl">LINK</span><span class="val" id="sLink">—</span></div>
          <div class="cell"><span class="lbl">FRAMES SENT</span><span class="val" id="sSent">0</span></div>
          <div class="cell"><span class="lbl">SEQ</span><span class="val" id="sSeq">0</span></div>
          <div class="cell"><span class="lbl">TX RATE</span><span class="val" id="sFps">—</span></div>
          <div class="cell"><span class="lbl">VIEWERS</span><span class="val" id="sViewers">0</span></div>
        </div>
        <div id="errBox" class="warn" hidden></div>
      </section>
    </div>
  </div>
  <?php chat_panel(true); ?>
</main>
<script>window.BOOT = <?= $boot ?>; window.CHAT_CFG = { admin: true };</script>
<script><?= ADMIN_JS ?></script>
<script><?= CHAT_JS ?></script>
</body>
</html>
<?php }

/* ── ROUTER ─────────────────────────────────────────────────────── */
storage_init();

$action = (string)($_GET['a'] ?? '');
if ($action !== '')             api($action);   // exits
elseif (isset($_GET['admin']))  page_admin();
else                            page_audience();