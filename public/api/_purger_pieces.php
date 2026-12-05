<?php
/**
 * YAAC — Purge des pièces d'identité et photos (durée de conservation).
 *
 * À lancer UNIQUEMENT en ligne de commande, par une tâche cron Hostinger,
 * une fois par jour :
 *
 *   php /home/<compte>/public_html/api/_purger_pieces.php
 *
 * Règles (modifiables dans config.php, clé `pieces`) :
 *   — demande jamais approuvée : pièce ET photo supprimées après
 *     `conservation_abandon_mois` (3 mois par défaut) ;
 *   — membre : pièce et photo conservées tant que la personne est membre
 *     ET que la pièce est valide, pour la sécurité de la gestion des biens
 *     de l'association :
 *       · pièce expirée (piece_expire_le dépassée) → pièce supprimée ;
 *       · adhésion terminée (statut ≠ actif, ou date_expiration dépassée
 *         de plus de `grace_fin_adhesion_mois`, 0 par défaut) → pièce ET
 *         photo supprimées, ainsi que la carte archivée (elle porte la photo).
 *
 * Le préfixe « _ » rend ce fichier inaccessible depuis le web (.htaccess).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/_lib.php';
require __DIR__ . '/_identite.php';
require __DIR__ . '/_carte.php';

$config = yaac_config();
$pdo = yaac_db();
$abandon = max(1, (int) ($config['pieces']['conservation_abandon_mois'] ?? 3));
$grace = max(0, (int) ($config['pieces']['grace_fin_adhesion_mois'] ?? 0));

$total = 0;

// 1. Demandes jamais approuvées : tout supprimer.
$req = $pdo->query(
    "SELECT id, piece_fichier, photo_fichier FROM candidature
      WHERE membre_id IS NULL AND (piece_fichier IS NOT NULL OR photo_fichier IS NOT NULL)
        AND cree_le < (NOW() - INTERVAL $abandon MONTH)"
);
foreach ($req->fetchAll() as $c) {
    yaac_supprimer_pieces([$c['piece_fichier'], $c['photo_fichier']], $config);
    $pdo->prepare('UPDATE candidature SET piece_fichier = NULL, photo_fichier = NULL WHERE id = ?')->execute([$c['id']]);
    $total++;
}

// 2. Adhésion terminée : pièce ET photo.
$req = $pdo->query(
    "SELECT c.id, c.piece_fichier, c.photo_fichier FROM candidature c JOIN membre m ON m.id = c.membre_id
      WHERE (c.piece_fichier IS NOT NULL OR c.photo_fichier IS NOT NULL)
        AND (m.statut <> 'actif'
             OR (m.date_expiration IS NOT NULL AND m.date_expiration < (CURDATE() - INTERVAL $grace MONTH)))"
);
foreach ($req->fetchAll() as $c) {
    yaac_supprimer_pieces([$c['piece_fichier'], $c['photo_fichier']], $config);
    $pdo->prepare('UPDATE candidature SET piece_fichier = NULL, photo_fichier = NULL WHERE id = ?')->execute([$c['id']]);
    $total++;
}

// 2 bis. Adhésion terminée : photo du membre et cartes archivées.
$req = $pdo->query(
    "SELECT id, numero, photo_fichier FROM membre
      WHERE (photo_fichier IS NOT NULL OR carte_generee_le IS NOT NULL)
        AND (statut <> 'actif' OR date_expiration < (CURDATE() - INTERVAL $grace MONTH))"
);
foreach ($req->fetchAll() as $m) {
    yaac_supprimer_pieces([$m['photo_fichier']], $config);
    try {
        foreach (yaac_carte_chemins((string) $m['numero'], $config) as $chemin) {
            @unlink($chemin);
        }
    } catch (InvalidArgumentException $e) {
        // Numéro hors format : aucune carte n'a pu être archivée sous ce nom.
    }
    $pdo->prepare('UPDATE membre SET photo_fichier = NULL, carte_generee_le = NULL WHERE id = ?')->execute([$m['id']]);
    $total++;
}

// 3. Membre toujours actif, mais pièce d'identité expirée : la pièce seulement
//    (la photo reste, elle sert à la carte).
$req = $pdo->query(
    "SELECT id, piece_fichier FROM candidature
      WHERE membre_id IS NOT NULL AND piece_fichier IS NOT NULL
        AND piece_expire_le IS NOT NULL AND piece_expire_le < CURDATE()"
);
foreach ($req->fetchAll() as $c) {
    yaac_supprimer_pieces([$c['piece_fichier']], $config);
    $pdo->prepare('UPDATE candidature SET piece_fichier = NULL WHERE id = ?')->execute([$c['id']]);
    yaac_log('piece_expiree_supprimee', ['candidature' => (int) $c['id']]);
    $total++;
}

yaac_log('pieces_purgees', ['candidatures' => $total]);
echo "Purge terminée : $total candidature(s) traitée(s).\n";
