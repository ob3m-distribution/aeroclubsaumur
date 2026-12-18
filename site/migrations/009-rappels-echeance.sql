-- Rappels d'échéance (licence, visite médicale) : un enregistrement par rappel
-- envoyé, pour ne jamais envoyer deux fois le même. Le récapitulatif du lundi
-- est noté avec membre_id = 0 et la date du jour.
CREATE TABLE IF NOT EXISTS rappels_echeance (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  membre_id  INT UNSIGNED NOT NULL,
  doc        ENUM('licence','medicale') NOT NULL,
  echeance   DATE NOT NULL,
  palier     TINYINT UNSIGNED NOT NULL,
  envoye_le  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_rappel (membre_id, doc, echeance, palier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
