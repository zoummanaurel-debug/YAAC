<?php
/**
 * YAAC — Formulaire d'adhésion : enregistrement puis ouverture du paiement.
 *
 *   POST /api/adhesion-init.php   (depuis /devenir-membre/)
 *
 * Enchaînement : le formulaire écrit une candidature, puis demande à Chariow
 * une session de paiement portant le jeton de cette candidature en
 * `custom_metadata`. Chariow renvoie ce jeton dans le Pulse `successful.sale`,
 * ce qui relie le paiement au formulaire avec certitude.
 *
 * Le checkout hébergé n'accepte aucun paramètre d'URL : c'est la seule façon
 * d'attacher des données à une vente, et donc de ne pas dépendre du visiteur
 * qui ressaisirait par hasard le même e-mail des deux côtés.
 *
 * Une candidature sans `membre_id` est un abandon avant paiement. C'est
 * exactement ce que l'ancien tunnel rendait invisible.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';
require __DIR__ . '/_mail.php';
require __DIR__ . '/_membre.php';
require __DIR__ . '/_wave.php';
require __DIR__ . '/_identite.php';

$config = yaac_config();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    yaac_json(405, ['erreur' => 'methode_non_autorisee']);
}

// Le formulaire est servi depuis le même domaine. Refuser une origine
// étrangère coûte une ligne et bloque la soumission automatisée la plus bête.
$origine = yaac_entete('Origin');
if ($origine !== '' && !in_array($origine, $config['cors_origines'], true)) {
    yaac_json(403, ['erreur' => 'origine_refusee']);
}

// Le formulaire envoie désormais du multipart/form-data, à cause de la pièce
// d'identité et de la photo. Le JSON reste lu pour ne casser aucun client.
if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0) {
    $entree = $_POST;
} else {
    $entree = json_decode(file_get_contents('php://input') ?: '', true);
}
if (!is_array($entree)) {
    yaac_json(400, ['erreur' => 'json_invalide']);
}

/** Champ texte nettoyé et borné. */
$texte = static function (string $cle, int $max) use ($entree): string {
    $v = $entree[$cle] ?? '';
    if (!is_scalar($v)) {
        return '';
    }
    // Neutralise les caractères de contrôle, sauf le saut de ligne des
    // champs libres : ils servent à injecter des en-têtes ailleurs.
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim((string) $v)) ?? '';
    return mb_substr($v, 0, $max);
};

// Piège à robots : un champ masqué en CSS, que seul un automate remplit.
// On répond 200 pour ne pas lui apprendre qu'il a été repéré.
if ($texte('site_web', 200) !== '') {
    yaac_log('candidature_piege', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '?']);
    yaac_json(200, ['statut' => 'ok']);
}

$prenom    = $texte('prenom', 120);
$nom       = $texte('nom', 120);
$email     = mb_strtolower($texte('email', 190));
$telephone = preg_replace('/\D+/', '', $texte('telephone', 40)) ?? '';
$tel_pays  = strtoupper($texte('tel_pays', 2));

$erreurs = [];
if ($prenom === '')                                   $erreurs['prenom']    = 'requis';
if ($nom === '')                                      $erreurs['nom']       = 'requis';
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $erreurs['email'] = 'invalide';
if (strlen($telephone) < 6)                           $erreurs['telephone'] = 'invalide';
if (!preg_match('/^[A-Z]{2}$/', $tel_pays))           $erreurs['tel_pays']  = 'requis';
if (empty($entree['statuts']))                        $erreurs['statuts']   = 'requis';

$naissance = $texte('date_naissance', 10);
if ($naissance !== '') {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $naissance);
    if ($d === false || $d->format('Y-m-d') !== $naissance) {
        $erreurs['date_naissance'] = 'invalide';
    } elseif ($d > new DateTimeImmutable('-13 years')) {
        // Garde-fou : une adhésion payante engage juridiquement.
        $erreurs['date_naissance'] = 'trop_jeune';
    }
}

// Motivation : obligatoire depuis décembre 2026. L'association s'ouvre à des
// personnes hors du réseau personnel des fondateurs ; le bureau doit pouvoir
// juger d'une demande avant de remettre une carte au nom de YAAC.
$motivation = $texte('motivation', 2000);
if ($motivation === '') {
    $erreurs['motivation'] = 'requis';
} elseif (mb_strlen($motivation) < 30) {
    $erreurs['motivation'] = 'trop_court';
}

