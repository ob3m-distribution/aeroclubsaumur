<?php
declare(strict_types=1);

/* Mises à jour de documents (licence pilote, certificat médical) déposées
   par un membre depuis son espace adhérents, en dehors de la réadhésion.
   Historique conservé dans membre_documents ; fichiers sous
   docs-inscriptions/<id membre>/ (dossier privé, servi par
   admin/doc-inscription.php). */

require_once __DIR__ . '/db.php';

const MEMBRE_DOCS_TYPES = ['licence' => 'Licence pilote', 'medicale' => 'Certificat médical'];

/**
 * Enregistre un document envoyé. Retourne [id, null] ou [null, message d'erreur].
 * $fichier : entrée de $_FILES ; $validite : date saisie par le membre (AAAA-MM-JJ).
 */
function membre_doc_enregistrer(int $membreId, string $type, array $fichier, string $validite): array
{
    if (!isset(MEMBRE_DOCS_TYPES[$type])) return [null, 'Type de document inconnu.'];
    $d = DateTime::createFromFormat('!Y-m-d', $validite);
    if (!$d || $d->format('Y-m-d') !== $validite) return [null, 'Indiquez la date de validité du document.'];
    if ($d < new DateTime('today')) return [null, 'La date de validité est dépassée.'];
    if ($d > new DateTime('+15 years')) return [null, 'La date de validité semble erronée.'];

    if (($fichier['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $fichier['tmp_name'])) {
        return [null, 'Le fichier n’a pas pu être envoyé.'];
    }
    $ext = strtolower(pathinfo((string) $fichier['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'], true)) {
        return [null, 'Format accepté : PDF, JPG, PNG, WEBP ou HEIC.'];
    }
    if ((int) filesize((string) $fichier['tmp_name']) > 8 * 1024 * 1024) {
        return [null, 'Fichier trop lourd (8 Mo maximum).'];
    }
    $dir = __DIR__ . '/../docs-inscriptions/' . $membreId;
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $nom = 'maj-' . $type . '-' . date('Ymd') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file((string) $fichier['tmp_name'], $dir . '/' . $nom)) {
        return [null, 'Le fichier n’a pas pu être enregistré.'];
    }
    db()->prepare('INSERT INTO membre_documents (membre_id, type, fichier, validite) VALUES (?,?,?,?)')
        ->execute([$membreId, $type, $membreId . '/' . $nom, $validite]);
    return [(int) db()->lastInsertId(), null];
}

/** Dernier document déposé par membre et par type : [membre_id][type] => ligne. */
function membre_docs_derniers(): array
{
    $out = [];
    try {
        $q = db()->query(
            'SELECT d.* FROM membre_documents d
               JOIN (SELECT MAX(id) AS mid FROM membre_documents GROUP BY membre_id, type) x ON x.mid = d.id'
        );
        foreach ($q as $r) $out[(int) $r['membre_id']][(string) $r['type']] = $r;
    } catch (Throwable $e) {
        // Table pas encore créée (migration en attente) : rien à afficher.
    }
    return $out;
}

/**
 * Documents personnels d'un membre, pour sa rubrique « Mes documents déposés » :
 * pièces jointes à ses dossiers d'inscription et mises à jour déposées depuis
 * l'espace adhérents. Plus récents d'abord. Chaque entrée :
 * ['libelle', 'validite' (AAAA-MM-JJ|null), 'depose' (AAAA-MM-JJ|null), 'ext', 'lien'].
 */
function membre_docs_personnels(int $membreId): array
{
    $out = [];
    try {
        $s = db()->prepare('SELECT id, type, fichier, validite, cree_le FROM membre_documents WHERE membre_id = ?');
        $s->execute([$membreId]);
        foreach ($s as $r) {
            $out[] = [
                'libelle'  => MEMBRE_DOCS_TYPES[$r['type']] ?? 'Document',
                'validite' => $r['validite'] ?: null,
                'depose'   => $r['cree_le'] ? substr((string) $r['cree_le'], 0, 10) : null,
                'ext'      => strtolower(pathinfo((string) $r['fichier'], PATHINFO_EXTENSION)),
                'lien'     => '/mon-document.php?m=' . (int) $r['id'],
            ];
        }
    } catch (Throwable $e) {
        // Table pas encore créée (migration en attente).
    }

    $s = db()->prepare('SELECT id, annee, licence_fichier, visite_medicale_fichier, validite_licence,
                               validite_visite_medicale, cree_le
                          FROM inscriptions WHERE membre_id = ?');
    $s->execute([$membreId]);
    $ins = $s->fetchAll();
    foreach ($ins as $r) {
        foreach (['licence' => ['licence_fichier', 'validite_licence'],
                  'medicale' => ['visite_medicale_fichier', 'validite_visite_medicale']] as $t => [$col, $val]) {
            if (empty($r[$col])) continue;
            $out[] = [
                'libelle'  => MEMBRE_DOCS_TYPES[$t] . ' (dossier ' . (int) $r['annee'] . ')',
                'validite' => $r[$val] ?: null,
                'depose'   => membre_doc_date_fichier((string) $r[$col]) ?? (!empty($r['cree_le']) ? substr((string) $r['cree_le'], 0, 10) : null),
                'ext'      => strtolower(pathinfo((string) $r[$col], PATHINFO_EXTENSION)),
                'lien'     => '/mon-document.php?i=' . (int) $r['id'] . '&t=' . $t,
            ];
        }
        try {
            $d = db()->prepare('SELECT id, nom, fichier, cree_le FROM inscription_documents WHERE inscription_id = ?');
            $d->execute([(int) $r['id']]);
            foreach ($d as $x) {
                $out[] = [
                    'libelle'  => (string) $x['nom'] . ' (dossier ' . (int) $r['annee'] . ')',
                    'validite' => null,
                    'depose'   => $x['cree_le'] ? substr((string) $x['cree_le'], 0, 10) : null,
                    'ext'      => strtolower(pathinfo((string) $x['fichier'], PATHINFO_EXTENSION)),
                    'lien'     => '/mon-document.php?d=' . (int) $x['id'],
                ];
            }
        } catch (Throwable $e) {
            // Table des documents additionnels absente : on s'en passe.
        }
    }

    usort($out, static fn(array $a, array $b): int => strcmp((string) $b['depose'], (string) $a['depose']));
    return $out;
}

/** Date de dépôt d'un fichier de docs-inscriptions (date de modification), ou null. */
function membre_doc_date_fichier(string $rel): ?string
{
    $chemin = __DIR__ . '/../docs-inscriptions/' . $rel;
    return (strpos($rel, '..') === false && is_file($chemin)) ? date('Y-m-d', (int) filemtime($chemin)) : null;
}

/**
 * Chemin relatif (dans docs-inscriptions) d'un document appartenant au membre,
 * ou null s'il n'existe pas ou n'est pas à lui. $q : paramètres m | i+t | d.
 */
function membre_doc_chemin_proprietaire(int $membreId, array $q): ?string
{
    if (($m = (int) ($q['m'] ?? 0)) > 0) {
        $s = db()->prepare('SELECT fichier FROM membre_documents WHERE id = ? AND membre_id = ?');
        $s->execute([$m, $membreId]);
    } elseif (($d = (int) ($q['d'] ?? 0)) > 0) {
        $s = db()->prepare('SELECT x.fichier FROM inscription_documents x
                              JOIN inscriptions i ON i.id = x.inscription_id
                             WHERE x.id = ? AND i.membre_id = ?');
        $s->execute([$d, $membreId]);
    } elseif (($i = (int) ($q['i'] ?? 0)) > 0) {
        $col = ($q['t'] ?? '') === 'medicale' ? 'visite_medicale_fichier' : 'licence_fichier';
        $s = db()->prepare('SELECT ' . $col . ' FROM inscriptions WHERE id = ? AND membre_id = ?');
        $s->execute([$i, $membreId]);
    } else {
        return null;
    }
    $rel = (string) ($s->fetchColumn() ?: '');
    if ($rel === '' || strpos($rel, '..') !== false || !preg_match('#^(\d+|demandes|photos)/[\w.\-]+$#', $rel)) {
        return null;
    }
    return $rel;
}
