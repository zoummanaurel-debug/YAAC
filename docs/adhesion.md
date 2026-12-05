# Adhésion, paiement et carte de membre

Le **paiement Chariow déclenche l'adhésion**. Sans vente confirmée, il n'y a ni
numéro de membre, ni carte.

```
/devenir-membre/   (ou /become-a-member/)
   │  Le tarif de 6 000 FCFA est écrit AVANT le premier champ.
   │  POST
   ▼
/api/adhesion-init.php
   ├─ valide, piège à robots, plafond de 5 candidatures/heure/IP
   ├─ écrit une `candidature` porteuse d'un jeton
   ├─ POST https://api.chariow.com/v1/checkout
   │     custom_metadata : { candidature: <jeton> }
   │     redirect_url    : /fr/adhesion-confirmee/ ou /en/membership-confirmed/
   └─ renvoie `checkout_url` ; le navigateur y va
   │
   ▼
Chariow — « Carte de Membre YAAC » (prd_npi7sgb1, 6 000 FCFA)
   │
   │  Pulse successful.sale — le jeton revient dans custom_metadata
   ▼
/api/adhesion.php
   ├─ vérifie la signature HMAC-SHA256 (x-chariow-signature)
   ├─ dédoublonne sur x-pulse-delivery-id
   ├─ retrouve la candidature par son jeton (repli : par e-mail)
   ├─ attribue le numéro YAAC-AAAA-NNN de façon atomique
   ├─ écrit le membre, referme la candidature
   └─ envoie l'e-mail : carte, /verify/, groupe WhatsApp
   │
   │  Pulses license.expired / license.revoked
   ▼
met à jour `membre.statut` (actif → expire / suspendu)

/verify/?id=YAAC-2026-001  →  /api/verify.php  →  lecture directe en base
```

## Ce que ça corrige

| Défaut de l'ancien système | État |
|---|---|
| La carte partait sans que le paiement soit vérifié | Corrigé — le paiement déclenche |
| E-mail annonçant « 5 000 FCFA + 15 000 FCFA/an » | Corrigé — 6 000 FCFA de frais d'adhésion |
| Le tarif n'apparaissait nulle part avant de quitter le site | Corrigé — annoncé sur `/devenir-membre/` |
| QR vers `/verify/`, e-mail vers `/verifier/`, aucun des deux n'existant | Corrigé — `/verify/` seul, et il existe |
| Vérification limitée à 5 membres codés en dur | Corrigé — lecture en base, sans redéploiement |
| Deux inscriptions simultanées pouvaient partager un numéro | Corrigé — compteur atomique MySQL |
| Resoumettre le formulaire délivrait un second numéro | Corrigé — e-mail unique en base |
| Un formulaire rempli sans paiement était invisible | Corrigé — candidature sans `membre_id` = abandon mesurable |
| Rien ne reliait une réponse de formulaire à un paiement | Corrigé — jeton en `custom_metadata` |
| `Statut` proposait « Expiré / Suspendu » sans déclencheur | Corrigé — événements de licence Chariow |
| Aucun lien WhatsApp dans l'e-mail | Corrigé — bloc dédié |
| Badge hors charte (Segoe UI, `#1B5E30`) | **Non traité** — générateur de carte à reprendre |
| Le badge se fabrique depuis l'URL, sans vérification | **Non traité** — c'est `/verify/` qui fait foi |

## Installation

### 1. Base de données

Hostinger → Bases de données MySQL → créer une base et un utilisateur, puis
importer via phpMyAdmin, dans cet ordre :

```
db/schema.sql              -- tables, aucun membre
db/import-membres.local.sql -- les membres existants (généré, voir §2)
```

`schema.sql` n'insère **aucun** membre, volontairement : deux sources
contradictoires existaient (`MEMBERS_DB` de l'ancienne page de vérification,
5 personnes en `YAAC-2024-000N` ; et `Membres.xlsx`, 18 personnes en
`YAAC-2026-NNN`). Les `YAAC-2024-000N` étaient des **numéros de test** — le
guide Power Automate les listait comme tels. La série réelle est
`YAAC-2026-NNN`, sur trois chiffres.

### 2. Importer les membres existants

```
node db/import-membres.mjs "C:/Users/PC/Downloads/Membres.xlsx" > db/import-membres.local.sql
```

Le fichier produit contient des données personnelles (e-mails, téléphones,
dates de naissance, motivations). Le suffixe `.local.sql` est ignoré par git :
**le dépôt est public**, ce fichier ne doit jamais y entrer.

