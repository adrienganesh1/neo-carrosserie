<?php
/*
 * Cockpit Neo — agenda des entrées de véhicules (mécanique et carrosserie).
 * Groupe admin : saisie et modification. Groupes carrossier et mécanicien : consultation.
 * Données : DATA_DIR/agenda.json (hors du dossier public).
 */
declare(strict_types=1);
if (!defined('NEO_COCKPIT')) { http_response_code(404); exit; }

const AGENDA_FILE = DATA_DIR . '/agenda.json';
const AG_TYPES  = ['mecanique' => 'Mécanique', 'carrosserie' => 'Carrosserie', 'les_deux' => 'Méca + carrosserie'];
const AG_STATUS = ['prevu' => 'Prévu', 'en_atelier' => 'À l\'atelier', 'termine' => 'Terminé', 'rendu' => 'Rendu au client', 'annule' => 'Annulé'];
const AG_JOURS  = ['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'];

function agenda_tx(callable $fn) {
    $fp = fopen(AGENDA_FILE, 'c+');
    if (!$fp) { throw new RuntimeException('agenda.json illisible'); }
    flock($fp, LOCK_EX);
    $d = json_decode(stream_get_contents($fp) ?: '', true);
    if (!is_array($d)) { $d = ['seq' => 0, 'entries' => []]; }
    [$res, $d] = $fn($d);
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    @chmod(AGENDA_FILE, 0600);
    return $res;
}

function agenda_entries(): array {
    if (!is_readable(AGENDA_FILE)) { return []; }
    $fp = fopen(AGENDA_FILE, 'r'); flock($fp, LOCK_SH);
    $d = json_decode(stream_get_contents($fp) ?: '', true);
    flock($fp, LOCK_UN); fclose($fp);
    return is_array($d['entries'] ?? null) ? $d['entries'] : [];
}

function ag_date(string $s): ?string {
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : null;
}
function ag_text(string $k, int $max): string { return mb_substr(trim(str_replace("\r", '', (string) ($_POST[$k] ?? ''))), 0, $max); }
function ag_monday(string $day): string { $d = new DateTime($day); $d->modify('monday this week'); return $d->format('Y-m-d'); }
function ag_fr(string $ymd): string { $d = new DateTime($ymd); return AG_JOURS[(int) $d->format('N') - 1] . ' ' . $d->format('d.m'); }

/** Traite les formulaires de l'agenda (groupe admin uniquement). Renvoie l'adresse de retour. */
function agenda_post(array $me): string {
    $back = '/cockpit/?p=agenda';
    if (!can_edit_agenda($me) || !csrf_ok()) { return $back . '&msg=refus'; }
    $act = (string) ($_POST['action'] ?? '');
    if ($act === 'ag_delete') {
        $id = (int) ($_POST['id'] ?? 0);
        $ok = agenda_tx(function (array $d) use ($id) {
            $before = count($d['entries']);
            $d['entries'] = array_values(array_filter($d['entries'], fn($e) => (int) $e['id'] !== $id));
            return [$before !== count($d['entries']), $d];
        });
        return $back . '&w=' . rawurlencode((string) ($_POST['w'] ?? '')) . '&msg=' . ($ok ? 'supprime' : 'introuvable');
    }
    if ($act !== 'ag_save') { return $back; }
    $again = (int) ($_POST['id'] ?? 0) > 0 ? '&edit=' . (int) $_POST['id'] : '&new=1';
    $in = ag_date((string) ($_POST['date_in'] ?? ''));
    $out = ($_POST['date_out'] ?? '') === '' ? '' : ag_date((string) $_POST['date_out']);
    $heure = (string) ($_POST['heure'] ?? '');
    $type = (string) ($_POST['type'] ?? '');
    $stat = (string) ($_POST['statut'] ?? 'prevu');
    $veh = ag_text('vehicule', 80);
    if (!$in || $out === null || ($out !== '' && $out < $in) || ($heure !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure))
        || !isset(AG_TYPES[$type]) || !isset(AG_STATUS[$stat]) || $veh === '') {
        return $back . '&msg=invalide' . $again;
    }
    $tel = ag_text('telephone', 30);
    if ($tel !== '' && !preg_match('/^[0-9 +().\/-]{6,30}$/', $tel)) { return $back . '&msg=invalide' . $again; }
    $e = [
        'date_in' => $in, 'heure' => $heure, 'date_out' => $out, 'type' => $type, 'statut' => $stat,
        'vehicule' => $veh, 'plaque' => ag_text('plaque', 20), 'client' => ag_text('client', 80), 'telephone' => $tel,
        'travaux' => ag_text('travaux', 600), 'assigne' => ag_text('assigne', 60), 'note' => ag_text('note', 400),
        'maj' => date('c'), 'maj_par' => $me['id'],
    ];
    $id = (int) ($_POST['id'] ?? 0);
    agenda_tx(function (array $d) use ($e, $id, $me) {
        if ($id > 0) {
            foreach ($d['entries'] as &$x) { if ((int) $x['id'] === $id) { $x = ['id' => $id, 'cree' => $x['cree'] ?? date('c'), 'cree_par' => $x['cree_par'] ?? ''] + $e; } }
            unset($x);
        } else {
            $d['seq'] = (int) ($d['seq'] ?? 0) + 1;
            $d['entries'][] = ['id' => $d['seq'], 'cree' => date('c'), 'cree_par' => $me['id']] + $e;
        }
        return [null, $d];
    });
    return $back . '&w=' . ag_monday($in) . '&msg=enregistre';
}

