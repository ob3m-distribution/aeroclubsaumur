<?php
declare(strict_types=1);

require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/inscription.php';
require_once __DIR__ . '/../inc/mail.php';
require_once __DIR__ . '/../inc/documents-membre.php';
exiger_droit('membres.documents');
$ecriture = peut('membres.gerer');   // validation des dossiers ; sinon consultation seule
$peutEnvoyer = $ecriture || peut('membres.relancer');   // envoi des liens de réinscription

$moi   = membre_connecte();
$campagne = COTISATION_ANNEE;   // année du formulaire de réinscription en cours

/* Année affichée dans la liste des adhésions. Nombre de dossiers par année
   (hors demandes) ; par défaut, la campagne en cours ou l'année précédente,
   celle qui a le plus de dossiers : au démarrage d'une campagne, la liste
   de l'an passé reste affichée tant que peu de membres se sont réinscrits. */
$parAnnee = [$campagne => 0, $campagne - 1 => 0];
foreach (db()->query('SELECT annee, COUNT(*) n FROM inscriptions WHERE type <> "demande" GROUP BY annee') as $r) {
    $parAnnee[(int) $r['annee']] = (int) $r['n'];
}
krsort($parAnnee);
$anneeDemandee = (int) ($_GET['annee'] ?? 0);
$annee = isset($parAnnee[$anneeDemandee])
    ? $anneeDemandee
    : ($parAnnee[$campagne - 1] > $parAnnee[$campagne] ? $campagne - 1 : $campagne);

