/**
 * Lance les tests PHP sans jamais écrire de config.php dans public/api/.
 *
 * `yaac_config()` lit `__DIR__ . '/config.php'` : les fichiers sont donc
 * recopiés dans un dossier temporaire, avec la config factice, et c'est là
 * que les tests tournent. Un config.php laissé dans public/api/ finirait
 * publié par la build — voir le garde-fou du workflow de déploiement.
 *
 *   node tests/run.mjs
 */
import { copyFileSync, mkdtempSync, rmSync, cpSync, existsSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const ici = dirname(fileURLToPath(import.meta.url));
const api = join(ici, '..', 'public', 'api');

const php = spawnSync(process.platform === 'win32' ? 'where' : 'which', ['php'], { encoding: 'utf8' });
if (php.status !== 0) {
  console.error("php introuvable dans le PATH. Installez-le : winget install --id PHP.PHP.8.4 --scope user");
  process.exit(127);
}
const bin = php.stdout.trim().split(/\r?\n/)[0];

const box = mkdtempSync(join(tmpdir(), 'yaac-tests-'));
try {
  for (const f of ['_lib.php', '_mail.php', '_membre.php', '_wave.php', '_identite.php', '_qr.php', '_carte.php']) copyFileSync(join(api, f), join(box, f));
  cpSync(join(api, '_ressources'), join(box, '_ressources'), { recursive: true });
  copyFileSync(join(ici, 'config.fixture.php'), join(box, 'config.php'));
  copyFileSync(join(ici, 'api.test.php'), join(box, 'test.php'));

  // Contrôle de syntaxe sur tous les points d'entrée, puis tests fonctionnels.
  let souci = 0;
  const fichiers = ['adhesion.php', 'adhesion-init.php', 'paiement-declare.php', 'valider.php', 'wave-webhook.php', 'verify.php',
    'piece.php', 'bureau.php', 'nouvelle-photo.php', '_qr.php', '_carte.php', '_lib.php', '_mail.php', '_membre.php', '_wave.php', '_identite.php', '_purger_pieces.php'];
  for (const f of fichiers) {
    const r = spawnSync(bin, ['-l', join(api, f)], { encoding: 'utf8' });
    if (r.status !== 0) { console.error(r.stdout || r.stderr); souci++; }
  }
  console.log(souci === 0 ? `${fichiers.length} fichiers PHP : aucune erreur de syntaxe\n` : `${souci} fichier(s) en erreur\n`);

  // GD et mbstring (dessin de la carte) : chargés s'ils sont fournis mais non
  // activés, cas d'un PHP Windows installé sans php.ini.
  const ext = join(dirname(bin), 'ext');
  const extensions = [];
  for (const [nom, dll] of [['gd', 'php_gd.dll'], ['mbstring', 'php_mbstring.dll']]) {
    const actif = spawnSync(bin, ['-r', `echo extension_loaded('${nom}') ? 1 : 0;`], { encoding: 'utf8' }).stdout === '1';
    if (!actif && existsSync(join(ext, dll))) extensions.push('-d', `extension_dir=${ext}`, '-d', `extension=${nom}`);
  }
  const r = spawnSync(bin, [...extensions, join(box, 'test.php')], { encoding: 'utf8', stdio: 'inherit' });
  // Règles du contrôle de photo (JavaScript, sans navigateur).
  const v = spawnSync(process.execPath, [join(ici, 'visage.test.mjs')], { encoding: 'utf8', stdio: 'inherit' });
  process.exit(souci === 0 && r.status === 0 && v.status === 0 ? 0 : 1);
} finally {
  rmSync(box, { recursive: true, force: true });
}
