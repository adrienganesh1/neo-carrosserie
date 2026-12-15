<?php
/*
 * Cockpit Neo Carrosserie — https://www.neo-carrosserie.ch/cockpit/
 * Indépendant de WordPress. Connexion par mot de passe (hash stocké hors du dossier public).
 * Les données du tableau de bord sont lues hors du dossier public : elles ne sont jamais
 * accessibles sans connexion.
 */
declare(strict_types=1);

const DATA_DIR    = '/var/www/vhosts/neo-carrosserie.ch/cockpit-data';
const MAX_FAILS   = 5;        // tentatives ratées avant blocage
const LOCK_SECS   = 900;      // durée du blocage (15 min)
const IDLE_SECS   = 28800;    // déconnexion après 8 h d'inactivité

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

session_name('neo_cockpit');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/cockpit/',
    'secure'   => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function attempts_path(): string { return DATA_DIR . '/attempts.json'; }

/** Lit et modifie le compteur d'échecs de façon atomique. */
function with_attempts(callable $fn) {
    $fp = @fopen(attempts_path(), 'c+');
    if (!$fp) { return $fn([]); }
    flock($fp, LOCK_EX);
    $raw  = stream_get_contents($fp);
    $data = json_decode($raw ?: '[]', true) ?: [];
    $now  = time();
    foreach ($data as $k => $v) {                       // purge des entrées anciennes
        if (($v['t'] ?? 0) < $now - LOCK_SECS) { unset($data[$k]); }
    }
    [$result, $data] = $fn($data);
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($data));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    return $result;
}

$ipKey = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|neo-cockpit');
$hashFile = DATA_DIR . '/password.hash';
$hash = is_readable($hashFile) ? trim((string) file_get_contents($hashFile)) : '';

// Déconnexion
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: /cockpit/');
    exit;
}

// Expiration après inactivité
if (!empty($_SESSION['ok']) && (time() - (int) ($_SESSION['t'] ?? 0)) > IDLE_SECS) {
    $_SESSION = [];
    session_regenerate_id(true);
}

if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(16)); }

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $locked = with_attempts(function (array $d) use ($ipKey) {
        $e = $d[$ipKey] ?? ['n' => 0, 't' => 0];
        return [$e['n'] >= MAX_FAILS, $d];
    });
    $tokenOk = hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));

    if ($hash === '') {
        $error = "L'accès n'est pas encore configuré.";
    } elseif ($locked) {
        $error = 'Trop de tentatives. Réessayez dans 15 minutes.';
    } elseif ($tokenOk && password_verify((string) ($_POST['password'] ?? ''), $hash)) {
        with_attempts(function (array $d) use ($ipKey) { unset($d[$ipKey]); return [null, $d]; });
        session_regenerate_id(true);
        $_SESSION['ok'] = true;
        $_SESSION['t']  = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        header('Location: /cockpit/');
        exit;
    } else {
        with_attempts(function (array $d) use ($ipKey) {
            $e = $d[$ipKey] ?? ['n' => 0, 't' => 0];
            $d[$ipKey] = ['n' => $e['n'] + 1, 't' => time()];
            return [null, $d];
        });
        usleep(800000);
        $error = 'Mot de passe incorrect.';
    }
}

$loggedIn = !empty($_SESSION['ok']);
if ($loggedIn) { $_SESSION['t'] = time(); }
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Cockpit · Neo Carrosserie</title>
<link rel="stylesheet" href="/cockpit/cockpit.css?v=2">
</head>
<body>
<?php if (!$loggedIn): ?>
<main class="login">
  <form class="login-card" method="post" action="/cockpit/" autocomplete="on">
    <div class="brand"><img class="brand-logo" src="/cockpit/logo-neo.svg?v=1" alt="Neo Carrosserie"><span class="brand-sub">Cockpit</span></div>
    <p class="login-intro">Tableau de bord privé de Neo Carrosserie.</p>
    <?php if ($hash === ''): ?>
      <p class="login-msg warn">L'accès n'est pas encore configuré. Le mot de passe doit d'abord être défini sur le serveur.</p>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <p class="login-msg crit" role="alert"><?= h($error) ?></p>
    <?php endif; ?>
    <input type="hidden" name="username" value="cockpit" autocomplete="username">
    <label for="pw">Mot de passe</label>
    <input id="pw" name="password" type="password" required autofocus autocomplete="current-password">
    <input type="hidden" name="csrf" value="<?= h((string) $_SESSION['csrf']) ?>">
    <button type="submit">Se connecter</button>
  </form>
</main>
<?php else: ?>
<header class="topbar">
  <div class="brand"><img class="brand-logo" src="/cockpit/logo-neo.svg?v=1" alt="Neo Carrosserie"><span class="brand-sub">Cockpit</span></div>
  <a class="logout" href="/cockpit/?logout=1">Se déconnecter</a>
</header>
<main class="board">
<?php
  $board = DATA_DIR . '/dashboard.html';
  if (is_readable($board)) { readfile($board); }
  else { echo '<p class="empty">Aucune donnée pour le moment.</p>'; }
?>
</main>
<?php endif; ?>
</body>
</html>
