<?php
declare(strict_types=1);

/* ==================================================================
   Échéances des licences et des certificats médicaux — tâche quotidienne.

   1. Rappels aux adhérents : un premier 30 jours avant l'échéance, un
      second 7 jours avant (chacun une seule fois par document).
   2. Le lundi : récapitulatif au secrétaire général, seulement s'il y a
      quelque chose à signaler.

   Appelé chaque matin par .github/workflows/echeances.yml.
   POST : k=<secret> ; dry=1 pour simuler sans rien envoyer ni noter.
   ================================================================== */

require_once __DIR__ . '/../inc/echeances.php';

header('Content-Type: text/plain; charset=utf-8');
$secret = defined('SAUMUR_EXPORT_SECRET') ? SAUMUR_EXPORT_SECRET : '';
$fourni = (string) ($_POST['k'] ?? ($_SERVER['HTTP_X_EXPORT_SECRET'] ?? ''));
if ($secret === '' || !hash_equals($secret, $fourni)) {
    http_response_code(403);
    exit("forbidden\n");
}
date_default_timezone_set('Europe/Paris');
set_time_limit(300);

$sec = !empty($_POST['dry']);
$liste = echeances_calculer();
$bilan = ['rappels' => 0, 'rappels_echec' => 0, 'ignores_sans_email' => 0, 'recap' => 'non'];

/* 1. Rappels aux adhérents (50 par exécution au maximum, le reste partira le lendemain). */
$deja = db()->prepare('SELECT 1 FROM rappels_echeance WHERE membre_id = ? AND doc = ? AND echeance = ? AND palier = ?');
$note = db()->prepare('INSERT IGNORE INTO rappels_echeance (membre_id, doc, echeance, palier) VALUES (?,?,?,?)');
$envoyes = 0;
foreach ($liste['bientot'] as $l) {
    if ($envoyes >= 50) break;
    if (!filter_var($l['email'], FILTER_VALIDATE_EMAIL)) { $bilan['ignores_sans_email']++; continue; }
    $palier = $l['jours'] <= 7 ? 7 : 30;
    $deja->execute([$l['membre_id'], $l['doc'], $l['date'], $palier]);
    if ($deja->fetchColumn()) continue;
    // Entré directement dans les 7 derniers jours : le rappel de 30 jours n'a plus lieu d'être.
    $paliers = $palier === 7 ? [30, 7] : [30];
    if ($sec) { $envoyes++; $bilan['rappels']++; continue; }
    if (email_rappel_echeance($l)) {
        foreach ($paliers as $p) $note->execute([$l['membre_id'], $l['doc'], $l['date'], $p]);
        journaliser('echeance.rappel', 'membre#' . $l['membre_id'], $l['doc'] . ' ' . $l['date'] . ' (J-' . $palier . ')');
        $bilan['rappels']++;
    } else {
        $bilan['rappels_echec']++;
    }
    $envoyes++;
}

/* 2. Récapitulatif du lundi. */
if ((int) date('N') === 1) {
    $aujourdhui = date('Y-m-d');
    $deja->execute([0, 'licence', $aujourdhui, 0]);
    if ($deja->fetchColumn()) {
        $bilan['recap'] = 'déjà envoyé';
    } else {
        $r = echeances_recap_envoyer($liste, !$sec);
        if ($r === null) {
            $bilan['recap'] = 'rien à signaler';
        } elseif ($r) {
            $bilan['recap'] = $sec ? 'simulé' : 'envoyé';
            if (!$sec) $note->execute([0, 'licence', $aujourdhui, 0]);
        } else {
            $bilan['recap'] = 'échec';
        }
    }
}

echo 'ok ' . json_encode($bilan + ['a_renouveler' => count($liste['bientot']), 'expires' => count($liste['expires']), 'sans_date' => count($liste['sans_date'])]) . "\n";
