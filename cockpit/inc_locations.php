<?php
/*
 * Cockpit Neo — locations et contraventions (groupe admin uniquement).
 * Base : DATA_DIR/locations/locations.sqlite (hors du dossier public), scans des permis compris.
 * Interface : inc_locations.js et inc_locations.css, insérés dans la page (jamais servis en direct).
 */
declare(strict_types=1);
if (!defined('NEO_COCKPIT')) { http_response_code(404); exit; }

define('LOC_DIR', DATA_DIR . '/locations');
const LOC_KEEP_BACKUPS = 14;                 // sauvegardes quotidiennes gardées (jours)
const LOC_SCAN_MAX     = 6 * 1024 * 1024;    // taille maximale d'un scan
const LOC_SCAN_TYPES   = ['image/jpeg' => "\xFF\xD8\xFF", 'image/png' => "\x89PNG", 'application/pdf' => '%PDF'];
const LOC_STATUTS      = ['a_traiter', 'designe', 'refacture', 'paye', 'classe'];
const LOC_PARAMS       = ['societe', 'adresse', 'npa', 'ville', 'tel', 'email', 'iban', 'signataire', 'fraisAdmin', 'marge', 'delaiFacture', 'tauxTVA', 'baseTVA', 'numTVA'];

/** Champ JavaScript => [colonne SQL, type]. L'ordre des tables est celui des dépendances. */
const LOC_MAP = [
    'vehicules' => ['plaque' => ['plaque', 'text'], 'marque' => ['marque', 'text'], 'modele' => ['modele', 'text'], 'couleur' => ['couleur', 'text'],
        'annee' => ['annee', 'num'], 'vin' => ['vin', 'text'], 'cree' => ['cree', 'text']],
    'clients' => ['prenom' => ['prenom', 'text'], 'nom' => ['nom', 'text'], 'naissance' => ['date_naissance', 'date'], 'nationalite' => ['nationalite', 'text'],
        'adresse' => ['adresse', 'text'], 'npa' => ['npa', 'text'], 'ville' => ['localite', 'text'], 'pays' => ['pays', 'text'], 'tel' => ['telephone', 'text'],
        'email' => ['email', 'text'], 'permis' => ['permis_numero', 'text'], 'permisPays' => ['permis_delivre_par', 'text'],
        'permisExpire' => ['permis_expiration', 'date'], 'notes' => ['notes', 'long'], 'cree' => ['cree', 'text']],
    'locations' => ['vehiculeId' => ['vehicule_id', 'id'], 'clientId' => ['client_id', 'id'], 'debut' => ['debut', 'datetime'], 'fin' => ['fin', 'datetime'],
        'contrat' => ['contrat', 'text'], 'prix' => ['prix', 'num'], 'kmDepart' => ['km_depart', 'num'], 'kmRetour' => ['km_retour', 'num'],
        'caution' => ['caution', 'num'], 'notes' => ['notes', 'long'], 'cree' => ['cree', 'text']],
    'contraventions' => ['plaque' => ['plaque', 'text'], 'dateHeure' => ['date_heure', 'datetime'], 'lieu' => ['lieu', 'text'], 'motif' => ['motif', 'text'],
        'montant' => ['montant', 'num'], 'autorite' => ['autorite', 'long'], 'reference' => ['reference', 'text'], 'recu' => ['recue_le', 'date'],
        'echeance' => ['echeance', 'date'], 'statut' => ['statut', 'statut'], 'locationId' => ['location_id', 'id'], 'notes' => ['notes', 'long'],
        'cree' => ['cree', 'text']],
];

class LocError extends RuntimeException {}

