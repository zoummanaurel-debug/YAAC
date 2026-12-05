<?php
/**
 * YAAC — Encodeur de QR code (mode octet, correction d'erreur M).
 *
 * Écrit à la main pour la même raison que le client SMTP de _mail.php : pas
 * de composer sur l'hébergement. Suit l'algorithme de référence de Project
 * Nayuki (licence MIT), réduit à ce dont la carte a besoin : une URL de
 * vérification, quelques dizaines d'octets, versions 1 à 15.
 *
 * Le résultat est une matrice de booléens (true = module noir), sans marge.
 */

declare(strict_types=1);

const YAAC_QR_ECC_PAR_BLOC = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24];
const YAAC_QR_NB_BLOCS     = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10];

/** @return list<list<bool>> */
function yaac_qr(string $texte): array
{
    $octets = array_values(unpack('C*', $texte) ?: []);
    $n = count($octets);

    // Plus petite version qui contient les données.
    for ($v = 1; ; $v++) {
        if ($v >= count(YAAC_QR_ECC_PAR_BLOC)) {
            throw new InvalidArgumentException('qr_trop_long');
        }
        $capacite = yaac_qr_codewords_donnees($v) * 8;
        $besoin = 4 + ($v < 10 ? 8 : 16) + 8 * $n;
        if ($besoin <= $capacite) {
            break;
        }
    }

    // Flux de bits : mode octet, longueur, données, terminateur, bourrage.
    $bits = [];
    $ajouter = static function (int $val, int $long) use (&$bits): void {
        for ($i = $long - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    };
    $ajouter(0b0100, 4);
    $ajouter($n, $v < 10 ? 8 : 16);
    foreach ($octets as $o) {
        $ajouter($o, 8);
    }
    $ajouter(0, min(4, $capacite - count($bits)));
    $ajouter(0, (8 - count($bits) % 8) % 8);
    for ($pad = 0xEC; count($bits) < $capacite; $pad ^= 0xEC ^ 0x11) {
        $ajouter($pad, 8);
    }
    $donnees = [];
    foreach (array_chunk($bits, 8) as $groupe) {
        $donnees[] = (int) bindec(implode('', $groupe));
    }

    $codewords = yaac_qr_ecc_entrelacer($donnees, $v);

    $taille = $v * 4 + 17;
    $m = array_fill(0, $taille, array_fill(0, $taille, false));
    $fonction = $m;
    yaac_qr_motifs($m, $fonction, $v);
    yaac_qr_placer($m, $fonction, $codewords);

    // Masque de moindre pénalité.
    $meilleur = null;
    $meilleure_note = PHP_INT_MAX;
    for ($masque = 0; $masque < 8; $masque++) {
        $essai = $m;
        yaac_qr_masquer($essai, $fonction, $masque);
        yaac_qr_format($essai, $fonction, $masque);
        $note = yaac_qr_penalite($essai);
        if ($note < $meilleure_note) {
            $meilleure_note = $note;
            $meilleur = $essai;
        }
    }
    return $meilleur;
}

function yaac_qr_modules_bruts(int $v): int
{
    $r = (16 * $v + 128) * $v + 64;
    if ($v >= 2) {
        $na = intdiv($v, 7) + 2;
        $r -= (25 * $na - 10) * $na - 55;
        if ($v >= 7) {
            $r -= 36;
        }
    }
    return $r;
}

function yaac_qr_codewords_donnees(int $v): int
{
    return intdiv(yaac_qr_modules_bruts($v), 8) - YAAC_QR_ECC_PAR_BLOC[$v] * YAAC_QR_NB_BLOCS[$v];
}

function yaac_qr_gf_mul(int $x, int $y): int
{
    $z = 0;
    for ($i = 7; $i >= 0; $i--) {
        $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
        $z ^= (($y >> $i) & 1) * $x;
    }
    return $z;
}

/** @return list<int> */
function yaac_qr_rs_diviseur(int $degre): array
{
    $r = array_fill(0, $degre, 0);
    $r[$degre - 1] = 1;
    $racine = 1;
    for ($i = 0; $i < $degre; $i++) {
        for ($j = 0; $j < $degre; $j++) {
            $r[$j] = yaac_qr_gf_mul($r[$j], $racine);
            if ($j + 1 < $degre) {
                $r[$j] ^= $r[$j + 1];
            }
        }
        $racine = yaac_qr_gf_mul($racine, 0x02);
    }
    return $r;
}

/** @return list<int> */
function yaac_qr_rs_reste(array $donnees, array $diviseur): array
{
    $r = array_fill(0, count($diviseur), 0);
    foreach ($donnees as $b) {
        $facteur = $b ^ array_shift($r);
        $r[] = 0;
        foreach ($diviseur as $i => $coef) {
            $r[$i] ^= yaac_qr_gf_mul($coef, $facteur);
        }
    }
    return $r;
}

/** @return list<int> */
function yaac_qr_ecc_entrelacer(array $donnees, int $v): array
{
    $nb_blocs = YAAC_QR_NB_BLOCS[$v];
    $ecc_len = YAAC_QR_ECC_PAR_BLOC[$v];
    $bruts = intdiv(yaac_qr_modules_bruts($v), 8);
    $courts = $nb_blocs - $bruts % $nb_blocs;
    $long_court = intdiv($bruts, $nb_blocs);
    $diviseur = yaac_qr_rs_diviseur($ecc_len);

    $blocs = [];
    for ($i = 0, $k = 0; $i < $nb_blocs; $i++) {
        $dat = array_slice($donnees, $k, $long_court - $ecc_len + ($i < $courts ? 0 : 1));
        $k += count($dat);
        $ecc = yaac_qr_rs_reste($dat, $diviseur);
        if ($i < $courts) {
            $dat[] = 0;
        }
        $blocs[] = array_merge($dat, $ecc);
    }
    $r = [];
    for ($i = 0, $l = count($blocs[0]); $i < $l; $i++) {
        foreach ($blocs as $j => $bloc) {
            if ($i !== $long_court - $ecc_len || $j >= $courts) {
                $r[] = $bloc[$i];
            }
        }
    }
    return $r;
}

function yaac_qr_motifs(array &$m, array &$f, int $v): void
{
    $t = count($m);
    $poser = static function (int $x, int $y, bool $noir) use (&$m, &$f): void {
        $m[$y][$x] = $noir;
        $f[$y][$x] = true;
    };
    for ($i = 0; $i < $t; $i++) {
        $poser(6, $i, $i % 2 === 0);
        $poser($i, 6, $i % 2 === 0);
    }
    foreach ([[3, 3], [$t - 4, 3], [3, $t - 4]] as [$cx, $cy]) {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $d = max(abs($dx), abs($dy));
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x >= 0 && $x < $t && $y >= 0 && $y < $t) {
                    $poser($x, $y, $d !== 2 && $d !== 4);
                }
            }
        }
    }
    if ($v > 1) {
        $na = intdiv($v, 7) + 2;
        $pas = (int) ceil(($v * 4 + 4) / ($na * 2 - 2)) * 2;
        $pos = [6];
        for ($p = $t - 7; count($pos) < $na; $p -= $pas) {
            array_splice($pos, 1, 0, [$p]);
        }
        foreach ($pos as $i => $px) {
            foreach ($pos as $j => $py) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $poser($px + $dx, $py + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
    }
    yaac_qr_format($m, $f, 0);
    if ($v >= 7) {
        $reste = $v;
        for ($i = 0; $i < 12; $i++) {
            $reste = ($reste << 1) ^ (($reste >> 11) * 0x1F25);
        }
        $bits = ($v << 12) | $reste;
        for ($i = 0; $i < 18; $i++) {
            $noir = (($bits >> $i) & 1) === 1;
            $a = $t - 11 + $i % 3;
            $b = intdiv($i, 3);
            $poser($a, $b, $noir);
            $poser($b, $a, $noir);
        }
    }
}

/** Bits de format (niveau M, masque) ; marque aussi les modules de fonction. */
function yaac_qr_format(array &$m, array &$f, int $masque): void
{
    $t = count($m);
    $data = (0 << 3) | $masque; // niveau M = 0
    $reste = $data;
    for ($i = 0; $i < 10; $i++) {
        $reste = ($reste << 1) ^ (($reste >> 9) * 0x537);
    }
    $bits = (($data << 10) | $reste) ^ 0x5412;
    $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
    $poser = static function (int $x, int $y, bool $noir) use (&$m, &$f): void {
        $m[$y][$x] = $noir;
        $f[$y][$x] = true;
    };
    for ($i = 0; $i <= 5; $i++) {
        $poser(8, $i, $bit($i));
    }
    $poser(8, 7, $bit(6));
    $poser(8, 8, $bit(7));
    $poser(7, 8, $bit(8));
    for ($i = 9; $i < 15; $i++) {
        $poser(14 - $i, 8, $bit($i));
    }
    for ($i = 0; $i < 8; $i++) {
        $poser($t - 1 - $i, 8, $bit($i));
    }
    for ($i = 8; $i < 15; $i++) {
        $poser(8, $t - 15 + $i, $bit($i));
    }
    $poser(8, $t - 8, true);
}

function yaac_qr_placer(array &$m, array $f, array $codewords): void
{
    $t = count($m);
    $total = count($codewords) * 8;
    $i = 0;
    for ($droite = $t - 1; $droite >= 1; $droite -= 2) {
        if ($droite === 6) {
            $droite = 5;
        }
        for ($vert = 0; $vert < $t; $vert++) {
            for ($j = 0; $j < 2; $j++) {
                $x = $droite - $j;
                $montant = (($droite + 1) & 2) === 0;
                $y = $montant ? $t - 1 - $vert : $vert;
                if (!$f[$y][$x] && $i < $total) {
                    $m[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $i++;
                }
            }
        }
    }
}

function yaac_qr_masquer(array &$m, array $f, int $masque): void
{
    $t = count($m);
    for ($y = 0; $y < $t; $y++) {
        for ($x = 0; $x < $t; $x++) {
            if ($f[$y][$x]) {
                continue;
            }
            switch ($masque) {
                case 0: $inv = ($x + $y) % 2 === 0; break;
                case 1: $inv = $y % 2 === 0; break;
                case 2: $inv = $x % 3 === 0; break;
                case 3: $inv = ($x + $y) % 3 === 0; break;
                case 4: $inv = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                case 5: $inv = $x * $y % 2 + $x * $y % 3 === 0; break;
                case 6: $inv = ($x * $y % 2 + $x * $y % 3) % 2 === 0; break;
                default: $inv = (($x + $y) % 2 + $x * $y % 3) % 2 === 0;
            }
            if ($inv) {
                $m[$y][$x] = !$m[$y][$x];
            }
        }
    }
}

/** Pénalité simplifiée : séries, blocs 2×2, équilibre noir/blanc. */
function yaac_qr_penalite(array $m): int
{
    $t = count($m);
    $note = 0;
    $noirs = 0;
    for ($a = 0; $a < $t; $a++) {
        foreach ([true, false] as $lignes) {
            $serie = 0;
            $prec = null;
            for ($b = 0; $b < $t; $b++) {
                $c = $lignes ? $m[$a][$b] : $m[$b][$a];
                if ($c === $prec) {
                    $serie++;
                    if ($serie === 5) {
                        $note += 3;
                    } elseif ($serie > 5) {
                        $note++;
                    }
                } else {
                    $serie = 1;
                    $prec = $c;
                }
            }
        }
    }
    for ($y = 0; $y < $t; $y++) {
        for ($x = 0; $x < $t; $x++) {
            if ($m[$y][$x]) {
                $noirs++;
            }
            if ($x + 1 < $t && $y + 1 < $t) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $note += 3;
                }
            }
        }
    }
    $total = $t * $t;
    $note += (int) (ceil(abs($noirs * 20 - $total * 10) / $total) - 1) * 10;
    return $note;
}
