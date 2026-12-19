<?php
declare(strict_types=1);

/* ==================================================================
   Échéances des validités SEP et des visites médicales.

   Source : les dates « Validité SEP » (la licence elle-même n'a pas de
   validité, seule la qualification SEP en a une) et « Validité visite médicale »
   du dernier dossier d'inscription (hors brouillon) de chaque membre actif.
   - échéances proches (30 jours), documents expirés, fiches sans date ;
   - rappels automatiques aux adhérents (30 puis 7 jours avant) ;
   - récapitulatif du lundi au secrétaire général, seulement s'il contient
     quelque chose.
   ================================================================== */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';

/** Destinataire du récapitulatif du lundi (et adresse de réponse des rappels). */
const ECHEANCES_RECAP_EMAIL = 'secretaire-general@saumurairclub.fr';
/** Fenêtre d'alerte, en jours. */
const ECHEANCES_JOURS = 30;
/** Options de cotisation « pilote » : SEP et visite médicale attendues. */
const ECHEANCES_OPTIONS_PILOTE = ['opt1', 'opt2', 'opt3', 'opt9'];

/** La clé « licence » désigne la qualification SEP (clé conservée : elle est enregistrée dans rappels_echeance). */
const ECHEANCES_DOCS = ['licence' => 'SEP', 'medicale' => 'Certificat médical'];

/** Nombre de jours entre aujourd'hui et une date AAAA-MM-JJ (négatif si dépassée). */
function echeance_jours(string $date): int
{
    $auj = new DateTimeImmutable('today');
    $d = new DateTimeImmutable($date);
    return (int) $auj->diff($d)->format('%r%a');
}

/**
 * Calcule les trois listes.
 * @return array{bientot: array, expires: array, sans_date: array}
 * Chaque ligne : inscription_id, membre_id, nom, prenom, email, doc, date, jours.
 */
function echeances_calculer(): array
{
    $sql = "SELECT i.id AS ins_id, i.membre_id, i.annee, i.option_cotisation, i.validite_sep, i.validite_visite_medicale,
                   m.email AS m_email, m.prenom AS m_prenom, m.nom AS m_nom
              FROM inscriptions i
              JOIN membres m ON m.id = i.membre_id AND m.actif = 1
             WHERE i.type = 'renouvellement'
               AND i.annee >= " . (int) (COTISATION_ANNEE - 1) . "
               AND i.id = (SELECT i2.id FROM inscriptions i2
                            WHERE i2.membre_id = i.membre_id AND i2.type = 'renouvellement'
                              AND i2.statut IN ('complet','paye','valide')
                            ORDER BY i2.annee DESC, i2.id DESC LIMIT 1)";
    $out = ['bientot' => [], 'expires' => [], 'sans_date' => []];
    foreach (db()->query($sql)->fetchAll() as $r) {
        $base = [
            'inscription_id' => (int) $r['ins_id'], 'membre_id' => (int) $r['membre_id'],
            'nom' => (string) $r['m_nom'], 'prenom' => (string) $r['m_prenom'], 'email' => (string) $r['m_email'],
        ];
        $pilote = in_array((string) $r['option_cotisation'], ECHEANCES_OPTIONS_PILOTE, true);
        // clé interne « licence » = qualification SEP
        foreach (['licence' => 'validite_sep', 'medicale' => 'validite_visite_medicale'] as $doc => $col) {
            $date = (string) ($r[$col] ?? '');
            if ($date === '' || $date === '0000-00-00') {
                if ($pilote) $out['sans_date'][] = $base + ['doc' => $doc, 'date' => '', 'jours' => 0];
                continue;
            }
            $j = echeance_jours($date);
            $ligne = $base + ['doc' => $doc, 'date' => $date, 'jours' => $j];
            if ($j < 0) $out['expires'][] = $ligne;
            elseif ($j <= ECHEANCES_JOURS) $out['bientot'][] = $ligne;
        }
    }
    usort($out['bientot'], fn($a, $b) => $a['jours'] <=> $b['jours'] ?: strcmp($a['nom'], $b['nom']));
    usort($out['expires'], fn($a, $b) => $b['jours'] <=> $a['jours'] ?: strcmp($a['nom'], $b['nom']));   // le plus récent d'abord
    usort($out['sans_date'], fn($a, $b) => strcmp($a['nom'] . $a['prenom'], $b['nom'] . $b['prenom']));
    return $out;
}

