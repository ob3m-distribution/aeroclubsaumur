<?php
declare(strict_types=1);

/* ==================================================================
   Support : e-mails d'alerte, de réponse, et référence de ticket.

   Le webmaster est alerté par e-mail à chaque ticket / réponse. S'il
   répond à cet e-mail, la réponse revient dans la boîte « support »
   (SUPPORT_REPONSE_EMAIL), est lue par taches/courrier-support.php,
   enregistrée dans le ticket et transmise à la personne concernée.

   Chaque e-mail porte une référence « N-xxxxxxxx » (N = n° du ticket,
   xxxxxxxx = signature HMAC) : sans elle, une réponse reçue est ignorée.
   ================================================================== */

require_once __DIR__ . '/mail.php';

/** Destinataire des alertes de support (le webmaster). */
const SUPPORT_EMAIL = 'ob3m.distribution@gmail.com';

/** Adresse où arrivent les réponses par e-mail (boîte lue par le site), ou null. */
function support_adresse_reponse(): ?string
{
    if (defined('SUPPORT_REPONSE_EMAIL') && filter_var(SUPPORT_REPONSE_EMAIL, FILTER_VALIDATE_EMAIL)) {
        return (string) SUPPORT_REPONSE_EMAIL;
    }
    return null;
}

/** Référence signée d'un ticket : « 12-3fa9c01b ». */
function support_ref(int $ticketId): string
{
    $cle = defined('SAUMUR_EXPORT_SECRET') && SAUMUR_EXPORT_SECRET !== ''
        ? SAUMUR_EXPORT_SECRET
        : (defined('BDD') ? (string) (BDD['mot_de_passe'] ?? '') : 'dev');
    return $ticketId . '-' . substr(hash_hmac('sha256', 'ticket:' . $ticketId, $cle), 0, 8);
}

/** Vérifie une référence ; retourne le n° du ticket ou null. */
function support_ref_valide(string $ref): ?int
{
    if (!preg_match('/^(\d{1,9})-([a-f0-9]{8})$/', $ref, $m)) return null;
    $id = (int) $m[1];
    return hash_equals(support_ref($id), $ref) ? $id : null;
}

/** Ligne de pied de page d'un e-mail de support (texte). */
function support_pied_texte(int $ticketId): string
{
    return "\n\n" . str_repeat('—', 40) . "\nRéf. ticket : " . support_ref($ticketId)
        . "\n(Pour répondre, écrivez au-dessus de cette ligne et ne la supprimez pas.)";
}

/** Même pied, version HTML. */
function support_pied_html(int $ticketId): string
{
    return '<p style="margin:18px 0 0;font-size:12px;color:#78859A;">Réf. ticket : ' . e(support_ref($ticketId))
        . '<br>Pour répondre, répondez simplement à cet e-mail (en laissant cette ligne).</p>';
}

/** Adresse de réponse à mettre dans les e-mails : la boîte support, sinon repli. */
function support_reply_to(?string $repli): ?string
{
    return support_adresse_reponse() ?? $repli;
}

/** Lien du ticket dans le back-office. */
function support_lien(int $ticketId): string
{
    $hote = $_SERVER['HTTP_HOST'] ?? 'aeroclub-saumur.fr';
    return 'https://' . $hote . '/admin/support.php?ticket=' . $ticketId;
}

/** Envoie au demandeur la réponse du club. */
function support_envoyer_reponse_au_membre(array $ticket, string $corps): bool
{
    $tid = (int) $ticket['id'];
    $sujet = sprintf('[Support Saumur #%d] Réponse du club — %s', $tid, $ticket['sujet']);
    $html =
        '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Bonjour <strong>' . e($ticket['membre_nom']) . '</strong>,<br>'
        . 'le club vient de répondre à votre demande <strong>« ' . e($ticket['sujet']) . ' »</strong> :</p>'
        . '<div style="border-left:3px solid #B08D2C;background:#f8f9f9;padding:12px 16px;margin:0 0 16px;font-size:14px;line-height:1.6;white-space:pre-wrap;">'
        . e($corps) . '</div>'
        . '<p style="margin:0;font-size:14px;color:#55595b;">Pour poursuivre l’échange, répondez simplement à cet e-mail.</p>'
        . support_pied_html($tid);
    $texte = "Bonjour {$ticket['membre_nom']},\n\nLe club a répondu à votre demande « {$ticket['sujet']} » :\n\n"
        . str_repeat('—', 40) . "\n" . $corps . "\n" . str_repeat('—', 40)
        . "\n\nPour poursuivre l’échange, répondez simplement à cet e-mail.\n\nLe Saumur Air Club"
        . support_pied_texte($tid);
    return envoyer_email_html_pj((string) $ticket['membre_email'], $sujet,
        email_gabarit('Réponse à votre demande', $html), $texte, [], support_reply_to(SUPPORT_EMAIL));
}

/** Alerte le webmaster : nouveau ticket ou nouvelle réponse du demandeur. */
function support_alerter_webmaster(array $ticket, string $titre, string $intro, string $message, ?string $repliA): bool
{
    $tid = (int) $ticket['id'];
    $lien = support_lien($tid);
    $sujet = sprintf('[Support Saumur #%d] %s — %s', $tid, $titre, $ticket['sujet']);
    $html = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . $intro . '</p>'
        . '<div style="border-left:3px solid #B08D2C;background:#f8f9f9;padding:12px 16px;margin:0 0 20px;font-size:14px;line-height:1.6;white-space:pre-wrap;">'
        . e($message) . '</div>'
        . '<p style="margin:0 0 22px;">' . email_bouton($lien, 'Ouvrir le ticket') . '</p>'
        . '<p style="margin:0;font-size:13px;line-height:1.6;color:#78859A;">'
        . (support_adresse_reponse()
            ? 'Répondez simplement à cet e-mail : votre réponse est enregistrée dans le ticket et envoyée à ' . e($ticket['membre_nom']) . '.'
            : 'Répondez directement à cet e-mail pour écrire à ' . e($ticket['membre_nom']) . '.')
        . '</p>' . support_pied_html($tid);
    $texte = strip_tags(str_replace(['<br>', '</p>'], "\n", $intro)) . "\n\n" . $message
        . "\n\n→ Ouvrir le ticket : " . $lien . support_pied_texte($tid);
    return envoyer_email_html_pj(SUPPORT_EMAIL, $sujet, email_gabarit($titre, $html), $texte, [],
        support_reply_to($repliA));
}
