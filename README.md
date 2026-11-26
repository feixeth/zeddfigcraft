# Maquettes (FigCraft) — `zeddfigcraft`

App Nextcloud de [ZEDD](https://zedd.fr) : ouvrir, modifier et enregistrer des maquettes `.figcraft` directement dans Nextcloud.
L'édition se fait dans la build web **officielle et non modifiée** de [FigCraft](https://github.com/storytold/figcraft),
chargée dans une iframe de même origine et pilotée par son « host mode » (`?host=parent` + `postMessage`).
Les fichiers restent dans Nextcloud : partages, versions et droits fonctionnent comme pour tout fichier.

- Nextcloud 33 à 36, PHP 8.2+.
- Niveau 1 : une personne édite à la fois (garde-fou par etag, verrou files_lock si présent).
  L'édition simultanée en direct (`figcraft-server`) n'est pas couverte.

## Licences et marques

- Code de l'app : AGPL-3.0-or-later, © ZEDD.
- FigCraft : double licence MIT **ou** Apache-2.0, © ArtCraft Team and FigCraft contributors.
  La build embarquée garde ses fichiers `LICENSE-MIT`, `LICENSE-APACHE`, `NOTICE`, `ATTRIBUTION.md` et les licences OFL de ses polices
  dans `figcraft-web/`.
- Les marques ArtCraft (nom, logo) ne sont pas open source : l'app a son propre nom et sa propre icône, et ne se présente pas
  comme soutenue par ArtCraft. Si un jour on modifie FigCraft, il faudra retirer ses marques de la build.

## Installer sur un serveur

1. Construire l'archive (build FigCraft épinglée incluse, vérifiée par SHA-256) :

   ```bash
   make dist
   ```

2. Sur le serveur, en tant qu'utilisateur PHP de Nextcloud, la décompresser dans le dossier des apps
   (`custom_apps/` ou `apps/`), puis activer l'app :

   ```bash
   tar -xzf zeddfigcraft-<version>.tar.gz -C /chemin/vers/nextcloud/custom_apps
   ```

   ```bash
   php occ app:enable zeddfigcraft
   ```

   L'activation enregistre le type `.figcraft` (`config/mimetypemapping.json`, `config/mimetypealiases.json`) et met à
   jour les fichiers déjà présents.

3. Dans **Administration › Maquettes (FigCraft)**, cliquer **Tester l'éditeur dans ce navigateur** : les cinq points
   doivent être verts (page servie, protection CSP, wasm en `application/wasm`, compression, démarrage de FigCraft). C'est
   la vérification que le serveur web sert bien les fichiers statiques de l'app, et qu'aucun proxy ne retire la CSP de la
   page de l'éditeur.

**Apache** : rien à ajouter si l'`.htaccess` de Nextcloud est actif (`AllowOverride All`) : il sert `.wasm` en
`application/wasm`, et le `.htaccess` de `figcraft-web/` règle le cache. Vérifier que `mod_deflate` compresse
`application/wasm` (sinon 25 Mo au lieu de 10 par ouverture, le test le signale).

**HTTPS** obligatoire hors `localhost` pour WebGPU (FigCraft retombe sinon sur WebGL 2).

**Mise à jour** : **supprimer d'abord l'ancien dossier de l'app**, puis décompresser la nouvelle archive et lancer
`php occ upgrade`. Décompressée par-dessus l'ancien dossier, une version laisse les fichiers que la nouvelle n'a plus.
Depuis 0.9.0, la mise à jour supprime d'elle-même l'ancien `figcraft-web/index.html`, qui servirait FigCraft sans sa
protection. Si elle n'y arrive pas (dossier non modifiable), l'administration de l'app le signale.

## Développement

```bash
make help
```

| Commande | Effet |
|---|---|
| `make dev` | Nextcloud + MariaDB dans Docker, app activée — http://localhost:8097 (admin / admin), joignable depuis cette machine seulement. `NC_VERSION=33 make dev` pour une autre version. Récupère la build FigCraft si elle manque. |
| `make build` / `make watch` | Compile le frontend dans `js/` |
| `make fetch-figcraft` | Remet dans `figcraft-web/` la build web FigCraft épinglée |
| `make test` | PHPUnit + vitest, sans Nextcloud |
| `make check` | Contrôle statique + tests, avant de commiter |
| `make dist` | Archive `build/zeddfigcraft-<version>.tar.gz` (build FigCraft incluse) |
| `make l10n` | Chaque texte de l'interface est traduit dans `l10n/fr.json` (`make l10n-js` régénère `fr.js`) |
| `tests/api.sh` | 72 scénarios contre l'instance de dev (vrais utilisateurs, partages, partages sans téléchargement, page de l'éditeur et sa CSP, versions, limites) |

