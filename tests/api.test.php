<?php
require __DIR__ . '/_lib.php';
require __DIR__ . '/_mail.php';
require __DIR__ . '/_membre.php';
require __DIR__ . '/_wave.php';
require __DIR__ . '/_identite.php';

$ok = 0; $ko = 0;
function t(string $nom, bool $cond, string $detail = '') {
    global $ok, $ko;
    if ($cond) { $ok++; printf("  OK    %s\n", $nom); }
    else { $ko++; printf("  ECHEC %s %s\n", $nom, $detail); }
}

echo "== Signature des Pulses Chariow ==\n";
$secret = 'whsec_secret_de_test';
$corps  = '{"event":"successful.sale","sale":{"id":"sal_123"}}';
$bonne  = 'sha256=' . hash_hmac('sha256', $corps, $secret);

t('signature valide acceptee',            yaac_signature_valide($corps, $bonne, $secret));
t('corps altere refuse',                  !yaac_signature_valide($corps . ' ', $bonne, $secret));
t('mauvais secret refuse',                !yaac_signature_valide($corps, $bonne, 'whsec_autre'));
t('signature vide refusee',               !yaac_signature_valide($corps, '', $secret));
t('secret vide refuse',                   !yaac_signature_valide($corps, $bonne, ''));
t('signature tronquee refusee',           !yaac_signature_valide($corps, substr($bonne, 0, 40), $secret));
t('prefixe absent refuse',                !yaac_signature_valide($corps, hash_hmac('sha256', $corps, $secret), $secret));

echo "\n== Plusieurs Pulses (un secret par Pulse) ==\n";
$s2   = 'whsec_second_pulse';
$sig2 = 'sha256=' . hash_hmac('sha256', $corps, $s2);
t('secret unique en chaine',              yaac_signature_valide_multi($corps, $bonne, $secret));
t('premier secret du tableau',            yaac_signature_valide_multi($corps, $bonne, [$secret, $s2]));
t('second secret du tableau',             yaac_signature_valide_multi($corps, $sig2, [$secret, $s2]));
t('aucun secret ne correspond',           !yaac_signature_valide_multi($corps, $bonne, ['whsec_a', 'whsec_b']));
t('tableau vide refuse',                  !yaac_signature_valide_multi($corps, $bonne, []));
t('corps altere refuse malgre 2 secrets', !yaac_signature_valide_multi($corps . 'x', $bonne, [$secret, $s2]));
t('valeur non chaine ignoree',            yaac_signature_valide_multi($corps, $bonne, [null, 42, $secret]));

echo "\n== Jetons de verification ==\n";
$j1 = yaac_jeton_carte('YAAC-2026-019');
$j2 = yaac_jeton_carte('YAAC-2026-020');
t('jeton de 10 caracteres hexa',          (bool) preg_match('/^[0-9a-f]{10}$/', $j1), $j1);
t('deterministe',                         $j1 === yaac_jeton_carte('YAAC-2026-019'));
t('different par numero',                 $j1 !== $j2);
t('insensible a la casse et aux espaces', $j1 === yaac_jeton_carte('  yaac-2026-019 '));
t('jeton correct accepte',                yaac_jeton_valide('YAAC-2026-019', $j1));
t('jeton du voisin refuse',               !yaac_jeton_valide('YAAC-2026-019', $j2));
t('jeton vide refuse',                    !yaac_jeton_valide('YAAC-2026-019', ''));
t('jeton tronque refuse',                 !yaac_jeton_valide('YAAC-2026-019', substr($j1, 0, 9)));
t('un caractere modifie refuse',          !yaac_jeton_valide('YAAC-2026-019', ($j1[0] === 'a' ? 'b' : 'a') . substr($j1, 1)));

echo "\n== Liens envoyes au membre ==\n";
$m = [
  'numero' => 'YAAC-2026-019', 'prenom' => 'Aminata', 'nom' => 'BALDÉ',
  'email' => 'aminata@example.org', 'role' => 'Membre',
  'date_adhesion' => '2026-08-21', 'date_expiration' => '2031-08-21',
];
$cfg = yaac_config();
$badge  = yaac_lien_badge($m, $cfg);
$verify = yaac_lien_verify($m, $cfg);
t('lien badge porte numero et jeton',     $badge === 'https://yaac.network/badge/?id=YAAC-2026-019&c=' . $j1, $badge);
t('lien badge sans nom ni role',          !str_contains($badge, 'prenom') && !str_contains($badge, 'role'));
t('lien verify porte le jeton',           $verify === 'https://yaac.network/verify/?id=YAAC-2026-019&c=' . $j1, $verify);

