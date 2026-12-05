<?php
/**
 * YAAC — Fabrication de la carte de membre par le serveur.
 *
 * Depuis le 05/12/2026, le bureau n'a plus de stock de cartes et le membre ne
 * fabrique plus sa carte lui-même sur /badge/ : à l'approbation, le site
 * dessine la carte (recto + verso) avec les informations du registre et la
 * photo envoyée avec la demande, l'archive hors de public_html et la joint à
 * l'e-mail de bienvenue.
 *
 * Mise en page reprise de /badge/ (476 × 756 px, CR80 portrait), dessinée ici
 * au double pour l'impression : 952 × 1512 px, soit environ 450 dpi.
 *
 * Fichiers produits, dans <pieces.dossier>/cartes/ :
 *   YAAC-2026-019.png  recto et verso côte à côte (pour le téléphone)
 *   YAAC-2026-019.pdf  deux pages au format carte, 53,98 × 85,6 mm (impression)
 *
 * Polices (licence OFL / Apache), logo et cachet : _ressources/, fermé au web.
 */

declare(strict_types=1);

require_once __DIR__ . '/_qr.php';

const YAAC_CARTE_ECHELLE = 2;
const YAAC_CARTE_L = 476;
const YAAC_CARTE_H = 756;

/** Références légales du verso (mêmes valeurs que src/i18n/utils.ts). */
const YAAC_CARTE_LEGAL = [
    ['Bénin', '2025 N°5/31/PDC/SGD/SAG-ASSSOC', 'IFU 6 2026 3013 2351'],
    ['Sénégal', 'Arrêté n° 01.12.2025*043403', 'NINEA 013305447'],
];
const YAAC_CARTE_CONTACT = 'www.yaac.network · communication@yaac.network';

function yaac_carte_ressource(string $nom): string
{
    return __DIR__ . '/_ressources/' . $nom;
}

function yaac_dossier_cartes(array $config): string
{
    $dossier = yaac_dossier_pieces($config) . '/cartes';
    if (!is_dir($dossier) && !mkdir($dossier, 0700, true) && !is_dir($dossier)) {
        throw new RuntimeException('dossier_cartes_inaccessible');
    }
    return $dossier;
}

/** Chemins des fichiers archivés d'un membre (le numéro est contrôlé). */
function yaac_carte_chemins(string $numero, array $config): array
{
    if (!preg_match('/^YAAC-\d{4}-\d{3,6}$/', $numero)) {
        throw new InvalidArgumentException('numero_invalide');
    }
    $base = yaac_dossier_cartes($config) . '/' . $numero;
    return ['png' => $base . '.png', 'pdf' => $base . '.pdf'];
}

/**
 * Dessine la carte, l'archive, et renvoie les chemins des deux fichiers.
 *
 * @param array $membre numero, prenom, nom, role, date_adhesion, date_expiration
 * @param ?string $photo chemin d'une photo (JPEG/PNG/WebP), ou null : initiales
 * @return array{png: string, pdf: string}
 */
