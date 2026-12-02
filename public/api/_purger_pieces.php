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
 *   — demande jamais payée : pièce ET photo supprimées après
 *     `conservation_abandon_mois` (3 mois par défaut) ;
 *   — membre validé : pièce d'identité supprimée après
 *     `conservation_identite_mois` (12 mois par défaut). La photo est gardée
 *     tant que la personne est membre.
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

$config = yaac_config();
$pdo = yaac_db();
$abandon = max(1, (int) ($config['pieces']['conservation_abandon_mois'] ?? 3));
$identite = max(1, (int) ($config['pieces']['conservation_identite_mois'] ?? 12));

$total = 0;

// 1. Demandes jamais payées : tout supprimer.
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

// 2. Membres : la pièce d'identité seulement.
$req = $pdo->query(
    "SELECT c.id, c.piece_fichier FROM candidature c JOIN membre m ON m.id = c.membre_id
      WHERE c.piece_fichier IS NOT NULL AND m.date_adhesion < (CURDATE() - INTERVAL $identite MONTH)"
);
foreach ($req->fetchAll() as $c) {
    yaac_supprimer_pieces([$c['piece_fichier']], $config);
    $pdo->prepare('UPDATE candidature SET piece_fichier = NULL WHERE id = ?')->execute([$c['id']]);
    $total++;
}

yaac_log('pieces_purgees', ['candidatures' => $total]);
echo "Purge terminée : $total candidature(s) traitée(s).\n";
