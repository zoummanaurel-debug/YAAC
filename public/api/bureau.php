<?php
/**
 * YAAC — Tableau de bord du bureau.
 *
 *   https://yaac.network/api/bureau.php
 *
 * Une seule page pour suivre les adhésions, sans ouvrir les e-mails un par un :
 *   — Paiements à vérifier : « J'ai payé » Wave / Orange Money à contrôler ;
 *   — À approuver         : payé, identité à vérifier, puis carte envoyée d'un clic ;
 *   — Membres             : cartes envoyées, renvoi, téléchargement, photo ;
 *   — Inscriptions en cours : formulaires remplis, pas encore payés ;
 *   — Journal             : qui a fait quoi.
 *
 * Connexion : l'adresse e-mail doit figurer dans `bureau.emails` (config.php).
 * Un code à 6 chiffres, valable 10 minutes, est envoyé à cette adresse. Pas de
 * mot de passe à gérer ; chaque action est signée de l'adresse connectée.
 *
 * Les liens signés envoyés par e-mail (valider.php) restent valables : c'est
 * la solution de secours si le tableau de bord est indisponible.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';
require __DIR__ . '/_mail.php';
require __DIR__ . '/_membre.php';
require __DIR__ . '/_identite.php';
require __DIR__ . '/_carte.php';

$config = yaac_config();
$pdo = yaac_db();

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$moi = basename(__FILE__);

/* ------------------------------------------------------------------------
   Session
   ------------------------------------------------------------------------ */

$https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
session_name('YAACBUREAU');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => dirname($_SERVER['SCRIPT_NAME'] ?? '/api/bureau.php') ?: '/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$heures = max(1, (int) ($config['bureau']['session_heures'] ?? 12));
$emails_bureau = array_map('strtolower', array_map('trim', (array) ($config['bureau']['emails'] ?? [])));

$connecte = null;
if (isset($_SESSION['bureau'], $_SESSION['depuis'], $_SESSION['vu'])) {
    $expire = time() - $_SESSION['depuis'] > $heures * 3600 || time() - $_SESSION['vu'] > 2 * 3600;
    // Une adresse retirée de config.php perd l'accès immédiatement.
    if ($expire || !in_array($_SESSION['bureau'], $emails_bureau, true)) {
        $_SESSION = [];
        session_regenerate_id(true);
    } else {
        $_SESSION['vu'] = time();
        $connecte = (string) $_SESSION['bureau'];
    }
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = (string) $_SESSION['csrf'];
$jeton_form = '<input type="hidden" name="csrf" value="' . $h($csrf) . '">';

$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? '');
if ($methode === 'POST' && !hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
    http_response_code(400);
    $_SESSION['flash'] = ['ko', 'La page avait expiré. Recommencez l\'opération.'];
    header('Location: ' . $moi);
    exit;
}

$ip = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: null;

/** Message affiché une fois après une redirection. */
$flash = static function (string $type, string $texte): void {
    $_SESSION['flash'] = [$type, $texte];
};
$rediriger = static function (string $vue = '') use ($moi): void {
    header('Location: ' . $moi . ($vue !== '' ? '?vue=' . rawurlencode($vue) : ''), true, 303);
    exit;
};
$journal = static function (string $action, ?string $cible, ?string $detail = null) use ($pdo, &$connecte): void {
    $pdo->prepare('INSERT INTO bureau_journal (email, action, cible, detail) VALUES (?, ?, ?, ?)')
        ->execute([(string) $connecte, $action, $cible, $detail !== null ? mb_substr($detail, 0, 255) : null]);
    yaac_log('bureau_' . $action, ['par' => $connecte, 'cible' => $cible]);
};

/* ------------------------------------------------------------------------
   Gabarit
   ------------------------------------------------------------------------ */