function ag_card(array $e, bool $edit, string $w): string {
    $t = (string) $e['type']; $s = (string) $e['statut'];
    $cls = ['prevu' => 'mute', 'en_atelier' => 'warn', 'termine' => 'ok', 'rendu' => 'ok', 'annule' => 'crit'][$s] ?? 'mute';
    $o = '<article class="veh t-' . h($t) . ($s === 'annule' ? ' annule' : '') . '" id="e' . (int) $e['id'] . '">';
    $o .= '<div class="veh-top"><span class="vt">' . h(AG_TYPES[$t] ?? $t) . '</span>'
        . ($e['heure'] !== '' ? '<span class="vh">' . h($e['heure']) . '</span>' : '') . '</div>';
    $o .= '<h3>' . h($e['vehicule']) . ($e['plaque'] !== '' ? ' <small>' . h($e['plaque']) . '</small>' : '') . '</h3>';
    if ($e['travaux'] !== '') { $o .= '<p class="vtrav">' . nl2br(h($e['travaux'])) . '</p>'; }
    $o .= '<p class="vmeta"><span class="tag ' . $cls . '">' . h(AG_STATUS[$s] ?? $s) . '</span>';
    if ($e['date_out'] !== '') { $o .= ' Sortie prévue : <b>' . h(ag_fr($e['date_out'])) . '</b>'; }
    $o .= '</p>';
    $who = [];
    if ($e['client'] !== '') { $who[] = h($e['client']); }
    if ($e['telephone'] !== '') { $who[] = '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $e['telephone'])) . '">' . h($e['telephone']) . '</a>'; }
    if ($who) { $o .= '<p class="vwho">' . implode(' · ', $who) . '</p>'; }
    if ($e['assigne'] !== '') { $o .= '<p class="vwho">Pour : <b>' . h($e['assigne']) . '</b></p>'; }
    if ($e['note'] !== '') { $o .= '<p class="vnote">' . nl2br(h($e['note'])) . '</p>'; }
    if ($edit) { $o .= '<p class="vedit"><a href="/cockpit/?p=agenda&amp;w=' . h($w) . '&amp;edit=' . (int) $e['id'] . '#form">Modifier</a></p>'; }
    return $o . '</article>';
}

function ag_form(?array $e, string $w): string {
    $v = fn($k, $def = '') => h((string) ($e[$k] ?? $def));
    $sel = function (string $name, array $opts, string $cur) {
        $o = '<select name="' . $name . '" id="f-' . $name . '">';
        foreach ($opts as $k => $l) { $o .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($l) . '</option>'; }
        return $o . '</select>';
    };
    $o = '<form class="agform" id="form" method="post" action="/cockpit/?p=agenda">' . csrf_field()
       . '<input type="hidden" name="action" value="ag_save"><input type="hidden" name="id" value="' . (int) ($e['id'] ?? 0) . '">'
       . '<div class="fgrid">'
       . '<div><label for="f-date_in">Date d\'entrée *</label><input type="date" id="f-date_in" name="date_in" required value="' . $v('date_in', date('Y-m-d')) . '"></div>'
       . '<div><label for="f-heure">Heure</label><input type="time" id="f-heure" name="heure" value="' . $v('heure') . '"></div>'
       . '<div><label for="f-date_out">Sortie prévue</label><input type="date" id="f-date_out" name="date_out" value="' . $v('date_out') . '"></div>'
       . '<div><label for="f-type">Type de travaux *</label>' . $sel('type', AG_TYPES, (string) ($e['type'] ?? 'mecanique')) . '</div>'
       . '<div class="wide"><label for="f-vehicule">Véhicule (marque, modèle, couleur) *</label><input id="f-vehicule" name="vehicule" maxlength="80" required value="' . $v('vehicule') . '" placeholder="Ex. : VW Golf grise"></div>'
       . '<div><label for="f-plaque">Plaque</label><input id="f-plaque" name="plaque" maxlength="20" value="' . $v('plaque') . '" placeholder="VD 123456"></div>'
       . '<div><label for="f-statut">Statut</label>' . $sel('statut', AG_STATUS, (string) ($e['statut'] ?? 'prevu')) . '</div>'
       . '<div class="wide"><label for="f-travaux">Travaux à faire</label><textarea id="f-travaux" name="travaux" rows="3" maxlength="600" placeholder="Ex. : service, plaquettes avant ; aile arrière gauche à redresser et peindre">' . $v('travaux') . '</textarea></div>'
       . '<div><label for="f-client">Client</label><input id="f-client" name="client" maxlength="80" value="' . $v('client') . '"></div>'
       . '<div><label for="f-telephone">Téléphone</label><input id="f-telephone" name="telephone" type="tel" maxlength="30" value="' . $v('telephone') . '"></div>'
       . '<div><label for="f-assigne">Pour qui (atelier)</label><input id="f-assigne" name="assigne" maxlength="60" value="' . $v('assigne') . '" placeholder="Ex. : carrosserie, Marco"></div>'
       . '<div class="wide"><label for="f-note">Remarque</label><textarea id="f-note" name="note" rows="2" maxlength="400" placeholder="Ex. : véhicule de courtoisie, pièces commandées">' . $v('note') . '</textarea></div>'
       . '</div><div class="btns"><button class="b-ok">' . ($e ? 'Enregistrer les modifications' : 'Ajouter au planning') . '</button>'
       . '<a class="b-link" href="/cockpit/?p=agenda&amp;w=' . h($w) . '">Annuler</a></div></form>';
    if ($e) {
        $o .= '<form method="post" action="/cockpit/?p=agenda" class="agdel" onsubmit="return confirm(\'Supprimer cette entrée du planning ?\')">' . csrf_field()
            . '<input type="hidden" name="action" value="ag_delete"><input type="hidden" name="id" value="' . (int) $e['id'] . '">'
            . '<input type="hidden" name="w" value="' . h($w) . '"><button class="b-del">Supprimer cette entrée</button></form>';
    }
    return $o;
}

function agenda_page(array $me): void {
    $edit = can_edit_agenda($me);
    $today = date('Y-m-d');
    $w = ag_date((string) ($_GET['w'] ?? '')) ? ag_monday((string) $_GET['w']) : ag_monday($today);
    $prev = (new DateTime($w))->modify('-7 days')->format('Y-m-d');
    $next = (new DateTime($w))->modify('+7 days')->format('Y-m-d');
    $end = (new DateTime($w))->modify('+6 days')->format('Y-m-d');
    $f = (string) ($_GET['f'] ?? '');
    $all = agenda_entries();
    $match = fn($e) => $f === '' || $e['type'] === $f || $e['type'] === 'les_deux';
    $q = fn($extra = '') => '/cockpit/?p=agenda&amp;w=' . h($w) . ($f !== '' ? '&amp;f=' . h($f) : '') . $extra;
    $msgs = ['enregistre' => ['ok', 'Entrée enregistrée.'], 'supprime' => ['ok', 'Entrée supprimée.'],
             'invalide' => ['crit', 'Formulaire incomplet : date d\'entrée, véhicule et type sont obligatoires ; la sortie ne peut pas précéder l\'entrée.'],
             'refus' => ['crit', 'Action refusée. Rechargez la page.'], 'introuvable' => ['crit', 'Entrée introuvable.']];
    $msg = $msgs[(string) ($_GET['msg'] ?? '')] ?? null;
    echo '<div class="ag-head"><div><h1>Planning de l\'atelier</h1><p class="stamp">Semaine du <b>' . h(ag_fr($w)) . '</b> au <b>' . h(ag_fr($end)) . '</b>'
       . ($edit ? '' : ' · consultation') . '</p></div><div class="ag-nav">'
       . '<a href="/cockpit/?p=agenda&amp;w=' . $prev . ($f ? '&amp;f=' . h($f) : '') . '">← Semaine précédente</a>'
       . '<a href="/cockpit/?p=agenda' . ($f ? '&amp;f=' . h($f) : '') . '">Cette semaine</a>'
       . '<a href="/cockpit/?p=agenda&amp;w=' . $next . ($f ? '&amp;f=' . h($f) : '') . '">Semaine suivante →</a></div></div>';
    echo '<nav class="ag-filter" aria-label="Filtrer">';
    foreach (['' => 'Tout', 'mecanique' => 'Mécanique', 'carrosserie' => 'Carrosserie'] as $k => $l) {
        echo '<a href="/cockpit/?p=agenda&amp;w=' . h($w) . ($k ? '&amp;f=' . $k : '') . '"' . ($f === $k ? ' aria-current="page"' : '') . '>' . $l . '</a>';
    }
    if ($edit) { echo '<a class="ag-add" href="' . $q('&amp;new=1') . '#form">+ Nouvelle entrée</a>'; }
    echo '</nav>';
    if ($msg) { echo '<p class="flash ' . $msg[0] . '" role="status">' . h($msg[1]) . '</p>'; }

    if ($edit && (isset($_GET['new']) || isset($_GET['edit']))) {
        $cur = null;
        if (isset($_GET['edit'])) { foreach ($all as $e) { if ((int) $e['id'] === (int) $_GET['edit']) { $cur = $e; } } }
        echo '<section class="sec"><div class="sec-h"><h2>' . ($cur ? 'Modifier l\'entrée' : 'Nouvelle entrée') . '</h2><span>* obligatoire</span></div><div class="panel">' . ag_form($cur, $w) . '</div></section>';
    }

    // Au garage maintenant
    $now = array_filter($all, fn($e) => $match($e) && ($e['statut'] === 'en_atelier' || ($e['statut'] === 'termine')));
    usort($now, fn($a, $b) => strcmp($a['date_out'] ?: '9999', $b['date_out'] ?: '9999'));
    echo '<section class="sec"><div class="sec-h"><h2>À l\'atelier en ce moment · ' . count($now) . '</h2><span>statut « À l\'atelier » ou « Terminé », pas encore rendu</span></div>';
    echo $now ? '<div class="veh-row">' . implode('', array_map(fn($e) => ag_card($e, $edit, $w), $now)) . '</div>' : '<p class="empty">Aucun véhicule à l\'atelier pour le moment.</p>';
    echo '</section>';

    // Semaine
    echo '<section class="sec"><div class="sec-h"><h2>Entrées de la semaine</h2><span>par jour d\'entrée · sorties prévues en bas de chaque jour</span></div><div class="week">';
    for ($i = 0; $i < 6; $i++) {
        $day = (new DateTime($w))->modify("+$i days")->format('Y-m-d');
        $ins = array_filter($all, fn($e) => $match($e) && $e['date_in'] === $day);
        usort($ins, fn($a, $b) => strcmp($a['heure'] ?: '99', $b['heure'] ?: '99'));
        $outs = array_filter($all, fn($e) => $match($e) && $e['date_out'] === $day && !in_array($e['statut'], ['rendu', 'annule'], true));
        echo '<div class="day' . ($day === $today ? ' today' : '') . '"><div class="day-h">' . h(ag_fr($day)) . ($day === $today ? ' <span class="tag ok">Aujourd\'hui</span>' : '') . '</div>';
        echo $ins ? implode('', array_map(fn($e) => ag_card($e, $edit, $w), $ins)) : '<p class="day-empty">Aucune entrée</p>';
        if ($outs) {
            echo '<div class="outs"><b>Sorties prévues</b>';
            foreach ($outs as $e) { echo '<p>' . h($e['vehicule']) . ($e['plaque'] !== '' ? ' · ' . h($e['plaque']) : '') . '</p>'; }
            echo '</div>';
        }
        echo '</div>';
    }
    echo '</div></section>';
}