## La build web FigCraft

`figcraft-web/` n'est **jamais commité** (environ 25 Mo de wasm). `FIGCRAFT_VERSION` épingle la release utilisée : version, tag,
commit, SHA-256 du zip publié, et SHA-256 de `ATTRIBUTION.md` et `LICENSE-brand.txt` (absents du zip, pris au commit du tag).

```bash
scripts/fetch-figcraft-web.sh
```

télécharge `figcraft-web-<version>.zip` depuis les releases GitHub de `storytold/figcraft`, refuse tout écart de SHA-256 ou toute
entrée hors de `figcraft-web-<version>/`, vérifie le contenu (un seul `.wasm`, URLs relatives, licences) puis remplace
`figcraft-web/` d'un coup. Un échec laisse l'ancienne build en place.

Un seul changement de forme : le `index.html` de la build est rangé dans `figcraft-web/host-page.json` (`{"html": "…"}`), pour
qu'aucun serveur web ne le serve jamais comme une page (voir « Servir la build »).

### Monter de version

FigCraft s'exécute sur l'origine de Nextcloud, avec la session de l'utilisateur : une build compromise agirait en son nom,
et la CSP de la page ne l'arrête pas (le cadre atteint la page parente). Une montée de version est donc une relecture.

1. **Signature.** La CI de FigCraft signe `SHA256SUMS.txt` (clé `568DC1F68F8FAECC797F3C7B006DAF6BB0EF334E`), mais FigCraft
   ne publie pas cette clé publique (ni sur keys.openpgp.org, ni dans le dépôt, ni dans les paquets, vérifié le 26/11/2026).
   Le jour où elle l'est par une source fiable, la ranger dans `scripts/figcraft-release-key.asc` : `--update` vérifie alors
   la signature avec `gpgv` et refuse une release qu'il ne vérifie pas. D'ici là, `--update` refuse par défaut.
2. **Vérifications à la main** avant de lancer la mise à jour :
   - la release est publiée par la CI de `storytold/figcraft` (auteur `github-actions[bot]`), au tag attendu, et ses notes
     ne surprennent pas ;
   - relire le diff entre l'ancien et le nouveau tag pour `apps/figcraft-web/` (pont hôte, `query.rs`, `web.rs`) et les
     serveurs ou URLs codés en dur (`DEFAULT_SERVER`, `open_url`) ;
   - le contrat host mode (`crates/web-host` de `storytold/craft-libs`, à la rev épinglée par `apps/figcraft-web/Cargo.toml`).
3. **Mise à jour** :

   ```bash
   ALLOW_UNSIGNED=1 scripts/fetch-figcraft-web.sh --update 0.19.0
   ```

   Le script vérifie que le SHA-256 de `SHA256SUMS.txt` est celui que GitHub a calculé à l'envoi du zip, installe la build
   puis réécrit `FIGCRAFT_VERSION`.
4. **Tests** : `make check`, `tests/api.sh` sur NC 35 et 33, l'éditeur dans le navigateur et le test de l'administration
   (5 lignes vertes, dont « Protection »), puis commiter `FIGCRAFT_VERSION`.

### Construire soi-même (option B)

```bash
scripts/fetch-figcraft-web.sh --build ../figcraft
```