function yaac_fabriquer_carte(array $membre, ?string $photo, array $config): array
{
    if (!function_exists('imagettftext')) {
        throw new RuntimeException('gd_freetype_absent');
    }
    $recto = yaac_carte_recto($membre, $photo, $config);
    $verso = yaac_carte_verso();
    $chemins = yaac_carte_chemins((string) $membre['numero'], $config);

    // PNG : recto et verso côte à côte, sur fond clair.
    $s = YAAC_CARTE_ECHELLE;
    $marge = 40 * $s;
    $l = YAAC_CARTE_L * $s;
    $h = YAAC_CARTE_H * $s;
    $planche = imagecreatetruecolor($l * 2 + $marge * 3, $h + $marge * 2);
    imagefill($planche, 0, 0, imagecolorallocate($planche, 0xF1, 0xF6, 0xEC));
    imagealphablending($planche, true);
    imagecopy($planche, $recto, $marge, $marge, 0, 0, $l, $h);
    imagecopy($planche, $verso, $marge * 2 + $l, $marge, 0, 0, $l, $h);
    $ok = imagepng($planche, $chemins['png'], 6);
    imagedestroy($planche);

    // PDF : une page par face, image JPEG sur fond blanc (coins carrés,
    // l'imprimeur arrondit à la découpe).
    $jpegs = [];
    foreach ([$recto, $verso] as $face) {
        $fond = imagecreatetruecolor($l, $h);
        imagefill($fond, 0, 0, imagecolorallocate($fond, 255, 255, 255));
        imagecopy($fond, $face, 0, 0, 0, 0, $l, $h);
        ob_start();
        imagejpeg($fond, null, 92);
        $jpegs[] = (string) ob_get_clean();
        imagedestroy($fond);
    }
    imagedestroy($recto);
    imagedestroy($verso);

    $ok = $ok && file_put_contents($chemins['pdf'], yaac_pdf_images($jpegs, $l, $h, 53.98, 85.6)) !== false;
    if (!$ok) {
        throw new RuntimeException('carte_ecriture_impossible');
    }
    @chmod($chemins['png'], 0600);
    @chmod($chemins['pdf'], 0600);
    return $chemins;
}

/**
 * Fabrique, archive et envoie la carte d'un membre, puis note le résultat.
 *
 * Si la carte ne peut pas être dessinée (GD absent, photo illisible…), l'e-mail
 * part quand même, avec l'ancien lien vers /badge/ : le membre n'est jamais
 * privé de son e-mail de bienvenue. L'erreur est notée dans membre.carte_erreur.
 *
 * @param array $membre ligne `membre` (numero, prenom, nom, email, role, dates, photo_fichier)
 * @return array{ok: bool, carte: bool, erreur: ?string}
 */
function yaac_delivrer_carte(PDO $pdo, array $membre, array $config): array
{
    $pj = [];
    $erreur_carte = null;
    try {
        $photo = !empty($membre['photo_fichier'])
            ? yaac_dossier_pieces($config) . '/' . basename((string) $membre['photo_fichier'])
            : null;
        $fichiers = yaac_fabriquer_carte($membre, $photo, $config);
        $pj = [
            ['nom' => $membre['numero'] . '-carte-YAAC.png', 'type' => 'image/png', 'contenu' => (string) file_get_contents($fichiers['png'])],
            ['nom' => $membre['numero'] . '-carte-YAAC.pdf', 'type' => 'application/pdf', 'contenu' => (string) file_get_contents($fichiers['pdf'])],
        ];
        $pdo->prepare('UPDATE membre SET carte_generee_le = NOW() WHERE numero = ?')->execute([$membre['numero']]);
    } catch (Throwable $e) {
        $erreur_carte = 'carte non fabriquée : ' . $e->getMessage();
        yaac_log('carte_echec', ['numero' => $membre['numero'], 'message' => $e->getMessage()]);
    }

    $envoi = yaac_envoyer_carte($membre, $pj);
    $erreur = $envoi['ok'] ? $erreur_carte : $envoi['erreur'];
    $pdo->prepare('UPDATE membre SET carte_envoyee_le = ?, carte_erreur = ? WHERE numero = ?')->execute([
        $envoi['ok'] ? gmdate('Y-m-d H:i:s') : null,
        $erreur,
        $membre['numero'],
    ]);
    return ['ok' => $envoi['ok'], 'carte' => $pj !== [], 'erreur' => $erreur];
}

/* --------------------------------------------------------------------------
   Outils de dessin. Toutes les coordonnées sont en px de la maquette /badge/,
   multipliées par l'échelle au moment de dessiner.
   -------------------------------------------------------------------------- */

function yaac_couleur($im, string $hex, int $alpha = 0): int
{
    $hex = ltrim($hex, '#');
    return imagecolorallocatealpha($im, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)),
        hexdec(substr($hex, 4, 2)), $alpha);
}

