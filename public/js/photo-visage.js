/**
 * YAAC — Contrôle de la photo du candidat, dans le navigateur.
 *
 * Vérifie qu'il y a UN visage, assez grand, de face et pas trop penché, puis
 * recadre la photo en carré autour du visage : c'est ce carré qui part au
 * serveur et qui figurera dans le rond de la carte de membre.
 *
 * La détection utilise MediaPipe Face Detector (Google, licence Apache 2.0),
 * chargé à la demande depuis jsDelivr, avec son modèle (BlazeFace, ~230 Ko).
 * La photo ne quitte pas l'appareil pour cette analyse.
 *
 * Ce contrôle évite les erreurs de bonne foi (photo de terrain, profil, photo
 * de groupe). Il se contourne : le bureau vérifie la photo avant toute carte.
 *
 * Utilisation :
 *   const { verifierPortrait } = await import('/js/photo-visage.js');
 *   const r = await verifierPortrait(fichier);
 *   // r.statut : 'ok'      → r.fichier (JPEG carré recadré), r.apercu (URL)
 *   //            'refus'   → r.code  (aucun_visage, plusieurs_visages,
 *   //                                 visage_petit, pas_de_face, tete_penchee,
 *   //                                 trop_sombre, trop_clair, illisible)
 *   //            'indispo' → détecteur non chargé (réseau) : le bureau contrôlera
 */

const VERSION = '1.3.0';
const BASE = `https://cdn.jsdelivr.net/npm/@mediapipe/tasks-vision@${VERSION}`;
const MODELE =
  'https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_short_range/float16/1/blaze_face_short_range.tflite';

/** Seuils, réglés sur des portraits de téléphone. */
export const SEUILS = {
  // Le visage du candidat doit être détecté avec cette confiance…
  confiance: 0.6,
  // …mais un autre visage compte dès cette confiance (photos de groupe : les
  // visages voisins, plus petits, sortent souvent avec un score faible).
  confianceAutres: 0.3,
  // Largeur du visage / largeur de la photo : cadrage tête et épaules, ou buste.
  tailleMin: 0.18,
  // Un second visage d'au moins ce rapport de surface = photo de groupe.
  secondVisage: 0.2,
  // Décalage du nez par rapport au milieu des yeux, en écart entre les yeux.
  lacet: 0.24,
  // Rapport des distances nez–oreille gauche / nez–oreille droite. Les points
  // des oreilles sont peu fiables (sourire, lunettes) : seuil large, le
  // décalage du nez fait l'essentiel.
  oreilles: 0.4,
  // Inclinaison de la ligne des yeux, en degrés.
  roulis: 18,
  // Luminosité moyenne du visage (0–255).
  sombre: 55,
  clair: 225,
  // Côté minimal du carré recadré, en pixels (le serveur exige 300).
  coteMin: 320,
  coteMax: 1200,
};

let promesse = null;

function detecteur() {
  if (!promesse) {
    promesse = (async () => {
      const vision = await import(/* @vite-ignore */ `${BASE}/vision_bundle.mjs`);
      const fichiers = await vision.FilesetResolver.forVisionTasks(`${BASE}/wasm`);
      return vision.FaceDetector.createFromOptions(fichiers, {
        baseOptions: { modelAssetPath: MODELE, delegate: 'CPU' },
        runningMode: 'IMAGE',
        minDetectionConfidence: SEUILS.confianceAutres,
      });
    })();
    // Un échec de chargement n'est pas définitif : on retentera au prochain fichier.
    promesse.catch(() => { promesse = null; });
  }
  return promesse;
}

/** Précharge le détecteur (au premier contact avec le champ photo). */
export function prechargerDetecteur() {
  detecteur().catch(() => {});
}

async function lireImage(fichier) {
  // `from-image` applique l'orientation EXIF des photos de téléphone.
  return createImageBitmap(fichier, { imageOrientation: 'from-image' });
}

function luminosite(ctx, x, y, l, h) {
  const d = ctx.getImageData(Math.max(0, x), Math.max(0, y), Math.max(1, l), Math.max(1, h)).data;
  let total = 0;
  for (let i = 0; i < d.length; i += 4) total += 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
  return total / (d.length / 4);
}

/**
 * Analyse une liste de détections (format MediaPipe) sur une image l × h.
 * Exportée pour les tests : aucune dépendance au navigateur.
 */
