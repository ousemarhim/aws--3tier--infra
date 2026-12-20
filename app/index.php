<?php
// Plateforme de gestion de cours universitaires - application PHP (3-tiers AWS)
require __DIR__ . '/config.php';          // DB_HOST, DB_NAME, DB_USER, DB_PASS, REDIS_HOST
const MAT_DIR = '/var/www/materials';     // point de montage EFS (hors racine web)
mysqli_report(MYSQLI_REPORT_OFF);

function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ---------- Mini client Redis (protocole RESP, sans extension) ---------- */
function redis_cmd(array $args) {
    $s = @fsockopen(REDIS_HOST, 6379, $en, $es, 1);
    if (!$s) return null;
    stream_set_timeout($s, 1);
    $c = '*' . count($args) . "\r\n";
    foreach ($args as $a) { $a = (string)$a; $c .= '$' . strlen($a) . "\r\n" . $a . "\r\n"; }
    fwrite($s, $c);
    $line = fgets($s);
    $res = null;
    if ($line !== false) {
        if ($line[0] === '$') {
            $len = (int)substr($line, 1);
            if ($len >= 0) {
                $data = '';
                while (strlen($data) < $len + 2) {
                    $chunk = fread($s, $len + 2 - strlen($data));
                    if ($chunk === false || $chunk === '') break;
                    $data .= $chunk;
                }
                $res = substr($data, 0, $len);
            }
        } elseif ($line[0] === '+' || $line[0] === ':') {
            $res = trim(substr($line, 1));
        }
    }
    fclose($s);
    return $res;
}

/* ---------- Sessions partagees dans Redis ---------- */
class RedisSessionHandler implements SessionHandlerInterface {
    public function open(string $p, string $n): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { $v = redis_cmd(['GET', 'sess:' . $id]); return $v ?? ''; }
    public function write(string $id, string $d): bool { redis_cmd(['SETEX', 'sess:' . $id, 3600, $d]); return true; }
    public function destroy(string $id): bool { redis_cmd(['DEL', 'sess:' . $id]); return true; }
    public function gc(int $m): int|false { return 0; }
}
session_set_save_handler(new RedisSessionHandler(), true);
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

/* ---------- Base de donnees (RDS) ---------- */
function db(): mysqli {
    static $db = null;
    if ($db) return $db;
    $db = mysqli_init();
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
    if (!@$db->real_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME, 3306)) {
        http_response_code(503); exit('Base de donnees indisponible');
    }
    $db->set_charset('utf8mb4');
    return $db;
}