// Identité : type de pièce, pièce, photo et consentement.
$piece_type = $texte('piece_type', 20);
if (!isset(YAAC_PIECES_TYPES[$piece_type])) {
    $erreurs['piece_type'] = 'requis';
}
// Date d'expiration de la pièce : obligatoire, la pièce doit être en cours de
// validité. Elle fixe la durée de conservation (voir _purger_pieces.php).
$piece_expire = $texte('piece_expire_le', 10);
if ($piece_expire === '') {
    $erreurs['piece_expire_le'] = 'requis';
} else {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $piece_expire);
    if ($d === false || $d->format('Y-m-d') !== $piece_expire || $d > new DateTimeImmutable('+30 years')) {
        $erreurs['piece_expire_le'] = 'invalide';
    } elseif ($d < new DateTimeImmutable('today')) {
        $erreurs['piece_expire_le'] = 'expiree';
    }
}
if (empty($entree['consentement_identite'])) {
    $erreurs['consentement_identite'] = 'requis';
}
$formats = [];
foreach (['identite' => 'piece_identite', 'photo' => 'photo'] as $role => $champ) {
    try {
        $formats[$role] = yaac_controler_piece($_FILES[$champ] ?? null, $role, $config);
    } catch (InvalidArgumentException $e) {
        $erreurs[$champ] = $e->getMessage();
    }
}

if ($erreurs) {
    yaac_json(422, ['erreur' => 'validation', 'champs' => $erreurs]);
}

$pdo = yaac_db();

// Déjà membre ? Inutile de le faire payer une deuxième fois.
$deja = $pdo->prepare('SELECT numero FROM membre WHERE email = ? LIMIT 1');
$deja->execute([$email]);
if (($numero = $deja->fetchColumn()) !== false) {
    yaac_json(409, ['erreur' => 'deja_membre', 'numero' => $numero]);
}

// Déjà payé, en attente de l'approbation du bureau : un second formulaire
// mènerait à un second paiement, non remboursable.
$attente = $pdo->prepare('SELECT 1 FROM candidature WHERE email = ? AND paye_le IS NOT NULL AND membre_id IS NULL LIMIT 1');
$attente->execute([$email]);
if ($attente->fetchColumn() !== false) {
    yaac_json(409, ['erreur' => 'en_attente_approbation']);
}

// Garde-fou de débit : au-delà de 5 candidatures par heure et par adresse IP,
// on arrête. Sans ça, le formulaire devient un robinet à appels facturés vers
// l'API Chariow.
$ip_binaire = @inet_pton((string) ($_SERVER['REMOTE_ADDR'] ?? '')) ?: null;
if ($ip_binaire !== null) {
    $debit = $pdo->prepare(
        'SELECT COUNT(*) FROM candidature WHERE ip = ? AND cree_le > (NOW() - INTERVAL 1 HOUR)'
    );
    $debit->execute([$ip_binaire]);
    if ((int) $debit->fetchColumn() >= 5) {
        yaac_json(429, ['erreur' => 'trop_de_tentatives']);
    }
}

$jeton = bin2hex(random_bytes(16));

// Les fichiers sont rangés AVANT l'insertion pour que la candidature ne
// pointe jamais vers un fichier absent ; ils sont supprimés si l'insertion échoue.
$fichiers = [];
try {
    foreach (['identite' => 'piece_identite', 'photo' => 'photo'] as $role => $champ) {
        $fichiers[$role] = yaac_ranger_piece($_FILES[$champ], $formats[$role], $jeton, $role, $config);
    }

    $pdo->prepare(
        'INSERT INTO candidature
           (jeton, prenom, nom, email, telephone, tel_pays, date_naissance,
            pays_origine, pays_residence, motivation, benevolat, source,
            piece_type, piece_expire_le, piece_fichier, photo_fichier, photo_controle, consentement_identite,
            statuts_acceptes, ip)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?)'
    )->execute([
        $jeton, $prenom, $nom, $email, $telephone, $tel_pays,
        $naissance !== '' ? $naissance : null,
        $texte('pays_origine', 80)   ?: null,
        $texte('pays_residence', 80) ?: null,
        $motivation,
        $texte('benevolat', 255)     ?: null,
        $texte('source', 120)        ?: null,
        $piece_type, $piece_expire, $fichiers['identite'], $fichiers['photo'],
        // Résultat du contrôle de visage fait dans le navigateur : indicatif
        // (contournable), affiché au bureau qui vérifie de toute façon.
        ($entree['photo_controle'] ?? '') === 'ok' ? 'ok' : 'indispo',
        $ip_binaire,
    ]);
} catch (Throwable $e) {
    yaac_supprimer_pieces(array_values($fichiers), $config);
    yaac_log('candidature_echec', ['email' => $email, 'message' => $e->getMessage()]);
    yaac_json(500, ['erreur' => 'enregistrement_impossible']);
}