export function analyser(detections, l, h) {
  const score = (d) => d.categories?.[0]?.score ?? 1;
  const visages = (detections || [])
    .filter((d) => score(d) >= SEUILS.confianceAutres)
    .map((d) => ({ ...d, aire: d.boundingBox.width * d.boundingBox.height }))
    .sort((a, b) => b.aire - a.aire);
  const surs = visages.filter((d) => score(d) >= SEUILS.confiance);
  if (surs.length === 0) return { code: 'aucun_visage' };
  const v = surs[0];
  if (visages.some((d) => d !== v && d.aire >= v.aire * SEUILS.secondVisage)) return { code: 'plusieurs_visages' };

  const b = v.boundingBox;
  if (b.width / l < SEUILS.tailleMin) return { code: 'visage_petit', visage: v };

  const k = (v.keypoints || []).map((p) => ({ x: p.x * l, y: p.y * h }));
  if (k.length >= 6) {
    const [oeilD, oeilG, nez, , oreilleD, oreilleG] = k;
    const dx = oeilG.x - oeilD.x;
    const dy = oeilG.y - oeilD.y;
    const ecart = Math.hypot(dx, dy) || 1;
    const roulis = Math.abs((Math.atan2(dy, dx) * 180) / Math.PI);
    if (Math.min(roulis, 180 - roulis) > SEUILS.roulis) return { code: 'tete_penchee', visage: v };

    // Projection du nez sur l'axe des yeux, depuis leur milieu.
    const mx = (oeilD.x + oeilG.x) / 2;
    const my = (oeilD.y + oeilG.y) / 2;
    const lacet = ((nez.x - mx) * dx + (nez.y - my) * dy) / (ecart * ecart);
    const dD = Math.hypot(nez.x - oreilleD.x, nez.y - oreilleD.y);
    const dG = Math.hypot(nez.x - oreilleG.x, nez.y - oreilleG.y);
    const symetrie = Math.min(dD, dG) / (Math.max(dD, dG) || 1);
    if (Math.abs(lacet) > SEUILS.lacet || symetrie < SEUILS.oreilles) {
      return { code: 'pas_de_face', visage: v, mesures: { lacet, symetrie, roulis } };
    }
    return { code: 'ok', visage: v, mesures: { lacet, symetrie, roulis } };
  }
  return { code: 'ok', visage: v };
}

/** Carré serré sur le visage (photo d'identité), limité à l'image. */
export function cadrer(b, l, h) {
  let cote = Math.max(b.width, b.height) * 1.8;
  cote = Math.min(cote, l, h);
  const cx = b.originX + b.width / 2;
  const cy = b.originY + b.height * 0.5;
  const x = Math.min(Math.max(0, cx - cote / 2), l - cote);
  const y = Math.min(Math.max(0, cy - cote / 2), h - cote);
  return { x, y, cote };
}

export async function verifierPortrait(fichier) {
  let image;
  try {
    image = await lireImage(fichier);
  } catch {
    return { statut: 'refus', code: 'illisible' };
  }

  let det;
  try {
    det = await detecteur();
  } catch {
    return { statut: 'indispo' };
  }

  // Analyse sur une copie réduite : plus rapide, et suffisant pour un visage.
  const k = Math.min(1, 1024 / Math.max(image.width, image.height));
  const l = Math.round(image.width * k);
  const h = Math.round(image.height * k);
  const toile = document.createElement('canvas');
  toile.width = l;
  toile.height = h;
  const ctx = toile.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(image, 0, 0, l, h);

  let resultat;
  try {
    resultat = analyser(det.detect(toile).detections, l, h);
  } catch {
    return { statut: 'indispo' };
  }
  if (resultat.code !== 'ok') return { statut: 'refus', code: resultat.code };

  const b = resultat.visage.boundingBox;
  const lum = luminosite(ctx, Math.round(b.originX), Math.round(b.originY), Math.round(b.width), Math.round(b.height));
  if (lum < SEUILS.sombre) return { statut: 'refus', code: 'trop_sombre' };
  if (lum > SEUILS.clair) return { statut: 'refus', code: 'trop_clair' };

  // Recadrage sur l'image d'origine (pleine résolution).
  const c = cadrer(
    { originX: b.originX / k, originY: b.originY / k, width: b.width / k, height: b.height / k },
    image.width,
    image.height,
  );
  if (c.cote < SEUILS.coteMin) return { statut: 'refus', code: 'visage_petit' };
  const sortie = Math.round(Math.min(c.cote, SEUILS.coteMax));
  const carre = document.createElement('canvas');
  carre.width = sortie;
  carre.height = sortie;
  carre.getContext('2d').drawImage(image, c.x, c.y, c.cote, c.cote, 0, 0, sortie, sortie);

  // Second passage sur le carré : un voisin trop petit pour être vu sur la
  // photo entière apparaît ici, et c'est ce carré qui ira sur la carte.
  try {
    const dans = det.detect(carre).detections
      .filter((d) => (d.categories?.[0]?.score ?? 1) >= SEUILS.confianceAutres)
      .map((d) => d.boundingBox.width * d.boundingBox.height)
      .sort((a, b) => b - a);
    if (dans.length === 0) return { statut: 'refus', code: 'aucun_visage' };
    if (dans.length > 1 && dans[1] >= dans[0] * SEUILS.secondVisage) return { statut: 'refus', code: 'plusieurs_visages' };
  } catch {
    // Sans second passage, le premier contrôle reste valable.
  }
  const blob = await new Promise((r) => carre.toBlob(r, 'image/jpeg', 0.9));
  if (!blob) return { statut: 'indispo' };
  const recadre = new File([blob], 'portrait.jpg', { type: 'image/jpeg' });
  return { statut: 'ok', fichier: recadre, apercu: URL.createObjectURL(recadre) };
}
