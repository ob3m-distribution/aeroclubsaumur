<?php
declare(strict_types=1);
/* Bloc « Licences et certificats à renouveler » du tableau de bord.
   Visible du bureau et du secrétariat (droit « membres.documents »). */

require_once __DIR__ . '/../../inc/echeances.php';

if (!peut('membres.documents')) return;

$ech = echeances_calculer();
$urgents = count(array_filter($ech['bientot'], fn($l) => $l['jours'] <= 7));
$peutRelancer = peut('membres.relancer');
$sansDate = [];
foreach ($ech['sans_date'] as $l) {
    $sansDate[$l['membre_id']]['l'] = $l;
    $sansDate[$l['membre_id']]['docs'][] = $l['doc'] === 'licence' ? 'SEP' : 'visite médicale';
}
$lignes = array_merge($ech['expires'], $ech['bientot']);
?>
<div class="bloc">
  <div class="bloc__titre"><h2>SEP et certificats médicaux à renouveler</h2></div>
  <p class="aide" style="margin:0 0 .6rem">
    Adhérents dont la validité SEP ou le certificat médical expire dans les <?= ECHEANCES_JOURS ?> prochains jours, ou a déjà expiré.
    Ils reçoivent un rappel automatique 30 puis 7 jours avant l’échéance.
  </p>
  <?php if (!$lignes): ?>
    <p class="vide" style="padding:1rem">Rien à renouveler dans les <?= ECHEANCES_JOURS ?> prochains jours.</p>
  <?php else: ?>
    <p style="display:flex;gap:.5rem;flex-wrap:wrap;margin:.2rem 0 .8rem">
      <?php if ($ech['expires']): ?><span class="etat etat--annule"><?= count($ech['expires']) ?> expiré<?= count($ech['expires']) > 1 ? 's' : '' ?></span><?php endif; ?>
      <?php if ($urgents): ?><span class="etat etat--annule"><?= $urgents ?> urgent<?= $urgents > 1 ? 's' : '' ?> (7 jours)</span><?php endif; ?>
      <span class="etat etat--attente"><?= count($ech['bientot']) ?> dans le mois</span>
    </p>
    <div class="tableau tableau--cartes">
      <table>
        <thead><tr><th data-mc="titre">Adhérent</th><th data-mc="resume">Document</th><th>Expire le</th><th data-mc="resume">Échéance</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($lignes as $l): $rouge = $l['jours'] <= 7; ?>
          <tr>
            <td><strong><?= e($l['prenom'] . ' ' . $l['nom']) ?></strong></td>
            <td><?= e(ECHEANCES_DOCS[$l['doc']]) ?></td>
            <td><?= e(echeance_date_fr($l['date'])) ?></td>
            <td><span class="etat etat--<?= $rouge ? 'annule' : 'attente' ?>"><?= e(echeance_libelle((int) $l['jours'], $l['doc'])) ?></span></td>
            <td class="nombre">
              <div class="actions" style="justify-content:flex-end">
                <a class="btn btn--contour btn--petit" href="/admin/adherent.php?i=<?= (int) $l['inscription_id'] ?>">Ouvrir la fiche</a>
                <?php if ($peutRelancer && $l['jours'] >= 0 && filter_var($l['email'], FILTER_VALIDATE_EMAIL)): ?>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= e(jeton_csrf()) ?>">
                  <input type="hidden" name="action" value="rappel_echeance">
                  <input type="hidden" name="membre" value="<?= (int) $l['membre_id'] ?>">
                  <input type="hidden" name="doc" value="<?= e($l['doc']) ?>">
                  <button type="submit" class="btn btn--petit"
                          data-confirmer="Envoyer un rappel à <?= e($l['prenom'] . ' ' . $l['nom']) ?> (<?= e($l['email']) ?>) ?">Envoyer un rappel</button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <?php if ($sansDate): ?>
    <details style="margin-top:1rem">
      <summary style="cursor:pointer;font-weight:500">Fiches sans date de validité SEP ou de visite médicale (<?= count($sansDate) ?>)</summary>
      <p class="aide" style="margin:.6rem 0">Ces adhérents « pilotes » ne peuvent pas être suivis tant que la date n’est pas renseignée sur leur fiche.</p>
      <ul style="margin:0;padding-left:1.1rem;display:grid;gap:.35rem">
        <?php foreach ($sansDate as $s): ?>
          <li><a href="/admin/adherent.php?i=<?= (int) $s['l']['inscription_id'] ?>"><?= e($s['l']['prenom'] . ' ' . $s['l']['nom']) ?></a>
              <span class="muet">(<?= e(implode(' et ', $s['docs'])) ?>)</span></li>
        <?php endforeach; ?>
      </ul>
    </details>
  <?php endif; ?>
</div>
