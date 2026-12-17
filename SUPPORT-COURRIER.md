# Support : alertes et réponses par e-mail

Chaque ticket (ouvert par un membre connecté ou depuis la page publique
« Un problème de connexion ? ») déclenche une alerte e-mail au webmaster
(`SUPPORT_EMAIL` dans `site/inc/support.php`).

## Répondre depuis sa messagerie
1. L'alerte a pour « Répondre à » la boîte `support@aeroclub-saumur.fr`.
2. `.github/workflows/support-courrier.yml` appelle toutes les 5 minutes
   `site/taches/courrier-support.php`, qui lit cette boîte en IMAP.
3. Chaque e-mail porte une référence signée « Réf. ticket : N-xxxxxxxx ».
   Sans référence valide, le message est ignoré (ainsi que les réponses
   automatiques et les expéditeurs inconnus).
4. Expéditeur = webmaster ou membre du bureau : la réponse est enregistrée dans
   le ticket et envoyée à la personne. Expéditeur = la personne : sa réponse est
   enregistrée et le webmaster est alerté. Le texte cité est retiré.

## Mise en route
1. Créer la boîte `support@aeroclub-saumur.fr` chez l'hébergeur (IONOS > E-mail).
2. Secrets GitHub (Settings > Secrets and variables > Actions) :
   - `PROD_SUPPORT_REPONSE_EMAIL` : l'adresse de la boîte ;
   - `PROD_SUPPORT_IMAP_MOT_DE_PASSE` : son mot de passe ;
   - facultatifs : `PROD_SUPPORT_IMAP_HOTE` (défaut `imap.ionos.fr`),
     `PROD_SUPPORT_IMAP_UTILISATEUR` (défaut : l'adresse de la boîte).
3. Relancer le déploiement (les valeurs sont écrites dans `inc/config-local.php`).
4. Test : ouvrir un ticket, répondre à l'alerte depuis la messagerie, attendre
   quelques minutes : la réponse apparaît dans Support et part à la personne.

Sans ces secrets, rien ne casse : le « Répondre à » reste l'adresse de la
personne et on répond directement par e-mail (sans trace dans le ticket).
