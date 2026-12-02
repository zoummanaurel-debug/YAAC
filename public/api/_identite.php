<?php
/**
 * YAAC — Pièce d'identité et photo jointes à la demande d'adhésion.
 *
 * Ce sont des données personnelles sensibles. Règles appliquées ici :
 *
 *   — stockage HORS de public_html (`pieces.dossier` dans config.php), avec
 *     un .htaccess « Require all denied » au cas où le dossier serait mal placé ;
 *   — nom de fichier aléatoire, jamais celui envoyé par le visiteur ;
 *   — format contrôlé par la signature binaire du fichier (JPEG, PNG, WebP,
 *     PDF), pas par l'extension ni par le type annoncé par le navigateur ;
 *   — les images sont réencodées quand GD est disponible : cela efface les
 *     métadonnées (position GPS du téléphone) et neutralise un fichier piégé ;
 *   — consultation uniquement par lien signé et limité dans le temps
 *     (piece.php), envoyé au bureau.
 */

declare(strict_types=1);

/** Types de pièce acceptés : code => libellé. */
const YAAC_PIECES_TYPES = [
    'cni'          => "Carte nationale d'identité",
    'passeport'    => 'Passeport',
    'consulaire'   => 'Carte consulaire',
    'titre_sejour' => 'Titre de séjour',
    'permis'       => 'Permis de conduire',
];

/** Rôle du fichier => formats acceptés. */
const YAAC_PIECES_FORMATS = [
    'identite' => ['jpeg', 'png', 'webp', 'pdf'],
    'photo'    => ['jpeg', 'png', 'webp'],
];

const YAAC_PIECES_MIME = [
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'pdf'  => 'application/pdf',
];

/** Dossier de stockage, créé et verrouillé au besoin. */
function yaac_dossier_pieces(array $config): string
{
    $dossier = rtrim((string) ($config['pieces']['dossier'] ?? (__DIR__ . '/../../yaac-pieces')), '/\\');
    if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
        throw new RuntimeException('dossier_pieces_inaccessible');
    }
    $verrou = $dossier . '/.htaccess';
    if (!is_file($verrou)) {
        @file_put_contents($verrou, "Require all denied\nDeny from all\n");
        @file_put_contents($dossier . '/index.html', '');
    }
    return $dossier;
}

/** Format d'un fichier d'après ses premiers octets, ou null. */
function yaac_format_fichier(string $debut): ?string
{
    if (strncmp($debut, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpeg';
    }
    if (strncmp($debut, "\x89PNG\r\n\x1A\n", 8) === 0) {
        return 'png';
    }
    if (strncmp($debut, 'RIFF', 4) === 0 && substr($debut, 8, 4) === 'WEBP') {
        return 'webp';
    }
    if (strncmp($debut, '%PDF-', 5) === 0) {
        return 'pdf';
    }
    return null;
}

/**
 * Contrôle un fichier reçu dans $_FILES. Renvoie le format, ou lève une
 * InvalidArgumentException dont le message est le code d'erreur renvoyé au
 * formulaire : requis, taille, format, image.
 */
function yaac_controler_piece(?array $fichier, string $role, array $config): string
{
    if (!$fichier || ($fichier['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new InvalidArgumentException('requis');
    }
    $erreur = (int) ($fichier['error'] ?? UPLOAD_ERR_NO_FILE);
    if (in_array($erreur, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new InvalidArgumentException('taille');
    }
    if ($erreur !== UPLOAD_ERR_OK || !is_file((string) $fichier['tmp_name'])) {
        throw new InvalidArgumentException('requis');
    }
    $max = (int) (($config['pieces']['taille_max_mo'] ?? 6) * 1024 * 1024);
    $taille = (int) filesize((string) $fichier['tmp_name']);
    if ($taille <= 0 || $taille > $max) {
        throw new InvalidArgumentException('taille');
    }
    $format = yaac_format_fichier((string) file_get_contents((string) $fichier['tmp_name'], false, null, 0, 16));
    if ($format === null || !in_array($format, YAAC_PIECES_FORMATS[$role] ?? [], true)) {
        throw new InvalidArgumentException('format');
    }
    if ($format !== 'pdf') {
        $dim = @getimagesize((string) $fichier['tmp_name']);
        // Une photo de moins de 300 px est inexploitable pour reconnaître quelqu'un.
        if ($dim === false || $dim[0] < 300 || $dim[1] < 300 || $dim[0] > 12000 || $dim[1] > 12000) {
            throw new InvalidArgumentException('image');
        }
    }
    return $format;
}

/**
 * Range un fichier contrôlé. Renvoie le nom de fichier stocké (sans chemin).
 * Les images sont réencodées en JPEG (2000 px maximum) si GD est présent.
 */
function yaac_ranger_piece(array $fichier, string $format, string $jeton, string $role, array $config): string
{
    $dossier = yaac_dossier_pieces($config);
    $base = $jeton . '-' . $role . '-' . bin2hex(random_bytes(6));
    $source = (string) $fichier['tmp_name'];

    if ($format !== 'pdf' && function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring((string) file_get_contents($source));
        if ($img !== false) {
            $l = imagesx($img);
            $h = imagesy($img);
            $k = min(1, 2000 / max($l, $h));
            if ($k < 1) {
                $petite = imagescale($img, (int) round($l * $k), (int) round($h * $k), IMG_BICUBIC);
                if ($petite !== false) {
                    imagedestroy($img);
                    $img = $petite;
                }
            }
            $nom = $base . '.jpg';
            $ok = imagejpeg($img, $dossier . '/' . $nom, 88);
            imagedestroy($img);
            if ($ok) {
                @chmod($dossier . '/' . $nom, 0600);
                return $nom;
            }
        }
    }

    $nom = $base . '.' . ($format === 'jpeg' ? 'jpg' : $format);
    $cible = $dossier . '/' . $nom;
    $deplace = is_uploaded_file($source) ? move_uploaded_file($source, $cible) : copy($source, $cible);
    if (!$deplace) {
        throw new RuntimeException('enregistrement_impossible');
    }
    @chmod($cible, 0600);
    return $nom;
}

/** Supprime les fichiers d'une candidature (échec d'enregistrement, purge). */
function yaac_supprimer_pieces(array $noms, array $config): void
{
    $dossier = yaac_dossier_pieces($config);
    foreach ($noms as $nom) {
        if (is_string($nom) && preg_match('/^[0-9a-f]{32}-(identite|photo)-[0-9a-f]{12}\.(jpg|png|webp|pdf)$/', $nom)) {
            @unlink($dossier . '/' . $nom);
        }
    }
}

/** Signature d'un lien de consultation : jeton + rôle + date d'expiration. */
function yaac_signature_piece(string $jeton, string $role, int $expire): string
{
    $config = yaac_config();
    return hash_hmac('sha256', 'piece|' . $jeton . '|' . $role . '|' . $expire, (string) $config['verification_secret']);
}

function yaac_signature_piece_ok(string $jeton, string $role, int $expire, string $fournie, ?int $maintenant = null): bool
{
    if ($expire < ($maintenant ?? time())) {
        return false;
    }
    return hash_equals(yaac_signature_piece($jeton, $role, $expire), $fournie);
}

/** Lien de consultation valable `$jours` jours. */
function yaac_lien_piece(string $jeton, string $role, array $config, int $jours = 30): string
{
    $expire = time() + $jours * 86400;
    return rtrim((string) $config['liens']['site'], '/') . '/api/piece.php?' . http_build_query([
        'j' => $jeton, 'r' => $role, 'e' => $expire, 's' => yaac_signature_piece($jeton, $role, $expire),
    ]);
}