/** Texte « demain », « dans 6 jours », « expirée depuis 16 jours ». */
function echeance_libelle(int $jours, string $doc): string
{
    if ($jours < 0) {
        $n = -$jours;
        return ($doc === 'licence' ? 'expirée' : 'expiré') . ' depuis ' . $n . ' jour' . ($n > 1 ? 's' : '');
    }
    if ($jours === 0) return 'aujourd’hui';
    if ($jours === 1) return 'demain';
    return 'dans ' . $jours . ' jours';
}

function echeance_date_fr(string $date): string
{
    return $date === '' ? '' : date('d/m/Y', strtotime($date));
}

/** Rappel envoyé à l'adhérent. */
function email_rappel_echeance(array $l): bool
{
    $article = $l['doc'] === 'licence' ? 'votre qualification SEP' : 'votre certificat médical';
    $quand = echeance_libelle((int) $l['jours'], $l['doc']);
    $date = echeance_date_fr($l['date']);
    $bonjour = $l['prenom'] !== '' ? 'Bonjour ' . $l['prenom'] . ',' : 'Bonjour,';
    $sujet = ucfirst($article) . ' arrive à échéance — Saumur Air Club';
    $texte = "{$bonjour}\n\n{$article} arrive à échéance le {$date} ({$quand}).\n\n"
        . "Pour continuer à voler sans interruption, pensez à le renouveler et à nous transmettre la nouvelle attestation (photo ou PDF) en répondant à cet e-mail.\n\n"
        . "Si c'est déjà fait, vous pouvez ignorer ce message.\n\nLe Saumur Air Club";
    $html = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . e($bonjour) . '<br><br>'
        . e($article) . ' arrive à échéance le <strong>' . e($date) . '</strong>, soit <strong>' . e($quand) . '</strong>.</p>'
        . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Pour continuer à voler sans interruption, pensez à le renouveler et à nous transmettre la nouvelle attestation (photo ou PDF) en répondant à cet e-mail.</p>'
        . '<p style="margin:0;font-size:13px;line-height:1.6;color:#78859A;">Si c’est déjà fait, vous pouvez ignorer ce message.</p>';
    return envoyer_email_html_pj($l['email'], $sujet, email_gabarit(ucfirst($article) . ' arrive à échéance', $html), $texte, [], ECHEANCES_RECAP_EMAIL);
}

