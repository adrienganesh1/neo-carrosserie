<?php
/*
 * Cockpit Neo — comptes, groupes et droits.
 * Fichier inclus par index.php ; le .htaccess interdit de l'appeler directement.
 * Comptes : DATA_DIR/users.json (hors du dossier public). Aucun mot de passe en clair n'est stocké.
 */
declare(strict_types=1);
if (!defined('NEO_COCKPIT')) { http_response_code(404); exit; }

const USERS_FILE  = DATA_DIR . '/users.json';
const SETUP_HOURS = 72;          // durée de validité d'un lien de création de mot de passe
const PW_MIN      = 10;

/** Groupes et pages autorisées. */
const GROUPS = [
    'admin'      => ['label' => 'Admin',      'pages' => ['tableau', 'reseaux', 'seo', 'agenda', 'locations', 'utilisateurs'], 'agenda_edit' => true],
    'carrossier' => ['label' => 'Carrossier', 'pages' => ['agenda'], 'agenda_edit' => false],
    'mecanicien' => ['label' => 'Mécanicien', 'pages' => ['agenda'], 'agenda_edit' => false],
];

/** Lit et modifie users.json sous verrou exclusif. $fn reçoit le tableau et renvoie [résultat, tableau]. */
function users_tx(callable $fn) {
    $fp = fopen(USERS_FILE, 'c+');
    if (!$fp) { throw new RuntimeException('users.json illisible'); }
    flock($fp, LOCK_EX);
    $data = json_decode(stream_get_contents($fp) ?: '', true);
    if (!is_array($data)) { $data = ['users' => []]; }
    [$res, $data] = $fn($data);
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    @chmod(USERS_FILE, 0600);
    return $res;
}

function users_all(): array {
    if (!is_readable(USERS_FILE)) { return []; }
    $fp = fopen(USERS_FILE, 'r'); flock($fp, LOCK_SH);
    $d = json_decode(stream_get_contents($fp) ?: '', true);
    flock($fp, LOCK_UN); fclose($fp);
    return is_array($d['users'] ?? null) ? $d['users'] : [];
}

/** Première mise en route : le mot de passe unique existant devient le compte « adrien » (groupe admin).
 * Le groupe « patron » d'avant le 21/12/2026 est converti en « admin ». */
function users_migrate(): void {
    if (is_file(USERS_FILE)) {
        $old = array_filter(users_all(), fn($x) => ($x['group'] ?? '') === 'patron');
        if ($old) {
            users_tx(function (array $d) {
                foreach ($d['users'] as &$x) { if (($x['group'] ?? '') === 'patron') { $x['group'] = 'admin'; } }
                unset($x);
                return [null, $d];
            });
        }
        return;
    }
    $legacy = DATA_DIR . '/password.hash';
    $hash = is_readable($legacy) ? trim((string) file_get_contents($legacy)) : '';
    if ($hash === '') { return; }
    users_tx(function (array $d) use ($hash) {
        if (empty($d['users'])) {
            $d['users']['adrien'] = ['name' => 'Adrien', 'group' => 'admin', 'hash' => $hash, 'active' => true,
                                     'created' => date('c'), 'setup' => null];
        }
        return [null, $d];
    });
}

function valid_username(string $u): bool { return (bool) preg_match('/^[a-z0-9][a-z0-9._-]{1,31}$/', $u); }

/** Crée un lien de création de mot de passe ; renvoie le jeton en clair (affiché une seule fois). */
function setup_token_for(array &$user): string {
    $tok = bin2hex(random_bytes(24));
    $user['setup'] = ['hash' => hash('sha256', $tok), 'exp' => time() + SETUP_HOURS * 3600];
    return $tok;
}

function setup_url(string $tok): string { return 'https://www.neo-carrosserie.ch/cockpit/?setup=' . $tok; }

/** Retrouve l'identifiant correspondant à un jeton valide. */
function setup_find(string $tok): ?string {
    if (!preg_match('/^[a-f0-9]{48}$/', $tok)) { return null; }
    $h = hash('sha256', $tok);
    foreach (users_all() as $u => $info) {
        $s = $info['setup'] ?? null;
        if (is_array($s) && hash_equals((string) $s['hash'], $h) && (int) $s['exp'] >= time() && !empty($info['active'])) { return (string) $u; }
    }
    return null;
}

/** Utilisateur connecté (revérifié à chaque requête : un compte désactivé est coupé tout de suite). */
function current_user(): ?array {
    $u = (string) ($_SESSION['user'] ?? '');
    if ($u === '') { return null; }
    $all = users_all();
    $info = $all[$u] ?? null;
    if (!$info || empty($info['active']) || empty($info['hash']) || !isset(GROUPS[$info['group'] ?? ''])) { return null; }
    return ['id' => $u, 'name' => (string) $info['name'], 'group' => (string) $info['group']];
}

function can_page(?array $me, string $page): bool { return $me && in_array($page, GROUPS[$me['group']]['pages'], true); }
function can_edit_agenda(?array $me): bool { return $me && GROUPS[$me['group']]['agenda_edit']; }
function csrf_ok(): bool { return hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? '')); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h((string) $_SESSION['csrf']) . '">'; }