État au 21/08/2026 : **34 membres, dont 18 numérotés** (`YAAC-2026-001` à
`018`) et **16 « à attribuer »** — des participants à l'AG constitutive qui
n'ont jamais rempli le formulaire en ligne. Ces 16 passeront par
`/devenir-membre/` et recevront `YAAC-2026-019` et suivants.

> Les colonnes `Date_Adhesion` et `Date_Expiration` sont vides dans le
> classeur : l'import retombe sur la date du jour et +5 ans. C'est **faux**
> pour qui a adhéré avant. Si les vraies dates existent ailleurs, les corriger
> avant d'exécuter le fichier.

### 3. Configuration

`config.php` **se crée directement sur le serveur**, jamais dans le dépôt.
`public/` est copié tel quel dans `dist/`, qui est publié ; GitHub Pages
n'exécute pas PHP et servirait donc le fichier en texte brut. Le `.gitignore`
empêche le commit, pas la publication — un garde-fou dans le workflow de
déploiement fait échouer la build si le fichier réapparaît.

```
cp public_html/api/config.example.php public_html/api/config.php
```

Valeurs confirmées le 21/08/2026 :

| Clé | Valeur |
|---|---|
| `chariow.product_id` | `prd_npi7sgb1` — déjà dans l'exemple |
| `chariow.api_key` | clé `sk_live_…` de la boutique, **nécessaire** pour créer une session de paiement |
| `chariow.pulse_secret` | `whsec_…` du Pulse — voir §4 |
| `adhesion.montant_affiche` | `6 000 FCFA` — déjà dans l'exemple |
| `mail.from_email` / `reply_to` / `smtp.user` | `communication@yaac.network` |
| `liens.whatsapp` | le lien `https://chat.whatsapp.com/…` du groupe des membres |
| `verification_secret` | à générer **une seule fois**, voir ci-dessous |

Restent à obtenir sur place : accès MySQL et mot de passe SMTP.

#### Le secret de vérification

```
php -r "echo bin2hex(random_bytes(32));"
```

**Générez-le une fois et ne le changez plus.** Il signe les jetons inscrits
dans les QR codes : le modifier invaliderait la vérification complète de
toutes les cartes déjà imprimées. Elles ne deviendraient pas fausses — elles
retomberaient sur la réponse réduite, sans nom.

## Vérification : public, mais non énumérable

Les numéros sont séquentiels. Sans protection, compter de `001` à `999`
suffirait à récupérer nom, rôle et dates de tous les membres — un annuaire
nominatif public, pour une organisation de jeunes militants du climat.

La parade n'est pas de fermer le portail : un QR code que seul le Bureau peut
lire ne sert à rien, alors que c'est au partenaire en face qu'il doit
répondre. Le QR porte donc, en plus du numéro, un **jeton** = HMAC-SHA256 du
numéro tronqué à 10 caractères hexadécimaux (40 bits). Il n'est pas stocké :
il se recalcule.

| Requête | Réponse |
|---|---|
| `/verify/?id=…&c=<jeton>` — quelqu'un qui **scanne la carte** | Fiche complète : nom, rôle, statut, expiration |
| `/verify/?id=…` — quelqu'un qui **tape un numéro** | Existence et statut seuls, **aucun nom** |
| Énumération de `001` à `999` | Rien d'exploitable |

La **date d'adhésion n'est jamais renvoyée** : elle n'aide pas à authentifier
une carte et n'ajoute que de la donnée personnelle.

> Ce qui mérite un verrou, c'est une future vue d'administration pour le
> Bureau — lister les membres, voir e-mails et téléphones, suspendre une
> adhésion. Elle n'existe pas encore. Vérification publique et administration
> sont deux surfaces distinctes ; les confondre reviendrait à verrouiller la
> mauvaise.

> `info@yaac.network` **n'existe pas** — erreur de l'ancien guide Power
> Automate. Le code du site n'y a jamais fait référence : zéro occurrence
> dans `src/`, vérifié.

### 4. Déclarer le Pulse dans Chariow

Automation → Pulses → Add Pulse :

- **URL : `https://yaac.network/api/adhesion.php`** — l'URL complète du script,
  pas le domaine seul. Un Pulse pointé sur `www.yaac.network` livrerait ses
  événements à la page d'accueil, un fichier HTML statique : rien ne serait
  traité, et **aucune erreur ne serait visible côté Chariow**, puisque la page
  répond 200.