function init_schema() {
    if (redis_cmd(['GET', 'schema_v1'])) return;
    $db = db(); $t = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    $db->query("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, email VARCHAR(120) UNIQUE, name VARCHAR(80), pass VARCHAR(255), role VARCHAR(10) DEFAULT 'student') $t");
    $db->query("CREATE TABLE IF NOT EXISTS courses (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) UNIQUE, title VARCHAR(120), description TEXT, capacity INT DEFAULT 30) $t");
    $db->query("CREATE TABLE IF NOT EXISTS registrations (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, course_id INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq (user_id, course_id)) $t");
    $db->query("CREATE TABLE IF NOT EXISTS materials (id INT AUTO_INCREMENT PRIMARY KEY, course_id INT, stored VARCHAR(64), original VARCHAR(160), uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) $t");
    $db->query("INSERT IGNORE INTO courses (code,title,description,capacity) VALUES
      ('CS101','Introduction a la programmation','Bases de l algorithmique et de Python.',30),
      ('NET201','Reseaux informatiques','Modele OSI, TCP/IP, routage et commutation.',30),
      ('CLD301','Cloud Computing AWS','Architectures 3-tiers, haute disponibilite, IaC.',25),
      ('DB202','Bases de donnees','Modelisation relationnelle et SQL.',30)");
    $hash = password_hash('Admin123!', PASSWORD_DEFAULT);
    $st = $db->prepare("INSERT IGNORE INTO users (email,name,pass,role) VALUES ('admin@univ.tn','Administrateur',?,'admin')");
    $st->bind_param('s', $hash); $st->execute();
    redis_cmd(['SET', 'schema_v1', '1']);
}
init_schema();

/* ---------- Utilitaires ---------- */
$me = $_SESSION['user'] ?? null;
function flash($m, $t = 'ok') { $_SESSION['flash'] = [$m, $t]; }
function go($p = 'home') { header('Location: ?p=' . $p); exit; }
function need_login() { global $me; if (!$me) { flash('Veuillez vous connecter.', 'ko'); go('login'); } }
function need_admin() { global $me; need_login(); if ($me['role'] !== 'admin') { http_response_code(403); exit('Acces refuse'); } }
function csrf() { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }

function courses(&$source) {
    $c = redis_cmd(['GET', 'courses_v1']);
    if ($c) { $source = 'Redis (cache)'; return json_decode($c, true); }
    $r = db()->query("SELECT c.*, (SELECT COUNT(*) FROM registrations r WHERE r.course_id=c.id) AS enrolled FROM courses c ORDER BY code");
    $rows = $r->fetch_all(MYSQLI_ASSOC);
    redis_cmd(['SETEX', 'courses_v1', 60, json_encode($rows)]);
    $source = 'RDS MySQL';
    return $rows;
}

/* ---------- Actions (POST) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) { http_response_code(400); exit('Jeton CSRF invalide'); }
    $a = $_POST['action'] ?? '';

    if ($a === 'login') {
        $st = db()->prepare("SELECT id,name,pass,role FROM users WHERE email=?");
        $st->bind_param('s', $_POST['email']); $st->execute();
        $u = $st->get_result()->fetch_assoc();
        if ($u && password_verify($_POST['password'] ?? '', $u['pass'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']];
            flash('Bienvenue ' . $u['name']); go('home');
        }
        flash('Email ou mot de passe incorrect.', 'ko'); go('login');
    }
    if ($a === 'register') {
        $email = trim($_POST['email'] ?? ''); $name = trim($_POST['name'] ?? ''); $pw = $_POST['password'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || strlen($pw) < 8) {
            flash('Donnees invalides (mot de passe : 8 caracteres minimum).', 'ko'); go('register');
        }
        $hash = password_hash($pw, PASSWORD_DEFAULT);
        $st = db()->prepare("INSERT INTO users (email,name,pass) VALUES (?,?,?)");
        $st->bind_param('sss', $email, $name, $hash);
        if ($st->execute()) { flash('Compte cree, connectez-vous.'); go('login'); }
        flash('Cet email est deja utilise.', 'ko'); go('register');
    }
    if ($a === 'logout') { session_destroy(); header('Location: ?p=login'); exit; }

    if ($a === 'enroll' || $a === 'unenroll') {
        need_login(); $cid = (int)($_POST['course_id'] ?? 0); $uid = (int)$me['id'];
        if ($a === 'enroll') {
            $st = db()->prepare("SELECT capacity, (SELECT COUNT(*) FROM registrations WHERE course_id=?) n FROM courses WHERE id=?");
            $st->bind_param('ii', $cid, $cid); $st->execute();
            $c = $st->get_result()->fetch_assoc();
            if (!$c) { flash('Cours introuvable.', 'ko'); }
            elseif ($c['n'] >= $c['capacity']) { flash('Cours complet.', 'ko'); }
            else {
                $st = db()->prepare("INSERT IGNORE INTO registrations (user_id,course_id) VALUES (?,?)");
                $st->bind_param('ii', $uid, $cid); $st->execute(); flash('Inscription enregistree.');
            }
        } else {
            $st = db()->prepare("DELETE FROM registrations WHERE user_id=? AND course_id=?");
            $st->bind_param('ii', $uid, $cid); $st->execute(); flash('Inscription annulee.');
        }
        redis_cmd(['DEL', 'courses_v1']); go($_POST['back'] ?? 'home');
    }
    if ($a === 'add_course') {
        need_admin();
        $st = db()->prepare("INSERT IGNORE INTO courses (code,title,description,capacity) VALUES (?,?,?,?)");
        $cap = max(1, (int)$_POST['capacity']);
        $st->bind_param('sssi', $_POST['code'], $_POST['title'], $_POST['description'], $cap);
        $st->execute(); redis_cmd(['DEL', 'courses_v1']); flash('Cours ajoute.'); go('home');
    }
    if ($a === 'upload') {
        need_admin(); $cid = (int)$_POST['course_id']; $f = $_FILES['file'] ?? null;
        $ext = strtolower(pathinfo($f['name'] ?? '', PATHINFO_EXTENSION));
        if (!$f || $f['error'] !== UPLOAD_ERR_OK || !in_array($ext, ['pdf','pptx','docx','xlsx','zip','txt','png','jpg'])) {
            flash('Fichier refuse (pdf, pptx, docx, xlsx, zip, txt, png, jpg - 10 Mo max).', 'ko'); go("course&id=$cid");
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext; $orig = substr(basename($f['name']), 0, 160);
        if (move_uploaded_file($f['tmp_name'], MAT_DIR . '/' . $stored)) {
            $st = db()->prepare("INSERT INTO materials (course_id,stored,original) VALUES (?,?,?)");
            $st->bind_param('iss', $cid, $stored, $orig); $st->execute(); flash('Support depose sur EFS.');
        } else { flash('Echec du depot sur EFS.', 'ko'); }
        go("course&id=$cid");
    }
    go('home');
}

/* ---------- Telechargement (controle d'acces) ---------- */
$p = $_GET['p'] ?? 'home';
if ($p === 'download') {
    need_login();
    $st = db()->prepare("SELECT stored, original FROM materials WHERE id=?");
    $id = (int)($_GET['id'] ?? 0); $st->bind_param('i', $id); $st->execute();
    $m = $st->get_result()->fetch_assoc();
    $path = $m ? MAT_DIR . '/' . $m['stored'] : '';
    if (!$m || !is_file($path)) { http_response_code(404); exit('Introuvable'); }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $m['original']) . '"');
    readfile($path); exit;
}

