<?php
/**
 * YAAC — Consultation d'une pièce jointe à une demande d'adhésion.
 *
 *   GET /api/piece.php?j=<jeton>&r=identite|photo&e=<expiration>&s=<signature>
 *
 * Le lien est fabriqué par yaac_lien_piece() et n'est envoyé qu'au bureau
 * (e-mail de nouvelle demande, page de validation). Sans signature valide et
 * non expirée, rien n'est servi. Le fichier n'est jamais mis en cache.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';
require __DIR__ . '/_identite.php';

$config = yaac_config();

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");

$jeton = is_string($_GET['j'] ?? null) ? $_GET['j'] : '';
$role  = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
$exp   = is_string($_GET['e'] ?? null) && ctype_digit($_GET['e']) ? (int) $_GET['e'] : 0;
$sig   = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';

if (
    !preg_match('/^[0-9a-f]{32}$/', $jeton)
    || !isset(YAAC_PIECES_FORMATS[$role])
    || !yaac_signature_piece_ok($jeton, $role, $exp, $sig)
) {
    yaac_log('piece_lien_refuse', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '?']);
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Lien invalide ou expiré.\n");
}

$colonne = $role === 'photo' ? 'photo_fichier' : 'piece_fichier';
$req = yaac_db()->prepare("SELECT $colonne FROM candidature WHERE jeton = ? LIMIT 1");
$req->execute([$jeton]);
$nom = $req->fetchColumn();

$chemin = is_string($nom) && $nom !== '' ? yaac_dossier_pieces($config) . '/' . basename($nom) : '';
if ($chemin === '' || !is_file($chemin)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Pièce introuvable : elle a peut-être été supprimée à l'issue de la durée de conservation.\n");
}

$format = yaac_format_fichier((string) file_get_contents($chemin, false, null, 0, 16)) ?? 'pdf';
yaac_log('piece_consultee', ['jeton' => $jeton, 'role' => $role, 'ip' => $_SERVER['REMOTE_ADDR'] ?? '?']);

header('Content-Type: ' . YAAC_PIECES_MIME[$format]);
header('Content-Length: ' . filesize($chemin));
header('Content-Disposition: inline; filename="yaac-' . $role . '.' . ($format === 'jpeg' ? 'jpg' : $format) . '"');
readfile($chemin);
