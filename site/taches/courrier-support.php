<?php
declare(strict_types=1);

/* ==================================================================
   Réponses par e-mail au support.

   Lit la boîte « support » (SUPPORT_IMAP_*), et pour chaque nouveau message :
   - retrouve le ticket grâce à la référence signée « Réf. ticket : N-xxxxxxxx »
     (sans référence valide, le message est ignoré) ;
   - si l'expéditeur est le webmaster / un membre du bureau : enregistre la
     réponse dans le ticket et l'envoie par e-mail à la personne ;
   - si c'est la personne qui a ouvert le ticket : enregistre sa réponse et
     alerte le webmaster ;
   - tout autre expéditeur est ignoré.

   Appelé toutes les 5 minutes par .github/workflows/support-courrier.yml.
   Protégé par le secret d'ops (POST : k=<secret>).
   ================================================================== */

require_once __DIR__ . '/../inc/auth.php';
require_once __DIR__ . '/../inc/support.php';
require_once __DIR__ . '/../inc/imap-mini.php';
require_once __DIR__ . '/../inc/courrier.php';

header('Content-Type: text/plain; charset=utf-8');

$secret = defined('SAUMUR_EXPORT_SECRET') ? SAUMUR_EXPORT_SECRET : '';
$fourni = (string) ($_POST['k'] ?? ($_SERVER['HTTP_X_EXPORT_SECRET'] ?? ''));
if ($secret === '' || !hash_equals($secret, $fourni)) {
    http_response_code(403);
    exit("forbidden\n");
}

if (!defined('SUPPORT_IMAP_HOTE') || SUPPORT_IMAP_HOTE === ''
    || !defined('SUPPORT_IMAP_UTILISATEUR') || SUPPORT_IMAP_UTILISATEUR === ''
    || !defined('SUPPORT_IMAP_MOT_DE_PASSE') || SUPPORT_IMAP_MOT_DE_PASSE === '') {
    exit("non configuré (boîte support absente)\n");
}

set_time_limit(120);

/** Le message est-il automatique (absence, notification d'échec…) ? */
function courrier_automatique(array $h, string $from): bool
{
    if (isset($h['auto-submitted']) && strtolower($h['auto-submitted']) !== 'no') return true;
    if (preg_match('/bulk|junk|list|auto_reply/i', $h['precedence'] ?? '')) return true;
    if (isset($h['x-autoreply']) || isset($h['x-autorespond']) || isset($h['x-auto-response-suppress'])) return true;
    if (preg_match('/^(mailer-daemon|postmaster|noreply|no-reply)@/i', $from)) return true;
    return false;
}

$tls = !defined('SUPPORT_IMAP_TLS') || SUPPORT_IMAP_TLS;
$port = defined('SUPPORT_IMAP_PORT') ? (int) SUPPORT_IMAP_PORT : 993;
$imap = new ImapMini((string) SUPPORT_IMAP_HOTE, $port, (bool) $tls);
$bilan = ['lus' => 0, 'bureau' => 0, 'demandeur' => 0, 'ignores' => 0];