- Choisir entre `yaac.network` et `www.yaac.network`, et s'y tenir : si l'un
  redirige vers l'autre, la redirection peut transformer le POST en GET et
  vider le corps signé, ce qui ferait échouer la vérification de signature.
- Événements : `successful.sale`, `license.expired`, `license.revoked`
- Produit : « Carte de Membre YAAC »
- Copier le **Signing secret** de l'onglet Overview dans `config.php`

> **Chaque Pulse a son propre secret.** Si un Pulse a été recréé, c'est le
> secret du nouveau qu'il faut, et l'ancien Pulse est à supprimer — sinon il
> continue de poster dans le vide et pollue le journal Chariow avec des
> livraisons « réussies » qui n'ont rien traité.

### 5. Vérifier la syntaxe PHP sur le serveur

Ces fichiers n'ont **pas** pu être vérifiés en local : aucun interpréteur PHP
n'est installé sur la machine de développement. Avant la première vente :

```
for f in adhesion.php adhesion-init.php verify.php _lib.php _mail.php; do
  php -l "public_html/api/$f"
done
```

### 6. Test de bout en bout

1. Ouvrir `/devenir-membre/`, remplir le formulaire, valider.
2. Vérifier la table `candidature` : une ligne, `membre_id` à NULL.
3. Aller au bout du paiement Chariow.
4. Vérifier `webhook_livraison` : une ligne, `resultat = traite`.
5. Vérifier `membre` : une ligne, numéro `YAAC-2026-0NN`, et `candidature.membre_id`
   désormais renseigné.
6. Vérifier l'e-mail : objet, **6 000 FCFA**, lien carte, lien `/verify/`, lien
   WhatsApp.
7. Ouvrir `/verify/?id=<le numéro>` → « Carte valide ».
8. Rejouer le même Pulse depuis Chariow → réponse `deja_traite`, aucun second
   membre.
9. Resoumettre le formulaire avec le même e-mail → `deja_membre`, pas de
   second paiement proposé.

## Forme de la charge utile Chariow

Les noms de champs client (`first_name` / `last_name` / `name`…) sont lus de
façon tolérante, faute d'avoir pu observer une charge réelle.
`webhook_livraison.charge_utile` conserve le JSON brut de chaque livraison :
**le premier événement réel donnera la forme exacte**, et l'extraction pourra
être resserrée dessus.

Le `phone.country_code` est envoyé en ISO alpha-2 (`SN`, `BJ`…), lecture
littérale de « ISO country code » dans la documentation. À confirmer au premier
appel réel : si Chariow attend l'indicatif (`221`), c'est une ligne à changer
dans `adhesion-init.php`.

## Points restants

- **Les 16 membres sans numéro.** S'ils passent par `/devenir-membre/`, ils
  paieront 6 000 FCFA. S'ils en sont dispensés — ce sont des membres
  fondateurs — il faut soit un code de réduction Chariow à 100 %, soit un
  `INSERT` direct en base. Décision à prendre avant de les solliciter.
- **Le générateur de carte** remplit nom, rôle et date depuis les seuls
  paramètres d'URL, sans consultation ni signature : n'importe qui peut
  fabriquer un PDF d'apparence authentique. C'est `/verify/` qui fait foi.
  À reprendre pour qu'il interroge `/api/verify.php`.
- **Le badge est hors charte** : Segoe UI et `#1B5E30` / `#6AB04C` au lieu de
  Palanquin / Roboto et `#006738` / `#87BD43`.
- **`base` dans `astro.config.mjs`** vaut `/YAAC` pour GitHub Pages. À passer
  à `/` lors de la bascule sur Hostinger, sinon les points d'entrée seront
  appelés sous `/YAAC/api/…`.
- **Le numéro de membre n'est pas un secret.** Imprimé sur la carte, encodé
  dans le QR, séquentiel donc énumérable. `/verify/` n'expose délibérément que
  nom, rôle, statut et dates — jamais e-mail, téléphone ni montant. Cesser de
  le présenter comme un « PIN à conserver précieusement », ce que faisait
  l'ancien e-mail.

## Wave : chaîne automatique (API Checkout)

Même chaîne que Chariow : le paiement déclenche l'adhésion, sans intervention.