/** Toile transparente aux coins arrondis, fond blanc. */
function yaac_carte_toile()
{
    $s = YAAC_CARTE_ECHELLE;
    $l = YAAC_CARTE_L * $s;
    $h = YAAC_CARTE_H * $s;
    $im = imagecreatetruecolor($l, $h);
    imagesavealpha($im, true);
    imagealphablending($im, false);
    imagefill($im, 0, 0, yaac_couleur($im, '#000000', 127));
    imagealphablending($im, true);
    yaac_rect_arrondi($im, 0, 0, $l, $h, 24 * $s, yaac_couleur($im, '#ffffff'));
    return $im;
}

function yaac_rect_arrondi($im, int $x, int $y, int $l, int $h, int $r, int $c): void
{
    $r = min($r, intdiv($l, 2), intdiv($h, 2));
    imagefilledrectangle($im, $x + $r, $y, $x + $l - $r - 1, $y + $h - 1, $c);
    imagefilledrectangle($im, $x, $y + $r, $x + $l - 1, $y + $h - $r - 1, $c);
    foreach ([[$x + $r, $y + $r], [$x + $l - $r - 1, $y + $r], [$x + $r, $y + $h - $r - 1], [$x + $l - $r - 1, $y + $h - $r - 1]] as [$cx, $cy]) {
        imagefilledellipse($im, $cx, $cy, $r * 2, $r * 2, $c);
    }
}

/** Bande pleine largeur, limitée à la forme arrondie de la carte. */
function yaac_bande($im, int $y0, int $y1, string $hex): void
{
    $s = YAAC_CARTE_ECHELLE;
    $l = YAAC_CARTE_L * $s;
    $h = YAAC_CARTE_H * $s;
    $r = 24 * $s;
    $c = yaac_couleur($im, $hex);
    $y0 *= $s;
    $y1 *= $s;
    for ($y = $y0; $y < $y1; $y++) {
        // Retrait horizontal dans les coins arrondis.
        $dy = $y < $r ? $r - $y - 0.5 : ($y >= $h - $r ? $y - ($h - $r) + 0.5 : 0);
        $retrait = $dy > 0 ? (int) ceil($r - sqrt(max(0, $r * $r - $dy * $dy))) : 0;
        imageline($im, $retrait, $y, $l - 1 - $retrait, $y, $c);
    }
}

/** Taille de police GD (points à 96 dpi) pour une taille CSS en px. */
function yaac_pt(float $px): float
{
    return $px * YAAC_CARTE_ECHELLE * 0.75;
}

/** Largeur d'un texte, espacement des lettres compris (px réels). */
function yaac_largeur(string $police, float $px, string $texte, float $espacement = 0): float
{
    if ($espacement == 0) {
        $b = imagettfbbox(yaac_pt($px), 0, $police, $texte);
        return $b[2] - $b[0];
    }
    $total = 0;
    foreach (mb_str_split($texte) as $car) {
        $b = imagettfbbox(yaac_pt($px), 0, $police, $car);
        $total += ($b[2] - $b[0]) + $espacement * YAAC_CARTE_ECHELLE;
    }
    return $total - $espacement * YAAC_CARTE_ECHELLE;
}

/**
 * Écrit un texte. $x en px maquette ; $aligne : 'g', 'c' (centré sur $x) ou 'd'.
 * $base : ligne de base, en px maquette.
 */
function yaac_texte($im, string $police, float $px, string $hex, float $x, float $base, string $texte,
                    string $aligne = 'g', float $espacement = 0): void
{
    $s = YAAC_CARTE_ECHELLE;
    $l = yaac_largeur($police, $px, $texte, $espacement);
    $x0 = $x * $s - ($aligne === 'c' ? $l / 2 : ($aligne === 'd' ? $l : 0));
    $c = yaac_couleur($im, $hex);
    if ($espacement == 0) {
        imagettftext($im, yaac_pt($px), 0, (int) round($x0), (int) round($base * $s), $c, $police, $texte);
        return;
    }
    foreach (mb_str_split($texte) as $car) {
        imagettftext($im, yaac_pt($px), 0, (int) round($x0), (int) round($base * $s), $c, $police, $car);
        $b = imagettfbbox(yaac_pt($px), 0, $police, $car);
        $x0 += ($b[2] - $b[0]) + $espacement * $s;
    }
}

