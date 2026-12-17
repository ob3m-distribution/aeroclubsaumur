<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/mail.php';
session_demarrer();

$page = 'aide-connexion';
$titre = 'Un problème de connexion ?';
$description = 'Écrivez au webmaster du Saumur Air Club : mot de passe, accès à l’espace adhérents.';

/** Destinataire des demandes d'aide (le webmaster). */
const AIDE_EMAIL = 'ob3m.distribution@gmail.com';

$erreurs = [];
$envoye = false;
$numero = 0;
$SUJETS = [
    'mot_de_passe' => 'Je n’arrive pas à choisir ou à changer mon mot de passe',
    'lien'         => 'Le lien reçu par e-mail ne fonctionne pas',
    'pas_de_mail'  => 'Je ne reçois pas l’e-mail',
    'autre'        => 'Autre problème de connexion',
];
$d = ['objet' => 'mot_de_passe', 'nom' => '', 'email' => '', 'tel' => '', 'message' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $d = [
        'objet'   => (string) ($_POST['objet'] ?? 'autre'),
        'nom'     => trim((string) ($_POST['nom'] ?? '')),
        'email'   => mb_strtolower(trim((string) ($_POST['email'] ?? ''))),
        'tel'     => trim((string) ($_POST['tel'] ?? '')),
        'message' => trim((string) ($_POST['message'] ?? '')),
    ];
    if (!jeton_csrf_valide($_POST['csrf'] ?? null)) {
        $erreurs['csrf'] = 'Votre session a expiré. Merci de renvoyer le formulaire.';
    } elseif (trim((string) ($_POST['site_web'] ?? '')) !== '') {
        $envoye = true;   // champ piège rempli par un robot : on fait comme si
    } else {
        if ($d['nom'] === '') $erreurs['nom'] = 'Indiquez votre nom.';
        if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $erreurs['email'] = 'Adresse e-mail valide obligatoire (pour vous répondre).';
        if (mb_strlen($d['message']) < 10) $erreurs['message'] = 'Décrivez votre problème en quelques mots.';
        $derniere = (int) ($_SESSION['aide_derniere'] ?? 0);
        if (!$erreurs && time() - $derniere < 60) $erreurs['csrf'] = 'Merci de patienter une minute avant un nouvel envoi.';
        if (!$erreurs) {   // Garde-fous anti-abus : par adresse (3 / 24 h) et au total (20 / h).
            $q = db()->prepare('SELECT COUNT(*) FROM tickets WHERE origine = "public" AND membre_email = ? AND cree_le > DATE_SUB(NOW(), INTERVAL 1 DAY)');
            $q->execute([$d['email']]);
            $total = (int) db()->query('SELECT COUNT(*) FROM tickets WHERE origine = "public" AND cree_le > DATE_SUB(NOW(), INTERVAL 1 HOUR)')->fetchColumn();
            if ((int) $q->fetchColumn() >= 3 || $total >= 20) {
                $erreurs['csrf'] = 'Trop de demandes pour le moment. Merci de réessayer plus tard, ou de téléphoner au club.';
            }
        }
        if (!$erreurs) {
            // Un vrai ticket (suivi dans Support), sans compte membre lié.
            $sujet = 'Connexion : ' . ($SUJETS[$d['objet']] ?? $SUJETS['autre']);
            db()->prepare('INSERT INTO tickets (membre_id, origine, membre_nom, membre_email, telephone, sujet, priorite, message)
                           VALUES (NULL, "public", ?, ?, ?, ?, "normale", ?)')
                ->execute([mb_substr($d['nom'], 0, 160), $d['email'], mb_substr($d['tel'], 0, 30),
                           mb_substr($sujet, 0, 180), mb_substr($d['message'], 0, 5000)]);
            $tid = (int) db()->lastInsertId();
            journaliser('ticket.cree_public', 'ticket#' . $tid, $d['email']);
            $_SESSION['aide_derniere'] = time();
            $numero = $tid;

            // Alerte au webmaster.
            $lien = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'aeroclub-saumur.fr') . '/admin/support.php?ticket=' . $tid;
            $corps = "Nouveau ticket n° {$tid} (page publique « Un problème de connexion ? »)\n\n"
                . "De        : {$d['nom']} <{$d['email']}>\nTéléphone : " . ($d['tel'] ?: '—') . "\n"
                . "Sujet     : {$sujet}\nDate      : " . date('d/m/Y à H:i') . "\n" . str_repeat('—', 40) . "\n\n"
                . mb_substr($d['message'], 0, 4000) . "\n\n" . str_repeat('—', 40)
                . "\n→ Répondez directement à cet e-mail pour écrire à la personne, ou traitez le ticket ici :\n{$lien}";
            $html = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;"><strong>' . e($d['nom']) . '</strong> &lt;' . e($d['email']) . '&gt; n’arrive pas à se connecter à l’espace adhérents (ticket n° ' . $tid . ', « ' . e($sujet) . ' ») :</p>'
                . '<div style="border-left:3px solid #B08D2C;background:#f8f9f9;padding:12px 16px;margin:0 0 20px;font-size:14px;line-height:1.6;white-space:pre-wrap;">' . e(mb_substr($d['message'], 0, 4000)) . '</div>'
                . '<p style="margin:0 0 22px;">' . email_bouton($lien, 'Ouvrir le ticket') . '</p>'
                . '<p style="margin:0;font-size:13px;line-height:1.6;color:#78859A;">Téléphone : ' . e($d['tel'] ?: 'non renseigné') . '. Vous pouvez aussi répondre directement à cet e-mail.</p>';
            @envoyer_email_html_pj(AIDE_EMAIL, '[Support Saumur #' . $tid . '] Problème de connexion — ' . $d['nom'],
                email_gabarit('Nouveau ticket : problème de connexion', $html), $corps, [], $d['email']);

            // Accusé de réception à la personne.
            $ar = "Bonjour {$d['nom']},\n\nNous avons bien reçu votre demande (ticket n° {$tid}). Le webmaster du club vous répond par e-mail dès que possible.\n\nLe Saumur Air Club";
            $arHtml = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Bonjour <strong>' . e($d['nom']) . '</strong>,<br><br>nous avons bien reçu votre demande <strong>(ticket n° ' . $tid . ')</strong>. Le webmaster du club vous répond par e-mail dès que possible.</p>'
                . '<p style="margin:0;font-size:13px;line-height:1.6;color:#78859A;">Pensez à vérifier vos courriers indésirables.</p>';
            @envoyer_email_html_pj($d['email'], 'Votre demande a bien été reçue (ticket n° ' . $tid . ') — Saumur Air Club',
                email_gabarit('Demande bien reçue', $arHtml), $ar, [], AIDE_EMAIL);
            $envoye = true;
        }
    }
}