/** Lien absolu vers un formulaire du site. */
function lien_formulaire(string $slug): string
{
    return 'https://' . ($_SERVER['HTTP_HOST'] ?? 'dev.aeroclub-saumur.fr') . '/' . $slug;
}
function lien_reinscription(): string { return lien_formulaire('reinscription'); }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? 'valider');
    $actionEnvoi = in_array($action, ['lien_email', 'lien_preinscription', 'lien_membre', 'lien_groupe'], true);
    if (!($actionEnvoi ? $peutEnvoyer : $ecriture)) {
        $_SESSION['message_erreur'] = 'Votre rôle ne permet pas cette action.';
    } elseif (!jeton_csrf_valide($_POST['csrf'] ?? null)) {
        $_SESSION['message_erreur'] = 'Session expirée, action non effectuée.';
    } elseif ($action === 'lien_email') {
        // Envoi du lien de réinscription à une adresse saisie librement.
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['message_erreur'] = 'Adresse e-mail invalide.';
        } else {
            $ok = email_lien_reinscription($email, '', lien_reinscription());
            journaliser('reinscription.lien_email', $email);
            $_SESSION['message_succes'] = $ok
                ? 'Lien de réinscription envoyé à ' . $email . '.'
                : 'L’e-mail n’a pas pu être envoyé.';
        }
    } elseif ($action === 'lien_preinscription') {
        // Envoi du lien de pré-inscription à une adresse (nouveau membre potentiel).
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['message_erreur'] = 'Adresse e-mail invalide.';
        } else {
            $ok = email_lien_preinscription($email, lien_formulaire('preinscription'));
            journaliser('preinscription.lien_email', $email);
            $_SESSION['message_succes'] = $ok
                ? 'Lien de pré-inscription envoyé à ' . $email . '.'
                : 'L’e-mail n’a pas pu être envoyé.';
        }
    } elseif ($action === 'lien_membre') {
        // Envoi du lien au membre / à l'adresse de la ligne.
        $email  = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $prenom = (string) ($_POST['prenom'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['message_erreur'] = 'Ce membre n’a pas d’adresse e-mail valide.';
        } else {
            $ok = email_lien_reinscription($email, $prenom, lien_reinscription());
            journaliser('reinscription.lien_membre', $email);
            $_SESSION['message_succes'] = $ok
                ? 'Lien de réinscription envoyé à ' . $email . '.'
                : 'L’e-mail n’a pas pu être envoyé.';
        }
    } elseif ($action === 'creer_dossier') {
        // Réinscription faite par le bureau : dossier de l'année en cours créé à partir de celui de l'an dernier.
        if (!$ecriture) {
            $_SESSION['message_erreur'] = 'Votre rôle ne permet pas cette action.';
        } else {
            $src = db()->prepare('SELECT membre_id FROM inscriptions WHERE id = ?');
            $src->execute([(int) ($_POST['id'] ?? 0)]);
            $mid = (int) ($src->fetchColumn() ?: 0);
            $mb = db()->prepare('SELECT * FROM membres WHERE id = ?');
            $mb->execute([$mid]);
            $membre = $mid ? $mb->fetch() : false;
            if (!$membre) {
                $_SESSION['message_erreur'] = 'Ce dossier n’est pas rattaché à un compte membre.';
            } else {
                $existant = inscription_annee($mid, $campagne);
                if ($existant) {
                    $nouvelId = (int) $existant['id'];
                } else {
                    $dNouveau = inscription_prefill($membre, $campagne);
                    $manque = inscription_manquants($dNouveau);
                    $nouvelId = inscription_enregistrer($mid, $campagne, $dNouveau, $manque ? 'brouillon' : 'complet');
                    journaliser('inscription.creee_par_bureau', 'inscription#' . $nouvelId, 'membre#' . $mid);
                    $_SESSION['message_succes'] = 'Dossier ' . $campagne . ' créé à partir de celui de l’an dernier.'
                        . ($manque ? ' Il manque : ' . implode(' ', $manque) . ' Complétez la fiche.' : ' Vérifiez la fiche, puis validez la cotisation dans la liste.');
                }
                header('Location: /admin/adherent.php?i=' . $nouvelId, true, 303);
                exit;
            }
        }
    } elseif ($action === 'lien_groupe') {
        // Envoi du lien de réinscription aux dossiers cochés (une adresse = un seul envoi).
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
        if (!$ids) {
            $_SESSION['message_erreur'] = 'Aucun adhérent sélectionné.';
        } else {
            set_time_limit(600);
            $lire = db()->prepare(
                'SELECT COALESCE(NULLIF(m.email, ""), i.courriel) AS email, COALESCE(NULLIF(m.prenom, ""), i.prenom) AS prenom
                   FROM inscriptions i LEFT JOIN membres m ON m.id = i.membre_id WHERE i.id = ?'
            );
            $deja = [];
            $ok = 0;
            $echecs = [];
            foreach ($ids as $idIns) {
                $lire->execute([$idIns]);
                $r = $lire->fetch();
                $email = mb_strtolower(trim((string) ($r['email'] ?? '')));
                if (!$r || isset($deja[$email])) continue;
                $deja[$email] = true;
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $echecs[] = $email !== '' ? $email : 'adresse manquante (dossier ' . $idIns . ')'; continue; }
                if (email_lien_reinscription($email, (string) $r['prenom'], lien_reinscription())) $ok++;
                else $echecs[] = $email;
            }
            journaliser('reinscription.lien_groupe', 'inscriptions', $ok . ' envoyé(s) / ' . count($ids));
            $_SESSION['message_succes'] = $ok . ' lien' . ($ok > 1 ? 's' : '') . ' de réinscription envoyé' . ($ok > 1 ? 's' : '') . '.';
            if ($echecs) {
                $_SESSION['message_erreur'] = 'Échec d’envoi pour : ' . implode(', ', $echecs) . '.';
            }
        }
    } else {
        // Validation manuelle (cotisation / licence / médicale) tracée.
        $id  = (int) ($_POST['id'] ?? 0);
        $moiId = (int) $moi['id'];
        $flags = [
            'cotisation' => !empty($_POST['cotisation_ok']) ? 1 : 0,
            'licence'    => !empty($_POST['licence_ok']) ? 1 : 0,
            'medicale'   => !empty($_POST['medicale_ok']) ? 1 : 0,
        ];
        foreach ($flags as $nom => $v) {
            $sql = "UPDATE inscriptions SET
                        {$nom}_ok = ?,
                        {$nom}_ok_le  = CASE WHEN ? = 1 THEN COALESCE({$nom}_ok_le, NOW()) ELSE NULL END,
                        {$nom}_ok_par = CASE WHEN ? = 1 THEN COALESCE({$nom}_ok_par, ?) ELSE NULL END
                    WHERE id = ?";
            db()->prepare($sql)->execute([$v, $v, $v, $moiId, $id]);
        }
        $modeChoisi = (string) ($_POST['mode_paiement'] ?? '');
        if ($flags['cotisation'] && isset(MODES_PAIEMENT_INSCRIPTION[$modeChoisi])) {
            db()->prepare('UPDATE inscriptions SET mode_paiement = ? WHERE id = ?')->execute([$modeChoisi, $id]);
        }
        // Un brouillon complet passe d'abord en « complet » ; un brouillon incomplet reste tel quel, avec la liste de ce qui manque.
        $manqueBrouillon = inscription_promouvoir_si_complet($id);
        if ($flags['cotisation']) {
            db()->prepare("UPDATE inscriptions SET statut = 'valide', valide_le = COALESCE(valide_le, NOW()),
                           valide_par = COALESCE(valide_par, ?) WHERE id = ? AND statut IN ('complet','paye')")
                ->execute([$moiId, $id]);
        } else {
            db()->prepare("UPDATE inscriptions SET statut = 'complet', valide_le = NULL, valide_par = NULL
                           WHERE id = ? AND statut = 'valide'")->execute([$id]);
        }
        journaliser('inscription.valide', 'inscription#' . $id, implode(',', array_keys(array_filter($flags))));
        $_SESSION['message_succes'] = 'Suivi mis à jour.';
        $statutApres = db()->prepare('SELECT statut FROM inscriptions WHERE id = ?');
        $statutApres->execute([$id]);
        if ($flags['cotisation'] && $statutApres->fetchColumn() === 'brouillon') {
            unset($_SESSION['message_succes']);
            $_SESSION['message_erreur'] = 'Cotisation notée, mais le dossier reste en brouillon : il manque '
                . implode(' ', array_map(fn($m) => rtrim((string) $m, '.') . '.', $manqueBrouillon))
                . ' Ouvrez la fiche (nom du membre) pour compléter, puis revalidez.';
        }
    }
    $ongletRetour = in_array($action, ['lien_preinscription'], true) ? 'nouvelle' : 'reinscription';
    $ancre = $action === 'valider' ? '#i-' . (int) ($_POST['id'] ?? 0) : '';
    $anneeRetour = (int) ($_POST['annee'] ?? 0);
    header('Location: /admin/suivi-membres.php?onglet=' . $ongletRetour
        . ($anneeRetour ? '&annee=' . $anneeRetour : '') . $ancre, true, 303);
    exit;
}

$onglet = ($_GET['onglet'] ?? '') === 'nouvelle' ? 'nouvelle' : 'reinscription';

// Réinscriptions : dossiers rattachés à un compte membre.
$lignes = db()->prepare(
    'SELECT i.*, m.prenom AS m_prenom, m.nom AS m_nom, m.email AS m_email,
            v.prenom AS v_prenom, v.nom AS v_nom
       FROM inscriptions i
       LEFT JOIN membres m ON m.id = i.membre_id
       LEFT JOIN membres v ON v.id = i.valide_par
      WHERE i.annee = ? AND i.type <> "demande"
      ORDER BY (i.statut = "valide"), m.nom, m.prenom'
);
$lignes->execute([$annee]);
$lignes = $lignes->fetchAll();

// Nouvelles inscriptions : demandes reçues via le formulaire public.
$demandes = db()->prepare(
    'SELECT * FROM inscriptions WHERE type = "demande" ORDER BY cree_le DESC'
);
$demandes->execute();
$demandes = $demandes->fetchAll();

$dossiersCampagne = [];   // membre_id => id du dossier de l'année en cours
foreach (db()->query('SELECT id, membre_id FROM inscriptions WHERE annee = ' . (int) $campagne . ' AND membre_id IS NOT NULL') as $rc) {
    $dossiersCampagne[(int) $rc['membre_id']] = (int) $rc['id'];
}
$fin = mktime(0, 0, 0, 12, 31, $annee); // 31/12 de l'année
$majsDocs = membre_docs_derniers();     // dernières mises à jour déposées par les membres

/** Mention « mis à jour le … » avec lien vers le dernier fichier déposé par le membre. */
$majDoc = static function (?int $membreId, string $type) use ($majsDocs): string {
    $d = $membreId ? ($majsDocs[$membreId][$type] ?? null) : null;
    if (!$d) return '';
    return '<br><span class="etat etat--planifie">mis à jour le ' . e(date('d/m/Y', strtotime((string) $d['cree_le']))) . '</span>'
        . '<br><span class="muet" style="font-size:.72rem">valable jusqu’au ' . e(date('d/m/Y', strtotime((string) $d['validite']))) . ' · '
        . '<a href="/admin/doc-inscription.php?m=' . (int) $d['id'] . '" target="_blank" rel="noopener">voir le fichier</a></span>';
};

// Noms des membres ayant validé une étape (pour la traçabilité).
$idsValideurs = [];
foreach (array_merge($lignes, $demandes) as $l) {
    foreach (['cotisation', 'licence', 'medicale', 'rencontre'] as $k) {
        if (!empty($l[$k . '_ok_par'])) $idsValideurs[] = (int) $l[$k . '_ok_par'];
    }
}
$nomsValideurs = inscription_noms_membres($idsValideurs);

$titre = 'Adhérents';
$actif = 'suivi';
require __DIR__ . '/inc/entete.php';

/** Puce « à jour » selon une date de validité comparée au 31/12. */
$ajour = static function (?string $date) use ($fin): string {
    if (!$date) return '<span class="muet">—</span>';
    $ok = strtotime($date) >= $fin;
    $lib = date('d/m/Y', strtotime($date));
    return '<span class="etat etat--' . ($ok ? 'paye">à jour' : 'annule">expire') . ' ' . e($lib) . '</span>';
};
?>

<div class="bo-onglets">
  <a href="?onglet=reinscription" class="bo-onglet<?= $onglet === 'reinscription' ? ' actif' : '' ?>">Réinscription</a>
  <a href="?onglet=nouvelle" class="bo-onglet<?= $onglet === 'nouvelle' ? ' actif' : '' ?>">Nouvelle inscription</a>
</div>

<?php if ($onglet === 'nouvelle'): ?>

<div class="bloc">
  <h2>Formulaire de pré-inscription</h2>
  <p class="aide" style="margin:.2rem 0 .9rem">
    Formulaire public pour les personnes qui souhaitent rejoindre le club (sans compte ni
    paiement à ce stade). Ouvrez-le, ou envoyez le lien à une adresse.
  </p>
  <div class="suivi-lien">
    <a class="btn btn--contour" href="/preinscription" target="_blank" rel="noopener">Ouvrir le formulaire ↗</a>
    <?php if ($peutEnvoyer): ?>
    <form method="post" class="suivi-lien__form">
      <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
      <input type="hidden" name="action" value="lien_preinscription">
      <input type="email" name="email" placeholder="adresse@exemple.fr" required>
      <button type="submit" class="btn">Envoyer le lien à cette adresse</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="bloc">
  <div class="bloc__titre">
    <h2>Demandes reçues — <?= count($demandes) ?></h2>
  </div>
  <?php if (!$demandes): ?>
    <p class="vide">Aucune demande de pré-inscription pour l’instant.</p>
  <?php else: ?>
    <div class="tableau tableau--filtrable tableau--cartes">
      <table>
        <thead>
          <tr><th data-mc="resume">Date</th><th data-mc="titre">Nom</th><th data-mc="resume">Prénom</th><th>Contact</th><th>Souhait</th><th data-mc="resume">Statut</th><th>Documents</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($demandes as $dm):
            $requises = demande_etapes_requises($dm);
            $faits = count(array_filter($requises, fn($k) => !empty($dm[$k . '_ok'])));
            $pret = $faits === count($requises); ?>
          <tr>
            <td><?= e(date('d/m/Y', strtotime((string) $dm['cree_le']))) ?></td>
            <td><?= $ecriture ? '<a href="/admin/adherent.php?i=' . (int) $dm['id'] . '">' . e($dm['nom']) . '</a>' : e($dm['nom']) ?></td>
            <td><?= e($dm['prenom']) ?></td>
            <td style="font-size:.8rem"><?= e($dm['courriel']) ?><br><span class="muet"><?= e($dm['tel_mobile']) ?></span></td>
            <td style="font-size:.8rem"><?= e(inscription_resume_cotisation($dm)) ?></td>
            <td><span class="etat etat--<?= $pret ? 'paye">Prête à valider' : ($faits ? 'planifie">En cours ' . $faits . '/' . count($requises) : 'attente">Reçue') ?></span></td>
            <td style="font-size:.8rem">
              <?= $dm['licence_fichier'] ? '<a href="/admin/doc-inscription.php?i=' . (int) $dm['id'] . '&t=licence" target="_blank" rel="noopener">Licence</a>' : '<span class="muet">licence —</span>' ?><br>
              <?= $dm['visite_medicale_fichier'] ? '<a href="/admin/doc-inscription.php?i=' . (int) $dm['id'] . '&t=medicale" target="_blank" rel="noopener">Médicale</a>' : '<span class="muet">médicale —</span>' ?>
            </td>
            <td class="nombre"><?php if ($ecriture): ?><a class="btn btn--contour btn--petit" href="/admin/adherent.php?i=<?= (int) $dm['id'] ?>">Voir le dossier</a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php else: ?>

<div class="bloc">
  <h2>Formulaire de réinscription <?= $campagne ?></h2>
  <p class="aide" style="margin:.2rem 0 .9rem">
    Les membres renouvellent leur adhésion en ligne via ce formulaire (accessible depuis leur
    espace adhérent). Vous pouvez l’ouvrir, ou envoyer le lien à une adresse précise.
  </p>
  <div class="suivi-lien">
    <a class="btn btn--contour" href="/reinscription" target="_blank" rel="noopener">Voir le formulaire vu par les adhérents ↗</a>
    <?php if ($peutEnvoyer): ?>
    <form method="post" class="suivi-lien__form">
      <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
      <input type="hidden" name="action" value="lien_email">
      <input type="email" name="email" placeholder="adresse@exemple.fr" required>
      <button type="submit" class="btn">Envoyer le lien à cette adresse</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<div class="bloc">
  <div class="bloc__titre">
    <h2>Adhésions <?= $annee ?> — <?= count($lignes) ?> dossier<?= count($lignes) > 1 ? 's' : '' ?></h2>
    <div class="actions">
      <?php foreach ($parAnnee as $an => $nb): ?>
        <a class="btn btn--petit<?= $an === $annee ? '' : ' btn--contour' ?>"
           href="/admin/suivi-membres.php?onglet=reinscription&amp;annee=<?= (int) $an ?>"
           <?= $an === $annee ? 'aria-current="page"' : '' ?>><?= (int) $an ?> (<?= (int) $nb ?>)</a>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if (!$lignes): ?>
    <p class="vide">Aucun dossier de réinscription pour <?= $annee ?> pour l’instant.</p>
  <?php else: ?>

    <?php foreach ($lignes as $l): $email = (string) ($l['m_email'] ?: $l['courriel']); ?>
      <form id="suivif-<?= (int) $l['id'] ?>" method="post" hidden>
        <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
        <input type="hidden" name="action" value="valider">
        <input type="hidden" name="annee" value="<?= (int) $annee ?>">
        <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
      </form>
      <form id="reinf-<?= (int) $l['id'] ?>" method="post" hidden>
        <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
        <input type="hidden" name="action" value="creer_dossier">
        <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
      </form>
      <form id="lienf-<?= (int) $l['id'] ?>" method="post" hidden>
        <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
        <input type="hidden" name="action" value="lien_membre">
        <input type="hidden" name="email" value="<?= e($email) ?>">
        <input type="hidden" name="prenom" value="<?= e((string) ($l['m_prenom'] ?: $l['prenom'])) ?>">
      </form>
    <?php endforeach; ?>

    <div class="recherche-suivi">
      <label for="f-recherche-suivi" class="visuellement-cache">Rechercher un adhérent</label>
      <input type="search" id="f-recherche-suivi" placeholder="Rechercher par nom, prénom ou e-mail…" autocomplete="off">
      <span class="muet" id="nb-recherche-suivi" aria-live="polite"></span>
    </div>

    <?php if ($peutEnvoyer): ?>
    <form method="post" id="lien-groupe" class="membres-selection">
      <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
      <input type="hidden" name="action" value="lien_groupe">
      <input type="hidden" name="annee" value="<?= (int) $annee ?>">
      <span><strong id="nb-selection">0</strong> sélectionné(s)</span>
      <button type="button" class="btn btn--contour btn--petit" id="tout-selectionner">Sélectionner tous les adhérents affichés</button>
      <button type="button" class="btn btn--contour btn--petit" id="rien-selectionner">Tout désélectionner</button>
      <button type="submit" class="btn btn--petit" id="envoyer-liens" disabled
              data-confirmer="Envoyer le lien de réinscription aux adhérents sélectionnés ?">
        Envoyer le lien de réinscription
      </button>
    </form>
    <?php endif; ?>

    <div class="tableau tableau--suivi tableau--filtrable tableau--cartes">
      <table id="table-suivi">
        <thead>
          <tr>
            <?php if ($peutEnvoyer): ?><th class="col-case"><input type="checkbox" id="case-toutes" aria-label="Sélectionner tous les adhérents affichés"></th><?php endif; ?>
            <th>Membre</th>
            <th data-prio="1">Cotisation</th>
            <th data-prio="3">Licence</th>
            <th data-prio="3">Visite médicale</th>
            <th>Validation</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($lignes as $l): $ff = 'form="suivif-' . (int) $l['id'] . '"'; ?>
          <tr id="i-<?= (int) $l['id'] ?>" data-texte="<?= e(mb_strtolower(trim(($l['m_prenom'] ?? $l['prenom']) . ' ' . ($l['m_nom'] ?? $l['nom']) . ' ' . ($l['m_nom'] ?? $l['nom']) . ' ' . ($l['m_prenom'] ?? $l['prenom']) . ' ' . ($l['m_email'] ?? '') . ' ' . ($l['courriel'] ?? '')))) ?>">
            <?php if ($peutEnvoyer): ?><td class="col-case"><input type="checkbox" name="ids[]" value="<?= (int) $l['id'] ?>" form="lien-groupe" aria-label="Sélectionner ce dossier"></td><?php endif; ?>
            <td>
              <?php $nomMembre = e(trim(($l['m_prenom'] ?? $l['prenom']) . ' ' . ($l['m_nom'] ?? $l['nom']))); ?>
              <strong><?= $ecriture ? '<a href="/admin/adherent.php?i=' . (int) $l['id'] . '">' . $nomMembre . '</a>' : $nomMembre ?></strong>
              <br><span class="muet" style="font-size:.8rem"><?= e($l['m_email'] ?? $l['courriel']) ?></span>
            </td>
            <td style="font-size:.82rem">
              <?= e(inscription_resume_cotisation($l)) ?><br>
              <strong><?= e(prix((int) $l['total_cents'])) ?></strong>
              <?php if ($l['mode_paiement']): ?><span class="muet"> · <?= e(inscription_mode_libelle($l['mode_paiement'])) ?></span><?php endif; ?>
              <br>
              <?php $st = ['brouillon'=>['Brouillon','attente'],'complet'=>['Complet','planifie'],'paye'=>['Payé','paye'],'valide'=>['Validé','paye']][$l['statut']] ?? [$l['statut'],'attente']; ?>
              <span class="etat etat--<?= e($st[1]) ?>"><?= e($st[0]) ?></span>
            </td>
            <td style="font-size:.8rem">
              <span class="muet">SEP</span> <?= $ajour($l['validite_sep']) ?><?= $majDoc((int) $l['membre_id'], 'licence') ?>
              <?php if ($l['licence_fichier']): ?>
                <br><a href="/admin/doc-inscription.php?i=<?= (int) $l['id'] ?>&t=licence" target="_blank" rel="noopener">Voir le fichier</a>
              <?php endif; ?>
            </td>
            <td style="font-size:.8rem">
              <?= $ajour($l['validite_visite_medicale']) ?><?= $majDoc((int) $l['membre_id'], 'medicale') ?>
              <?php if ($l['visite_medicale_fichier']): ?>
                <br><a href="/admin/doc-inscription.php?i=<?= (int) $l['id'] ?>&t=medicale" target="_blank" rel="noopener">Voir le fichier</a>
              <?php endif; ?>
            </td>
            <td style="font-size:.82rem">
              <?php foreach (['cotisation' => 'Cotisation reçue', 'licence' => 'Licence à jour', 'medicale' => 'Médicale à jour'] as $cle => $lib):
                  $tr = inscription_trace($l, $cle, $nomsValideurs); ?>
                <label style="display:flex;gap:.4rem;align-items:flex-start">
                  <input type="checkbox" name="<?= $cle ?>_ok" value="1" <?= $ff ?> <?= $l[$cle . '_ok'] ? 'checked' : '' ?> <?= $ecriture ? '' : 'disabled' ?>>
                  <span><?= $lib ?><?php if ($tr): ?><br><span class="muet" style="font-size:.72rem"><?= e($tr) ?></span><?php endif; ?></span>
                </label>
              <?php endforeach; ?>
              <?php if ($ecriture): ?>
                <select name="mode_paiement" <?= $ff ?> aria-label="Mode de paiement" style="margin-top:.35rem;max-width:11rem;font-family:inherit;font-size:.78rem;padding:.25rem .3rem">
                  <option value="">Mode de paiement…</option>
                  <?php foreach (MODES_PAIEMENT_INSCRIPTION as $k => $lib): ?>
                    <option value="<?= e($k) ?>"<?= (string) $l['mode_paiement'] === $k ? ' selected' : '' ?>><?= e($lib) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </td>
            <td class="col-actions">
              <?php if ($ecriture): ?>
              <button type="submit" <?= $ff ?> class="btn btn--petit">Enregistrer</button>
              <?php endif; ?>
              <?php if ($ecriture && $annee < $campagne && !empty($l['membre_id'])): ?>
                <button type="submit" form="reinf-<?= (int) $l['id'] ?>" class="btn btn--petit"
                        title="Crée le dossier <?= (int) $campagne ?> à partir de celui-ci et ouvre la fiche"><?= isset($dossiersCampagne[(int) $l['membre_id']]) ? 'Ouvrir le dossier ' . (int) $campagne : 'Réinscrire en ' . (int) $campagne ?></button>
              <?php endif; ?>
              <?php if ($peutEnvoyer && ($l['m_email'] ?: $l['courriel'])): ?>
                <button type="submit" form="lienf-<?= (int) $l['id'] ?>" class="btn btn--contour btn--petit"
                        data-confirmer="Envoyer le lien de réinscription à <?= e((string) ($l['m_email'] ?: $l['courriel'])) ?> ?">Envoyer le lien</button>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php endif; /* onglet */ ?>

<?php if ($onglet === 'reinscription' && $lignes): ?>
<script>
// Recherche par nom / prénom / e-mail (insensible aux accents et à la casse).
(function () {
  var table = document.getElementById('table-suivi');
  var champ = document.getElementById('f-recherche-suivi');
  var info = document.getElementById('nb-recherche-suivi');
  if (!table || !champ) return;
  var lignes = [].slice.call(table.tBodies[0].rows);
  function norm(t) { return t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+/g, ' ').trim(); }
  lignes.forEach(function (tr) { tr.dataset.texteNorm = norm(tr.dataset.texte || ''); });
  champ.addEventListener('input', function () {
    var mots = norm(champ.value).split(' ').filter(Boolean);
    var nb = 0;
    lignes.forEach(function (tr) {
      var ok = mots.every(function (m) { return tr.dataset.texteNorm.indexOf(m) !== -1; });
      if (ok) { tr.removeAttribute('data-cache'); nb++; } else tr.setAttribute('data-cache', '');
    });
    info.textContent = mots.length ? nb + ' résultat' + (nb > 1 ? 's' : '') : '';
    table.dispatchEvent(new CustomEvent('tableau:filtrer'));
  });
})();
</script>
<?php endif; ?>

