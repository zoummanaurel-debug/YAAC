-- =========================================================================
-- YAAC — Migration du 02/12/2026 : identité dans la demande d'adhésion
--
-- À exécuter UNE fois dans phpMyAdmin (Hostinger), AVANT de publier le code
-- qui l'utilise : sans ces colonnes, le formulaire d'adhésion échoue.
--
-- Ajoute à `candidature` le type de pièce, les noms des fichiers stockés
-- (pièce d'identité et photo) et le consentement explicite du candidat.
-- Les fichiers eux-mêmes ne sont PAS dans la base : ils sont rangés hors de
-- public_html (voir `pieces.dossier` dans config.php).
-- =========================================================================

ALTER TABLE candidature
  ADD COLUMN piece_type            VARCHAR(20)  NULL AFTER source,
  ADD COLUMN piece_fichier         VARCHAR(100) NULL AFTER piece_type,
  ADD COLUMN photo_fichier         VARCHAR(100) NULL AFTER piece_fichier,
  ADD COLUMN consentement_identite TINYINT(1)   NOT NULL DEFAULT 0 AFTER photo_fichier;