/* ---------- Pages ---------- */
$source = 'n/a';
ob_start();
if ($p === 'login') { ?>
  <h2>Connexion</h2>
  <form method="post"><?= csrf() ?><input type="hidden" name="action" value="login">
    <input name="email" type="email" placeholder="Email" required>
    <input name="password" type="password" placeholder="Mot de passe" required>
    <button>Se connecter</button></form>
  <p>Pas de compte ? <a href="?p=register">Creer un compte</a></p>
<?php } elseif ($p === 'register') { ?>
  <h2>Creer un compte etudiant</h2>
  <form method="post"><?= csrf() ?><input type="hidden" name="action" value="register">
    <input name="name" placeholder="Nom complet" required>
    <input name="email" type="email" placeholder="Email" required>
    <input name="password" type="password" placeholder="Mot de passe (8+ car.)" required>
    <button>S'inscrire</button></form>
<?php } elseif ($p === 'my') { need_login();
    $st = db()->prepare("SELECT c.id,c.code,c.title FROM registrations r JOIN courses c ON c.id=r.course_id WHERE r.user_id=? ORDER BY c.code");
    $uid = (int)$me['id']; $st->bind_param('i', $uid); $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); ?>
  <h2>Mes cours</h2>
  <?php if (!$rows) echo '<p>Aucune inscription pour le moment.</p>'; ?>
  <ul><?php foreach ($rows as $c) { ?>
    <li><a href="?p=course&id=<?= $c['id'] ?>"><?= h($c['code']) ?> - <?= h($c['title']) ?></a>
      <form method="post" class="inline"><?= csrf() ?><input type="hidden" name="action" value="unenroll">
      <input type="hidden" name="course_id" value="<?= $c['id'] ?>"><input type="hidden" name="back" value="my"><button>Annuler</button></form></li>
  <?php } ?></ul>
