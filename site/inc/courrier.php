<?php
declare(strict_types=1);

/* ==================================================================
   Lecture d'un e-mail brut : en-têtes, texte, et retrait de la partie
   citée (« Le … a écrit : », lignes commençant par « > »).
   ================================================================== */

/** Sépare en-têtes et corps ; retourne [en-têtes (tableau minuscule => valeur), corps brut]. */
function courrier_decouper(string $brut): array
{
    $brut = str_replace("\r\n", "\n", $brut);
    $pos = strpos($brut, "\n\n");
    $tete = $pos === false ? $brut : substr($brut, 0, $pos);
    $corps = $pos === false ? '' : substr($brut, $pos + 2);
    $tete = preg_replace('/\n[ \t]+/', ' ', $tete);   // en-têtes repliés
    $h = [];
    foreach (explode("\n", (string) $tete) as $l) {
        if (strpos($l, ':') === false) continue;
        [$k, $v] = explode(':', $l, 2);
        $k = strtolower(trim($k));
        if (!isset($h[$k])) $h[$k] = trim($v);
    }
    return [$h, $corps];
}

function courrier_en_utf8(string $texte, string $jeu): string
{
    $jeu = strtolower(trim($jeu, " \"'"));
    if ($jeu === '' || $jeu === 'utf-8' || $jeu === 'utf8' || $jeu === 'us-ascii') return $texte;
    $r = @mb_convert_encoding($texte, 'UTF-8', $jeu);
    return $r === false ? $texte : $r;
}

function courrier_decoder_corps(string $corps, string $encodage, string $jeu): string
{
    $enc = strtolower(trim($encodage));
    if ($enc === 'base64') $corps = (string) base64_decode($corps, false);
    elseif ($enc === 'quoted-printable') $corps = quoted_printable_decode($corps);
    return courrier_en_utf8($corps, $jeu);
}