/** Colle une image (PNG avec transparence) redimensionnée, centrée sur $cx. */
function yaac_coller($im, string $fichier, float $cx, float $y, float $largeur): float
{
    $s = YAAC_CARTE_ECHELLE;
    $src = imagecreatefromstring((string) file_get_contents($fichier));
    imagesavealpha($src, true);
    $l = (int) round($largeur * $s);
    $h = (int) round(imagesy($src) * $l / imagesx($src));
    imagecopyresampled($im, $src, (int) round($cx * $s - $l / 2), (int) round($y * $s), 0, 0, $l, $h, imagesx($src), imagesy($src));
    imagedestroy($src);
    return $h / $s;
}

/** Photo recadrée en disque, bord lissé. */
function yaac_portrait($im, ?string $photo, string $initiales, float $cx, float $cy, float $diametre): void
{
    $s = YAAC_CARTE_ECHELLE;
    $d = (int) round($diametre * $s);
    $x0 = (int) round($cx * $s - $d / 2);
    $y0 = (int) round($cy * $s - $d / 2);
    $bord = 4 * $s;

    imagefilledellipse($im, $x0 + intdiv($d, 2), $y0 + intdiv($d, 2), $d, $d, yaac_couleur($im, '#006738'));
    $interieur = $d - 2 * $bord;

    $src = $photo !== null && is_file($photo) ? @imagecreatefromstring((string) file_get_contents($photo)) : false;
    if ($src === false) {
        imagefilledellipse($im, $x0 + intdiv($d, 2), $y0 + intdiv($d, 2), $interieur, $interieur, yaac_couleur($im, '#f1f6ec'));
        yaac_texte($im, yaac_carte_ressource('MontserratAlternates-Bold.ttf'), 40, '#006738', $cx, $cy + 14, $initiales, 'c');
        return;
    }

    // Recadrage carré, légèrement vers le haut (le visage est rarement au centre exact).
    $sl = imagesx($src);
    $sh = imagesy($src);
    $cote = min($sl, $sh);
    $sx = intdiv($sl - $cote, 2);
    $sy = (int) round(($sh - $cote) * 0.3);
    $carre = imagecreatetruecolor($interieur, $interieur);
    imagecopyresampled($carre, $src, 0, 0, $sx, $sy, $interieur, $interieur, $cote, $cote);
    imagedestroy($src);

    // Masque circulaire, anticrénelé sur un pixel.
    $rayon = $interieur / 2;
    $ox = $x0 + $bord;
    $oy = $y0 + $bord;
    for ($y = 0; $y < $interieur; $y++) {
        for ($x = 0; $x < $interieur; $x++) {
            $dist = sqrt(($x + 0.5 - $rayon) ** 2 + ($y + 0.5 - $rayon) ** 2);
            $couv = max(0.0, min(1.0, $rayon - $dist + 0.5));
            if ($couv <= 0) {
                continue;
            }
            $rgb = imagecolorat($carre, $x, $y);
            $alpha = (int) round(127 * (1 - $couv));
            imagesetpixel($im, $ox + $x, $oy + $y,
                imagecolorallocatealpha($im, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255, $alpha));
        }
    }
    imagedestroy($carre);
}

function yaac_date_carte(string $iso): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($iso, 0, 10));
    return $d ? $d->format('d/m/Y') : $iso;
}

/* --------------------------------------------------------------------------
   Les deux faces
   -------------------------------------------------------------------------- */

