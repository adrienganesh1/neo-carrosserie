<?php
/*
 * Cockpit Neo — gestion des comptes (groupe admin) et création du mot de passe par lien personnel.
 * Personne d'autre que l'utilisateur ne choisit ni ne voit son mot de passe.
 */
declare(strict_types=1);
if (!defined('NEO_COCKPIT')) { http_response_code(404); exit; }

/** Formulaires de la page Utilisateurs. Renvoie l'adresse de retour ; un nouveau lien est gardé une fois en session. */
function users_post(array $me): string {
    $back = '/cockpit/?p=utilisateurs';
    if (!can_page($me, 'utilisateurs') || !csrf_ok()) { return $back . '&msg=refus'; }
    $act = (string) ($_POST['action'] ?? '');
    $u = strtolower(trim((string) ($_POST['u'] ?? '')));
    if (!valid_username($u)) { return $back . '&msg=identifiant'; }
    $res = users_tx(function (array $d) use ($act, $u, $me) {
        $users = &$d['users'];
        switch ($act) {
            case 'u_add':
                if (isset($users[$u])) { return [['msg' => 'existe'], $d]; }
                $g = (string) ($_POST['group'] ?? '');
                $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 60);
                if (!isset(GROUPS[$g]) || $name === '') { return [['msg' => 'incomplet'], $d]; }
                $users[$u] = ['name' => $name, 'group' => $g, 'hash' => '', 'active' => true, 'created' => date('c'), 'created_by' => $me['id'], 'setup' => null];
                $tok = setup_token_for($users[$u]);
                return [['msg' => 'cree', 'link' => [$u, setup_url($tok)]], $d];
            case 'u_link':
                if (!isset($users[$u])) { return [['msg' => 'introuvable'], $d]; }
                $tok = setup_token_for($users[$u]);
                return [['msg' => 'lien', 'link' => [$u, setup_url($tok)]], $d];
            case 'u_group':
                $g = (string) ($_POST['group'] ?? '');
                if (!isset($users[$u]) || !isset(GROUPS[$g])) { return [['msg' => 'introuvable'], $d]; }
                if ($u === $me['id']) { return [['msg' => 'soimeme'], $d]; }
                $users[$u]['group'] = $g;
                return [['msg' => 'groupe'], $d];
            case 'u_toggle':
                if (!isset($users[$u])) { return [['msg' => 'introuvable'], $d]; }
                if ($u === $me['id']) { return [['msg' => 'soimeme'], $d]; }
                $users[$u]['active'] = empty($users[$u]['active']);
                if (!$users[$u]['active']) { $users[$u]['setup'] = null; }
                $nAdmins = count(array_filter($users, fn($x) => !empty($x['active']) && ($x['group'] ?? '') === 'admin' && !empty($x['hash'])));
                if ($nAdmins < 1) { $users[$u]['active'] = true; return [['msg' => 'dernieradmin'], $d]; }
                return [['msg' => $users[$u]['active'] ? 'reactive' : 'desactive'], $d];
        }
        return [['msg' => 'refus'], $d];
    });
    if (!empty($res['link'])) { $_SESSION['new_link'] = $res['link']; }
    return $back . '&msg=' . $res['msg'];
}