try {
    $imap->connecter();
    $imap->identifier((string) SUPPORT_IMAP_UTILISATEUR, (string) SUPPORT_IMAP_MOT_DE_PASSE);
    $imap->ouvrir('INBOX');
    $uids = array_slice($imap->non_lus(), 0, 25);

    foreach ($uids as $uid) {
        $bilan['lus']++;
        try {
            $brut = $imap->lire($uid);
            $imap->marquer_lu($uid);   // une seule fois, même en cas d'échec ensuite (pas de double envoi)
            if (strlen($brut) > 3 * 1024 * 1024) { $bilan['ignores']++; continue; }
            [$h] = courrier_decouper($brut);
            $from = courrier_adresse(courrier_entete($h, 'from'));
            $texte = courrier_texte($brut);

            // Référence signée obligatoire (dans le texte, y compris la partie citée).
            $tid = preg_match('/R[ée]f\.\s*ticket\s*:\s*(\d+-[a-f0-9]{8})/iu', $texte, $m) ? support_ref_valide(strtolower($m[1])) : null;
            $ticket = null;
            if ($tid !== null) {
                $st = db()->prepare('SELECT * FROM tickets WHERE id = ?');
                $st->execute([$tid]);
                $ticket = $st->fetch() ?: null;
            }
            if (!$ticket || courrier_automatique($h, $from) || $from === '') { $bilan['ignores']++; continue; }

            $corps = mb_substr(courrier_sans_citation($texte), 0, 8000);
            $pieces = courrier_pieces($brut, support_types_pj());
            if ($corps === '' && $pieces) $corps = '(voir pièce(s) jointe(s))';
            if ($corps === '') { $bilan['ignores']++; continue; }

            $demandeur = mb_strtolower((string) $ticket['membre_email']);
            // Membre du bureau (droit « gérer les membres ») ou webmaster ?
            $bureau = null;
            if ($from !== $demandeur) {
                $q = db()->prepare('SELECT * FROM membres WHERE LOWER(email) = ? AND actif = 1 LIMIT 1');
                $q->execute([$from]);
                $mb = $q->fetch();
                if ($mb && in_array('membres.gerer', droits_du_membre($mb), true)) $bureau = $mb;
                elseif ($from === mb_strtolower(SUPPORT_EMAIL)) $bureau = ['id' => 0, 'prenom' => 'Webmaster', 'nom' => ''];
            }

            if ($bureau !== null) {
                db()->prepare('INSERT INTO ticket_reponses (ticket_id, auteur_id, auteur_nom, cote, corps, pieces) VALUES (?,?,?,?,?,?)')
                    ->execute([(int) $ticket['id'], (int) $bureau['id'], trim($bureau['prenom'] . ' ' . $bureau['nom']), 'bureau', $corps, support_noms_pieces($pieces)]);
                db()->prepare("UPDATE tickets SET statut = 'en_cours' WHERE id = ?")->execute([(int) $ticket['id']]);
                support_envoyer_reponse_au_membre($ticket, $corps, $pieces);
                journaliser('ticket.reponse_par_mail', 'ticket#' . $ticket['id'], 'bureau');
                $bilan['bureau']++;
            } elseif ($from === $demandeur) {
                db()->prepare('INSERT INTO ticket_reponses (ticket_id, auteur_id, auteur_nom, cote, corps, pieces) VALUES (?,?,?,?,?,?)')
                    ->execute([(int) $ticket['id'], (int) ($ticket['membre_id'] ?? 0), (string) $ticket['membre_nom'], 'membre', $corps, support_noms_pieces($pieces)]);
                db()->prepare("UPDATE tickets SET statut = 'ouvert' WHERE id = ?")->execute([(int) $ticket['id']]);
                support_alerter_webmaster($ticket, 'Nouvelle réponse',
                    '<strong>' . e((string) $ticket['membre_nom']) . '</strong> a répondu au ticket n° ' . (int) $ticket['id'] . ' <strong>« ' . e((string) $ticket['sujet']) . ' »</strong> :',
                    $corps, $demandeur, $pieces);
                journaliser('ticket.reponse_par_mail', 'ticket#' . $ticket['id'], 'demandeur');
                $bilan['demandeur']++;
            } else {
                $bilan['ignores']++;
            }
        } catch (Throwable $e) {
            // Un message en échec ne doit pas bloquer les suivants (il est déjà marqué lu : pas de double envoi).
            error_log('courrier-support uid ' . $uid . ' : ' . $e->getMessage());
        }
    }
    $imap->fermer();
} catch (Throwable $e) {
    $imap->fermer();
    http_response_code(500);
    exit('erreur : ' . $e->getMessage() . "\n");
}

echo 'ok ' . json_encode($bilan) . "\n";
