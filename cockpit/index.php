<?php
/*
 * Cockpit Neo Carrosserie — https://www.neo-carrosserie.ch/cockpit/
 * Indépendant de WordPress. Connexion par mot de passe (hash stocké hors du dossier public).
 * Les données du tableau de bord sont lues hors du dossier public : elles ne sont jamais
 * accessibles sans connexion.
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Zurich');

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

/* ---------- Page « Réseaux sociaux » (réservée aux personnes connectées) ---------- */
const SOCIAL_FILE  = DATA_DIR . '/reseaux.json';   // publications, régénéré par les tâches
const MEDIA_DIR    = DATA_DIR . '/media';          // vidéos et images à regarder
const RETOURS_FILE = DATA_DIR . '/retours.json';   // retours d'Adrien, lus par les tâches

function social_data(): array {
    $d = is_readable(SOCIAL_FILE) ? json_decode((string) file_get_contents(SOCIAL_FILE), true) : null;
    return is_array($d) ? $d : [];
}

/** Liste blanche des médias : seulement ceux cités dans reseaux.json. */
function media_allowed(string $name): bool {
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.(mp4|jpg|jpeg|png)$/', $name)) { return false; }
    foreach (social_data()['items'] ?? [] as $it) {
        if (($it['media'] ?? '') === $name) { return true; }
    }
    return false;
}

/** Envoie un média avec prise en charge des plages (lecture et avance rapide sur téléphone). */
function send_media(string $name): void {
    $path = MEDIA_DIR . '/' . $name;
    if (!media_allowed($name) || !is_file($path)) { http_response_code(404); exit; }
    $size = filesize($path);
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $type = ['mp4' => 'video/mp4', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][$ext];
    $start = 0; $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int) $m[2]); }
        else { $start = (int) $m[1]; if ($m[2] !== '') { $end = min((int) $m[2], $size - 1); } }
        if ($start > $end || $start >= $size) {
            http_response_code(416); header("Content-Range: bytes */$size"); exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Cache-Control: private, max-age=3600');
    header('Content-Type: ' . $type);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . ($end - $start + 1));
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp)) {
        $chunk = fread($fp, (int) min(262144, $left));
        if ($chunk === false) { break; }
        echo $chunk; flush();
        $left -= strlen($chunk);
    }
    fclose($fp);
    exit;
}

function retours_all(): array {
    $d = is_readable(RETOURS_FILE) ? json_decode((string) file_get_contents(RETOURS_FILE), true) : null;
    return is_array($d) ? $d : [];
}

$isLogged = !empty($_SESSION['ok']) && (time() - (int) ($_SESSION['t'] ?? 0)) <= IDLE_SECS;

if ($isLogged && isset($_GET['media'])) {
    $_SESSION['t'] = time();
    session_write_close();                 // ne bloque pas les autres pages pendant la lecture
    send_media((string) $_GET['media']);
}

