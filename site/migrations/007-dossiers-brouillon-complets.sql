-- Les réinscriptions saisies par le bureau pour le compte des adhérents
-- restaient en « Brouillon » (le statut ne changeait jamais). Les dossiers 2027
-- dont toutes les informations obligatoires sont renseignées passent en
-- « Complet » ; ceux qui ne le sont pas restent en brouillon (la fiche indique
-- ce qui manque). Mêmes règles que inscription_manquants() dans inc/inscription.php.
UPDATE inscriptions
   SET statut = 'complet'
 WHERE type = 'renouvellement'
   AND statut = 'brouillon'
   AND annee = 2027
   AND nom <> '' AND prenom <> ''
   AND date_naissance IS NOT NULL
   AND adresse <> ''
   AND (tel_mobile <> '' OR tel_perso <> '')
   AND courriel REGEXP '^[^@ ]+@[^@ ]+[.][^@ ]+$'
   AND option_cotisation <> ''
   AND rgpd_accepte = 1
   AND (date_naissance <= DATE_SUB(CURDATE(), INTERVAL 18 YEAR) OR pere_nom <> '' OR mere_nom <> '');