echo "\n== Dates en francais ==\n";
t('21 aout 2026',                         yaac_date_fr('2026-08-21') === '21 août 2026', yaac_date_fr('2026-08-21'));
t('1er janvier',                          yaac_date_fr('2031-01-01') === '1 janvier 2031', yaac_date_fr('2031-01-01'));
t('date invalide renvoyee telle quelle',  yaac_date_fr('bidon') === 'bidon');

echo "\n== E-mail de carte ==\n";
$html  = yaac_corps_html($m, $cfg);
$texte = yaac_corps_texte($m, $cfg);
t('montant 6 000 FCFA present',           str_contains($html, '6 000 FCFA') && str_contains($texte, '6 000 FCFA'));
t('ancien tarif 5 000 absent',            !str_contains($html, '5 000') && !str_contains($html, '15 000'));
t('info@yaac.network absent',             !str_contains($html, 'info@yaac.network') && !str_contains($texte, 'info@yaac.network'));
t('communication@ present',               str_contains($html, 'communication@yaac.network'));
t('numero affiche',                       str_contains($html, 'YAAC-2026-019') && str_contains($texte, 'YAAC-2026-019'));
t('lien badge dans le HTML',              str_contains($html, 'badge/?id=YAAC-2026-019'));
t('lien verify dans le HTML',             str_contains($html, 'verify/?id=YAAC-2026-019'));
t('bloc WhatsApp present',                str_contains($html, 'chat.whatsapp.com') && str_contains($texte, 'chat.whatsapp.com'));
t('dates lisibles',                       str_contains($html, '21 août 2026') && str_contains($html, '21 août 2031'));
t('nom accentue non casse',               str_contains($html, 'Aminata'));
t('couleurs de la charte',                str_contains($html, '#006738') && str_contains($html, '#123524'));
t('verts hors charte absents',            !str_contains($html, '#1B5E30') && !str_contains($html, '#6AB04C'));
t('pas de PIN a conserver',               !str_contains($html, 'PIN'));

echo "\n== E-mail sans WhatsApp configure ==\n";
$sans = $cfg; $sans['liens']['whatsapp'] = '';
t('bloc WhatsApp omis',                   !str_contains(yaac_corps_html($m, $sans), 'chat.whatsapp.com'));

echo "\n== Encodage des en-tetes ==\n";
t('ASCII inchange',                       yaac_encoder_entete('Bienvenue') === 'Bienvenue');
t('accents encodes RFC 2047',             str_starts_with(yaac_encoder_entete('Adhésion'), '=?UTF-8?B?'));

echo "\n== Corps MIME ==\n";
$mime = yaac_corps_mime('<p>x</p>', 'x', 'FRONTIERE');
t('deux parties alternatives',            substr_count($mime, '--FRONTIERE') === 3);
t('partie texte declaree',                str_contains($mime, 'text/plain; charset=UTF-8'));
t('partie html declaree',                 str_contains($mime, 'text/html; charset=UTF-8'));

echo "\n== Paiements Wave / Orange Money ==\n";
t('numero payeur garde ses chiffres',     yaac_numero_propre('77 123 45 67') === '771234567');
t('indicatif accepte',                    yaac_numero_propre('+221 77 123 45 67') === '221771234567');
t('numero trop court refuse',             yaac_numero_propre('12345') === '');
t('numero trop long refuse',              yaac_numero_propre(str_repeat('1', 16)) === '');
$jt  = str_repeat('a', 32);
$sig = yaac_signature_validation($jt, 'wave');
t('signature validation acceptee',        yaac_signature_validation_ok($jt, 'wave', $sig));
t('autre mode refuse',                    !yaac_signature_validation_ok($jt, 'om', $sig));
t('autre jeton refuse',                   !yaac_signature_validation_ok(str_repeat('b', 32), 'wave', $sig));
t('signature vide refusee',               !yaac_signature_validation_ok($jt, 'wave', ''));
$lienV = yaac_lien_validation($jt, 'om', $cfg);
t('lien validation sur le site',          str_starts_with($lienV, 'https://yaac.network/api/valider.php?j=' . $jt . '&m=om&s='), $lienV);
t('montant par defaut 6000',              yaac_montant_adhesion($cfg) === 6000);