function loc_db(): PDO {
    static $db = null;
    if ($db) { return $db; }
    if (!is_dir(LOC_DIR) && !mkdir(LOC_DIR, 0700, true)) { throw new RuntimeException('dossier locations impossible à créer'); }
    $file = LOC_DIR . '/locations.sqlite';
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    @chmod($file, 0600);
    $db->exec('PRAGMA busy_timeout=5000');
    foreach (LOC_MAP as $table => $fields) {
        $cols = ['id TEXT PRIMARY KEY'];
        foreach ($fields as [$col, $type]) { $cols[] = $col . ($type === 'num' ? ' REAL' : ' TEXT'); }
        $cols[] = 'rev INTEGER NOT NULL DEFAULT 1';
        $cols[] = 'maj_par TEXT';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . $table . '(' . implode(', ', $cols) . ')');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS scans_permis(id TEXT PRIMARY KEY, client_id TEXT, libelle TEXT, type_mime TEXT, nom_fichier TEXT, contenu BLOB, date_ajout TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS parametres(cle TEXT PRIMARY KEY, valeur TEXT)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_scans_client ON scans_permis(client_id)');
    return $db;
}

/** Copie cohérente de la base (le SQLite du serveur, 3.7, ne connaît pas VACUUM INTO). */
function loc_copy_db(string $dest): void {
    loc_db();
    $src = new SQLite3(LOC_DIR . '/locations.sqlite', SQLITE3_OPEN_READONLY);
    $dst = new SQLite3($dest);
    $src->busyTimeout(5000);
    $ok = $src->backup($dst);
    $dst->close(); $src->close();
    if (!$ok) { @unlink($dest); throw new RuntimeException('copie de la base impossible'); }
    @chmod($dest, 0600);
}

/** Copie de la base avant la première modification de la journée. */
function loc_backup_daily(): void {
    $dir = LOC_DIR . '/sauvegardes';
    $today = $dir . '/locations-' . date('Y-m-d') . '.sqlite';
    if (is_file($today)) { return; }
    if (!is_dir($dir)) { mkdir($dir, 0700, true); }
    $part = $today . '.' . bin2hex(random_bytes(4));
    loc_copy_db($part);
    rename($part, $today);
    $all = glob($dir . '/locations-*.sqlite') ?: [];
    rsort($all);
    foreach (array_slice($all, LOC_KEEP_BACKUPS) as $old) { @unlink($old); }
}

function loc_valid_id($id): bool { return is_string($id) && (bool) preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id); }

/** Nettoie une valeur selon son type ; null = vide. Lève LocError si elle est invalide. */
function loc_value($v, string $type, string $field) {
    if ($v === null || $v === '') { return $type === 'statut' ? 'a_traiter' : null; }
    if (!is_scalar($v)) { throw new LocError("Valeur invalide ($field)."); }
    if ($type === 'num') {
        if (!is_numeric($v)) { throw new LocError("Nombre invalide ($field)."); }
        return (float) $v;
    }
    $s = str_replace("\r", '', (string) $v);
    $ok = match ($type) {
        'id'       => loc_valid_id($s),
        'date'     => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s),
        'datetime' => (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $s),
        'statut'   => in_array($s, LOC_STATUTS, true),
        default    => true,
    };
    if (!$ok) { throw new LocError("Valeur invalide ($field)."); }
    return mb_substr($s, 0, $type === 'long' ? 4000 : 300);
}

function loc_norm_plate(?string $p): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $p)); }

function loc_rev(PDO $db, string $table, string $id): ?int {
    $st = $db->prepare("SELECT rev FROM $table WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetchColumn();
    return $r === false ? null : (int) $r;
}

function loc_count(PDO $db, string $sql, array $args): int { $st = $db->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); }

