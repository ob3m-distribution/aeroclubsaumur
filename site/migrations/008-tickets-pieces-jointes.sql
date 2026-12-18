-- Pièces jointes des réponses du support : les fichiers partent par e-mail,
-- le fil du ticket garde le nom des fichiers envoyés (séparés par « | »).
ALTER TABLE ticket_reponses
  ADD COLUMN IF NOT EXISTS pieces VARCHAR(600) NOT NULL DEFAULT '';