function users_page(array $me): void {
    $msgs = ['cree' => ['ok', 'Compte créé. Envoyez le lien ci-dessous à la personne : elle choisira elle-même son mot de passe.'],
             'lien' => ['ok', 'Nouveau lien créé. L\'ancien lien ne fonctionne plus.'],
             'groupe' => ['ok', 'Groupe modifié.'], 'desactive' => ['ok', 'Compte désactivé : la personne est déconnectée immédiatement.'],
             'reactive' => ['ok', 'Compte réactivé.'], 'existe' => ['crit', 'Cet identifiant existe déjà.'],
             'incomplet' => ['crit', 'Nom et groupe obligatoires.'], 'identifiant' => ['crit', 'Identifiant : 2 à 32 caractères, minuscules, chiffres, point, tiret.'],
             'soimeme' => ['crit', 'Vous ne pouvez pas modifier votre propre groupe ni désactiver votre compte.'],
             'dernieradmin' => ['crit', 'Il doit rester au moins un compte admin actif.'], 'introuvable' => ['crit', 'Compte introuvable.'],
             'refus' => ['crit', 'Action refusée. Rechargez la page.']];
    $msg = $msgs[(string) ($_GET['msg'] ?? '')] ?? null;
    echo '<h1>Utilisateurs</h1><p class="stamp">Groupe <b>admin</b> : tout le cockpit et la saisie du planning. Groupes <b>carrossier</b> et <b>mécanicien</b> : consultation du planning uniquement.</p>';
    if ($msg) { echo '<p class="flash ' . $msg[0] . '" role="status">' . h($msg[1]) . '</p>'; }
    $link = $_SESSION['new_link'] ?? null; unset($_SESSION['new_link']);
    if ($link) {
        echo '<div class="panel linkbox"><p><b>Lien pour ' . h($link[0]) . '</b> (valable ' . SETUP_HOURS . ' h, une seule fois). Copiez-le maintenant : il ne sera plus affiché.</p>'
           . '<input readonly class="linkfield" value="' . h($link[1]) . '" onclick="this.select()"></div>';
    }
    $groupSel = function (string $cur, string $name = 'group') {
        $o = '<select name="' . $name . '">';
        foreach (GROUPS as $k => $g) { $o .= '<option value="' . $k . '"' . ($k === $cur ? ' selected' : '') . '>' . h($g['label']) . '</option>'; }
        return $o . '</select>';
    };
    echo '<section class="sec"><div class="sec-h"><h2>Comptes</h2><span>' . count(users_all()) . '</span></div><div class="tbl"><table>'
       . '<tr><th>Nom</th><th>Identifiant</th><th>Groupe</th><th>État</th><th>Actions</th></tr>';
    foreach (users_all() as $u => $info) {
        $state = empty($info['active']) ? '<span class="tag crit">Désactivé</span>'
              : (empty($info['hash']) ? '<span class="tag warn">Mot de passe à créer</span>' : '<span class="tag ok">Actif</span>');
        $self = $u === $me['id'];
        echo '<tr><td>' . h((string) $info['name']) . ($self ? ' <small>(vous)</small>' : '') . '</td><td>' . h((string) $u) . '</td><td>';
        if ($self) { echo h(GROUPS[$info['group']]['label'] ?? $info['group']); }
        else {
            echo '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="u_group"><input type="hidden" name="u" value="' . h((string) $u) . '">'
               . $groupSel((string) $info['group']) . ' <button class="b-small">Changer</button></form>';
        }
        echo '</td><td>' . $state . '</td><td class="acts">';
        if (!empty($info['active'])) {
            echo '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="action" value="u_link"><input type="hidden" name="u" value="' . h((string) $u) . '">'
               . '<button class="b-small">' . (empty($info['hash']) ? 'Nouveau lien' : 'Lien pour changer le mot de passe') . '</button></form>';
        }
        if (!$self) {
            echo '<form method="post" class="inline"' . (!empty($info['active']) ? ' onsubmit="return confirm(\'Désactiver ce compte ?\')"' : '') . '>' . csrf_field()
               . '<input type="hidden" name="action" value="u_toggle"><input type="hidden" name="u" value="' . h((string) $u) . '">'
               . '<button class="b-small">' . (!empty($info['active']) ? 'Désactiver' : 'Réactiver') . '</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</table></div></section>';
    echo '<section class="sec"><div class="sec-h"><h2>Ajouter une personne</h2><span>un lien personnel lui permettra de choisir son mot de passe</span></div><div class="panel">'
       . '<form method="post" class="agform">' . csrf_field() . '<input type="hidden" name="action" value="u_add"><div class="fgrid">'
       . '<div><label for="nu-name">Nom affiché *</label><input id="nu-name" name="name" maxlength="60" required placeholder="Ex. : Alija"></div>'
       . '<div><label for="nu-u">Identifiant de connexion *</label><input id="nu-u" name="u" maxlength="32" required pattern="[a-z0-9][a-z0-9._\-]{1,31}" placeholder="ex. alija"></div>'
       . '<div><label for="nu-g">Groupe *</label>' . $groupSel('carrossier') . '</div>'
       . '</div><div class="btns"><button class="b-ok">Créer le compte et le lien</button></div></form></div></section>';
}

/** Page publique de création du mot de passe (lien personnel). */
function setup_page(string $tok, string &$error): void {
    $u = setup_find($tok);
    if (!$u) { echo '<p class="login-msg crit">Ce lien n\'est plus valable. Demandez un nouveau lien à un administrateur (Adrien ou Alija).</p>'; return; }
    $info = users_all()[$u];
    echo '<p class="login-intro">Bonjour ' . h((string) $info['name']) . '. Choisissez votre mot de passe (' . PW_MIN . ' caractères minimum).</p>';
    if ($error !== '') { echo '<p class="login-msg crit" role="alert">' . h($error) . '</p>'; }
    echo '<input type="hidden" name="action" value="setup"><input type="hidden" name="tok" value="' . h($tok) . '">'
       . '<label for="su-u">Identifiant</label><input id="su-u" name="username" value="' . h($u) . '" readonly autocomplete="username" class="ro">'
       . '<label for="pw1">Nouveau mot de passe</label><input id="pw1" name="pw1" type="password" required minlength="' . PW_MIN . '" autocomplete="new-password" autofocus>'
       . '<label for="pw2">Confirmez</label><input id="pw2" name="pw2" type="password" required minlength="' . PW_MIN . '" autocomplete="new-password">'
       . csrf_field() . '<button type="submit">Enregistrer mon mot de passe</button>';
}

/** Traite la création du mot de passe. Renvoie un message d'erreur, ou '' si c'est fait. */
function setup_post(): string {
    if (!csrf_ok()) { return 'Session expirée. Rechargez la page.'; }
    $tok = (string) ($_POST['tok'] ?? '');
    $u = setup_find($tok);
    if (!$u) { return 'Ce lien n\'est plus valable.'; }
    $p1 = (string) ($_POST['pw1'] ?? ''); $p2 = (string) ($_POST['pw2'] ?? '');
    if (mb_strlen($p1) < PW_MIN) { return 'Mot de passe trop court : ' . PW_MIN . ' caractères minimum.'; }
    if (!hash_equals($p1, $p2)) { return 'Les deux saisies sont différentes.'; }
    if (strtolower($p1) === $u) { return 'Le mot de passe ne peut pas être votre identifiant.'; }
    $ok = users_tx(function (array $d) use ($u, $tok) {
        $s = $d['users'][$u]['setup'] ?? null;
        if (!is_array($s) || !hash_equals((string) $s['hash'], hash('sha256', $tok)) || (int) $s['exp'] < time()) { return [false, $d]; }
        $d['users'][$u]['hash'] = password_hash((string) $_POST['pw1'], PASSWORD_DEFAULT);
        $d['users'][$u]['setup'] = null;
        $d['users'][$u]['pw_set'] = date('c');
        return [true, $d];
    });
    return $ok ? '' : 'Ce lien n\'est plus valable.';
}