echo "\n== Webhooks Wave ==\n";
$ws = 'wave_sn_WHS_test';
$wc = '{"id":"AE_1","type":"checkout.session.completed"}';
$wt = 1762300000;
$wv = hash_hmac('sha256', $wt . $wc, $ws);
t('signature Wave valide',                yaac_signature_wave_valide($wc, "t=$wt,v1=$wv", $ws, $wt + 10));
t('rotation : second v1 accepte',         yaac_signature_wave_valide($wc, "t=$wt,v1=" . str_repeat('0', 64) . ",v1=$wv", $ws, $wt));
t('corps altere refuse',                  !yaac_signature_wave_valide($wc . ' ', "t=$wt,v1=$wv", $ws, $wt));
t('mauvais secret refuse',                !yaac_signature_wave_valide($wc, "t=$wt,v1=$wv", 'autre', $wt));
t('horodatage > 5 min refuse',            !yaac_signature_wave_valide($wc, "t=$wt,v1=$wv", $ws, $wt + 301));
t('horodatage absent refuse',             !yaac_signature_wave_valide($wc, "v1=$wv", $ws, $wt));
t('en-tete vide refuse',                  !yaac_signature_wave_valide($wc, '', $ws, $wt));
t('secret vide refuse',                   !yaac_signature_wave_valide($wc, "t=$wt,v1=$wv", '', $wt));
t('Wave inactif sans cles',               !yaac_wave_actif($cfg));
t('Wave actif avec les deux cles',        yaac_wave_actif(['wave' => ['api_key' => 'k', 'webhook_secret' => 's']]));
t('Wave inactif avec une seule cle',      !yaac_wave_actif(['wave' => ['api_key' => 'k', 'webhook_secret' => '']]));