$page = static function (string $titre, string $corps, ?string $vue = null) use ($h, &$connecte, $moi, $jeton_form): void {
    $onglets = [
        'apercu'    => 'Vue d\'ensemble',
        'paiements' => 'Paiements à vérifier',
        'approuver' => 'À approuver',
        'membres'   => 'Membres',
        'encours'   => 'Inscriptions en cours',
        'journal'   => 'Journal',
    ];
    $nav = '';
    if ($connecte !== null) {
        foreach ($onglets as $k => $libelle) {
            $nav .= '<a href="' . $moi . '?vue=' . $k . '"' . ($vue === $k ? ' aria-current="page"' : '') . '>' . $h($libelle) . '</a>';
        }
        $nav = '<nav aria-label="Rubriques">' . $nav . '</nav>'
            . '<form method="post" class="sortie">' . $jeton_form . '<input type="hidden" name="action" value="deconnexion">'
            . '<span>' . $h($connecte) . '</span><button class="lien">Se déconnecter</button></form>';
    }
    $message = '';
    if (!empty($_SESSION['flash'])) {
        [$type, $texte] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        $message = '<p class="flash ' . $h($type) . '" role="status">' . $h($texte) . '</p>';
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $h($titre) . ' — Bureau YAAC</title><style>'
        . ':root{--vert:#006738;--foret:#123524;--feuille:#87BD43;--pale:#f1f6ec;--gris:#5d6b63;--trait:#dfe5dc;--rouge:#8f2b23}'
        . '*{box-sizing:border-box}body{margin:0;font:15px/1.5 Roboto,"Segoe UI",system-ui,sans-serif;color:var(--foret);background:#f6f8f5}'
        . 'header{background:var(--foret);color:#fff;padding:12px 20px;display:flex;flex-wrap:wrap;gap:8px 20px;align-items:center}'
        . 'header strong{font-size:1.05rem;margin-right:auto}'
        . 'nav{display:flex;flex-wrap:wrap;gap:4px;width:100%;order:3}'
        . 'nav a{color:#c2dd9e;text-decoration:none;padding:6px 12px;border-radius:999px}'
        . 'nav a[aria-current]{background:var(--feuille);color:var(--foret);font-weight:700}nav a:hover{color:#fff}'
        . '.sortie{display:flex;gap:10px;align-items:center;font-size:.85rem;color:#c2dd9e}'
        . 'main{max-width:1180px;margin:0 auto;padding:20px 16px 60px}h1{font-size:1.35rem;margin:6px 0 16px}'
        . 'h2{font-size:1.05rem;margin:0 0 6px}.note{color:var(--gris);font-size:.9rem}'
        . '.flash{padding:10px 14px;border-radius:8px;margin:0 0 16px}.flash.ok{background:#e3f1d3}.flash.ko{background:#f8e1de;color:var(--rouge)}'
        . '.tuiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}'
        . '.tuile{display:block;background:#fff;border:1px solid var(--trait);border-radius:12px;padding:16px;text-decoration:none;color:inherit}'
        . '.tuile b{display:block;font-size:2rem;color:var(--vert);line-height:1.1}.tuile.alerte b{color:#b45f00}'
        . '.fiche{background:#fff;border:1px solid var(--trait);border-radius:12px;padding:16px;margin:0 0 14px;display:grid;gap:14px;grid-template-columns:170px 1fr}'
        . '@media(max-width:640px){.fiche{grid-template-columns:1fr}}'
        . '.photo{width:160px;height:200px;object-fit:cover;border-radius:8px;background:var(--pale);display:grid;place-items:center;color:var(--gris);font-size:.85rem;text-align:center}'
        . 'dl{display:grid;grid-template-columns:max-content 1fr;gap:3px 14px;margin:8px 0}dt{color:var(--gris)}dd{margin:0;overflow-wrap:anywhere}'
        . '.actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.actions form{display:flex;gap:6px;flex-wrap:wrap;align-items:center}'
        . 'button,.bouton{font:inherit;font-weight:600;border-radius:999px;padding:8px 16px;cursor:pointer;border:2px solid var(--vert);background:var(--vert);color:#fff;text-decoration:none;display:inline-block}'
        . 'button.second,.bouton.second{background:#fff;color:var(--vert)}button.danger{background:#fff;color:var(--rouge);border-color:var(--rouge)}'
        . 'button.lien{background:none;border:0;color:#fff;text-decoration:underline;padding:0;font-weight:400}'
        . 'input[type=text],input[type=email],input[type=search],select{font:inherit;padding:8px 10px;border:1px solid #9ba5a0;border-radius:8px;min-width:0}'
        . 'table{width:100%;border-collapse:collapse;background:#fff;border:1px solid var(--trait);border-radius:12px;overflow:hidden}'
        . 'th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--trait);vertical-align:top;font-size:.92rem}th{background:var(--pale);font-weight:600}'
        . '.tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:.8rem;background:var(--pale)}.tag.ok{background:#e3f1d3}.tag.ko{background:#f8e1de;color:var(--rouge)}.tag.att{background:#fdf0d5}'
        . '.defile{overflow-x:auto}.vide{background:#fff;border:1px dashed var(--trait);border-radius:12px;padding:24px;text-align:center;color:var(--gris)}'
        . '.connexion{max-width:420px;margin:40px auto;background:#fff;border:1px solid var(--trait);border-radius:12px;padding:24px}'
        . '.connexion input{width:100%;margin:6px 0 14px}.connexion button{width:100%}'
        . '</style></head><body><header><strong>YAAC · Bureau</strong>' . $nav . '</header><main>'
        . $message . '<h1>' . $h($titre) . '</h1>' . $corps . '</main></body></html>';
    exit;
};

/* ------------------------------------------------------------------------
   Connexion par code à usage unique
   ------------------------------------------------------------------------ */

$hash_code = static fn (string $email, string $code): string
    => hash_hmac('sha256', 'bureau|' . $email . '|' . $code, (string) $config['verification_secret']);

if ($connecte === null) {
    if ($action === 'code_demande') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $_SESSION['email_connexion'] = $email;
        if (in_array($email, $emails_bureau, true)) {
            $par_email = $pdo->prepare('SELECT COUNT(*) FROM bureau_code WHERE email = ? AND cree_le > (NOW() - INTERVAL 1 HOUR)');
            $par_email->execute([$email]);
            $par_ip = $pdo->prepare('SELECT COUNT(*) FROM bureau_code WHERE ip = ? AND cree_le > (NOW() - INTERVAL 1 HOUR)');
            $par_ip->execute([$ip]);
            if ((int) $par_email->fetchColumn() < 5 && (int) $par_ip->fetchColumn() < 20) {
                $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $pdo->prepare('INSERT INTO bureau_code (email, code_hash, ip, expire_le) VALUES (?, ?, ?, NOW() + INTERVAL 10 MINUTE)')
                    ->execute([$email, $hash_code($email, $code), $ip]);
                try {
                    yaac_envoyer($email, 'Code de connexion au tableau de bord YAAC : ' . $code,
                        '<p style="font-family:Arial,sans-serif;font-size:15px">Votre code de connexion au tableau de bord du bureau :</p>'
                        . '<p style="font-family:Arial,sans-serif;font-size:28px;font-weight:bold;letter-spacing:4px;color:#006738">' . $code . '</p>'
                        . '<p style="font-family:Arial,sans-serif;font-size:13px;color:#555">Valable 10 minutes. Si vous n\'avez rien demandé, ignorez ce message.</p>',
                        "Votre code de connexion au tableau de bord du bureau YAAC : $code\nValable 10 minutes.\n", $config);
                } catch (Throwable $e) {
                    yaac_log('bureau_code_mail_echec', ['email' => $email, 'message' => $e->getMessage()]);
                }
            } else {
                yaac_log('bureau_code_limite', ['email' => $email]);
            }
        } else {
            yaac_log('bureau_code_adresse_inconnue', ['email' => $email]);
        }
        // Même réponse dans tous les cas : la page ne révèle pas qui est au bureau.
        $flash('ok', 'Si cette adresse fait partie du bureau, un code vient d\'y être envoyé.');
        $rediriger('code');
    }

    if ($action === 'code_verif') {
        $email = (string) ($_SESSION['email_connexion'] ?? '');
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')) ?? '';
        $req = $pdo->prepare('SELECT id, code_hash FROM bureau_code
                               WHERE email = ? AND expire_le > NOW() AND essais < 5 ORDER BY id DESC LIMIT 1');
        $req->execute([$email]);
        $ligne = $req->fetch();
        if ($ligne && in_array($email, $emails_bureau, true) && hash_equals($ligne['code_hash'], $hash_code($email, $code))) {
            $pdo->prepare('DELETE FROM bureau_code WHERE email = ?')->execute([$email]);
            session_regenerate_id(true);
            $_SESSION = ['bureau' => $email, 'depuis' => time(), 'vu' => time(), 'csrf' => bin2hex(random_bytes(16))];
            $connecte = $email;
            $journal('connexion', null);
            $rediriger();
        }
        if ($ligne) {
            $pdo->prepare('UPDATE bureau_code SET essais = essais + 1 WHERE id = ?')->execute([$ligne['id']]);
        }
        $flash('ko', 'Code incorrect ou expiré.');
        $rediriger('code');
    }

    if (($_GET['vue'] ?? '') === 'code' && !empty($_SESSION['email_connexion'])) {
        $page('Connexion', '<form method="post" class="connexion">' . $jeton_form
            . '<input type="hidden" name="action" value="code_verif">'
            . '<label for="code">Code reçu à <strong>' . $h($_SESSION['email_connexion']) . '</strong></label>'
            . '<input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus>'
            . '<button>Se connecter</button>'
            . '<p class="note"><a href="' . $moi . '">Changer d\'adresse ou redemander un code</a></p></form>');
    }

    $page('Connexion', '<form method="post" class="connexion">' . $jeton_form
        . '<input type="hidden" name="action" value="code_demande">'
        . '<label for="email">Adresse e-mail du bureau</label>'
        . '<input id="email" name="email" type="email" autocomplete="email" required autofocus>'
        . '<button>Recevoir un code</button>'
        . '<p class="note">Un code à 6 chiffres, valable 10 minutes, est envoyé à l\'adresse si elle fait partie du bureau.</p></form>');
}

/* ------------------------------------------------------------------------
   Connecté : fichiers (photo, pièce, carte)
   ------------------------------------------------------------------------ */

$envoyer_fichier = static function (string $chemin, string $nom_telechargement = '', bool $joindre = false): void {
    if (!is_file($chemin)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];
    $ext = strtolower(pathinfo($chemin, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($chemin));
    header('Content-Disposition: ' . ($joindre ? 'attachment' : 'inline')
        . ($nom_telechargement !== '' ? '; filename="' . $nom_telechargement . '"' : ''));
    header_remove('Content-Security-Policy');
    readfile($chemin);
    exit;
};

if (isset($_GET['fichier'])) {
    $dossier = yaac_dossier_pieces($config);
    $quoi = (string) $_GET['fichier'];
    if ($quoi === 'photo' || $quoi === 'piece') {
        $req = $pdo->prepare('SELECT photo_fichier, piece_fichier FROM candidature WHERE id = ?');
        $req->execute([(int) ($_GET['id'] ?? 0)]);
        $c = $req->fetch();
        $nom = $c ? ($quoi === 'photo' ? $c['photo_fichier'] : $c['piece_fichier']) : null;
        if ($quoi === 'piece' && $nom) {
            $journal('piece_consultee', 'candidature:' . (int) $_GET['id']);
        }
        $envoyer_fichier($nom ? $dossier . '/' . basename((string) $nom) : '');
    }
    if ($quoi === 'photo_membre') {
        $req = $pdo->prepare('SELECT photo_fichier FROM membre WHERE numero = ?');
        $req->execute([(string) ($_GET['numero'] ?? '')]);
        $nom = $req->fetchColumn();
        $envoyer_fichier($nom ? $dossier . '/' . basename((string) $nom) : '');
    }
    if ($quoi === 'carte') {
        $numero = (string) ($_GET['numero'] ?? '');
        $format = ($_GET['format'] ?? 'pdf') === 'png' ? 'png' : 'pdf';
        try {
            $chemins = yaac_carte_chemins($numero, $config);
        } catch (InvalidArgumentException $e) {
            http_response_code(404);
            exit('Numéro invalide.');
        }
        $envoyer_fichier($chemins[$format], $numero . '-carte-YAAC.' . $format, true);
    }
    http_response_code(404);
    exit;
}

/* ------------------------------------------------------------------------
   Connecté : actions
   ------------------------------------------------------------------------ */

$candidature = static function (int $id) use ($pdo): ?array {
    $req = $pdo->prepare('SELECT * FROM candidature WHERE id = ?');
    $req->execute([$id]);
    return $req->fetch() ?: null;
};
$membre_par_numero = static function (string $numero) use ($pdo): ?array {
    $req = $pdo->prepare('SELECT * FROM membre WHERE numero = ?');
    $req->execute([$numero]);
    return $req->fetch() ?: null;
};

if ($methode === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);

    switch ($action) {
        case 'deconnexion':
            $journal('deconnexion', null);
            $_SESSION = [];
            session_regenerate_id(true);
            $rediriger();

        case 'paiement_recu':
            $c = $candidature($id);
            if (!$c || $c['membre_id'] !== null || !empty($c['paye_le']) || empty($c['declare_le'])) {
                $flash('ko', 'Cette déclaration a déjà été traitée.');
                $rediriger('paiements');
            }
            $pdo->prepare('UPDATE candidature SET paye_le = NOW(), paiement_mode = declare_mode,
                                  paiement_ref = CONCAT(\'declare:\', id, \':\', declare_payeur), paiement_montant = ?, paiement_devise = \'XOF\'
                            WHERE id = ? AND paye_le IS NULL')
                ->execute([yaac_montant_adhesion($config) * 100, $id]);
            $journal('paiement_recu', 'candidature:' . $id, $c['declare_mode'] . ' ' . $c['declare_payeur']);
            $flash('ok', 'Paiement de ' . $c['prenom'] . ' ' . $c['nom'] . ' confirmé. La demande passe dans « À approuver ».');
            $rediriger('paiements');

        case 'paiement_absent':
            $c = $candidature($id);
            if ($c && empty($c['paye_le'])) {
                $pdo->prepare('UPDATE candidature SET declare_le = NULL WHERE id = ? AND paye_le IS NULL')->execute([$id]);
                $journal('paiement_absent', 'candidature:' . $id, $c['declare_mode'] . ' ' . $c['declare_payeur']);
                $flash('ok', 'Déclaration retirée. Pensez à contacter ' . $c['prenom'] . ' ' . $c['nom'] . ' (' . $c['email'] . ').');
            }
            $rediriger('paiements');

        case 'approuver':
            $c = $candidature($id);
            if (!$c || $c['membre_id'] !== null || empty($c['paye_le']) || !empty($c['refuse_le'])) {
                $flash('ko', 'Cette demande n\'est pas (ou plus) à approuver.');
                $rediriger('approuver');
            }
            if (!empty($c['photo_demandee_le'])) {
                $flash('ko', 'Une nouvelle photo a été demandée : attendez qu\'elle arrive avant d\'approuver.');
                $rediriger('approuver');
            }
            if (($_POST['photo_ok'] ?? '') !== '1') {
                $flash('ko', 'Cochez « Photo de face… » après avoir vérifié la photo, ou demandez-en une autre.');
                $rediriger('approuver');
            }
            try {
                $res = yaac_creer_membre_manuel($pdo, $c, (string) ($c['paiement_mode'] ?: 'wave'), $config);
            } catch (PDOException $e) {
                yaac_log('bureau_approbation_echec', ['message' => $e->getMessage()]);
                $flash('ko', $e->getCode() === '23000'
                    ? 'Un membre existe déjà avec l\'adresse ' . $c['email'] . '. Rien n\'a été créé.'
                    : 'L\'enregistrement a échoué. Rien n\'a été créé ; réessayez.');
                $rediriger('approuver');
            }
            $journal('approbation', $res['numero'], trim($c['prenom'] . ' ' . $c['nom']));
            $flash($res['carte_envoyee'] && !$res['erreur'] ? 'ok' : 'ko',
                'Membre ' . $res['numero'] . ' créé. ' . ($res['carte_envoyee']
                    ? ($res['erreur'] ? 'E-mail envoyé SANS la carte (' . $res['erreur'] . ').' : 'Carte et lien WhatsApp envoyés à ' . $c['email'] . '.')
                    : 'L\'e-mail n\'est pas parti (' . $res['erreur'] . ') : renvoyez-le depuis « Membres ».'));
            $rediriger('approuver');

        case 'demander_photo':
            $c = $candidature($id);
            if (!$c || $c['membre_id'] !== null || !empty($c['refuse_le'])) {
                $rediriger('approuver');
            }
            $motif = trim((string) ($_POST['motif'] ?? ''));
            $expire = time() + 14 * 86400;
            $lien = $config['liens']['site'] . '/api/nouvelle-photo.php?' . http_build_query([
                'j' => $c['jeton'], 'e' => $expire, 's' => yaac_signature_piece((string) $c['jeton'], 'nouvelle_photo', $expire),
            ]);
            $raison = $motif !== '' ? $motif : 'la photo envoyée ne convient pas pour la carte de membre';
            $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#123524;max-width:560px">'
                . '<p>Bonjour ' . $h($c['prenom']) . ',</p>'
                . '<p>Le bureau de YAAC a bien reçu votre demande d\'adhésion et votre paiement. Avant de vous envoyer votre carte '
                . 'de membre, nous avons besoin d\'une nouvelle photo : ' . $h($raison) . '.</p>'
                . '<p>Il faut un <strong>portrait de face</strong>, tête et épaules, visage bien visible, sans lunettes de soleil, '
                . 'seul(e) sur la photo.</p>'
                . '<p style="margin:24px 0"><a href="' . $h($lien) . '" style="background:#006738;color:#fff;padding:12px 20px;'
                . 'border-radius:999px;text-decoration:none;font-weight:bold">Envoyer ma nouvelle photo</a></p>'
                . '<p style="color:#555;font-size:13px">Lien valable 14 jours. Aucun nouveau paiement n\'est demandé.</p>'
                . '<p style="color:#555;font-size:13px">English: the YAAC board needs a new front-facing photo for your membership '
                . 'card. Use the button above (valid 14 days). No new payment is required.</p></div>';
            $texte = "Bonjour {$c['prenom']},\n\nLe bureau de YAAC a besoin d'une nouvelle photo pour votre carte de membre : $raison.\n"
                . "Un portrait de face, tête et épaules, visage bien visible, seul(e) sur la photo.\n\n"
                . "Envoyer ma nouvelle photo (lien valable 14 jours) : $lien\n\nAucun nouveau paiement n'est demandé.\n";
            try {
                yaac_envoyer((string) $c['email'], 'YAAC — une nouvelle photo pour votre carte de membre', $html, $texte, $config);
            } catch (Throwable $e) {
                yaac_log('demande_photo_mail_echec', ['message' => $e->getMessage()]);
                $flash('ko', 'L\'e-mail n\'est pas parti (' . $e->getMessage() . '). Rien n\'a été changé.');
                $rediriger('approuver');
            }
            $pdo->prepare('UPDATE candidature SET photo_demandee_le = NOW(), photo_recue_le = NULL WHERE id = ?')->execute([$id]);
            $journal('photo_demandee', 'candidature:' . $id, $motif !== '' ? $motif : null);
            $flash('ok', 'Demande de nouvelle photo envoyée à ' . $c['email'] . '. La demande reste ici, en attente.');
            $rediriger('approuver');

        case 'refuser':
            $c = $candidature($id);
            $motif = trim((string) ($_POST['motif'] ?? ''));
            if (!$c || $c['membre_id'] !== null) {
                $rediriger('approuver');
            }
            if ($motif === '') {
                $flash('ko', 'Indiquez le motif du refus.');
                $rediriger('approuver');
            }
            $pdo->prepare('UPDATE candidature SET refuse_le = NOW(), refuse_par = ?, refus_motif = ? WHERE id = ? AND membre_id IS NULL')
                ->execute([$connecte, mb_substr($motif, 0, 255), $id]);
            $journal('refus', 'candidature:' . $id, $motif);
            $flash('ok', 'Demande de ' . $c['prenom'] . ' ' . $c['nom'] . ' refusée. Prévenez la personne (' . $c['email'] . ').');
            $rediriger('approuver');

        case 'envoyer_carte':
            $m = $membre_par_numero((string) ($_POST['numero'] ?? ''));
            if (!$m || empty($m['email'])) {
                $flash('ko', 'Ce membre n\'a pas d\'adresse e-mail.');
                $rediriger('membres');
            }
            $res = yaac_delivrer_carte($pdo, $m, $config);
            $journal('carte_envoyee', $m['numero'], $res['ok'] ? ($res['carte'] ? 'carte jointe' : 'sans carte') : 'échec');
            $flash($res['ok'] && $res['carte'] ? 'ok' : 'ko', $res['ok']
                ? ($res['carte'] ? 'Carte et lien WhatsApp envoyés à ' . $m['email'] . '.' : 'E-mail envoyé sans la carte : ' . $res['erreur'])
                : 'Échec de l\'envoi : ' . $res['erreur']);
            $rediriger('membres');

        case 'photo_membre':
            $m = $membre_par_numero((string) ($_POST['numero'] ?? ''));
            if (!$m) {
                $rediriger('membres');
            }
            try {
                $format = yaac_controler_piece($_FILES['photo'] ?? null, 'photo', $config);
                $nom = yaac_ranger_piece($_FILES['photo'], $format, bin2hex(random_bytes(16)), 'photo', $config);
            } catch (Throwable $e) {
                $flash('ko', 'Photo refusée (' . $e->getMessage() . ') : JPEG, PNG ou WebP, visage net, 300 px minimum.');
                $rediriger('membres');
            }
            // L'ancienne photo est supprimée si aucune demande ne s'y réfère.
            if (!empty($m['photo_fichier'])) {
                $ref = $pdo->prepare('SELECT COUNT(*) FROM candidature WHERE photo_fichier = ?');
                $ref->execute([$m['photo_fichier']]);
                if ((int) $ref->fetchColumn() === 0) {
                    yaac_supprimer_pieces([$m['photo_fichier']], $config);
                }
            }
            $pdo->prepare('UPDATE membre SET photo_fichier = ? WHERE id = ?')->execute([$nom, $m['id']]);
            $journal('photo_membre', $m['numero']);
            $flash('ok', 'Photo enregistrée pour ' . $m['numero'] . '. Cliquez sur « Envoyer la carte » pour lui envoyer sa carte.');
            $rediriger('membres');
    }
    $rediriger();
}

/* ------------------------------------------------------------------------
   Connecté : vues
   ------------------------------------------------------------------------ */

$vue = (string) ($_GET['vue'] ?? 'apercu');
$date = static fn ($d): string => $d ? date('d/m/Y H:i', strtotime((string) $d)) : '—';
$jour = static fn ($d): string => $d ? date('d/m/Y', strtotime((string) $d)) : '—';
$tel = static fn (array $c): string => trim(($c['tel_pays'] ?? '') . ' ' . ($c['telephone'] ?? ''));
$montant = number_format(yaac_montant_adhesion($config), 0, ',', ' ') . ' FCFA';
$bouton = static function (string $action, string $libelle, array $champs = [], string $classe = '') use ($h, $jeton_form): string {
    $cache = '';
    foreach ($champs as $k => $v) {
        $cache .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">';
    }
    return '<form method="post">' . $jeton_form . '<input type="hidden" name="action" value="' . $h($action) . '">' . $cache
        . '<button' . ($classe !== '' ? ' class="' . $h($classe) . '"' : '') . '>' . $h($libelle) . '</button></form>';
};

$compter = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$SQL_PAIEMENTS = 'FROM candidature WHERE declare_le IS NOT NULL AND paye_le IS NULL AND membre_id IS NULL AND refuse_le IS NULL';
$SQL_APPROUVER = 'FROM candidature WHERE paye_le IS NOT NULL AND membre_id IS NULL AND refuse_le IS NULL';
$SQL_ENCOURS   = 'FROM candidature WHERE paye_le IS NULL AND declare_le IS NULL AND membre_id IS NULL AND refuse_le IS NULL
                   AND cree_le > (NOW() - INTERVAL 30 DAY)';

switch ($vue) {
    case 'paiements':
        $lignes = $pdo->query('SELECT * ' . $SQL_PAIEMENTS . ' ORDER BY declare_le')->fetchAll();
        $corps = '<p class="note">Vérifiez sur le compte Wave Business ou Orange Money qu\'un paiement de <strong>'
            . $h($montant) . '</strong> est arrivé depuis le numéro indiqué. Une fois confirmé, la demande passe dans « À approuver ».</p>';
        if (!$lignes) {
            $corps .= '<p class="vide">Aucun paiement à vérifier.</p>';
        }
        foreach ($lignes as $c) {
            $corps .= '<section class="fiche" style="grid-template-columns:1fr"><div>'
                . '<h2>' . $h($c['prenom'] . ' ' . $c['nom']) . '</h2><dl>'
                . '<dt>Moyen</dt><dd><strong>' . $h(yaac_libelle_paiement((string) $c['declare_mode'])) . '</strong></dd>'
                . '<dt>Numéro qui a payé</dt><dd><strong>' . $h($c['declare_payeur']) . '</strong></dd>'
                . '<dt>Montant attendu</dt><dd>' . $h($montant) . '</dd>'
                . '<dt>Déclaré le</dt><dd>' . $h($date($c['declare_le'])) . '</dd>'
                . '<dt>Contact</dt><dd>' . $h($c['email']) . ' · ' . $h($tel($c)) . '</dd></dl>'
                . '<div class="actions">'
                . $bouton('paiement_recu', 'Paiement reçu', ['id' => $c['id']])
                . $bouton('paiement_absent', 'Rien reçu', ['id' => $c['id']], 'second')
                . '</div></div></section>';
        }
        $page('Paiements à vérifier', $corps, $vue);

    case 'approuver':
        $lignes = $pdo->query('SELECT * ' . $SQL_APPROUVER . ' ORDER BY paye_le')->fetchAll();
        $corps = '<p class="note">Le paiement est acquis. Vérifiez que la photo et la pièce correspondent au nom, puis approuvez : '
            . 'le numéro YAAC est attribué et la carte part par e-mail avec le lien du groupe WhatsApp.</p>';
        if (!$lignes) {
            $corps .= '<p class="vide">Aucune adhésion à approuver.</p>';
        }
        foreach ($lignes as $c) {
            $piece_expiree = !empty($c['piece_expire_le']) && strtotime((string) $c['piece_expire_le']) < strtotime('today');
            $corps .= '<section class="fiche">'
                . ($c['photo_fichier']
                    ? '<img class="photo" src="' . $moi . '?fichier=photo&amp;id=' . (int) $c['id'] . '" alt="Photo de ' . $h($c['prenom']) . '">'
                    : '<div class="photo">Pas de photo</div>')
                . '<div><h2>' . $h($c['prenom'] . ' ' . $c['nom']) . '</h2><dl>'
                . '<dt>Paiement</dt><dd><span class="tag ok">' . $h(yaac_libelle_paiement((string) $c['paiement_mode'])) . '</span> le '
                . $h($date($c['paye_le'])) . ($c['paiement_ref'] ? ' · réf. ' . $h($c['paiement_ref']) : '') . '</dd>'
                . '<dt>Pièce</dt><dd>' . ($c['piece_fichier']
                    ? '<a href="' . $moi . '?fichier=piece&amp;id=' . (int) $c['id'] . '" target="_blank" rel="noopener">'
                      . $h(YAAC_PIECES_TYPES[$c['piece_type'] ?? ''] ?? 'Pièce') . '</a>'
                      . ($c['piece_expire_le'] ? ' · valable jusqu\'au ' . $h($jour($c['piece_expire_le'])) : '')
                      . ($piece_expiree ? ' <span class="tag ko">expirée</span>' : '')
                    : '<span class="tag ko">manquante</span>') . '</dd>'
                . '<dt>E-mail</dt><dd>' . $h($c['email']) . '</dd>'
                . '<dt>Téléphone</dt><dd>' . $h($tel($c)) . '</dd>'
                . '<dt>Pays</dt><dd>' . $h(($c['pays_origine'] ?: '—') . ' / résidence ' . ($c['pays_residence'] ?: '—')) . '</dd>'
                . '<dt>Motivation</dt><dd>' . nl2br($h($c['motivation'] ?? '—')) . '</dd>'
                . '<dt>Photo</dt><dd>' . ($c['photo_controle'] === 'ok'
                    ? '<span class="tag ok">contrôle automatique : de face</span>'
                    : '<span class="tag att">non vérifiée automatiquement</span>')
                . ($c['photo_recue_le'] ? ' · nouvelle photo reçue le ' . $h($date($c['photo_recue_le'])) : '') . '</dd></dl>'
                . '<div class="actions">'
                . ($c['photo_demandee_le']
                    ? '<span class="tag att">Nouvelle photo demandée le ' . $h($date($c['photo_demandee_le']))
                      . ' : en attente du candidat</span>'
                    : '<form method="post">' . $jeton_form . '<input type="hidden" name="action" value="approuver">'
                      . '<input type="hidden" name="id" value="' . (int) $c['id'] . '">'
                      . '<label><input type="checkbox" name="photo_ok" value="1" required> '
                      . 'Photo de face, visage net, même personne que sur la pièce</label>'
                      . '<button>Approuver et envoyer la carte</button></form>')
                . '<form method="post">' . $jeton_form . '<input type="hidden" name="action" value="demander_photo">'
                . '<input type="hidden" name="id" value="' . (int) $c['id'] . '">'
                . '<input type="text" name="motif" placeholder="Raison (ex. : photo de profil)" aria-label="Raison de la demande">'
                . '<button class="second">' . ($c['photo_demandee_le'] ? 'Renvoyer la demande de photo' : 'Demander une autre photo') . '</button></form>'
                . '<form method="post">' . $jeton_form . '<input type="hidden" name="action" value="refuser">'
                . '<input type="hidden" name="id" value="' . (int) $c['id'] . '">'
                . '<input type="text" name="motif" placeholder="Motif du refus" aria-label="Motif du refus" required>'
                . '<button class="danger">Refuser</button></form>'
                . '</div></div></section>';
        }
        $page('Adhésions à approuver', $corps, $vue);

    case 'membres':
        $q = trim((string) ($_GET['q'] ?? ''));
        $sql = 'SELECT * FROM membre';
        $params = [];
        if ($q !== '') {
            $sql .= ' WHERE numero LIKE ? OR prenom LIKE ? OR nom LIKE ? OR email LIKE ?';
            $params = array_fill(0, 4, '%' . $q . '%');
        }
        $req = $pdo->prepare($sql . ' ORDER BY numero DESC LIMIT 300');
        $req->execute($params);
        $lignes = $req->fetchAll();
        $corps = '<form method="get" class="actions" style="margin-bottom:14px"><input type="hidden" name="vue" value="membres">'
            . '<input type="search" name="q" value="' . $h($q) . '" placeholder="Nom, numéro ou e-mail" aria-label="Rechercher">'
            . '<button class="second">Rechercher</button></form>'
            . '<div class="defile"><table><thead><tr><th>Numéro</th><th>Membre</th><th>Statut</th><th>Validité</th>'
            . '<th>Carte</th><th>Actions</th></tr></thead><tbody>';
        foreach ($lignes as $m) {
            $carte = $m['carte_envoyee_le']
                ? '<span class="tag ok">envoyée</span> ' . $h($date($m['carte_envoyee_le']))
                : '<span class="tag att">pas envoyée</span>';
            if ($m['carte_erreur']) {
                $carte .= '<br><span class="tag ko" title="' . $h($m['carte_erreur']) . '">erreur</span>';
            }
            $archive = $m['carte_generee_le']
                ? '<br><a href="' . $moi . '?fichier=carte&amp;format=pdf&amp;numero=' . $h(rawurlencode($m['numero'])) . '">PDF</a> · '
                  . '<a href="' . $moi . '?fichier=carte&amp;format=png&amp;numero=' . $h(rawurlencode($m['numero'])) . '">image</a>'
                : '';
            $statut = ['actif' => 'ok', 'expire' => 'att', 'suspendu' => 'ko'][$m['statut']] ?? '';
            $corps .= '<tr><td><strong>' . $h($m['numero']) . '</strong></td>'
                . '<td>' . $h($m['prenom'] . ' ' . $m['nom']) . '<br><span class="note">' . $h($m['email'] ?: 'pas d\'e-mail')
                . ' · ' . $h($m['role']) . '</span>'
                . ($m['photo_fichier'] ? '' : '<br><span class="tag att">pas de photo</span>') . '</td>'
                . '<td><span class="tag ' . $statut . '">' . $h($m['statut']) . '</span></td>'
                . '<td>' . $h($jour($m['date_adhesion'])) . '<br>→ ' . $h($jour($m['date_expiration'])) . '</td>'
                . '<td>' . $carte . $archive . '</td><td><div class="actions" style="margin:0">'
                . ($m['email'] && $m['statut'] === 'actif'
                    ? $bouton('envoyer_carte', $m['carte_envoyee_le'] ? 'Renvoyer la carte' : 'Envoyer la carte', ['numero' => $m['numero']],
                        $m['carte_envoyee_le'] ? 'second' : '')
                    : '')
                . '<form method="post" enctype="multipart/form-data">' . $jeton_form
                . '<input type="hidden" name="action" value="photo_membre"><input type="hidden" name="numero" value="' . $h($m['numero']) . '">'
                . '<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required aria-label="Photo de ' . $h($m['prenom']) . '">'
                . '<button class="second">' . ($m['photo_fichier'] ? 'Changer la photo' : 'Ajouter la photo') . '</button></form>'
                . '</div></td></tr>';
        }
        $corps .= '</tbody></table></div>' . ($lignes ? '' : '<p class="vide">Aucun membre trouvé.</p>');
        $page('Membres', $corps, $vue);

    case 'encours':
        $lignes = $pdo->query('SELECT * ' . $SQL_ENCOURS . ' ORDER BY cree_le DESC')->fetchAll();
        $corps = '<p class="note">Formulaires remplis ces 30 derniers jours, sans paiement ni déclaration « J\'ai payé ». '
            . 'Les pièces des demandes jamais abouties sont supprimées au bout de 3 mois.</p>';
        if (!$lignes) {
            $corps .= '<p class="vide">Aucune inscription en cours.</p>';
        } else {
            $corps .= '<div class="defile"><table><thead><tr><th>Date</th><th>Candidat</th><th>Contact</th><th>Relance</th></tr></thead><tbody>';
            foreach ($lignes as $c) {
                $sujet = rawurlencode('Votre adhésion à YAAC');
                $texte = rawurlencode('Bonjour ' . $c['prenom'] . ",\n\nVous avez commencé votre adhésion à YAAC. "
                    . 'Il ne reste que le paiement pour la finaliser : ' . $config['liens']['site'] . "/fr/devenir-membre/\n\nLe bureau de YAAC");
                $corps .= '<tr><td>' . $h($date($c['cree_le'])) . '</td><td>' . $h($c['prenom'] . ' ' . $c['nom']) . '</td>'
                    . '<td>' . $h($c['email']) . '<br>' . $h($tel($c)) . '</td>'
                    . '<td><a class="bouton second" href="mailto:' . $h($c['email']) . '?subject=' . $sujet . '&amp;body=' . $texte . '">Relancer par e-mail</a></td></tr>';
            }
            $corps .= '</tbody></table></div>';
        }
        $page('Inscriptions en cours', $corps, $vue);

    case 'journal':
        $lignes = $pdo->query('SELECT * FROM bureau_journal ORDER BY id DESC LIMIT 200')->fetchAll();
        $corps = '<div class="defile"><table><thead><tr><th>Quand</th><th>Qui</th><th>Action</th><th>Sur</th><th>Détail</th></tr></thead><tbody>';
        foreach ($lignes as $j) {
            $corps .= '<tr><td>' . $h($date($j['le'])) . '</td><td>' . $h($j['email']) . '</td><td>' . $h($j['action']) . '</td>'
                . '<td>' . $h($j['cible'] ?? '') . '</td><td>' . $h($j['detail'] ?? '') . '</td></tr>';
        }
        $corps .= '</tbody></table></div>';
        $page('Journal des actions', $corps, $vue);
}

// Vue d'ensemble.
$n_paiements = $compter('SELECT COUNT(*) ' . $SQL_PAIEMENTS);
$n_approuver = $compter('SELECT COUNT(*) ' . $SQL_APPROUVER);
$n_encours   = $compter('SELECT COUNT(*) ' . $SQL_ENCOURS);
$n_actifs    = $compter("SELECT COUNT(*) FROM membre WHERE statut = 'actif'");
$n_sans_carte = $compter("SELECT COUNT(*) FROM membre WHERE statut = 'actif' AND carte_envoyee_le IS NULL");
$tuile = static fn (string $vue, int $n, string $libelle, bool $alerte = false): string
    => '<a class="tuile' . ($alerte && $n > 0 ? ' alerte' : '') . '" href="' . $moi . '?vue=' . $vue . '"><b>' . $n . '</b>' . $libelle . '</a>';
$page('Vue d\'ensemble',
    '<div class="tuiles">'
    . $tuile('paiements', $n_paiements, 'paiements à vérifier', true)
    . $tuile('approuver', $n_approuver, 'adhésions à approuver', true)
    . $tuile('membres', $n_actifs, 'membres actifs')
    . $tuile('membres', $n_sans_carte, 'membres actifs sans carte envoyée', true)
    . $tuile('encours', $n_encours, 'inscriptions en cours (30 jours)')
    . '</div>', 'apercu');