// Le bureau est prévenu de chaque nouvelle demande, avec la motivation et des
// liens signés (30 jours) vers la photo et la pièce. Un échec d'envoi ne doit
// pas bloquer le candidat : il est seulement journalisé.
try {
    $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $lien_photo = yaac_lien_piece($jeton, 'photo', $config);
    $lien_piece = yaac_lien_piece($jeton, 'identite', $config);
    $paiement_lib = ['wave' => 'Wave', 'om' => 'Orange Money', 'chariow' => 'Carte bancaire (Chariow)'][$texte('paiement', 10)] ?? '—';
    $lignes = [
        'Nom'                => "$prenom $nom",
        'E-mail'             => $email,
        'Téléphone'          => "$tel_pays $telephone",
        "Pays d'origine"     => $texte('pays_origine', 80) ?: '—',
        'Pays de résidence'  => $texte('pays_residence', 80) ?: '—',
        'Pièce fournie'      => YAAC_PIECES_TYPES[$piece_type] . ', valable jusqu\'au '
                                . DateTimeImmutable::createFromFormat('!Y-m-d', $piece_expire)->format('d/m/Y'),
        'Paiement choisi'    => $paiement_lib . ' (en attente)',
    ];
    $html = '<p>Nouvelle demande d\'adhésion sur yaac.network.</p><table cellpadding="4">';
    foreach ($lignes as $k => $v) {
        $html .= '<tr><td style="color:#555">' . $h($k) . '</td><td><strong>' . $h($v) . '</strong></td></tr>';
    }
    $html .= '</table><p><strong>Motivation</strong><br>' . nl2br($h($motivation)) . '</p>'
        . '<p><a href="' . $h($lien_photo) . '">Voir la photo</a> · <a href="' . $h($lien_piece) . '">Voir la pièce d\'identité</a>'
        . '<br><small>Liens personnels, valables 30 jours. Ne les transférez pas.</small></p>';
    $texte_mail = "Nouvelle demande d'adhésion sur yaac.network.\n\n";
    foreach ($lignes as $k => $v) {
        $texte_mail .= "$k : $v\n";
    }
    $texte_mail .= "\nMotivation :\n$motivation\n\nPhoto : $lien_photo\nPièce d'identité : $lien_piece\n"
        . "(liens personnels, valables 30 jours)\n";
    yaac_envoyer((string) ($config['paiement']['notifier'] ?? $config['mail']['reply_to']),
        "Nouvelle demande d'adhésion : $prenom $nom", $html, $texte_mail, $config);
} catch (Throwable $e) {
    yaac_log('candidature_notification_echec', ['email' => $email, 'message' => $e->getMessage()]);
}

// ---------------------------------------------------------------------
// Wave et Orange Money : pas de session à créer
//
// Le visiteur paie par lien permanent (Wave) ou par transfert (OM), puis
// déclare sa référence à /api/paiement-declare.php avec ce jeton. La page
// affiche elle-même les instructions : elles sont publiques et vivent dans
// src/data/paiement.ts. Voir _membre.php pour la suite.
// ---------------------------------------------------------------------
$mode_paiement = $texte('paiement', 10);

// Wave avec l'API configurée : chaîne automatique, comme Chariow. Le
// visiteur part sur Wave, le webhook crée le membre et envoie la carte.
// Sans clés dans config.php, on retombe sur la validation d'un clic.
if ($mode_paiement === 'wave' && yaac_wave_actif($config)) {
    try {
        $url = yaac_wave_session($jeton, $texte('lang', 2), $config);
    } catch (RuntimeException $e) {
        yaac_json(502, ['erreur' => 'paiement_indisponible']);
    }
    yaac_log('wave_session_creee', ['email' => $email, 'jeton' => $jeton]);
    yaac_json(200, ['statut' => 'ok', 'checkout_url' => $url]);
}

if ($mode_paiement === 'wave' || $mode_paiement === 'om') {
    yaac_log('paiement_manuel_choisi', ['email' => $email, 'mode' => $mode_paiement, 'jeton' => $jeton]);
    yaac_json(200, ['statut' => 'ok', 'paiement' => $mode_paiement, 'jeton' => $jeton]);
}

// ---------------------------------------------------------------------
// Session de paiement Chariow
// ---------------------------------------------------------------------
// Code de réduction : la page de paiement hébergée n'offre aucun champ pour
// le saisir, il doit donc voyager depuis notre formulaire. Sans ça, un membre
// fondateur dispensé n'a aucun moyen de faire valoir sa dispense.
// Page de retour, dans la langue où le visiteur est parti. Sert deux fois :
// comme `redirect_url` après paiement, et comme destination directe quand la
// vente est gratuite et n'ouvre aucune page de paiement.
$confirmation = $config['liens']['site']
    . ($texte('lang', 2) === 'en' ? '/en/membership-confirmed/' : '/fr/adhesion-confirmee/');

