<?php
/**
 * YAAC — Nouvelle photo demandée par le bureau.
 *
 *   GET  /api/nouvelle-photo.php?j=…&e=…&s=…   → formulaire (lien reçu par e-mail)
 *   POST /api/nouvelle-photo.php (mêmes champs + photo) → JSON
 *
 * Le bureau clique « Demander une autre photo » dans le tableau de bord : le
 * candidat reçoit un lien signé, valable 14 jours. La photo passe par le même
 * contrôle de visage que le formulaire d'adhésion (js/photo-visage.js), puis
 * remplace l'ancienne. La demande revient dans « À approuver », sans nouveau
 * paiement.
 */

declare(strict_types=1);

require __DIR__ . '/_lib.php';
require __DIR__ . '/_mail.php';
require __DIR__ . '/_membre.php';
require __DIR__ . '/_identite.php';

$config = yaac_config();

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$h = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$src = $methode === 'POST' ? $_POST : $_GET;
$jeton = is_string($src['j'] ?? null) ? $src['j'] : '';
$expire = (int) ($src['e'] ?? 0);
$signature = is_string($src['s'] ?? null) ? $src['s'] : '';

$page = static function (int $code, string $titre, string $corps) use ($h): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $h($titre) . ' — YAAC</title><style>'
        . 'body{font:16px/1.55 Roboto,"Segoe UI",system-ui,sans-serif;color:#123524;background:#f6f8f5;margin:0;padding:24px 16px}'
        . 'main{max-width:560px;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 1px 3px #0002}'
        . 'h1{font-size:1.35rem;margin:0 0 12px}.en{color:#5d6b63;font-size:.92rem}'
        . 'label{display:block;font-weight:600;margin:16px 0 6px}input[type=file]{width:100%;padding:10px;border:1px dashed #9ba5a0;border-radius:10px;background:#f1f6ec}'
        . 'button{margin-top:18px;width:100%;background:#006738;color:#fff;border:0;border-radius:999px;padding:14px;font:inherit;font-weight:700;cursor:pointer}'
        . 'button:disabled{opacity:.5;cursor:not-allowed}'
        . '.portrait{display:flex;gap:14px;align-items:center;margin-top:14px}.portrait[hidden]{display:none}'
        . '.portrait img{width:96px;height:96px;border-radius:50%;object-fit:cover;border:3px solid #006738;background:#f1f6ec}'
        . '.portrait img:not([src]){visibility:hidden}'
        . '.msg{color:#8f2b23;font-weight:500;min-height:1.2em;margin:8px 0 0}.ok{color:#0b4527}.ko{color:#8f2b23}'
        . '</style></head><body><main><h1>' . $h($titre) . '</h1>' . $corps . '</main></body></html>';
    exit;
};
$json = static function (int $code, array $donnees): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE);
    exit;
};

$valide = preg_match('/^[0-9a-f]{32}$/', $jeton)
    && yaac_signature_piece_ok($jeton, 'nouvelle_photo', $expire, $signature);
if (!$valide) {
    yaac_log('nouvelle_photo_lien_invalide', ['ip' => $_SERVER['REMOTE_ADDR'] ?? '?']);
    if ($methode === 'POST') {
        $json(403, ['erreur' => 'lien_invalide']);
    }
    $page(403, 'Lien expiré ou invalide', '<p class="ko">Ce lien a expiré ou a été modifié. Répondez à l\'e-mail du bureau '
        . 'pour en recevoir un nouveau.</p><p class="en">This link has expired or is invalid. Reply to the board\'s e-mail to get a new one.</p>');
}

$pdo = yaac_db();
$req = $pdo->prepare('SELECT * FROM candidature WHERE jeton = ? LIMIT 1');
$req->execute([$jeton]);
$c = $req->fetch();
$attendue = $c && $c['membre_id'] === null && empty($c['refuse_le']) && !empty($c['photo_demandee_le']);
if (!$attendue) {
    if ($methode === 'POST') {
        $json(409, ['erreur' => 'plus_attendue']);
    }
    $page(200, 'Rien à envoyer', '<p>Aucune nouvelle photo n\'est attendue pour cette demande.</p>'
        . '<p class="en">No new photo is expected for this application.</p>');
}