function yaac_carte_recto(array $membre, ?string $photo, array $config)
{
    $im = yaac_carte_toile();
    $s = YAAC_CARTE_ECHELLE;
    $cx = YAAC_CARTE_L / 2;
    $titre = yaac_carte_ressource('Palanquin-SemiBold.ttf');
    $corps = yaac_carte_ressource('Roboto-Regular.ttf');
    $moyen = yaac_carte_ressource('Roboto-Medium.ttf');
    $chiffre = yaac_carte_ressource('MontserratAlternates-Bold.ttf');

    // Couronne : logo sur vert forêt.
    yaac_bande($im, 0, 137, '#123524');
    yaac_coller($im, yaac_carte_ressource('logo.png'), $cx, 26, 150);
    yaac_bande($im, 137, 143, '#87BD43');

    $prenom = trim((string) $membre['prenom']);
    $nom = trim((string) $membre['nom']);
    $initiales = mb_strtoupper(mb_substr($prenom, 0, 1) . mb_substr($nom, 0, 1));
    yaac_portrait($im, $photo, $initiales !== '' ? $initiales : '—', $cx, 169 + 66, 132);

    // Nom : réduit jusqu'à tenir sur la largeur utile (408 px).
    $nom_complet = trim($prenom . ' ' . mb_strtoupper($nom));
    $taille = 23;
    while ($taille > 14 && yaac_largeur($titre, $taille, $nom_complet) > 408 * $s) {
        $taille--;
    }
    yaac_texte($im, $titre, $taille, '#123524', $cx, 340, $nom_complet, 'c');

    // Rôle : pastille verte.
    $role = mb_strtoupper((string) ($membre['role'] ?? 'Membre'));
    $lr = yaac_largeur($moyen, 11, $role, 0.88) / $s + 32;
    yaac_rect_arrondi($im, (int) round(($cx - $lr / 2) * $s), 352 * $s, (int) round($lr * $s), 22 * $s, 11 * $s,
        yaac_couleur($im, '#006738'));
    yaac_texte($im, $moyen, 11, '#ffffff', $cx, 367, $role, 'c', 0.88);

    // Informations.
    imagefilledrectangle($im, 34 * $s, 396 * $s, (YAAC_CARTE_L - 34) * $s, 396 * $s + 1, yaac_couleur($im, '#dfe5dc'));
    $lignes = [
        ['NUMÉRO DE MEMBRE', (string) $membre['numero'], true],
        ['ADHÉSION', yaac_date_carte((string) $membre['date_adhesion']), false],
        ["VALABLE JUSQU'AU", yaac_date_carte((string) $membre['date_expiration']), false],
    ];
    $y = 428;
    foreach ($lignes as [$etiquette, $valeur, $fort]) {
        yaac_texte($im, $corps, 10, '#5d6b63', 34, $y, $etiquette, 'g', 0.8);
        yaac_texte($im, $fort ? $chiffre : $moyen, $fort ? 15 : 13, $fort ? '#006738' : '#123524',
            YAAC_CARTE_L - 34, $y + 1, $valeur, 'd');
        $y += 26;
    }

    // QR code de vérification.
    $matrice = yaac_qr(yaac_lien_verify($membre, $config));
    $n = count($matrice);
    $cote = 104 * $s;
    $module = $cote / $n;
    $qx = (int) round($cx * $s - $cote / 2);
    $qy = 596 * $s;
    yaac_rect_arrondi($im, $qx - 8 * $s, $qy - 8 * $s, $cote + 16 * $s, $cote + 16 * $s, 10 * $s, yaac_couleur($im, '#dfe5dc'));
    yaac_rect_arrondi($im, $qx - 7 * $s, $qy - 7 * $s, $cote + 14 * $s, $cote + 14 * $s, 9 * $s, yaac_couleur($im, '#ffffff'));
    $noir = yaac_couleur($im, '#123524');
    foreach ($matrice as $my => $ligne) {
        foreach ($ligne as $mx => $plein) {
            if ($plein) {
                imagefilledrectangle($im, (int) round($qx + $mx * $module), (int) round($qy + $my * $module),
                    (int) round($qx + ($mx + 1) * $module) - 1, (int) round($qy + ($my + 1) * $module) - 1, $noir);
            }
        }
    }
    yaac_texte($im, $corps, 9, '#5d6b63', $cx, 726, 'SCANNER POUR VÉRIFIER', 'c', 0.9);

    yaac_bande($im, 742, YAAC_CARTE_H, '#123524');
    return $im;
}

