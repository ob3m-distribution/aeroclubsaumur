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

/** Pièces jointes : limites (l'e-mail grossit d'un tiers une fois encodé). */
const SUPPORT_PJ_MAX_OCTETS  = 15 * 1024 * 1024;
const SUPPORT_PJ_MAX_FICHIERS = 8;

/** Extensions acceptées => type MIME (photos, vidéos, documents). */
function support_types_pj(): array
{
    return [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'heic' => 'image/heic',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'm4v' => 'video/x-m4v', 'webm' => 'video/webm', '3gp' => 'video/3gpp',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];
}

/**
 * Lit les fichiers envoyés par un champ « <input type=file name=pj[] multiple> ».
 * @return array{pieces: array<int,array{nom:string,type:string,data:string}>, erreur: ?string}
 */
function support_lire_pieces(string $champ = 'pj'): array
{
    $pieces = [];
    $total = 0;
    $types = support_types_pj();
    if (empty($_FILES[$champ]) || !is_array($_FILES[$champ]['name'])) return ['pieces' => [], 'erreur' => null];
    $n = count($_FILES[$champ]['name']);
    for ($i = 0; $i < $n; $i++) {
        $err = $_FILES[$champ]['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        $nom = preg_replace('/[\r\n"]/', '', basename((string) $_FILES[$champ]['name'][$i]));
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return ['pieces' => [], 'erreur' => '« ' . $nom . ' » est trop lourd pour le serveur (limite : ' . ini_get('upload_max_filesize') . ').'];
        }
        if ($err !== UPLOAD_ERR_OK) return ['pieces' => [], 'erreur' => 'L’envoi de « ' . $nom . ' » a échoué, merci de réessayer.'];
        if (count($pieces) >= SUPPORT_PJ_MAX_FICHIERS) return ['pieces' => [], 'erreur' => 'Huit pièces jointes au maximum.'];
        $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        if (!isset($types[$ext])) {
            return ['pieces' => [], 'erreur' => '« ' . $nom . ' » : format non accepté (photos, vidéos, PDF, Word, Excel, texte).'];
        }
        $tmp = (string) $_FILES[$champ]['tmp_name'][$i];
        if (!is_uploaded_file($tmp)) continue;
        $total += (int) filesize($tmp);
        if ($total > SUPPORT_PJ_MAX_OCTETS) return ['pieces' => [], 'erreur' => 'Les pièces jointes dépassent ' . (SUPPORT_PJ_MAX_OCTETS / 1048576) . ' Mo au total.'];
        $pieces[] = ['nom' => $nom, 'type' => $types[$ext], 'data' => (string) file_get_contents($tmp)];
    }
    return ['pieces' => $pieces, 'erreur' => null];
}

/** Noms des pièces, au format stocké dans ticket_reponses.pieces. */
function support_noms_pieces(array $pieces): string
{
    return mb_substr(implode(' | ', array_map(fn($p) => (string) $p['nom'], $pieces)), 0, 600);
}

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
function support_envoyer_reponse_au_membre(array $ticket, string $corps, array $pieces = []): bool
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
        email_gabarit('Réponse à votre demande', $html), $texte, $pieces, support_reply_to(SUPPORT_EMAIL));
}

/** Alerte le webmaster : nouveau ticket ou nouvelle réponse du demandeur. */
function support_alerter_webmaster(array $ticket, string $titre, string $intro, string $message, ?string $repliA, array $pieces = []): bool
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
    return envoyer_email_html_pj(SUPPORT_EMAIL, $sujet, email_gabarit($titre, $html), $texte, $pieces,
        support_reply_to($repliA));
}