function courrier_param(string $valeur, string $nom): string
{
    if (!preg_match('/' . preg_quote($nom, '/') . '\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $valeur, $m)) return '';
    return (string) (($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? ''));
}

/** Texte brut d'un message (text/plain de préférence, sinon HTML dépouillé). */
function courrier_texte(string $brut): string
{
    [$h, $corps] = courrier_decouper($brut);
    return courrier_texte_partie($h, $corps);
}

function courrier_texte_partie(array $h, string $corps): string
{
    $type = $h['content-type'] ?? 'text/plain';
    $mime = strtolower(trim(explode(';', $type)[0]));
    if (str_starts_with($mime, 'multipart/')) {
        $b = courrier_param($type, 'boundary');
        if ($b === '') return '';
        $plain = '';
        $html = '';
        foreach (explode('--' . $b, $corps) as $partie) {
            $partie = ltrim($partie, "\n");
            if ($partie === '' || str_starts_with($partie, '--')) continue;
            [$ph, $pc] = courrier_decouper($partie);
            $t = courrier_texte_partie($ph, $pc);
            $pm = strtolower(trim(explode(';', $ph['content-type'] ?? 'text/plain')[0]));
            if (($ph['content-disposition'] ?? '') !== '' && stripos($ph['content-disposition'], 'attachment') === 0) continue;
            if ($pm === 'text/plain' && $plain === '') $plain = $t;
            elseif ($pm === 'text/html' && $html === '') $html = $t;
            elseif (str_starts_with($pm, 'multipart/') && $plain === '') $plain = $t;
        }
        return $plain !== '' ? $plain : $html;
    }
    $txt = courrier_decoder_corps($corps, $h['content-transfer-encoding'] ?? '', courrier_param($type, 'charset'));
    if ($mime === 'text/html') {
        $txt = preg_replace('#<(br|/p|/div|/tr)\s*/?>#i', "\n", $txt);
        $txt = html_entity_decode(strip_tags((string) $txt), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    } elseif ($mime !== 'text/plain') {
        return '';
    }
    return $txt;
}

/** En-tête décodé (« =?UTF-8?B?…?= »). */
function courrier_entete(array $h, string $nom): string
{
    $v = $h[$nom] ?? '';
    return $v === '' ? '' : trim((string) mb_decode_mimeheader($v));
}

/** Adresse seule d'un en-tête From (« Nom <a@b.fr> » → a@b.fr), en minuscules. */
function courrier_adresse(string $from): string
{
    if (preg_match('/<([^>]+)>/', $from, $m)) return mb_strtolower(trim($m[1]));
    return mb_strtolower(trim($from));
}

/**
 * Ne garde que le texte écrit par l'expéditeur : coupe au premier signe de
 * citation (« Le … a écrit : », « On … wrote: », message d'origine, ligne
 * « Réf. ticket », ligne commençant par « > »), puis nettoie la signature.
 */
function courrier_sans_citation(string $texte): string
{
    $texte = str_replace(["\r\n", "\r"], "\n", $texte);
    $lignes = explode("\n", $texte);
    $out = [];
    $n = count($lignes);
    for ($i = 0; $i < $n; $i++) {
        $l = $lignes[$i];
        $t = trim($l);
        if (preg_match('/^>/', $t)) break;
        if (preg_match('/R[ée]f\.\s*ticket\s*:/iu', $t)) break;
        if (preg_match('/^(-{2,}\s*(message d.origine|original message|forwarded message)|_{5,}$)/iu', $t)) break;
        if (preg_match('/(a écrit|wrote)\s*:\s*$/iu', $t)) {
            // L'introduction peut tenir sur la ligne précédente (« Le … » repliée).
            if ($out && preg_match('/^(Le |On )/u', trim((string) end($out))) && !preg_match('/^(Le |On )/u', $t)) array_pop($out);
            break;
        }
        if (preg_match('/^(Le |On ).{5,200},?\s*$/u', $t) && isset($lignes[$i + 1]) && preg_match('/(a écrit|wrote)\s*:\s*$/iu', trim($lignes[$i + 1]))) break;
        if ($t === '--' || $t === '-- ') break;      // signature
        $out[] = $l;
    }
    return trim(implode("\n", $out));
}

/**
 * Pièces jointes d'un message : [['nom','type','data'], …] (extensions acceptées
 * par le support seulement, 8 fichiers et 15 Mo au maximum au total).
 */
function courrier_pieces(string $brut, array $acceptees): array
{
    [$h, $corps] = courrier_decouper($brut);
    $out = [];
    $total = 0;
    courrier_pieces_partie($h, $corps, $acceptees, $out, $total);
    return $out;
}

function courrier_pieces_partie(array $h, string $corps, array $acceptees, array &$out, int &$total): void
{
    $type = $h['content-type'] ?? 'text/plain';
    $mime = strtolower(trim(explode(';', $type)[0]));
    if (str_starts_with($mime, 'multipart/')) {
        $b = courrier_param($type, 'boundary');
        if ($b === '') return;
        foreach (explode('--' . $b, $corps) as $partie) {
            $partie = ltrim($partie, "\n");
            if ($partie === '' || str_starts_with($partie, '--')) continue;
            [$ph, $pc] = courrier_decouper($partie);
            courrier_pieces_partie($ph, $pc, $acceptees, $out, $total);
        }
        return;
    }
    $dispo = $h['content-disposition'] ?? '';
    $nom = courrier_param($dispo, 'filename');
    if ($nom === '') $nom = courrier_param($type, 'name');
    if ($nom === '' ) return;                       // corps du message, image intégrée sans nom…
    $nom = trim((string) mb_decode_mimeheader($nom));
    $nom = preg_replace('/[\r\n"\/\\\\]/', '', $nom);
    $ext = strtolower(pathinfo((string) $nom, PATHINFO_EXTENSION));
    if (!isset($acceptees[$ext]) || count($out) >= 8) return;
    $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
    $data = $enc === 'base64' ? (string) base64_decode($corps, false)
          : ($enc === 'quoted-printable' ? quoted_printable_decode($corps) : $corps);
    $total += strlen($data);
    if ($total > 15 * 1024 * 1024 || $data === '') return;
    $out[] = ['nom' => (string) $nom, 'type' => $acceptees[$ext], 'data' => $data];
}