<?php if ($peutEnvoyer && $onglet === 'reinscription' && $lignes): ?>
<script>
(function () {
  var table = document.getElementById('table-suivi');
  if (!table) return;
  var tbody = table.tBodies[0];
  var lignes = [].slice.call(tbody.rows);
  function visible(tr) { return tr.style.display !== 'none' && !tr.hasAttribute('data-cache'); }
  function cases() { return tbody.querySelectorAll('input[name="ids[]"]'); }
  function maj() {
    var nb = [].filter.call(cases(), function (c) { return c.checked; }).length;
    document.getElementById('nb-selection').textContent = nb;
    document.getElementById('envoyer-liens').disabled = nb === 0;
    var vis = lignes.filter(visible);
    document.getElementById('case-toutes').checked = vis.length > 0 && vis.every(function (tr) {
      var c = tr.querySelector('input[name="ids[]"]'); return c && c.checked;
    });
  }
  function selectionner(etat) {
    lignes.forEach(function (tr) {
      var c = tr.querySelector('input[name="ids[]"]');
      if (c && visible(tr)) c.checked = etat;
    });
    maj();
  }
  tbody.addEventListener('change', function (ev) { if (ev.target.name === 'ids[]') maj(); });
  table.addEventListener('tableau:filtre-applique', maj);
  document.getElementById('case-toutes').addEventListener('change', function () { selectionner(this.checked); });
  document.getElementById('tout-selectionner').addEventListener('click', function () { selectionner(true); });
  document.getElementById('rien-selectionner').addEventListener('click', function () {
    [].forEach.call(cases(), function (c) { c.checked = false; }); maj();
  });
  maj();
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/inc/pied.php'; ?>