```
/devenir-membre/  — le visiteur choisit Wave
   │  POST /api/adhesion-init.php  { …, paiement: "wave" }
   │  → candidature écrite
   │  → POST https://api.wave.com/v1/checkout/sessions
   │       amount "6000", currency XOF, client_reference = jeton
   │  → renvoie wave_launch_url ; le navigateur y va
   ▼
Wave — le visiteur paie 6 000 FCFA (montant fixé par le serveur)
   │  retour sur /fr/adhesion-confirmee/ (success_url)
   │  webhook checkout.session.completed
   ▼
/api/wave-webhook.php
   ├─ vérifie Wave-Signature (t=…,v1=… ; HMAC-SHA256 de t + corps ; < 5 min)
   ├─ dédoublonne sur l'id d'événement (webhook_livraison, préfixe wave:)
   ├─ contrôle payment_status = succeeded, XOF, montant ≥ 6 000
   ├─ retrouve la candidature par client_reference
   ├─ attribue le numéro YAAC, écrit le membre (chariow_sale_id = wave:<transaction>)
   └─ envoie le même e-mail de bienvenue et de carte que Chariow
```

Le lien marchand statique (`pay.wave.com/m/…`) ne convient pas : il ne porte
aucune référence de candidature et Wave ne lui documente pas de webhook.

### Mise en service

Dans Wave Business → Développeurs (business.wave.com/dev-portal, compte Admin) :

1. **Clé API** avec accès « Checkout API » → `wave.api_key` dans `config.php`.
2. **Webhook** : URL `https://yaac.network/api/wave-webhook.php`, stratégie
   « Signing Secret », événement `checkout.session.completed` → secret dans
   `wave.webhook_secret`.
3. Les deux valeurs ne s'affichent qu'une fois. Elles vont dans `config.php`
   sur le serveur, jamais dans le dépôt (public) ni dans un message.
4. Passer `wave.apiActive` à `true` dans `src/data/paiement.ts` et publier :
   la page annonce alors une carte envoyée « tout de suite » par Wave au lieu
   de « sous 48 heures ».

Sans ces deux valeurs, Wave retombe sur la validation d'un clic décrite
ci-dessous, et rien ne casse.

## Orange Money (et Wave sans API) : validation d'un clic

Le lien Wave est statique, au montant exact (6 000 FCFA). Mais ni ce lien ni un
transfert Orange Money ne disent au site QUI a payé : il n'y a pas de webhook.
Envoyer la carte sur un simple « J'ai payé » la donnerait à quiconque clique.
Le trésorier valide donc d'un clic, ce qui produit le même résultat que Chariow
(numéro YAAC + e-mail de carte). Le membre n'a aucun code de transaction à
saisir.

```
/devenir-membre/  — le visiteur choisit Wave ou Orange Money
   │  POST /api/adhesion-init.php  { …, paiement: "wave" | "om" }
   │  → candidature écrite, renvoie { jeton } au lieu d'une URL Chariow
   ▼
La page affiche le bouton Wave (lien statique 6 000 FCFA) ou le numéro OM + #144#
   │  le visiteur paie, puis clique « J'ai payé » en confirmant le numéro
   │  qui a payé (pré-rempli avec celui du formulaire)
   │  POST /api/paiement-declare.php  { jeton, mode, payeur }
   ▼
E-mail à `paiement.notifier` : nom, numéro qui a payé, lien signé
   │  le trésorier retrouve ce numéro dans Wave Business / OM
   ▼
/api/valider.php  — GET : page de confirmation (ne crée rien)
                  — POST : crée le membre, envoie la carte
```

- `membre.chariow_sale_id` reçoit `wave:<jeton>` ou `om:<jeton>` : l'index
  unique empêche de valider deux fois la même candidature. Aucune migration.
- Le GET de `valider.php` ne fait rien, à dessein : les messageries ouvrent
  les liens des e-mails pour les analyser.
- Le lien Wave et le numéro OM sont publics et se règlent dans
  `src/data/paiement.ts`. Lien Wave vide : l'option Wave n'est pas proposée.
- `config.php` (serveur) : ajouter le bloc `paiement` de `config.example.php`.
  Sans lui, les déclarations partent à `mail.reply_to` et le montant vaut 6 000.

## Identité du candidat (depuis le 02/12/2026)