/** Récapitulatif du lundi (null s'il n'y a rien à dire). */
function echeances_recap_envoyer(array $liste, bool $reel = true): ?bool
{
    if (!$liste['bientot'] && !$liste['expires'] && !$liste['sans_date']) return null;
    $th = 'style="text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#78859A;padding:6px 8px;border-bottom:1px solid #dce3ec;"';
    $td = 'style="padding:8px;border-bottom:1px solid #eef1f5;font-size:14px;"';
    $tab = static function (array $lignes) use ($th, $td): string {
        $r = '';
        foreach ($lignes as $l) {
            $col = $l['jours'] <= 7 ? '#b3261e' : '#8c6e1f';
            $r .= '<tr><td ' . $td . '><strong>' . e($l['prenom'] . ' ' . $l['nom']) . '</strong></td><td ' . $td . '>'
                . e(ECHEANCES_DOCS[$l['doc']]) . '<br>' . e(echeance_date_fr($l['date']))
                . '</td><td style="padding:8px;border-bottom:1px solid #eef1f5;font-size:14px;font-weight:600;color:' . $col . ';">'
                . e(echeance_libelle((int) $l['jours'], $l['doc'])) . '</td></tr>';
        }
        return '<table style="width:100%;border-collapse:collapse;margin:0 0 6px;"><tr><th ' . $th . '>Adhérent</th><th ' . $th . '>Document</th><th ' . $th . '>Échéance</th></tr>' . $r . '</table>';
    };
    $h2 = 'margin:18px 0 6px;font-size:15px;color:#14294D;';
    $lien = 'https://aeroclub-saumur.fr/admin/';
    $html = '<p style="margin:0 0 6px;font-size:15px;line-height:1.6;">Bonjour,<br>voici le point du lundi sur les validités SEP et les certificats médicaux.</p>';
    $texte = "Bonjour,\nvoici le point du lundi sur les validités SEP et les certificats médicaux.\n";
    if ($liste['bientot']) {
        $html .= '<h3 style="' . $h2 . '">À renouveler dans les ' . ECHEANCES_JOURS . ' jours (' . count($liste['bientot']) . ')</h3>' . $tab($liste['bientot']);
        $texte .= "\nÀ renouveler dans les " . ECHEANCES_JOURS . " jours (" . count($liste['bientot']) . ") :\n";
        foreach ($liste['bientot'] as $l) $texte .= '- ' . $l['prenom'] . ' ' . $l['nom'] . ' : ' . ECHEANCES_DOCS[$l['doc']] . ' ' . echeance_date_fr($l['date']) . ' (' . echeance_libelle((int) $l['jours'], $l['doc']) . ")\n";
    }
    if ($liste['expires']) {
        $html .= '<h3 style="' . $h2 . '">Déjà expirés (' . count($liste['expires']) . ')</h3>' . $tab($liste['expires']);
        $texte .= "\nDéjà expirés (" . count($liste['expires']) . ") :\n";
        foreach ($liste['expires'] as $l) $texte .= '- ' . $l['prenom'] . ' ' . $l['nom'] . ' : ' . ECHEANCES_DOCS[$l['doc']] . ' ' . echeance_date_fr($l['date']) . ' (' . echeance_libelle((int) $l['jours'], $l['doc']) . ")\n";
    }
    if ($liste['sans_date']) {
        $par = [];
        foreach ($liste['sans_date'] as $l) $par[$l['membre_id']]['nom'] = $l['prenom'] . ' ' . $l['nom'];
        foreach ($liste['sans_date'] as $l) $par[$l['membre_id']]['docs'][] = $l['doc'] === 'licence' ? 'SEP' : 'visite médicale';
        $noms = [];
        foreach ($par as $p) $noms[] = '<strong>' . e($p['nom']) . '</strong> (' . e(implode(' et ', $p['docs'])) . ')';
        $html .= '<h3 style="' . $h2 . '">Fiches sans date (' . count($par) . ')</h3><p style="margin:0 0 6px;font-size:14px;line-height:1.6;">Ces adhérents n’ont pas de date de SEP ou de visite médicale sur leur fiche, ils ne peuvent donc pas être suivis : ' . implode(', ', $noms) . '.</p>';
        $texte .= "\nFiches sans date (" . count($par) . ") :\n";
        foreach ($par as $p) $texte .= '- ' . $p['nom'] . ' (' . implode(' et ', $p['docs']) . ")\n";
    }
    $html .= '<p style="margin:14px 0 18px;font-size:13px;color:#55595b;">Les adhérents de la première liste reçoivent un rappel automatique 30 jours puis 7 jours avant l’échéance.</p>'
        . '<p style="margin:0 0 22px;">' . email_bouton($lien, 'Ouvrir le tableau de bord') . '</p>'
        . '<p style="margin:0;font-size:13px;line-height:1.6;color:#78859A;">Cet e-mail part chaque lundi matin, seulement s’il y a au moins une ligne à traiter.</p>';
    $texte .= "\nTableau de bord : {$lien}\n";
    if (!$reel) return true;
    return envoyer_email_html_pj(ECHEANCES_RECAP_EMAIL, 'SEP et certificats médicaux : le point du lundi', email_gabarit('SEP et certificats médicaux : le point du lundi', $html), $texte);
}
