/**
 * Tests des règles du contrôle de photo (public/js/photo-visage.js), sur des
 * détections fabriquées : pas de navigateur ni de modèle nécessaires.
 *
 *   node tests/visage.test.mjs
 *
 * Les seuils ont été réglés le 05/12/2026 sur de vraies photos (portraits de
 * face acceptés, profils et photos de groupe refusés) ; ces tests figent les
 * décisions attendues.
 */

import { analyser, cadrer } from '../public/js/photo-visage.js';

let ok = 0;
let ko = 0;
function t(nom, cond) {
  if (cond) { ok++; console.log('  OK    ' + nom); } else { ko++; console.log('  ECHEC ' + nom); }
}

/**
 * Visage fabriqué. Points en coordonnées normalisées, dans l'ordre MediaPipe :
 * œil droit, œil gauche, nez, bouche, oreille droite, oreille gauche.
 */
function visage({ x = 400, y = 300, l = 300, score = 0.95, nez = 0, roulis = 0, oreilleG = 1 } = {}, W = 1000, H = 1000) {
  const cx = x + l / 2;
  const cy = y + l / 2;
  const e = l * 0.35;
  const a = (roulis * Math.PI) / 180;
  const pt = (dx, dy) => ({
    x: (cx + dx * Math.cos(a) - dy * Math.sin(a)) / W,
    y: (cy + dx * Math.sin(a) + dy * Math.cos(a)) / H,
  });
  return {
    categories: [{ score }],
    boundingBox: { originX: x, originY: y, width: l, height: l },
    keypoints: [pt(-e / 2, -l * 0.1), pt(e / 2, -l * 0.1), pt(nez * e, l * 0.1), pt(0, l * 0.3),
      pt(-l * 0.5, 0), pt(l * 0.5 * oreilleG, 0)],
  };
}

console.log('\n== Contrôle de la photo (règles) ==');
t('portrait de face accepté',           analyser([visage()], 1000, 1000).code === 'ok');
t('aucun visage',                       analyser([], 1000, 1000).code === 'aucun_visage');
t('visage peu sûr seul = aucun visage', analyser([visage({ score: 0.45 })], 1000, 1000).code === 'aucun_visage');
t('deux visages = groupe',              analyser([visage(), visage({ x: 50, l: 250 })], 1000, 1000).code === 'plusieurs_visages');
t('voisin peu sûr compte quand même',   analyser([visage(), visage({ x: 50, l: 250, score: 0.35 })], 1000, 1000).code === 'plusieurs_visages');
t('petit visage lointain ignoré',       analyser([visage(), visage({ x: 50, l: 60, score: 0.4 })], 1000, 1000).code === 'ok');
t('visage trop petit (photo de loin)',  analyser([visage({ l: 150 })], 1000, 1000).code === 'visage_petit');
t('profil (nez décalé) refusé',         analyser([visage({ nez: 0.4 })], 1000, 1000).code === 'pas_de_face');
t('léger trois-quarts accepté',         analyser([visage({ nez: 0.15, oreilleG: 0.55 })], 1000, 1000).code === 'ok');
t('oreilles très asymétriques refusées', analyser([visage({ oreilleG: 0.3 })], 1000, 1000).code === 'pas_de_face');
t('tête penchée refusée',               analyser([visage({ roulis: 30 })], 1000, 1000).code === 'tete_penchee');
t('légère inclinaison acceptée',        analyser([visage({ roulis: 8 })], 1000, 1000).code === 'ok');

const c = cadrer({ originX: 400, originY: 300, width: 200, height: 200 }, 1000, 1500);
t('cadrage carré autour du visage',     c.cote === 360 && c.x >= 0 && c.x + c.cote <= 1000);
t('cadrage contient le visage',         c.x <= 400 && c.x + c.cote >= 600 && c.y <= 300 && c.y + c.cote >= 500);
const bord = cadrer({ originX: 10, originY: 5, width: 300, height: 300 }, 600, 900);
t('cadrage limité à la photo',          bord.x === 0 && bord.y === 0 && bord.cote <= 600);

console.log(`\n---- ${ok} reussis, ${ko} echecs ----`);
process.exit(ko === 0 ? 0 : 1);
