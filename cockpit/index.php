<?php
/*
 * Cockpit Neo Carrosserie — https://www.neo-carrosserie.ch/cockpit/
 * Indépendant de WordPress. Comptes individuels par groupe (admin, carrossier, mécanicien) :
 * voir inc_auth.php. Toutes les données sont hors du dossier public et jamais accessibles sans connexion.
 */
declare(strict_types=1);
date_default_timezone_set('Europe/Zurich');
define('NEO_COCKPIT', true);

if (!defined('DATA_DIR')) { define('DATA_DIR', '/var/www/vhosts/neo-carrosserie.ch/cockpit-data'); }   // modifiable pour les tests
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

require __DIR__ . '/inc_auth.php';
require __DIR__ . '/inc_agenda.php';
require __DIR__ . '/inc_users.php';
try { require __DIR__ . '/inc_locations.php'; }          // une erreur dans ce module ne doit pas bloquer le reste du cockpit
catch (Throwable $e) {
    error_log('cockpit locations : ' . $e->getMessage());
    function loc_json(array $d, int $c = 200): void { http_response_code($c); header('Content-Type: application/json'); echo json_encode($d); exit; }
    function loc_api(array $me): void { loc_json(['error' => 'Module Locations indisponible.'], 500); }
    function locations_page(array $me): void { echo '<p class="empty">Module Locations indisponible.</p>'; }
}
users_migrate();

// Déconnexion
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: /cockpit/');
    exit;
}

