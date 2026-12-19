<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/openflyers.php';

session_demarrer();
$page = 'tableau-de-bord';
$titre = 'Tableau de bord OpenFlyers';
$description = 'Tableau de bord OpenFlyers du Saumur Air Club (accès réservé).';
$noindex = true;

$membre = membre_connecte();
if (!$membre) {
    header('Location: ' . url('adherents'), true, 303);
    exit;
}
$superadmin = ($membre['role'] ?? '') === 'superadmin';

/* ---- Invitations à la bêta (super administrateur seulement) --------- */
$invitOk = false;
if ($superadmin && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['form'] ?? '') === 'beta') {
    if (jeton_csrf_valide($_POST['csrf'] ?? null)) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['membres'] ?? [])))));
        definir_parametre(OPENFLYERS_PARAMETRE, implode(',', $ids));
        journaliser('openflyers.beta', null, implode(',', $ids));
        $invitOk = true;
    }
}

if (!openflyers_acces($membre)) {
    http_response_code(403);
}
$autorise = openflyers_acces($membre);
$contenu = $autorise && is_readable(OPENFLYERS_FICHIER) ? (string) file_get_contents(OPENFLYERS_FICHIER) : null;
if ($autorise) {
    journaliser('openflyers.consultation');
}

require __DIR__ . '/inc/header.php';
?>
<section class="bib-hero">
  <div class="conteneur bib-hero__in">
    <div>
      <p class="surtitre">Espace adhérents · Bêta réservée au bureau</p>
      <h1>Tableau de bord OpenFlyers</h1>
    </div>
    <div class="bib-hero__actions">
      <a class="bouton bouton--fantome" href="<?= e(url('adherents')) ?>">Retour à l’espace adhérents</a>
    </div>
  </div>
</section>

<section class="section">
  <div class="conteneur">
    <?php if (!$autorise): ?>
      <p class="bib-aucun">Cette page est en test auprès du bureau. Elle n’est pas encore ouverte à tous les adhérents.</p>
    <?php elseif ($contenu === null): ?>
      <p class="bib-aucun">Les données OpenFlyers n’ont pas encore été importées. Elles le sont plusieurs fois par jour : revenez un peu plus tard.</p>
    <?php else: ?>
      <p class="bib-aucun" style="margin:0 0 1.75rem">Version de test : dites-nous ce qui vous sert, ce qui manque et ce qui est faux. Les chiffres viennent d’OpenFlyers et sont recalculés plusieurs fois par jour.</p>
      <?= $contenu /* fragment produit par openflyers_sync.py, valeurs échappées à la génération */ ?>
    <?php endif; ?>

    <?php if ($superadmin):
        $invites = openflyers_beta_ids();
        $liste = db()->query('SELECT id, prenom, nom, email FROM membres WHERE actif = 1 ORDER BY nom, prenom')->fetchAll(); ?>
    <details class="bib-partage bib-acc" id="acces-beta"<?= $invitOk ? ' open' : '' ?> style="margin-top:3rem">
      <summary><span class="bib-acc__txt"><h2>Qui voit cette page ?</h2><span class="bib-acc__desc"><?= count($invites) ?> membre(s) invité(s) à la bêta, en plus de vous.</span></span></summary>
      <form method="post" action="#acces-beta">
        <input type="hidden" name="form" value="beta">
        <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
        <?php if ($invitOk): ?><p class="bib-ok" role="status">Liste enregistrée.</p><?php endif; ?>
        <div class="champ" style="margin-bottom:.75rem"><label for="beta-q">Filtrer</label><input id="beta-q" type="search" placeholder="Nom ou e-mail…" autocomplete="off"></div>
        <div id="beta-liste" style="max-height:22rem;overflow:auto;border:1px solid var(--gris-200);border-radius:var(--rayon);background:#fff;padding:.5rem .75rem">
          <?php foreach ($liste as $m): if (($m['id'] ?? 0) == $membre['id']) continue; ?>
            <label style="display:flex;gap:.6rem;align-items:center;padding:.3rem 0" data-n="<?= e(mb_strtolower($m['nom'] . ' ' . $m['prenom'] . ' ' . $m['email'])) ?>">
              <input type="checkbox" name="membres[]" value="<?= (int) $m['id'] ?>"<?= in_array((int) $m['id'], $invites, true) ? ' checked' : '' ?>>
              <span><b><?= e($m['nom'] . ' ' . $m['prenom']) ?></b> <span style="color:var(--gris-500);font-size:.85rem"><?= e($m['email']) ?></span></span>
            </label>
          <?php endforeach; ?>
        </div>
        <div class="bib-envoi"><button class="bouton" type="submit">Enregistrer</button></div>
      </form>
    </details>
    <script>
    (function(){var q=document.getElementById('beta-q');q.addEventListener('input',function(){var t=q.value.trim().toLowerCase();
      document.querySelectorAll('#beta-liste label').forEach(function(l){l.style.display=!t||l.dataset.n.indexOf(t)>=0?'flex':'none';});});})();
    </script>
    <?php endif; ?>
  </div>
</section>

<?php require __DIR__ . '/inc/footer.php'; ?>
