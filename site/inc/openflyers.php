<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/* ==================================================================
   Tableau de bord OpenFlyers (bêta).

   Le fragment HTML est produit chaque nuit par openflyers_sync.py
   (GitHub Actions) à partir de l'API OpenFlyers, puis déposé dans
   donnees-openflyers/ — dossier fermé au web (.htaccess). Seule la page
   tableau-de-bord.php le lit, pour les membres autorisés.

   Accès pendant la bêta : le super administrateur, plus les membres
   qu'il coche sur la page (paramètre « openflyers_beta_membres »,
   identifiants séparés par des virgules).
   ================================================================== */

const OPENFLYERS_FICHIER = __DIR__ . '/../donnees-openflyers/tableau.html';
const OPENFLYERS_PARAMETRE = 'openflyers_beta_membres';

/** Identifiants des membres invités à la bêta. */
function openflyers_beta_ids(): array
{
    $v = (string) parametre(OPENFLYERS_PARAMETRE, '');
    return array_values(array_filter(array_map('intval', explode(',', $v))));
}

function openflyers_acces(?array $m): bool
{
    if ($m === null || empty($m['actif'])) {
        return false;
    }
    return ($m['role'] ?? '') === 'superadmin'
        || in_array((int) $m['id'], openflyers_beta_ids(), true);
}