if ($isLogged && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'retour') {
    $id    = (string) ($_POST['id'] ?? '');
    $avis  = (string) ($_POST['avis'] ?? '');
    $ids   = array_column(social_data()['items'] ?? [], 'id');
    $okTok = hash_equals((string) $_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));
    if ($okTok && in_array($id, $ids, true) && in_array($avis, ['ok', 'corriger', 'commentaire'], true)) {
        $com = trim(str_replace("\r", '', (string) ($_POST['commentaire'] ?? '')));
        $com = mb_substr($com, 0, 2000);
        $entry = [
            'id'           => $id,
            'avis'         => $avis,
            'texte_valide' => !empty($_POST['texte_valide']),
            'commentaire'  => $com,
            'date'         => date('c'),
            'traite'       => false,
        ];
        $fp = fopen(RETOURS_FILE, 'c+');
        if ($fp) {
            flock($fp, LOCK_EX);
            $all = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
            $all[] = $entry;
            ftruncate($fp, 0); rewind($fp);
            fwrite($fp, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($fp); flock($fp, LOCK_UN); fclose($fp);
            @chmod(RETOURS_FILE, 0600);
        }
        $_SESSION['t'] = time();
        header('Location: /cockpit/?p=reseaux&merci=' . rawurlencode($id) . '#' . rawurlencode($id));
        exit;
    }
    header('Location: /cockpit/?p=reseaux&erreur=1');
    exit;
}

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
<link rel="stylesheet" href="/cockpit/cockpit.css?v=3">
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
<?php $page = (($_GET['p'] ?? '') === 'reseaux') ? 'reseaux' : 'tableau'; ?>
<header class="topbar">
  <div class="brand"><img class="brand-logo" src="/cockpit/logo-neo.svg?v=1" alt="Neo Carrosserie"><span class="brand-sub">Cockpit</span></div>
  <nav class="tabs" aria-label="Pages du cockpit">
    <a href="/cockpit/"<?= $page === 'tableau' ? ' aria-current="page"' : '' ?>>Tableau de bord</a>
    <a href="/cockpit/?p=reseaux"<?= $page === 'reseaux' ? ' aria-current="page"' : '' ?>>Réseaux sociaux</a>
  </nav>
  <a class="logout" href="/cockpit/?logout=1">Se déconnecter</a>
</header>
<main class="board">
<?php if ($page === 'tableau'): ?>
<?php
  $board = DATA_DIR . '/dashboard.html';
  if (is_readable($board)) { readfile($board); }
  else { echo '<p class="empty">Aucune donnée pour le moment.</p>'; }
?>
<?php else:
  $sd = social_data();
  $items = $sd['items'] ?? [];
  $last = [];
  foreach (retours_all() as $r) { $last[$r['id'] ?? ''][] = $r; }
  $groups = [
    'a_valider' => ['À regarder et valider', 'votre accord est nécessaire avant toute publication'],
    'programme' => ['Programmé', 'partira automatiquement à la date indiquée'],
    'publie'    => ['Publié', 'en ligne : liens pour regarder sur chaque réseau'],
  ];
  $avisTxt = ['ok' => 'Approuvé', 'corriger' => 'À corriger', 'commentaire' => 'Commentaire'];
