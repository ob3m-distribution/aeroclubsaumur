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
$d = ['nom' => '', 'email' => '', 'tel' => '', 'message' => ''];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $d = [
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
        if (!$erreurs) {
            $corps = "Demande d’aide (page « Un problème de connexion ? »)\n\n"
                . "Nom       : {$d['nom']}\nE-mail    : {$d['email']}\nTéléphone : " . ($d['tel'] ?: '—') . "\n"
                . "Date      : " . date('d/m/Y à H:i') . "\n" . str_repeat('—', 40) . "\n\n"
                . mb_substr($d['message'], 0, 4000) . "\n\n" . str_repeat('—', 40)
                . "\nRépondez directement à cet e-mail pour écrire à la personne.";
            $ok = envoyer_email(AIDE_EMAIL, '[Aide connexion] ' . mb_substr($d['nom'], 0, 60), $corps, $d['email']);
            journaliser('aide.connexion', null, $d['email']);
            $_SESSION['aide_derniere'] = time();
            if ($ok) { $envoye = true; }
            else { $erreurs['csrf'] = 'L’envoi a échoué. Merci de réessayer, ou d’écrire à ' . CLUB['email'] . '.'; }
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
          <p class="bib-ok" role="status">Merci, votre message est bien envoyé au webmaster. Il vous répond par e-mail.</p>
          <p class="connexion__aide"><a href="<?= e(url('adherents')) ?>">Retour à la connexion</a></p>
        <?php else: ?>
          <p style="margin:0 0 1rem;font-size:.92rem;color:var(--gris-700)">
            Mot de passe qui ne passe pas, lien reçu qui ne fonctionne pas… Expliquez-nous en quelques mots :
            le webmaster du club vous répond directement par e-mail.
          </p>
          <?php if (isset($erreurs['csrf'])): ?><p class="connexion__erreur" role="alert"><?= e($erreurs['csrf']) ?></p><?php endif; ?>
          <form method="post" class="champs" novalidate>
            <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
            <div style="position:absolute;left:-9999px" aria-hidden="true"><label>Ne pas remplir <input type="text" name="site_web" tabindex="-1" autocomplete="off"></label></div>
            <div class="champ<?= $err('nom') ?>"><label for="nom">Votre nom</label>
              <input type="text" id="nom" name="nom" value="<?= e($d['nom']) ?>" autocomplete="name" required maxlength="120">
              <?php if (isset($erreurs['nom'])): ?><small class="connexion__erreur"><?= e($erreurs['nom']) ?></small><?php endif; ?></div>
            <div class="champ<?= $err('email') ?>"><label for="email">Votre adresse e-mail</label>
              <input type="email" id="email" name="email" value="<?= e($d['email']) ?>" autocomplete="email" autocapitalize="none" required maxlength="180">
              <?php if (isset($erreurs['email'])): ?><small class="connexion__erreur"><?= e($erreurs['email']) ?></small><?php endif; ?></div>
            <div class="champ"><label for="tel">Téléphone (facultatif)</label>
              <input type="tel" id="tel" name="tel" value="<?= e($d['tel']) ?>" autocomplete="tel" maxlength="30"></div>
            <div class="champ<?= $err('message') ?>"><label for="message">Votre problème</label>
              <textarea id="message" name="message" rows="5" required maxlength="4000"><?= e($d['message']) ?></textarea>
              <?php if (isset($erreurs['message'])): ?><small class="connexion__erreur"><?= e($erreurs['message']) ?></small><?php endif; ?></div>
            <button class="bouton" type="submit">Envoyer au webmaster</button>
          </form>
          <p class="connexion__aide"><a href="<?= e(url('adherents')) ?>">Retour à la connexion</a></p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</section>
<?php require __DIR__ . '/inc/footer.php'; ?>
