-- =========================================================================
-- YAAC — Migration du 02/12/2026 : identité dans la demande d'adhésion
--
-- À exécuter UNE fois dans phpMyAdmin (Hostinger), AVANT de publier le code
-- qui l'utilise : sans ces colonnes, le formulaire d'adhésion échoue.
--
-- Ajoute à `candidature` le paiement constaté, le type de pièce, sa date d'expiration, les noms des fichiers stockés
-- (pièce d'identité et photo) et le consentement explicite du candidat.
-- Les fichiers eux-mêmes ne sont PAS dans la base : ils sont rangés hors de
-- public_html (voir `pieces.dossier` dans config.php).
-- =========================================================================

ALTER TABLE candidature
  ADD COLUMN piece_type            VARCHAR(20)  NULL AFTER source,
  -- Date d'expiration de la pièce : elle n'est conservée que tant qu'elle est valide.
  ADD COLUMN piece_expire_le       DATE         NULL AFTER piece_type,
  ADD COLUMN piece_fichier         VARCHAR(100) NULL AFTER piece_expire_le,
  ADD COLUMN photo_fichier         VARCHAR(100) NULL AFTER piece_fichier,
  ADD COLUMN consentement_identite TINYINT(1)   NOT NULL DEFAULT 0 AFTER photo_fichier,
  -- Paiement constaté (webhook Chariow / Wave, ou validation du trésorier).
  -- Depuis le 03/12/2026, le membre n'est créé qu'à l'approbation du bureau :
  -- une demande payée en attente a paye_le renseigné et membre_id vide.
  ADD COLUMN paye_le               DATETIME     NULL AFTER consentement_identite,
  ADD COLUMN paiement_mode         VARCHAR(10)  NULL AFTER paye_le,
  ADD COLUMN paiement_ref          VARCHAR(64)  NULL AFTER paiement_mode,
  ADD COLUMN paiement_licence      VARCHAR(64)  NULL AFTER paiement_ref,
  ADD COLUMN paiement_montant      INT UNSIGNED NULL AFTER paiement_licence,
  ADD COLUMN paiement_devise       CHAR(3)      NULL AFTER paiement_montant,
  ADD KEY idx_candidature_paye (paye_le);

-- Demandes payées en attente d'approbation :
--   SELECT prenom, nom, email, paiement_mode, paye_le FROM candidature
--    WHERE paye_le IS NOT NULL AND membre_id IS NULL ORDER BY paye_le;

-- =========================================================================
-- Ajout du 05/12/2026 : carte fabriquée par le site et tableau de bord du
-- bureau (/api/bureau.php). Fait partie de la même mise en service.
-- =========================================================================

-- Carte : photo du membre (copiée de la demande, ou ajoutée par le bureau
-- pour les membres inscrits avant le site) et date de fabrication.
ALTER TABLE membre
  ADD COLUMN photo_fichier    VARCHAR(100) NULL AFTER devise,
  ADD COLUMN carte_generee_le DATETIME     NULL AFTER photo_fichier;

-- Déclaration « J'ai payé » (Wave, Orange Money) et refus par le bureau.
ALTER TABLE candidature
  ADD COLUMN declare_le      DATETIME     NULL AFTER paiement_devise,
  ADD COLUMN declare_mode    VARCHAR(10)  NULL AFTER declare_le,
  ADD COLUMN declare_payeur  VARCHAR(20)  NULL AFTER declare_mode,
  ADD COLUMN refuse_le       DATETIME     NULL AFTER declare_payeur,
  ADD COLUMN refuse_par      VARCHAR(190) NULL AFTER refuse_le,
  ADD COLUMN refus_motif     VARCHAR(255) NULL AFTER refuse_par,
  -- Photo : contrôle automatique dans le navigateur ('ok' / 'indispo'),
  -- nouvelle photo demandée par le bureau, puis reçue.
  ADD COLUMN photo_controle    VARCHAR(10)  NULL AFTER refus_motif,
  ADD COLUMN photo_demandee_le DATETIME     NULL AFTER photo_controle,
  ADD COLUMN photo_recue_le    DATETIME     NULL AFTER photo_demandee_le,
  ADD KEY idx_candidature_declare (declare_le);

-- Codes de connexion à usage unique envoyés aux membres du bureau.
CREATE TABLE IF NOT EXISTS bureau_code (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email      VARCHAR(190) NOT NULL,
  code_hash  CHAR(64)     NOT NULL,
  essais     TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ip         VARBINARY(16)    NULL,
  expire_le  DATETIME     NOT NULL,
  cree_le    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bureau_code_email (email, cree_le),
  KEY idx_bureau_code_ip (ip, cree_le)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Qui a fait quoi, et quand, dans le tableau de bord.
CREATE TABLE IF NOT EXISTS bureau_journal (
  id      INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email   VARCHAR(190) NOT NULL,
  action  VARCHAR(40)  NOT NULL,
  cible   VARCHAR(60)      NULL,
  detail  VARCHAR(255)     NULL,
  le      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bureau_journal_le (le)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