/** Enregistre les modifications fiche par fiche ; refuse si quelqu'un d'autre a modifié la fiche entre-temps. */
function loc_save(array $in, array $me): array {
    $ops = is_array($in['ops'] ?? null) ? $in['ops'] : [];
    $params = is_array($in['params'] ?? null) ? $in['params'] : [];
    loc_backup_daily();
    $db = loc_db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $revs = [];
        foreach ($ops as $op) {
            $table = (string) ($op['c'] ?? '');
            $id = (string) (($op['t'] ?? '') === 'delete' ? ($op['id'] ?? '') : ($op['o']['id'] ?? ''));
            if (!isset(LOC_MAP[$table]) || !loc_valid_id($id)) { throw new LocError('Demande invalide.'); }
            $cur = loc_rev($db, $table, $id);
            $seen = isset($op['v']) ? (int) $op['v'] : null;
            if ($cur !== $seen) { throw new LocError('conflit'); }

            if (($op['t'] ?? '') === 'delete') {
                if ($table === 'vehicules' && loc_count($db, 'SELECT COUNT(*) FROM locations WHERE vehicule_id = ?', [$id])) { throw new LocError('Ce véhicule a des locations : supprimez-les d\'abord.'); }
                if ($table === 'clients') {
                    if (loc_count($db, 'SELECT COUNT(*) FROM locations WHERE client_id = ?', [$id])) { throw new LocError('Ce client a des locations : supprimez-les d\'abord.'); }
                    $db->prepare('DELETE FROM scans_permis WHERE client_id = ?')->execute([$id]);
                }
                if ($table === 'locations') { $db->prepare("UPDATE contraventions SET location_id = NULL, rev = rev + 1 WHERE location_id = ?")->execute([$id]); }
                $db->prepare("DELETE FROM $table WHERE id = ?")->execute([$id]);
                continue;
            }

            $obj = is_array($op['o'] ?? null) ? $op['o'] : [];
            $row = [];
            foreach (LOC_MAP[$table] as $field => [$col, $type]) { $row[$col] = loc_value($obj[$field] ?? null, $type, $field); }
            if ($table === 'vehicules') {
                if (loc_norm_plate($row['plaque']) === '') { throw new LocError('Plaque obligatoire.'); }
                $st = $db->prepare('SELECT plaque FROM vehicules WHERE id <> ?');
                $st->execute([$id]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) {
                    if (loc_norm_plate($p) === loc_norm_plate($row['plaque'])) { throw new LocError('Cette plaque existe déjà.'); }
                }
            }
            if ($table === 'locations') {
                if (!$row['vehicule_id'] || loc_rev($db, 'vehicules', $row['vehicule_id']) === null
                    || !$row['client_id'] || loc_rev($db, 'clients', $row['client_id']) === null) { throw new LocError('Véhicule ou client introuvable.'); }
                if (!$row['debut'] || ($row['fin'] && $row['fin'] <= $row['debut'])) { throw new LocError('La fin doit être après le début.'); }
            }
            $row['maj_par'] = $me['id'];
            $row['rev'] = ($cur ?? 0) + 1;
            $cols = array_keys($row);
            if ($cur === null) {
                $db->prepare("INSERT INTO $table(id," . implode(',', $cols) . ') VALUES(?' . str_repeat(',?', count($cols)) . ')')
                   ->execute(array_merge([$id], array_values($row)));
            } else {
                $db->prepare("UPDATE $table SET " . implode(' = ?, ', $cols) . ' = ? WHERE id = ?')
                   ->execute(array_merge(array_values($row), [$id]));
            }
            $revs[$id] = $row['rev'];
        }
        $sp = $db->prepare('INSERT OR REPLACE INTO parametres(cle, valeur) VALUES(?, ?)');
        foreach ($params as $k => $v) {
            if (in_array($k, LOC_PARAMS, true) && is_scalar($v)) { $sp->execute([$k, mb_substr((string) $v, 0, 300)]); }
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return ['ok' => true, 'revs' => $revs];
}

function loc_load(): array {
    $db = loc_db();
    $out = ['data' => [], 'params' => new stdClass()];
    foreach (LOC_MAP as $table => $fields) {
        $sel = ['id', 'rev'];
        foreach ($fields as $field => [$col, $type]) { $sel[] = "$col AS \"$field\""; }
        $rows = $db->query('SELECT ' . implode(', ', $sel) . " FROM $table")->fetchAll();
        foreach ($rows as &$r) { foreach ($r as &$v) { if ($v === null) { $v = ''; } } unset($v); }
        unset($r);
        $out['data'][$table] = $rows;
    }
    $counts = $db->query('SELECT client_id, COUNT(*) FROM scans_permis GROUP BY client_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($out['data']['clients'] as &$c) { $c['scans'] = (int) ($counts[$c['id']] ?? 0); }
    unset($c);
    $p = $db->query('SELECT cle, valeur FROM parametres')->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($p) { $out['params'] = $p; }
    return $out;
}

/** Vérifie le type réel du contenu d'un scan. */
function loc_scan_ok(string $type, string $bytes): bool {
    return isset(LOC_SCAN_TYPES[$type]) && strlen($bytes) <= LOC_SCAN_MAX && str_starts_with($bytes, LOC_SCAN_TYPES[$type]);
}

function loc_scan_insert(PDO $db, array $s, string $bytes, string $verb = 'INSERT'): void {
    $st = $db->prepare("$verb INTO scans_permis(id, client_id, libelle, type_mime, nom_fichier, contenu, date_ajout) VALUES(?,?,?,?,?,?,?)");
    $st->bindValue(1, $s['id']);
    $st->bindValue(2, $s['client']);
    $st->bindValue(3, mb_substr($s['label'], 0, 60));
    $st->bindValue(4, $s['type']);
    $st->bindValue(5, mb_substr($s['nom'], 0, 160));
    $st->bindValue(6, $bytes, PDO::PARAM_LOB);
    $st->bindValue(7, mb_substr($s['date'], 0, 40));
    $st->execute();
}

function loc_scan_add(array $in): array {
    $id = (string) ($in['id'] ?? ''); $client = (string) ($in['clientId'] ?? ''); $type = (string) ($in['type'] ?? '');
    $data = (string) ($in['data'] ?? '');
    $bytes = base64_decode((string) substr($data, (int) strpos($data, ',') + 1), true);
    if (!loc_valid_id($id) || !loc_valid_id($client) || loc_rev(loc_db(), 'clients', $client) === null) { throw new LocError('Demande invalide.'); }
    if ($bytes === false || !loc_scan_ok($type, $bytes)) { throw new LocError('Fichier refusé : image JPEG/PNG ou PDF de 6 Mo au maximum.'); }
    loc_backup_daily();
    loc_scan_insert(loc_db(), ['id' => $id, 'client' => $client, 'label' => (string) ($in['label'] ?? 'Permis'), 'type' => $type,
        'nom' => (string) ($in['nom'] ?? ''), 'date' => date('c')], $bytes);
    return ['ok' => true];
}

function loc_scan_list(string $client): array {
    $st = loc_db()->prepare('SELECT id, client_id AS "clientId", libelle AS label, type_mime AS type, nom_fichier AS nom, date_ajout AS date FROM scans_permis WHERE client_id = ? ORDER BY date_ajout');
    $st->execute([$client]);
    return $st->fetchAll();
}

function loc_scan_send(string $id): void {
    $st = loc_db()->prepare('SELECT type_mime, contenu FROM scans_permis WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r || !isset(LOC_SCAN_TYPES[$r['type_mime']])) { http_response_code(404); exit; }
    $bytes = is_resource($r['contenu']) ? (string) stream_get_contents($r['contenu']) : (string) $r['contenu'];
    header('Content-Type: ' . $r['type_mime']);
    header('Content-Length: ' . strlen($bytes));
    header('Content-Disposition: inline');
    echo $bytes;
    exit;
}

/** Reprend une base de l'ancien outil (fichier .sqlite du PC). N'écrase jamais une fiche existante ; les comptes sont ignorés. */
function loc_import(array $file, array $me): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) { throw new LocError('Fichier non reçu (trop volumineux pour le serveur ?).'); }
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 15);
    if ($head !== 'SQLite format 3') { throw new LocError('Ce fichier n\'est pas une base SQLite.'); }
    try {
        $src = new PDO('sqlite:' . $file['tmp_name'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $src->query('SELECT COUNT(*) FROM vehicules');
    } catch (PDOException $e) { throw new LocError('Base non reconnue.'); }
    loc_backup_daily();
    $db = loc_db();
    $n = ['vehicules' => 0, 'clients' => 0, 'locations' => 0, 'contraventions' => 0, 'scans' => 0, 'ignores' => 0];
    $db->exec('BEGIN IMMEDIATE');
    try {
        foreach (LOC_MAP as $table => $fields) {
            foreach ($src->query("SELECT * FROM $table") as $r) {
                $id = (string) ($r['id'] ?? '');
                if (!loc_valid_id($id) || loc_rev($db, $table, $id) !== null) { $n['ignores']++; continue; }
                $row = [];
                try { foreach ($fields as $field => [$col, $type]) { $row[$col] = loc_value($r[$col] ?? null, $type, $field); } }
                catch (LocError $e) { $n['ignores']++; continue; }
                $row['maj_par'] = $me['id'];
                $cols = array_keys($row);
                $db->prepare("INSERT INTO $table(id," . implode(',', $cols) . ') VALUES(?' . str_repeat(',?', count($cols)) . ')')
                   ->execute(array_merge([$id], array_values($row)));
                $n[$table]++;
            }
        }
        foreach ($src->query('SELECT * FROM scans_permis') as $r) {
            $id = (string) ($r['id'] ?? ''); $client = (string) ($r['client_id'] ?? ''); $type = (string) ($r['type_mime'] ?? '');
            $bytes = is_resource($r['contenu']) ? (string) stream_get_contents($r['contenu']) : (string) $r['contenu'];
            if (!loc_valid_id($id) || !loc_valid_id($client) || loc_rev($db, 'clients', $client) === null || !loc_scan_ok($type, $bytes)
                || loc_count($db, 'SELECT COUNT(*) FROM scans_permis WHERE id = ?', [$id])) { $n['ignores']++; continue; }
            loc_scan_insert($db, ['id' => $id, 'client' => $client, 'label' => (string) ($r['libelle'] ?? 'Permis'), 'type' => $type,
                'nom' => (string) ($r['nom_fichier'] ?? ''), 'date' => (string) ($r['date_ajout'] ?? date('c'))], $bytes);
            $n['scans']++;
        }
        $sp = $db->prepare('INSERT OR IGNORE INTO parametres(cle, valeur) VALUES(?, ?)');
        foreach ($src->query('SELECT cle, valeur FROM parametres') as $r) {
            if (in_array($r['cle'], LOC_PARAMS, true)) { $sp->execute([$r['cle'], mb_substr((string) $r['valeur'], 0, 300)]); }
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return ['ok' => true, 'ajoute' => $n];
}

function loc_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Point d'entrée des appels de la page (?api=...). La session est déjà vérifiée par index.php. */
function loc_api(array $me): void {
    if (!can_page($me, 'locations')) { loc_json(['error' => 'Accès refusé.'], 403); }
    $api = (string) $_GET['api'];
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($post && !hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) { loc_json(['error' => 'Session expirée : rechargez la page.'], 403); }
    session_write_close();
    try {
        $body = [];
        if ($post && $api !== 'import') { $body = json_decode((string) file_get_contents('php://input'), true); if (!is_array($body)) { throw new LocError('Demande illisible ou trop volumineuse.'); } }
        if (!$post && $api === 'data') { loc_json(loc_load()); }
        if (!$post && $api === 'scans') { loc_json(['scans' => loc_scan_list((string) ($_GET['client'] ?? ''))]); }
        if (!$post && $api === 'scan') { loc_scan_send((string) ($_GET['id'] ?? '')); }
        if (!$post && $api === 'backup') {
            $tmp = LOC_DIR . '/copie-' . bin2hex(random_bytes(6)) . '.sqlite';
            loc_copy_db($tmp);
            header('Content-Type: application/x-sqlite3');
            header('Content-Disposition: attachment; filename="neo-locations-' . date('Y-m-d') . '.sqlite"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
            unlink($tmp);
            exit;
        }
        if ($post && $api === 'save') { loc_json(loc_save($body, $me)); }
        if ($post && $api === 'scan_add') { loc_json(loc_scan_add($body)); }
        if ($post && $api === 'scan_del') { loc_backup_daily(); loc_db()->prepare('DELETE FROM scans_permis WHERE id = ?')->execute([(string) ($body['id'] ?? '')]); loc_json(['ok' => true]); }
        if ($post && $api === 'import') { loc_json(loc_import($_FILES['base'] ?? [], $me)); }
        loc_json(['error' => 'Demande inconnue.'], 404);
    } catch (LocError $e) {
        loc_json(['error' => $e->getMessage()], $e->getMessage() === 'conflit' ? 409 : 422);
    } catch (Throwable $e) {
        error_log('cockpit locations : ' . $e->getMessage());
        loc_json(['error' => 'Erreur du serveur. Rien n\'a été enregistré.'], 500);
    }
}

function locations_page(array $me): void {
    $cfg = ['csrf' => (string) $_SESSION['csrf'], 'user' => $me['id']];
    echo '<style>'; readfile(__DIR__ . '/inc_locations.css'); echo '</style>';
    echo '<div class="loc"><div class="loc-head"><h1>Locations &amp; contraventions</h1></div>'
       . '<nav class="loc-nav" id="loc-nav" aria-label="Rubriques"></nav><div id="loc-view"><p class="empty">Chargement…</p></div></div>';
    echo '<script>window.LOC_CFG=' . json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP) . ';';
    readfile(__DIR__ . '/inc_locations.js');
    echo '</script>';
}