if ($methode === 'POST') {
    try {
        $format = yaac_controler_piece($_FILES['photo'] ?? null, 'photo', $config);
        $nom = yaac_ranger_piece($_FILES['photo'], $format, $jeton, 'photo', $config);
    } catch (InvalidArgumentException $e) {
        $json(422, ['erreur' => 'photo', 'code' => $e->getMessage()]);
    } catch (Throwable $e) {
        yaac_log('nouvelle_photo_echec', ['message' => $e->getMessage()]);
        $json(500, ['erreur' => 'enregistrement_impossible']);
    }
    $ancienne = $c['photo_fichier'];
    $pdo->prepare('UPDATE candidature SET photo_fichier = ?, photo_controle = ?, photo_demandee_le = NULL,
                          photo_recue_le = NOW() WHERE id = ?')
        ->execute([$nom, ($_POST['photo_controle'] ?? '') === 'ok' ? 'ok' : 'indispo', (int) $c['id']]);
    if ($ancienne) {
        yaac_supprimer_pieces([$ancienne], $config);
    }
    yaac_log('nouvelle_photo_recue', ['email' => $c['email']]);

    $nomc = trim($c['prenom'] . ' ' . $c['nom']);
    $lien = $config['liens']['site'] . '/api/bureau.php?vue=approuver';
    try {
        yaac_envoyer((string) ($config['paiement']['notifier'] ?? $config['mail']['reply_to']),
            "Nouvelle photo reçue : $nomc",
            '<p>' . $h($nomc) . ' a envoyé la nouvelle photo demandée.</p><p><a href="' . $h($lien) . '">Ouvrir « À approuver »</a></p>',
            "$nomc a envoyé la nouvelle photo demandée.\nÀ approuver : $lien\n", $config);
    } catch (Throwable $e) {
        yaac_log('nouvelle_photo_mail_echec', ['message' => $e->getMessage()]);
    }
    $json(200, ['statut' => 'ok']);
}

$module = '/js/photo-visage.js';
$champs = '';
foreach (['j' => $jeton, 'e' => (string) $expire, 's' => $signature] as $k => $v) {
    $champs .= '<input type="hidden" name="' . $k . '" value="' . $h($v) . '">';
}
$page(200, 'Nouvelle photo pour votre carte',
    '<p>Bonjour ' . $h($c['prenom']) . ', le bureau de YAAC vous demande une nouvelle photo pour votre carte de membre.</p>'
    . '<p>Il faut un <strong>portrait de face</strong>, tête et épaules, visage bien visible, sans lunettes de soleil, '
    . 'seul(e) sur la photo.</p>'
    . '<p class="en">The YAAC board needs a new photo for your membership card: a front-facing portrait, head and shoulders, '
    . 'face clearly visible, alone in the photo.</p>'
    . '<form id="f" novalidate>' . $champs
    . '<label for="photo">Votre photo / Your photo</label>'
    . '<input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required>'
    . '<div class="portrait" id="bloc" hidden><img id="apercu" alt="Aperçu / Preview"><span id="etat" role="status"></span></div>'
    . '<p class="msg" id="msg" role="alert"></p>'
    . '<button id="b" disabled>Envoyer la photo / Send the photo</button></form>'
    . '<script type="module">
const T = {
  attente: "Vérification de la photo… / Checking the photo…",
  ok: "Photo acceptée : voici comment elle apparaîtra sur votre carte. / Photo accepted.",
  indispo: "La photo n\'a pas pu être vérifiée automatiquement ; le bureau la contrôlera. / Could not be checked automatically; the board will check it.",
  aucun_visage: "Aucun visage détecté. / No face detected.",
  plusieurs_visages: "Plusieurs personnes sur la photo. / Several people in the photo.",
  visage_petit: "Visage trop petit : rapprochez-vous (tête et épaules). / Face too small: come closer.",
  pas_de_face: "Le visage n\'est pas de face : regardez l\'objectif. / Not facing the camera.",
  tete_penchee: "La tête est trop penchée. / Head tilted too much.",
  trop_sombre: "Photo trop sombre. / Photo too dark.",
  trop_clair: "Photo trop claire. / Photo too bright.",
  illisible: "Image illisible : essayez un JPEG ou PNG. / Unreadable image.",
  envoi: "Envoi… / Sending…",
  erreur: "L\'envoi a échoué. Réessayez. / Sending failed. Please try again.",
  fini: "Merci ! Votre photo a été transmise au bureau. / Thank you! Your photo has been sent to the board.",
};
const f = document.getElementById("f"), champ = document.getElementById("photo"), b = document.getElementById("b");
const bloc = document.getElementById("bloc"), img = document.getElementById("apercu"), etat = document.getElementById("etat"), msg = document.getElementById("msg");
let resultat = null;
champ.addEventListener("change", async () => {
  msg.textContent = ""; b.disabled = true; resultat = null;
  const fichier = champ.files[0];
  if (!fichier) { bloc.hidden = true; return; }
  bloc.hidden = false; img.removeAttribute("src"); etat.textContent = T.attente;
  let r;
  try { r = await (await import("' . $module . '")).verifierPortrait(fichier); } catch { r = { statut: "indispo" }; }
  if (champ.files[0] !== fichier) return;
  if (r.statut === "refus") { bloc.hidden = true; msg.textContent = T[r.code] || T.aucun_visage; return; }
  resultat = r.statut === "ok" ? { fichier: r.fichier, controle: "ok" } : { fichier, controle: "indispo" };
  img.src = r.statut === "ok" ? r.apercu : URL.createObjectURL(fichier);
  etat.textContent = T[r.statut]; b.disabled = false;
});
f.addEventListener("submit", async (e) => {
  e.preventDefault();
  if (!resultat) return;
  b.disabled = true; b.textContent = T.envoi;
  const envoi = new FormData(f);
  envoi.set("photo", resultat.fichier, "portrait.jpg");
  envoi.set("photo_controle", resultat.controle);
  try {
    const rep = await fetch(location.pathname, { method: "POST", body: envoi });
    if (!rep.ok) throw new Error();
    f.replaceWith(Object.assign(document.createElement("p"), { className: "ok", textContent: T.fini }));
  } catch {
    b.disabled = false; b.textContent = "Envoyer la photo / Send the photo"; msg.textContent = T.erreur;
  }
});
</script>');