function yaac_carte_verso()
{
    $im = yaac_carte_toile();
    $s = YAAC_CARTE_ECHELLE;
    $cx = YAAC_CARTE_L / 2;
    $titre = yaac_carte_ressource('Palanquin-SemiBold.ttf');
    $corps = yaac_carte_ressource('Roboto-Regular.ttf');
    $gras = yaac_carte_ressource('Roboto-Bold.ttf');

    yaac_bande($im, 0, 90, '#123524');
    yaac_texte($im, $titre, 19, '#ffffff', 30, 48, 'Carte de membre');
    yaac_texte($im, $corps, 10, '#c2dd9e', 30, 70, 'YOUTH ALLIANCE FOR AGROECOLOGY AND CLIMATE', 'g', 1);
    yaac_bande($im, 90, 96, '#87BD43');

    yaac_texte($im, $titre, 16, '#123524', $cx, 150, 'La durabilité commence ici et maintenant !', 'c');
    yaac_texte($im, $corps, 11, '#5d6b63', $cx, 172, 'Sustainability starts here and now!', 'c');

    yaac_coller($im, yaac_carte_ressource('cachet.png'), $cx, 222, 150);

    $y = 448;
    foreach (YAAC_CARTE_LEGAL as [$pays, $reference, $fiscal]) {
        yaac_texte($im, $gras, 9, '#006738', $cx, $y, mb_strtoupper($pays), 'c', 1.1);
        yaac_texte($im, $corps, 10, '#5d6b63', $cx, $y + 17, $reference, 'c');
        yaac_texte($im, $corps, 10, '#5d6b63', $cx, $y + 32, $fiscal, 'c');
        $y += 70;
    }

    imagefilledrectangle($im, 34 * $s, 690 * $s, (YAAC_CARTE_L - 34) * $s, 690 * $s + 1, yaac_couleur($im, '#dfe5dc'));
    yaac_texte($im, $corps, 10, '#5d6b63', $cx, 714, YAAC_CARTE_CONTACT, 'c');

    yaac_bande($im, 742, YAAC_CARTE_H, '#123524');
    return $im;
}

/**
 * PDF minimal : une page par image JPEG, à la taille physique donnée (mm).
 *
 * @param list<string> $jpegs
 */
function yaac_pdf_images(array $jpegs, int $l, int $h, float $mm_l, float $mm_h): string
{
    $pl = round($mm_l * 72 / 25.4, 2);
    $ph = round($mm_h * 72 / 25.4, 2);
    $objets = [];
    $pages = [];
    $n = count($jpegs);
    // 1 catalogue, 2 arbre des pages, puis par page : page, contenu, image.
    foreach ($jpegs as $i => $jpeg) {
        $page = 3 + $i * 3;
        $pages[] = "$page 0 R";
        $flux = "q $pl 0 0 $ph 0 0 cm /Im0 Do Q";
        $objets[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pl $ph] "
            . '/Resources << /XObject << /Im0 ' . ($page + 2) . ' 0 R >> >> /Contents ' . ($page + 1) . ' 0 R >>';
        $objets[$page + 1] = '<< /Length ' . strlen($flux) . " >>\nstream\n$flux\nendstream";
        $objets[$page + 2] = "<< /Type /XObject /Subtype /Image /Width $l /Height $h /ColorSpace /DeviceRGB "
            . '/BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($jpeg) . " >>\nstream\n$jpeg\nendstream";
    }
    $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $objets[2] = '<< /Type /Pages /Kids [' . implode(' ', $pages) . "] /Count $n >>";
    ksort($objets);

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $positions = [];
    foreach ($objets as $num => $contenu) {
        $positions[$num] = strlen($pdf);
        $pdf .= "$num 0 obj\n$contenu\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= 'xref' . "\n0 " . (count($objets) + 1) . "\n0000000000 65535 f \n";
    foreach ($positions as $pos) {
        $pdf .= sprintf("%010d 00000 n \n", $pos);
    }
    $pdf .= 'trailer' . "\n<< /Size " . (count($objets) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    return $pdf;
}