<?php } elseif ($p === 'course') { need_login();
    $cid = (int)($_GET['id'] ?? 0);
    $st = db()->prepare("SELECT * FROM courses WHERE id=?"); $st->bind_param('i', $cid); $st->execute();
    $c = $st->get_result()->fetch_assoc();
    if (!$c) { echo '<p>Cours introuvable.</p>'; } else {
      $st = db()->prepare("SELECT id,original,uploaded_at FROM materials WHERE course_id=? ORDER BY id DESC"); $st->bind_param('i', $cid); $st->execute();
      $mats = $st->get_result()->fetch_all(MYSQLI_ASSOC); ?>
  <h2><?= h($c['code']) ?> - <?= h($c['title']) ?></h2>
  <p><?= nl2br(h($c['description'])) ?></p>
  <h3>Supports de cours (stockes sur EFS)</h3>
  <?php if (!$mats) echo '<p>Aucun support.</p>'; ?>
  <ul><?php foreach ($mats as $m) { ?><li><a href="?p=download&id=<?= $m['id'] ?>"><?= h($m['original']) ?></a> <small><?= h($m['uploaded_at']) ?></small></li><?php } ?></ul>
  <?php if ($me['role'] === 'admin') { ?>
    <h3>Deposer un support</h3>
    <form method="post" enctype="multipart/form-data"><?= csrf() ?><input type="hidden" name="action" value="upload">
      <input type="hidden" name="course_id" value="<?= $cid ?>"><input type="file" name="file" required><button>Envoyer</button></form>
  <?php } } ?>
<?php } else { // home : catalogue
    $rows = courses($source); ?>
  <h2>Catalogue des cours</h2>
  <table><tr><th>Code</th><th>Intitule</th><th>Places</th><th></th></tr>
  <?php foreach ($rows as $c) { ?>
    <tr><td><?= h($c['code']) ?></td>
      <td><?= $me ? '<a href="?p=course&id=' . (int)$c['id'] . '">' . h($c['title']) . '</a>' : h($c['title']) ?></td>
      <td><?= (int)$c['enrolled'] ?> / <?= (int)$c['capacity'] ?></td>
      <td><?php if ($me) { ?><form method="post" class="inline"><?= csrf() ?><input type="hidden" name="action" value="enroll">
        <input type="hidden" name="course_id" value="<?= $c['id'] ?>"><button>S'inscrire</button></form><?php } ?></td></tr>
  <?php } ?></table>
  <?php if (!$me) echo '<p><a href="?p=login">Connectez-vous</a> pour vous inscrire.</p>'; ?>
  <?php if ($me && $me['role'] === 'admin') { ?>
    <h3>Ajouter un cours</h3>
    <form method="post"><?= csrf() ?><input type="hidden" name="action" value="add_course">
      <input name="code" placeholder="Code" required size="8"><input name="title" placeholder="Intitule" required>
      <input name="description" placeholder="Description"><input name="capacity" type="number" value="30" min="1" style="width:70px"><button>Ajouter</button></form>
  <?php } ?>
<?php }
$content = ob_get_clean();
$instance = trim(@file_get_contents('/var/www/instance-id')); $az = trim(@file_get_contents('/var/www/instance-az'));
$fl = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
?><!DOCTYPE html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Plateforme de cours</title>
<style>body{font-family:system-ui,sans-serif;max-width:860px;margin:0 auto;padding:1em}nav{display:flex;gap:1em;align-items:center;border-bottom:2px solid #232f3e;padding-bottom:.5em}
nav .sp{flex:1}table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid #ddd;padding:.5em;text-align:left}
input,button,select{padding:.4em;margin:.2em}.inline{display:inline}.ok{background:#e6f4ea;padding:.6em}.ko{background:#fce8e6;padding:.6em}
footer{margin-top:2em;font-size:.8em;color:#666;border-top:1px solid #ddd;padding-top:.5em}</style></head><body>
<nav><b>Univ Courses</b><a href="?p=home">Catalogue</a><?php if ($me) { ?><a href="?p=my">Mes cours</a><?php } ?><span class="sp"></span>
<?php if ($me) { ?><?= h($me['name']) ?> (<?= h($me['role']) ?>)
  <form method="post" class="inline"><?= csrf() ?><input type="hidden" name="action" value="logout"><button>Deconnexion</button></form>
<?php } else { ?><a href="?p=login">Connexion</a><?php } ?></nav>
<?php if ($fl) echo '<p class="' . $fl[1] . '">' . h($fl[0]) . '</p>'; ?>
<?= $content ?>
<footer>Instance <b><?= h($instance) ?></b> - zone <b><?= h($az) ?></b> - catalogue : <b><?= h($source) ?></b> - sessions : Redis - fichiers : EFS</footer>
</body></html>
