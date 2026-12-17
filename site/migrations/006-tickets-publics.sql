-- Tickets ouverts depuis la page publique « Un problème de connexion ? » :
-- la personne n'a pas pu se connecter, il n'y a donc pas de compte membre
-- lié (membre_id vide). Le nom et l'e-mail saisis servent à lui répondre.
ALTER TABLE tickets
  MODIFY COLUMN membre_id INT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS origine ENUM('membre','public') NOT NULL DEFAULT 'membre',
  ADD COLUMN IF NOT EXISTS telephone VARCHAR(30) NOT NULL DEFAULT '';