// Expiration après inactivité
if (!empty($_SESSION['user']) && (time() - (int) ($_SESSION['t'] ?? 0)) > IDLE_SECS) {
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

$me = current_user();
if (!$me && !empty($_SESSION['user'])) { $_SESSION = ['csrf' => bin2hex(random_bytes(16))]; }   // compte désactivé ou supprimé
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$act = (string) ($_POST['action'] ?? '');
if (isset($_GET['api']) && !$me) { loc_json(['error' => 'Session terminée : rechargez la page et reconnectez-vous.'], 401); }

function locked_ip(string $ipKey): bool {
    return with_attempts(function (array $d) use ($ipKey) { $e = $d[$ipKey] ?? ['n' => 0, 't' => 0]; return [$e['n'] >= MAX_FAILS, $d]; });
}
function count_fail(string $ipKey): void {
    with_attempts(function (array $d) use ($ipKey) { $e = $d[$ipKey] ?? ['n' => 0, 't' => 0]; $d[$ipKey] = ['n' => $e['n'] + 1, 't' => time()]; return [null, $d]; });
    usleep(800000);
}

if ($me) {
    $_SESSION['t'] = time();
    if (isset($_GET['api'])) { loc_api($me); }
    if (isset($_GET['media'])) {
        if (!can_page($me, 'reseaux')) { http_response_code(404); exit; }
        session_write_close();                 // ne bloque pas les autres pages pendant la lecture
        send_media((string) $_GET['media']);
    }
    if ($method === 'POST' && $act === 'retour') {
        if (!can_page($me, 'reseaux')) { header('Location: /cockpit/'); exit; }
        $id    = (string) ($_POST['id'] ?? '');
        $avis  = (string) ($_POST['avis'] ?? '');
        $ids   = array_column(social_data()['items'] ?? [], 'id');
        if (csrf_ok() && in_array($id, $ids, true) && in_array($avis, ['ok', 'corriger', 'commentaire'], true)) {
            $com = mb_substr(trim(str_replace("\r", '', (string) ($_POST['commentaire'] ?? ''))), 0, 2000);
            $entry = ['id' => $id, 'avis' => $avis, 'texte_valide' => !empty($_POST['texte_valide']), 'commentaire' => $com,
                      'date' => date('c'), 'par' => $me['id'], 'traite' => false];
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
            header('Location: /cockpit/?p=reseaux&merci=' . rawurlencode($id) . '#' . rawurlencode($id));
            exit;
        }
        header('Location: /cockpit/?p=reseaux&erreur=1');
        exit;
    }
    if ($method === 'POST' && in_array($act, ['ag_save', 'ag_delete'], true)) { header('Location: ' . agenda_post($me)); exit; }
    if ($method === 'POST' && str_starts_with($act, 'u_')) { header('Location: ' . users_post($me)); exit; }
}

// Création du mot de passe par lien personnel
$error = '';
$setupTok = (string) ($_GET['setup'] ?? $_POST['tok'] ?? '');
if ($method === 'POST' && $act === 'setup') {
    if (locked_ip($ipKey)) { $error = 'Trop de tentatives. Réessayez dans 15 minutes.'; }
    else {
        $error = setup_post();
        if ($error === '') { $_SESSION = ['csrf' => bin2hex(random_bytes(16))]; session_regenerate_id(true); header('Location: /cockpit/?pret=1'); exit; }
        if (!setup_find($setupTok)) { count_fail($ipKey); }
    }
}

// Connexion
if ($method === 'POST' && $act === 'login') {
    $u = strtolower(trim((string) ($_POST['username'] ?? '')));
    if (locked_ip($ipKey)) {
        $error = 'Trop de tentatives. Réessayez dans 15 minutes.';
    } else {
        $info = valid_username($u) ? (users_all()[$u] ?? null) : null;
        $okPw = $info && !empty($info['active']) && !empty($info['hash'])
              && password_verify((string) ($_POST['password'] ?? ''), (string) $info['hash']);
        if (csrf_ok() && $okPw) {
            with_attempts(function (array $d) use ($ipKey) { unset($d[$ipKey]); return [null, $d]; });
            if (password_needs_rehash((string) $info['hash'], PASSWORD_DEFAULT)) {
                users_tx(function (array $d) use ($u) { $d['users'][$u]['hash'] = password_hash((string) $_POST['password'], PASSWORD_DEFAULT); return [null, $d]; });
            }
            session_regenerate_id(true);
            $_SESSION['user'] = $u;
            $_SESSION['t'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
            header('Location: /cockpit/');
            exit;
        }
        count_fail($ipKey);
        $error = 'Identifiant ou mot de passe incorrect.';
    }
}
$noUsers = !users_all();
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Cockpit · Neo Carrosserie</title>
<script>(function(){var t;try{t=localStorage.getItem('neo-theme');}catch(e){}if(t!=='light'&&t!=='dark'){t=window.matchMedia&&matchMedia('(prefers-color-scheme: light)').matches?'light':'dark';}document.documentElement.setAttribute('data-theme',t);})();
function neoTheme(){var r=document.documentElement,t=r.getAttribute('data-theme')==='light'?'dark':'light';r.setAttribute('data-theme',t);try{localStorage.setItem('neo-theme',t);}catch(e){}}</script>
<link rel="stylesheet" href="/cockpit/cockpit.css?v=7">
</head>
<body>
<?php if (!$me): ?>
<main class="login">
  <button type="button" class="theme-btn" onclick="neoTheme()" title="Vue claire ou sombre" aria-label="Basculer entre la vue claire et la vue sombre">&#9728;&#xFE0E; / &#9790;&#xFE0E;</button>
  <form class="login-card" method="post" action="/cockpit/<?= $setupTok !== '' ? '?setup=' . h($setupTok) : '' ?>" autocomplete="on">
    <div class="brand"><img class="brand-logo logo-dark" src="/cockpit/logo-neo.svg?v=1" alt="Neo Carrosserie"><img class="brand-logo logo-light" src="/cockpit/logo-neo-clair.svg?v=1" alt="Neo Carrosserie"><span class="brand-sub">Cockpit</span></div>
    <?php if ($setupTok !== ''): setup_page($setupTok, $error); else: ?>
    <p class="login-intro">Espace privé de Neo Carrosserie.</p>
    <?php if (isset($_GET['pret'])): ?><p class="login-msg ok">Mot de passe enregistré. Vous pouvez vous connecter.</p><?php endif; ?>
    <?php if ($noUsers): ?><p class="login-msg warn">L'accès n'est pas encore configuré sur le serveur.</p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="login-msg crit" role="alert"><?= h($error) ?></p><?php endif; ?>
    <input type="hidden" name="action" value="login">
    <label for="un">Identifiant</label>
    <input id="un" name="username" required autocomplete="username" autocapitalize="none" spellcheck="false" autofocus>
    <label for="pw">Mot de passe</label>
    <input id="pw" name="password" type="password" required autocomplete="current-password">
    <?= csrf_field() ?>
    <button type="submit">Se connecter</button>
    <?php endif; ?>
  </form>
</main>
<?php else:
  $pages = ['tableau' => 'Tableau de bord', 'reseaux' => 'Réseaux sociaux', 'seo' => 'SEO', 'agenda' => 'Planning atelier', 'locations' => 'Locations', 'utilisateurs' => 'Utilisateurs'];
  $page = (string) ($_GET['p'] ?? '');
  if (!isset($pages[$page]) || !can_page($me, $page)) { $page = can_page($me, 'tableau') ? 'tableau' : 'agenda'; }
?>
<header class="topbar">
  <div class="brand"><img class="brand-logo logo-dark" src="/cockpit/logo-neo.svg?v=1" alt="Neo Carrosserie"><img class="brand-logo logo-light" src="/cockpit/logo-neo-clair.svg?v=1" alt="Neo Carrosserie"><span class="brand-sub">Cockpit</span></div>
  <nav class="tabs" aria-label="Pages du cockpit">
    <?php foreach ($pages as $k => $label): if (!can_page($me, $k)) { continue; } ?>
    <a href="/cockpit/<?= $k === 'tableau' ? '' : '?p=' . $k ?>"<?= $page === $k ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="topbar-r"><span class="who"><?= h($me['name']) ?> · <?= h(GROUPS[$me['group']]['label']) ?></span>
  <button type="button" class="theme-btn" onclick="neoTheme()" title="Vue claire ou sombre" aria-label="Basculer entre la vue claire et la vue sombre">&#9728;&#xFE0E; / &#9790;&#xFE0E;</button>
  <a class="logout" href="/cockpit/?logout=1">Se déconnecter</a></div>
</header>
<main class="board">
<?php if ($page === 'tableau'): ?>
<?php
  $board = DATA_DIR . '/dashboard.html';
  if (is_readable($board)) { readfile($board); }
  else { echo '<p class="empty">Aucune donnée pour le moment.</p>'; }
?>
<?php elseif ($page === 'seo'):
  $seo = DATA_DIR . '/seo.html';                 // régénéré chaque matin par la tâche neo-seo-quotidien
  if (is_readable($seo)) { readfile($seo); }
  else { echo '<p class="empty">Aucune donnée pour le moment.</p>'; }
?>
<?php elseif ($page === 'agenda'): agenda_page($me); ?>
<?php elseif ($page === 'locations'): locations_page($me); ?>
<?php elseif ($page === 'utilisateurs'): users_page($me); ?>
<?php elseif ($page === 'reseaux'):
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