// ---------------------------------------------------------------------
// Deux façons d'envoyer le visiteur payer.
//
// `liens.checkout` renseigné : on redirige vers la page produit hébergée par
// Chariow, qui affiche son propre formulaire. C'est le mode retenu le
// 24/08/2026, la session créée par l'API ne s'affichant pas correctement.
//
// Ce que ce mode coûte, et qu'il faut assumer :
//   — pas de `custom_metadata`, donc pas de jeton : le rapprochement entre la
//     candidature et la vente retombe sur l'ADRESSE E-MAIL. Si la personne en
//     saisit une autre chez Chariow, sa candidature reste orpheline ;
//   — pas de `redirect_url` : elle ne revient pas sur /adhesion-confirmee/ ;
//   — pas de `discount_code` : le formulaire de Chariow doit le proposer.
//
// La candidature est écrite avant la redirection dans les deux cas : c'est
// elle qui garde les champs que Chariow ne demande pas (motivation, pays,
// bénévolat) et qui rend un abandon mesurable.
// ---------------------------------------------------------------------
$checkout_direct = trim((string) ($config['liens']['checkout'] ?? ''));

if ($checkout_direct !== '') {
    yaac_log('checkout_direct', ['email' => $email, 'jeton' => $jeton]);
    yaac_json(200, ['statut' => 'ok', 'checkout_url' => $checkout_direct]);
}

$charge = [
    'product_id' => $config['chariow']['product_id'],
    'email'      => $email,
    'first_name' => mb_substr($prenom, 0, 50),
    'last_name'  => mb_substr($nom, 0, 50),
    'phone'      => ['number' => $telephone, 'country_code' => $tel_pays],
    // Le jeton est la clé de rapprochement. 255 caractères max par valeur,
    // 10 clés max : on n'en utilise qu'une.
    'custom_metadata' => ['candidature' => $jeton],
    // Le visiteur revient dans la langue où il est parti.
    'redirect_url'    => $confirmation,
    'customer_ip'     => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
];

$corps = json_encode($charge, JSON_UNESCAPED_UNICODE);

$ch = curl_init('https://api.chariow.com/v1/checkout');
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $corps,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $config['chariow']['api_key'],
        'Content-Type: application/json',
        'Accept: application/json',
    ],
]);
$reponse = curl_exec($ch);
$http    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err     = curl_error($ch);
curl_close($ch);

if ($reponse === false || $http < 200 || $http >= 300) {
    // La candidature reste en base : la personne n'est pas perdue, et l'appel
    // peut être rejoué. On ne renvoie pas le détail de Chariow au visiteur.
    yaac_log('checkout_echec', ['http' => $http, 'curl' => $err, 'reponse' => (string) $reponse]);

    yaac_json(502, ['erreur' => 'paiement_indisponible']);
}

$data = json_decode((string) $reponse, true)['data'] ?? [];
$url  = $data['payment']['checkout_url'] ?? null;

// `already_purchased` : Chariow connaît déjà cet e-mail sur ce produit, et ne
// renvoie donc pas d'URL. Le membre n'existe pourtant pas chez nous — soit le
// Pulse s'est perdu, soit il a payé avant la mise en service. À traiter à la
// main plutôt qu'à faire payer deux fois.
if (($data['step'] ?? '') === 'already_purchased') {
    yaac_log('checkout_deja_achete', ['email' => $email, 'jeton' => $jeton]);
    yaac_json(409, ['erreur' => 'deja_paye']);
}

// `completed` : la vente est finalisée sur-le-champ, sans page de paiement.
// C'est le cas d'un code de réduction à 100 % — celui des membres fondateurs
// dispensés. Il n'y a donc AUCUN `checkout_url`, et le traiter comme une
// panne afficherait « service indisponible » sur une vente réussie.
//
// Le Pulse `successful.sale` part quand même : le membre sera créé et son
// e-mail envoyé, exactement comme pour une vente payante.
if (($data['step'] ?? '') === 'completed') {
    yaac_log('checkout_gratuit', ['email' => $email, 'jeton' => $jeton]);
    yaac_json(200, ['statut' => 'ok', 'redirection' => $confirmation]);
}

if (!is_string($url) || $url === '') {
    yaac_log('checkout_sans_url', ['reponse' => (string) $reponse]);
    yaac_json(502, ['erreur' => 'paiement_indisponible']);
}

yaac_json(200, ['statut' => 'ok', 'checkout_url' => $url]);