?>
  <p class="stamp">Mis à jour le <b><?= h((string) ($sd['maj'] ?? '?')) ?></b> · <?= h((string) ($sd['note'] ?? '')) ?></p>
  <?php if (isset($_GET['merci'])): ?>
    <p class="flash ok" role="status">Retour enregistré pour <?= h((string) $_GET['merci']) ?>. Merci.</p>
  <?php elseif (isset($_GET['erreur'])): ?>
    <p class="flash crit" role="alert">Le retour n'a pas pu être enregistré. Rechargez la page et réessayez.</p>
  <?php endif; ?>
  <?php foreach ($groups as $g => [$title, $hint]):
    $list = array_values(array_filter($items, fn($it) => ($it['groupe'] ?? '') === $g));
    if (!$list) { continue; } ?>
  <section class="sec">
    <div class="sec-h"><h2><?= h($title) ?> · <?= count($list) ?></h2><span><?= h($hint) ?></span></div>
    <div class="posts">
    <?php foreach ($list as $it):
      $id = (string) $it['id']; $media = (string) ($it['media'] ?? '');
      $isVideo = (bool) preg_match('/\.mp4$/', $media); ?>
      <article class="post" id="<?= h($id) ?>">
        <div class="post-media">
          <?php if ($media !== '' && $isVideo): ?>
            <video controls playsinline preload="metadata" src="/cockpit/?media=<?= h(rawurlencode($media)) ?>#t=0.1"></video>
          <?php elseif ($media !== ''): ?>
            <img src="/cockpit/?media=<?= h(rawurlencode($media)) ?>" alt="Visuel de <?= h($id) ?>" loading="lazy">
          <?php else: ?>
            <div class="nomedia">Pas de visuel</div>
          <?php endif; ?>
        </div>
        <div class="post-body">
          <div class="post-top">
            <span class="pid"><?= h($id) ?></span>
            <span class="tag <?= h((string) ($it['etat_classe'] ?? 'mute')) ?>"><?= h((string) ($it['etat'] ?? '')) ?></span>
          </div>
          <h3><?= h((string) ($it['titre'] ?? '')) ?></h3>
          <p class="meta"><b><?= h((string) ($it['quand'] ?? '')) ?></b> · <?= h((string) ($it['reseaux'] ?? '')) ?></p>
          <?php if (!empty($it['texte'])): ?><blockquote><?= nl2br(h((string) $it['texte'])) ?></blockquote><?php endif; ?>
          <?php if (!empty($it['manque'])): ?><p class="manque"><b>Ce qui manque :</b> <?= h((string) $it['manque']) ?></p><?php endif; ?>
          <?php if (!empty($it['liens'])): ?>
            <p class="links"><?php foreach ($it['liens'] as $l): if (!preg_match('#^https://#', (string) ($l['url'] ?? ''))) { continue; } ?><a href="<?= h((string) $l['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h((string) $l['label']) ?> ↗</a><?php endforeach; ?></p>
          <?php endif; ?>
          <?php if (!empty($last[$id])): ?>
            <div class="retours">
            <?php foreach (array_slice(array_reverse($last[$id]), 0, 3) as $r): ?>
              <p><span class="tag <?= ($r['avis'] ?? '') === 'ok' ? 'ok' : (($r['avis'] ?? '') === 'corriger' ? 'warn' : 'mute') ?>"><?= h($avisTxt[$r['avis'] ?? ''] ?? '') ?></span>
              <?= !empty($r['texte_valide']) ? ' <span class="tag ok">Texte VALIDÉ</span>' : '' ?>
              <small><?= h(date('d/m H:i', strtotime((string) ($r['date'] ?? 'now')))) ?><?= !empty($r['traite']) ? ' · pris en compte' : ' · pas encore lu par Claude' ?></small>
              <?php if (($r['commentaire'] ?? '') !== ''): ?><br><?= nl2br(h((string) $r['commentaire'])) ?><?php endif; ?></p>
            <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <details class="avis"<?= $g === 'a_valider' ? ' open' : '' ?>>
            <summary>Donner mon retour</summary>
            <form method="post" action="/cockpit/?p=reseaux">
              <input type="hidden" name="action" value="retour">
              <input type="hidden" name="id" value="<?= h($id) ?>">
              <input type="hidden" name="csrf" value="<?= h((string) $_SESSION['csrf']) ?>">
              <label for="c-<?= h($id) ?>">Commentaire (facultatif)</label>
              <textarea id="c-<?= h($id) ?>" name="commentaire" rows="3" maxlength="2000" placeholder="Ex. : enlever la 2e photo, texte trop long au début…"></textarea>
              <?php if ($g === 'a_valider'): ?>
              <label class="chk"><input type="checkbox" name="texte_valide" value="1"> Je valide aussi le texte (VALIDÉ)</label>
              <?php endif; ?>
              <div class="btns">
                <?php if ($g !== 'publie'): ?><button name="avis" value="ok" class="b-ok">OK, j'approuve</button><?php endif; ?>
                <button name="avis" value="corriger" class="b-fix">À corriger</button>
                <button name="avis" value="commentaire" class="b-com">Envoyer le commentaire</button>
              </div>
            </form>
          </details>
        </div>
      </article>
    <?php endforeach; ?>
    </div>
  </section>
  <?php endforeach; ?>
  <?php if (!$items): ?><p class="empty">Aucune publication pour le moment.</p><?php endif; ?>
<?php endif; ?>
</main>
<?php endif; ?>
</body>
</html>