Depuis que YAAC accueille des personnes hors du réseau des fondateurs, le
formulaire exige une **motivation** (30 caractères minimum), une **pièce
d'identité** (CNI, passeport, carte consulaire, titre de séjour ou permis ;
JPG, PNG, WebP ou PDF, 6 Mo maximum) **en cours de validité**, avec sa
**date d'expiration**, une **photo** du candidat et son
**consentement** explicite à leur conservation.

```
/devenir-membre/  — envoi multipart (photos compressées à 2000 px dans le navigateur)
   │  POST /api/adhesion-init.php
   │  → contrôle : signature binaire du fichier, taille, dimensions >= 300 px
   │  → fichiers rangés HORS de public_html (pieces.dossier), nom aléatoire,
   │    images réencodées par GD (métadonnées GPS effacées)
   │  → candidature écrite avec piece_type, piece_fichier, photo_fichier
   │  → e-mail « Nouvelle demande d'adhésion » au bureau (paiement.notifier),
   │    avec motivation et liens signés valables 30 jours
   ▼
/api/piece.php?j=…&r=identite|photo&e=…&s=…   (lien signé, expirant, jamais en cache)
/api/valider.php                               (photo, pièce et motivation affichées
                                                avant de valider un paiement Wave/OM)
```

### Mise en service (dans cet ordre)

1. **Base** : exécuter `db/migration-2026-12-identite.sql` dans phpMyAdmin.
   Sans ces colonnes, le formulaire échoue : à faire AVANT la publication.
2. **config.php** sur le serveur : ajouter le bloc `pieces` de
   `config.example.php` (dossier hors de public_html).
3. **Cron Hostinger** (quotidien) : `php ~/public_html/api/_purger_pieces.php`.
   Règles de conservation (depuis le 05/12/2026) : pièce et photo sont gardées
   **tant que la personne est membre et que sa pièce est valide**, pour la
   sécurité de la gestion des biens de l'association.
   - demande jamais approuvée : pièce et photo supprimées après 3 mois ;
   - pièce expirée (date saisie dans le formulaire) : pièce supprimée, photo gardée ;
   - adhésion terminée (statut non actif ou `date_expiration` dépassée, plus
     `grace_fin_adhesion_mois`, 0 par défaut) : pièce et photo supprimées.

### Protection des données

Pièces d'identité et photos sont des données personnelles. Au Sénégal, leur
traitement relève de la loi n° 2008-12 et de la CDP (Commission de protection
des données personnelles) ; au Bénin, de l'APDP. Une déclaration du
traitement auprès de la CDP est à prévoir. Le formulaire informe le candidat
de la finalité, de la durée de conservation et de son droit de suppression.

## Approbation systématique par le bureau (depuis le 03/12/2026)

Le paiement est réglé à l'inscription et n'est pas remboursable (annoncé dans
le formulaire et dans la case des statuts). La carte, elle, ne part qu'après
la vérification de l'identité, quel que soit le moyen de paiement :

| Moyen | Paiement constaté par | Carte envoyée par |
|---|---|---|
| Carte bancaire (Chariow) | webhook `adhesion.php` → `candidature.paye_le` | clic « Approuver » sur `valider.php?m=chariow` |
| Wave en ligne (API) | webhook `wave-webhook.php` → `candidature.paye_le` | clic « Approuver » sur `valider.php?m=wave_api` |
| Wave manuel, Orange Money | le trésorier (`valider.php?m=wave|om`) | le même clic, qui vaut paiement ET identité vérifiés |

Le numéro YAAC n'est attribué qu'à l'approbation. Une vente Chariow sans
formulaire ouvre un dossier sans pièce : le bureau est averti de les demander.
Un candidat payé en attente qui resoumet le formulaire est arrêté
(`en_attente_approbation`) pour ne pas payer deux fois.

Demandes payées en attente : `SELECT prenom, nom, email, paiement_mode, paye_le
FROM candidature WHERE paye_le IS NOT NULL AND membre_id IS NULL;`

## Carte fabriquée par le site et tableau de bord du bureau (depuis le 05/12/2026)