$err = static fn(string $c): string => isset($erreurs[$c]) ? ' champ--erreur' : '';
require __DIR__ . '/inc/header.php';
?>
<section class="section section--centree">
  <div class="conteneur">
    <div class="connexion">
      <img class="connexion__logo" src="/assets/img/logo.png?v=2" alt="<?= e(CLUB['nom']) ?>" width="752" height="184">
      <div class="formulaire connexion__carte">
        <p class="surtitre">Espace adhérents</p>
        <h1 class="connexion__titre">Un problème de connexion ?</h1>

        <?php if ($envoye): ?>
          <p class="bib-ok" role="status">Merci, votre demande est bien enregistrée (<strong>ticket n° <?= (int) $numero ?></strong>). Le webmaster vous répond par e-mail : vous allez aussi recevoir un accusé de réception.</p>
          <p class="connexion__aide"><a href="<?= e(url('adherents')) ?>">Retour à la connexion</a></p>
        <?php else: ?>
          <p style="margin:0 0 1rem;font-size:.92rem;color:var(--gris-700)">
            Mot de passe qui ne passe pas, lien reçu qui ne fonctionne pas… Votre demande est enregistrée sous forme
            de ticket : le webmaster du club vous répond directement par e-mail.
          </p>
          <?php if (isset($erreurs['csrf'])): ?><p class="connexion__erreur" role="alert"><?= e($erreurs['csrf']) ?></p><?php endif; ?>
          <form method="post" class="champs" novalidate>
            <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
            <div style="position:absolute;left:-9999px" aria-hidden="true"><label>Ne pas remplir <input type="text" name="site_web" tabindex="-1" autocomplete="off"></label></div>
            <div class="champ"><label for="objet">Votre problème</label>
              <select id="objet" name="objet" style="width:100%;max-width:100%;min-height:46px;font:inherit;padding:.5rem;border:1px solid var(--gris-300);border-radius:4px;background:#fff">
                <?php foreach ($SUJETS as $k => $lib): ?><option value="<?= e($k) ?>"<?= $d['objet'] === $k ? ' selected' : '' ?>><?= e($lib) ?></option><?php endforeach; ?>
              </select></div>
            <div class="champ<?= $err('nom') ?>"><label for="nom">Votre nom</label>
              <input type="text" id="nom" name="nom" value="<?= e($d['nom']) ?>" autocomplete="name" required maxlength="120">
              <?php if (isset($erreurs['nom'])): ?><small class="connexion__erreur"><?= e($erreurs['nom']) ?></small><?php endif; ?></div>
            <div class="champ<?= $err('email') ?>"><label for="email">Votre adresse e-mail</label>
              <input type="email" id="email" name="email" value="<?= e($d['email']) ?>" autocomplete="email" autocapitalize="none" required maxlength="180">
              <?php if (isset($erreurs['email'])): ?><small class="connexion__erreur"><?= e($erreurs['email']) ?></small><?php endif; ?></div>
            <div class="champ"><label for="tel">Téléphone (facultatif)</label>
              <input type="tel" id="tel" name="tel" value="<?= e($d['tel']) ?>" autocomplete="tel" maxlength="30"></div>
            <div class="champ<?= $err('message') ?>"><label for="message">Expliquez-nous en quelques mots</label>
              <textarea id="message" name="message" rows="5" required maxlength="4000"><?= e($d['message']) ?></textarea>
              <?php if (isset($erreurs['message'])): ?><small class="connexion__erreur"><?= e($erreurs['message']) ?></small><?php endif; ?></div>
            <button class="bouton" type="submit">Ouvrir un ticket</button>
          </form>
          <p class="connexion__aide"><a href="<?= e(url('adherents')) ?>">Retour à la connexion</a></p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php require __DIR__ . '/inc/footer.php'; ?>