demande `cargo`, `trunk`, la cible `wasm32-unknown-unknown` et `craft-fonts` cloné à côté de `figcraft`. `make dist` refuse une telle
build (seule la release épinglée part en production). Ce chemin n'a pas encore été essayé.

### Servir la build

**La page** de l'iframe est servie par Nextcloud : `/apps/zeddfigcraft/frame` (`FrameController`, utilisateurs connectés
seulement). Elle reprend le `index.html` de la build, ses URLs relatives réécrites vers le dossier de la build, avec une
**Content-Security-Policy stricte** (`FramePage`) :

```
default-src 'none'; base-uri 'none'; script-src 'self' 'sha256-<script inline>' 'wasm-unsafe-eval';
style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self';
frame-ancestors 'self'; worker-src 'self' blob:; form-action 'none'
```

FigCraft tourne sur l'origine de Nextcloud (le host mode l'exige) : la page ne reçoit que ce dont l'éditeur a besoin.
Surtout, `connect-src 'self'` empêche le partage en ligne de FigCraft (« Partager ▸ En ligne », codes d'accès) de joindre
son serveur public `collab.craftapps.dev`, ce qui sortirait une maquette de Nextcloud. Le jour où un `figcraft-server`
interne (niveau 2) sera servi sous l'hôte Nextcloud, il reste dans `'self'`.

**Les fichiers** (`.js`, `.wasm`) sont servis **en statique** par le serveur web, depuis le dossier de l'app
(`/custom_apps/zeddfigcraft/figcraft-web/`). Vérifié sur l'Apache des images `nextcloud:35-apache` et `nextcloud:33-apache` :
`.wasm` en `application/wasm`, gzip (le `.htaccess` livré par FigCraft l'active), `X-Frame-Options: SAMEORIGIN`. Les règles
de Nextcloud ne servent pas `host-page.json` (404).

nginx : vérifié le 26/11/2026 avec la configuration officielle des exemples Docker de Nextcloud (`nextcloud:35-fpm` +
`nginx`) : `.wasm` en `application/wasm`, gzip, pas de `index.html` (404), `host-page.json` servi en `application/json`
(jamais en HTML), `tests/api.sh` 72/72. Le test de l'administration vérifie aussi que la CSP arrive bien au navigateur.

## Intégration à Nextcloud

- **Type de fichier** : `.figcraft` → `application/x-figcraft`. À l'installation (et à chaque mise à jour), l'app ajoute ses
  entrées dans `config/mimetypemapping.json` et `config/mimetypealiases.json` en gardant celles de l'admin, puis met à jour le
  cache des fichiers déjà présents. L'icône est celle « dessin » du cœur (`x-office-drawing`) : une icône dédiée imposerait
  d'écrire dans `core/img/`, ce que le contrôle d'intégrité signalerait. Désactiver l'app retire ses entrées (Nextcloud lance
  l'étape de désinstallation à chaque désactivation) ; la réactiver les remet.
- **Fichiers** : « Ouvrir dans Maquettes » est l'action par défaut des `.figcraft` (pas des `.json`, trop génériques ; l'éditeur
  sait les ouvrir par sa route). Le nom du type et l'icône sont aussi donnés à la liste de Fichiers dans la page, sans
  `occ maintenance:mimetype:update-js`.
- **Nouvelle maquette** : « New mockup » dans le menu Nouveau de Fichiers. Nextcloud demande le nom, propose les
  `.figcraft` du dossier Modèles de l'utilisateur s'il en a, crée le fichier puis l'ouvre dans l'éditeur. Sans modèle, le
  fichier reçoit `assets/blank.figcraft`, une maquette vide enregistrée par FigCraft (un `document.json` écrit à la main
  est refusé). Un `.figcraft` de 0 octet, d'où qu'il vienne, s'ouvre aussi comme maquette vide.
- **Aperçus** : Fichiers montre la miniature `thumbnail.png` que FigCraft range dans le `.figcraft`, quand il y en a une
  (pas pour une maquette vide). Seule cette entrée est lue, bornée en taille et en taux de compression.
- **Verrouillage** (option, désactivée par défaut, avec l'application Verrouillage de fichiers) : la page pose un verrou
  utilisateur sur le fichier une fois chargée, le rafraîchit toutes les 2 minutes et le relâche en partant. Les autres
  ouvrent le fichier en lecture seule (« X modifie ce fichier ») et ne peuvent pas l'écrire, même par WebDAV.
  ⚠️ Par défaut files_lock ne fait **jamais** expirer un verrou : réglez
  `occ config:app:set files_lock lock_timeout --value=60 --type=integer` (minutes) pour qu'un navigateur planté ne
  bloque pas un fichier indéfiniment. Sans verrouillage, le contrôle d'etag empêche tout écrasement silencieux.
- **Éditeur** : `/apps/zeddfigcraft/edit/{fileId}`, pour tout fichier `.figcraft` ou `.json` que l'utilisateur peut lire dans
  sa propre vue (ses fichiers, partages reçus, dossiers d'équipe). Sinon 404, sans distinguer « absent » et « pas à vous ».
- **Partages sans téléchargement** (attribut de partage « autoriser le téléchargement » décoché) : l'app suit Nextcloud.
  Le contenu reste consultable (sauf si l'admin a désactivé `shareapi_allow_view_without_download` : le fichier est alors
  introuvable pour l'app, comme pour WebDAV), mais rien ne sort du fichier : ni Enregistrer sous, ni copie, ni export, ni
  copie de conflit ; un bandeau l'explique. Si le partage permet la modification, les enregistrements vont dans le fichier
  lui-même.

## API fichiers

Routes de l'app, protégées par le jeton CSRF de Nextcloud (en-tête `requesttoken`, ajouté par `@nextcloud/axios`) et par les
droits de l'utilisateur, vérifiés à chaque requête dans sa propre vue des fichiers (partages reçus compris). Erreurs en JSON :
`{"error": "<code>", "message": "…"}`.

| Route | Réponse |
|---|---|
| `GET /apps/zeddfigcraft/api/file/{fileId}` | Octets du fichier, `ETag`. 404 hors de portée, 413 au-delà de la limite. |
| `GET /apps/zeddfigcraft/api/file/{fileId}/meta` | `fileId`, `name`, `path`, `folderId`, `etag`, `mtime`, `size`, `canUpdate`, `canCreateInFolder`, `canDownload` |
| `PUT /apps/zeddfigcraft/api/file/{fileId}` + `If-Match: "<etag>"` | 200 + nouvelles métadonnées. 428 sans `If-Match`, **409** si le fichier a changé (le corps contient `file`, l'état actuel), 403 lecture seule, 423 verrouillé, 413 trop gros, 400 corps vide ou qui n'est pas un document. |
| `PUT /apps/zeddfigcraft/api/folder/{folderId}/file?name=…&kind=document\|export` | 201 + métadonnées du fichier créé, sous le nom demandé ou avec ` (2)`, ` (3)`… Jamais d'écrasement. `document` = `.figcraft`/`.json` (Save As), `export` = le reste. |

**PUT et pas POST pour créer** : PHP jette un corps POST au-delà de `post_max_size` (souvent quelques Mo sur un serveur courant) ;
un corps PUT n'est borné que par la limite de l'app.

**Limite de taille** : `occ config:app:set zeddfigcraft max_file_size_mb --value=100 --type=integer` (défaut 100, de 1 à 512 :
FigCraft n'ouvre pas plus de 512 Mo dans le navigateur). Réglage dans l'administration à l'étape 8.

Scénarios contre l'instance de dev (utilisateurs `admin`, `bob` créé au besoin) :

```bash
tests/api.sh
```

```bash
NC_URL=http://localhost:8133 COMPOSE_PROJECT_NAME=zfc33 tests/api.sh
```

## Enregistrement

FigCraft remet ses fichiers à la page par `figcraft:save` ; `src/saveManager.ts` décide où ils vont :

| Message | Ce que fait l'app |
|---|---|
| `saveAs: false`, nom du document (casse ASCII ignorée) | Écrase le fichier avec `If-Match` |
| `saveAs: true` | Crée le fichier dans le dossier, qui devient le document (URL et nom suivent) |
| autre nom, `saveAs: false` | Export ou copie, créé à côté (` (2)` au besoin), jamais d'écrasement |

FigCraft n'a pas de dialogue « Enregistrer sous » dans le navigateur : il nomme le fichier d'après le document. FigCraft
se croit enregistré dès qu'il a posté le message ; l'app garde donc son propre état, les octets jusqu'au succès, et un
garde-fou de sortie. Un seul envoi à la fois.

## Scénarios manuels

Vérifiés sur Nextcloud 35.0.3 et 33.0.11 (Chromium) au 25/11/2026 (« New mockup » : NC 35 sans modèle, NC 33 avec) :

| Scénario | État |
|---|---|
| Ouvrir un `.figcraft` depuis Fichiers | OK |
| Nouveau › New mockup → nom, création, ouverture dans l'éditeur, Ctrl+S sur place | OK |
| Nouveau › New mockup avec un `.figcraft` dans Modèles → sélecteur, contenu du modèle | OK |
| `.figcraft` de 0 octet → maquette vide, Ctrl+S l'écrit | OK |
| Ctrl+S → fichier mis à jour, nouvelle version | OK |
| Save As → nouveau fichier, le Save suivant le cible | OK |
| Export PNG → fichier créé à côté | OK |
| Fichier modifié ailleurs → dialogue de conflit, copie ou écrasement | OK (NC 35 ; 409 vérifié sur NC 33 par `tests/api.sh`) |
| Envoi en échec → « Non enregistré », Réessayer | OK (réseau coupé simulé) |
| Fermer avec un envoi en échec → avertissement | OK |
| Partage en lecture seule → bandeau ; Ctrl+S → choix du dossier, copie qui devient la cible, original intact | OK (NC 35) |
| Bouton Partager → Fichiers, panneau Partage ouvert | OK (NC 35) |
| Réglages d'administration enregistrés ; test de l'éditeur (page, wasm, compression, démarrage) | OK (NC 35 et 33) |
| Interface en français (éditeur, Fichiers, administration) | OK |
| Aperçus des maquettes dans Fichiers (miniature, icône pour une maquette vide) | OK (NC 35) |
| Verrouillage : l'autre utilisateur est en lecture seule et refusé (423) ; relâché à la fermeture ; tient aux rechargements | OK (NC 35 ; files_lock absent de NC 33, interrupteur grisé) |
| Navigateur sans WebGL2/WebGPU → message lisible | OK (message `figcraft:failed` envoyé depuis l'iframe) |
| Archive `make dist` installée dans un Nextcloud neuf → API 53/53, test de l'éditeur 4/4 | OK (NC 35) |
| Aucune erreur CSP ; wasm en `application/wasm` compressé | OK |

Vérifiés au 26/11/2026 (version 0.9.0), par un scénario automatisé (connexion, ouverture d'une maquette, Cmd+S, CSP, refus
du serveur public de FigCraft, bandeau d'un partage sans téléchargement) et `tests/api.sh` :

| Environnement | `tests/api.sh` | Firefox 160 (headless, WebGL 2) | WebKit 27.2 (moteur de Safari, Playwright) | Chromium |
|---|---|---|---|---|
| NC 35.0.3, Apache | 72/72 | 7/7 | 7/7 | OK (à la main) |
| NC 33.0.11, Apache | 72/72 | — | — | OK (à la main) |
| NC 35.0.3, nginx, archive 0.9.0 installée | 72/72 | 7/7 | 7/7 | — |
| NC 36.0.0 dev (nightly du 25/11), archive 0.9.0 installée | 72/72 | 7/7 | 7/7 | — |

Pas encore vérifiés : le vrai Safari (il faut activer « Autoriser l'automatisation à distance », ce qui demande un mot de
passe administrateur du Mac), Firefox avec WebGPU, et la version finale de Nextcloud 36 (pas encore publiée).
