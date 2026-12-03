-- =========================================================================
-- YAAC — Migration du 02/12/2026 : identité dans la demande d'adhésion
--
-- À exécuter UNE fois dans phpMyAdmin (Hostinger), AVANT de publier le code
-- qui l'utilise : sans ces colonnes, le formulaire d'adhésion échoue.
--
-- Ajoute à `candidature` le paiement constaté, le type de pièce, les noms des fichiers stockés
-- (pièce d'identité et photo) et le consentement explicite du candidat.
-- Les fichiers eux-mêmes ne sont PAS dans la base : ils sont rangés hors de
-- public_html (voir `pieces.dossier` dans config.php).
-- =========================================================================

ALTER TABLE candidature
  ADD COLUMN piece_type            VARCHAR(20)  NULL AFTER source,
  ADD COLUMN piece_fichier         VARCHAR(100) NULL AFTER piece_type,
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
