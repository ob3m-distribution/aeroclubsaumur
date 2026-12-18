<?php
declare(strict_types=1);

/* Sert à un membre connecté SES propres documents personnels (licence,
   certificat médical, pièces de ses dossiers d'inscription), stockés dans
   /docs-inscriptions (accès direct interdit). Un membre ne peut ouvrir que
   les documents rattachés à son compte. */

require_once __DIR__ . '/inc/auth.php';
require_once __DIR__ . '/inc/documents-membre.php';

function refuser(int $code, string $msg): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($msg);
}

$membre = membre_connecte();
if (!$membre) refuser(403, 'Accès réservé aux adhérents connectés.');

$rel = membre_doc_chemin_proprietaire((int) $membre['id'], $_GET);
if ($rel === null) refuser(404, 'Document introuvable.');

$base = realpath(__DIR__ . '/docs-inscriptions');
$real = realpath(__DIR__ . '/docs-inscriptions/' . $rel);
if ($base === false || $real === false
    || strncmp($real, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) !== 0
    || !is_file($real)) {
    refuser(404, 'Fichier introuvable sur le serveur.');
}

$ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
$mime = [
    'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic',
][$ext] ?? 'application/octet-stream';

journaliser('membre.doc_vu', 'membre#' . (int) $membre['id'], basename($real));

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($real));
header('Content-Disposition: inline; filename="' . basename($real) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($real);