Le bureau n'a pas de stock de cartes. À l'approbation, le site **fabrique la
carte** avec les informations du registre et la photo envoyée avec la demande,
l'**archive** hors de `public_html`, et la **joint à l'e-mail de bienvenue**
(reformulé, même lien WhatsApp qu'avant). Le membre ne passe plus par `/badge/`.

```
Approbation (bureau.php ou valider.php)
   │  yaac_creer_membre_manuel()  → numéro YAAC, membre.photo_fichier
   │  yaac_delivrer_carte()       (_carte.php)
   │     → dessin GD : recto (photo, nom, rôle, numéro, dates, QR de vérification)
   │                   + verso (devise, cachet, références légales)
   │     → <pieces.dossier>/cartes/YAAC-AAAA-NNN.png  (recto + verso, téléphone)
   │       <pieces.dossier>/cartes/YAAC-AAAA-NNN.pdf  (2 pages 53,98 × 85,6 mm, impression)
   │     → e-mail de bienvenue, PNG + PDF en pièces jointes
   ▼
membre.carte_generee_le, carte_envoyee_le, carte_erreur
```

Si la carte ne peut pas être dessinée (GD absent sur le serveur, photo
illisible…), l'e-mail part quand même avec l'ancien lien `/badge/`, et l'erreur
s'affiche dans le tableau de bord.

QR code : encodeur maison `_qr.php` (pas de composer). Polices Palanquin, Roboto
et Montserrat Alternates (licences libres), logo et cachet : `_ressources/`,
fermé au web.

### Tableau de bord : `https://yaac.network/api/bureau.php`

| Onglet | Contenu | Action |
|---|---|---|
| Paiements à vérifier | « J'ai payé » Wave / OM : numéro payeur, date | Paiement reçu / Rien reçu |
| À approuver | payé : photo, pièce (et sa validité), motivation | Approuver et envoyer la carte / Refuser (motif) |
| Membres | statut, validité, carte envoyée, archive PDF / image | Envoyer ou renvoyer la carte, ajouter ou changer la photo |
| Inscriptions en cours | formulaires des 30 derniers jours sans paiement | Relancer par e-mail |
| Journal | qui a fait quoi, quand | — |

- **Connexion** : adresse e-mail listée dans `bureau.emails` (config.php), puis
  code à 6 chiffres envoyé par e-mail, valable 10 minutes (5 essais). Session
  fermée après 2 h sans activité, 12 h au plus. Pas de mot de passe.
- **Mêmes droits pour tous** les membres du bureau ; chaque action est notée
  dans `bureau_journal` avec l'adresse connectée.
- **Membres inscrits avant le site** : ajouter leur photo depuis l'onglet
  Membres, puis « Envoyer la carte ».
- Les liens signés reçus par e-mail (`valider.php`) restent valables : c'est la
  solution de secours.
- Un refus n'envoie rien au candidat (le paiement n'est pas remboursable) :
  le bureau le contacte lui-même.

### Mise en service (en plus des étapes de l'identité ci-dessus)

1. `db/migration-2026-12-identite.sql` contient aussi les ajouts du 05/12/2026 :
   une seule exécution dans phpMyAdmin suffit.
2. `config.php` sur le serveur : ajouter le bloc `bureau` (adresses du bureau).
3. Vérifier que PHP a l'extension **GD avec FreeType** (hPanel → Avancé →
   Configuration PHP → Extensions : `gd`). Sans elle, les e-mails partent avec
   le lien `/badge/` au lieu de la carte.
4. Le cron de purge supprime aussi la photo du membre et ses cartes archivées
   à la fin de l'adhésion.

## Photo de face : double contrôle (depuis le 05/12/2026)

1. **Dans le navigateur du candidat** (`public/js/photo-visage.js`) : MediaPipe
   Face Detector (Google, Apache 2.0, chargé depuis jsDelivr ; la photo ne quitte
   pas l'appareil). Refuse : aucun visage, plusieurs personnes, visage trop petit
   (photo de loin), visage pas de face, tête penchée, photo trop sombre ou trop
   claire. La photo acceptée est **recadrée en carré autour du visage** : c'est
   ce carré qui est envoyé et qui va sur la carte. Seuils réglés sur de vraies
   photos ; règles figées par `tests/visage.test.mjs`. Si le détecteur ne se
   charge pas (réseau), la photo passe et `candidature.photo_controle = 'indispo'`.
   Ce contrôle se contourne : il évite les erreurs de bonne foi.
2. **Par le bureau** (la garantie) : case obligatoire « Photo de face, visage
   net, même personne que sur la pièce » pour approuver (tableau de bord et
   lien `valider.php`). Bouton « Demander une autre photo » : e-mail au candidat
   avec un lien signé valable 14 jours vers `/api/nouvelle-photo.php` (même
   contrôle automatique) ; la demande reste dans « À approuver », approbation
   bloquée jusqu'à réception, sans nouveau paiement.