echo "\n== Piece d'identite et photo ==\n";
/** PNG minimal (en-tete IHDR suffisant pour getimagesize). */
function png_factice(int $l, int $h): string {
    $ihdr = pack('NNCCCCC', $l, $h, 8, 2, 0, 0, 0);
    return "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr)) . str_repeat("\0", 64);
}
/** Simule une entree de $_FILES. */
function fichier_factice(string $contenu): array {
    $tmp = tempnam(sys_get_temp_dir(), 'yaac');
    file_put_contents($tmp, $contenu);
    return ['tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($contenu), 'name' => 'x'];
}
$cfgp = ['pieces' => ['taille_max_mo' => 1, 'dossier' => sys_get_temp_dir() . '/yaac-pieces-test']];
$code = static function (?array $f, string $role) use ($cfgp): string {
    try { return yaac_controler_piece($f, $role, $cfgp); } catch (InvalidArgumentException $e) { return 'err:' . $e->getMessage(); }
};
t('format JPEG reconnu',                  yaac_format_fichier("\xFF\xD8\xFF\xE0abc") === 'jpeg');
t('format PNG reconnu',                   yaac_format_fichier("\x89PNG\r\n\x1A\nxxxx") === 'png');
t('format WebP reconnu',                  yaac_format_fichier('RIFF1234WEBPVP8 ') === 'webp');
t('format PDF reconnu',                   yaac_format_fichier('%PDF-1.7 ') === 'pdf');
t('format inconnu refuse',                yaac_format_fichier('<?php echo 1;') === null);
t('photo PNG 400x500 acceptee',           $code(fichier_factice(png_factice(400, 500)), 'photo') === 'png');
t('photo trop petite refusee',            $code(fichier_factice(png_factice(120, 160)), 'photo') === 'err:image');
t('PDF accepte comme piece',              $code(fichier_factice('%PDF-1.4 contenu'), 'identite') === 'pdf');
t('PDF refuse comme photo',               $code(fichier_factice('%PDF-1.4 contenu'), 'photo') === 'err:format');
t('script deguise refuse',                $code(fichier_factice('<?php system($_GET[1]);'), 'identite') === 'err:format');
t('fichier trop lourd refuse',            $code(fichier_factice('%PDF-' . str_repeat('a', 1100000)), 'identite') === 'err:taille');
t('fichier absent = requis',              $code(null, 'photo') === 'err:requis');
t('envoi tronque par PHP = taille',       $code(['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => ''], 'photo') === 'err:taille');
$jp = str_repeat('a', 32);
$exp = time() + 3600;
t('lien de piece : signature valide',     yaac_signature_piece_ok($jp, 'photo', $exp, yaac_signature_piece($jp, 'photo', $exp)));
t('lien de piece : role echange refuse',  !yaac_signature_piece_ok($jp, 'identite', $exp, yaac_signature_piece($jp, 'photo', $exp)));
t('lien de piece : expiration allongee',  !yaac_signature_piece_ok($jp, 'photo', $exp + 86400, yaac_signature_piece($jp, 'photo', $exp)));
t('lien de piece : expire refuse',        !yaac_signature_piece_ok($jp, 'photo', $exp, yaac_signature_piece($jp, 'photo', $exp), $exp + 1));
$lien = yaac_lien_piece($jp, 'photo', yaac_config(), 30);
t('lien de piece : URL du site',          strpos($lien, '/api/piece.php?j=' . $jp . '&r=photo&e=') !== false);
$nomp = yaac_ranger_piece(fichier_factice('%PDF-1.4 test'), 'pdf', $jp, 'identite', $cfgp);
t('rangement : nom aleatoire controle',   (bool) preg_match('/^a{32}-identite-[0-9a-f]{12}\.pdf$/', $nomp));
t('rangement : dossier verrouille',       is_file($cfgp['pieces']['dossier'] . '/.htaccess'));
yaac_supprimer_pieces([$nomp, '../../config.php'], $cfgp);
t('suppression du fichier',               !is_file($cfgp['pieces']['dossier'] . '/' . $nomp));

echo "\n== Approbation du bureau (tous moyens de paiement) ==\n";
t('mode OM accepte',                      yaac_mode_validation_connu('om'));
t('mode Wave manuel accepte',             yaac_mode_validation_connu('wave'));
t('mode carte (Chariow) accepte',         yaac_mode_validation_connu('chariow'));
t('mode Wave en ligne accepte',           yaac_mode_validation_connu('wave_api'));
t('mode inconnu refuse',                  !yaac_mode_validation_connu('paypal'));
t('libelle carte',                        yaac_libelle_paiement('chariow') === 'Carte bancaire (Chariow)');
$lv = yaac_lien_validation($jp, 'chariow', yaac_config());
parse_str((string) parse_url($lv, PHP_URL_QUERY), $q);
t('lien d\'approbation carte signe',      yaac_signature_validation_ok($jp, 'chariow', (string) $q['s']));
t('signature carte refusee pour OM',      !yaac_signature_validation_ok($jp, 'om', (string) $q['s']));

echo "\n== Carte fabriquee par le site (05/12/2026) ==\n";
require_once __DIR__ . '/_carte.php';
$q1 = yaac_qr('A');
t('QR : version 1 = 21 modules',          count($q1) === 21 && count($q1[0]) === 21);
t('QR : motif de reperage en haut a gauche', $q1[0][0] && $q1[0][6] && !$q1[1][1] && $q1[3][3]);
$qv = yaac_qr('https://yaac.network/verify/?id=YAAC-2026-019&c=0123456789');
t('QR : URL de verification en version 4', count($qv) === 33);
t('QR : identique a chaque appel',        $qv === yaac_qr('https://yaac.network/verify/?id=YAAC-2026-019&c=0123456789'));
$trop = false;
try { yaac_qr(str_repeat('x', 500)); } catch (InvalidArgumentException $e) { $trop = true; }
t('QR : texte trop long refuse',          $trop);

$pdf = yaac_pdf_images(["\xFF\xD8\xFFfaux1", "\xFF\xD8\xFFfaux2"], 952, 1512, 53.98, 85.6);
t('PDF : en-tete et fin',                 str_starts_with($pdf, '%PDF-1.4') && str_ends_with($pdf, "%%EOF\n"));
t('PDF : deux pages au format carte',     str_contains($pdf, '/Count 2') && str_contains($pdf, '/MediaBox [0 0 153.01 242.65]'));
preg_match('/startxref\n(\d+)/', $pdf, $sx);
$xref_ok = substr($pdf, (int) $sx[1], 4) === 'xref';
preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $offs);
foreach ($offs[1] as $i => $o) {
    $xref_ok = $xref_ok && substr($pdf, (int) $o, strlen(($i + 1) . ' 0 obj')) === ($i + 1) . ' 0 obj';
}
t('PDF : table xref exacte',              $xref_ok && count($offs[1]) === 8);

$cartes_ok = true;
foreach (['../x', 'YAAC-2026-019/../a', ''] as $mauvais) {
    try { yaac_carte_chemins($mauvais, yaac_config()); $cartes_ok = false; } catch (InvalidArgumentException $e) {}
}
t('carte : numero hors format refuse',    $cartes_ok);

$cfg = yaac_config();
$mj = ['numero' => 'YAAC-2026-019', 'prenom' => 'Awa', 'nom' => 'Ndiaye', 'email' => 'awa@example.org',
       'role' => 'Membre', 'date_adhesion' => '2026-12-05', 'date_expiration' => '2031-12-05'];
$avec = yaac_corps_html($mj + ['carte_jointe' => true], $cfg);
$sans = yaac_corps_html($mj, $cfg);
t('e-mail : carte jointe annoncee',       str_contains($avec, 'jointe à ce message') && !str_contains($avec, '/badge/'));
t('e-mail : sans carte, lien /badge/',    str_contains($sans, '/badge/'));
t('e-mail : lien WhatsApp inchange',      ($cfg['liens']['whatsapp'] ?? '') === '' || (str_contains($avec, $cfg['liens']['whatsapp']) && str_contains($sans, $cfg['liens']['whatsapp'])));
t('e-mail texte : carte jointe annoncee', str_contains(yaac_corps_texte($mj + ['carte_jointe' => true], $cfg), 'jointe à ce message'));

$mime = yaac_corps_mime('<p>h</p>', 't', 'FRONT', [['nom' => 'YAAC-2026-019-carte YAAC.pdf', 'type' => 'application/pdf', 'contenu' => '%PDF-x']]);
t('MIME : alternative dans mixed',        str_contains($mime, 'multipart/alternative; boundary="FRONTalt"') && str_contains($mime, '--FRONTalt--'));
t('MIME : piece jointe nommee, nettoyee', str_contains($mime, 'filename="YAAC-2026-019-carte_YAAC.pdf"') && str_contains($mime, base64_encode('%PDF-x')));
t('MIME : fermeture du mixed',            str_ends_with(rtrim($mime), '--FRONT--'));
t('MIME : sans piece jointe inchange',    !str_contains(yaac_corps_mime('<p>h</p>', 't', 'F'), 'mixed') && str_contains(implode("\n", yaac_entetes_communs($cfg, 'F')), 'multipart/alternative'));
t('MIME : en-tete mixed si pieces',       str_contains(implode("\n", yaac_entetes_communs($cfg, 'F', true)), 'multipart/mixed'));

if (function_exists('imagettftext')) {
    $dossier = sys_get_temp_dir() . '/yaac-cartes-' . bin2hex(random_bytes(4));
    $cfg['pieces']['dossier'] = $dossier;
    $f = yaac_fabriquer_carte($mj, null, $cfg);
    $taille = getimagesize($f['png']);
    t('carte : PNG recto + verso',            $taille && $taille[0] === 2144 && $taille[1] === 1672);
    t('carte : PDF archive',                  str_starts_with((string) file_get_contents($f['pdf']), '%PDF-1.4'));
    t('carte : rangee dans cartes/',          dirname($f['png']) === $dossier . '/cartes');
} else {
    echo "  (GD absent : dessin de la carte non teste ici)\n";
}

printf("\n---- %d reussis, %d echecs ----\n", $ok, $ko);
exit($ko === 0 ? 0 : 1);
