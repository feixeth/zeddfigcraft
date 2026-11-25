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

3. Dans **Administration › Maquettes (FigCraft)**, cliquer **Tester l'éditeur dans ce navigateur** : les quatre points
   doivent être verts (page servie, wasm en `application/wasm`, compression, démarrage de FigCraft). C'est la vérification
   que le serveur web sert bien les fichiers statiques de l'app.

**Apache** : rien à ajouter si l'`.htaccess` de Nextcloud est actif (`AllowOverride All`) : il sert `.wasm` en
`application/wasm`, et le `.htaccess` de `figcraft-web/` règle le cache. Vérifier que `mod_deflate` compresse
`application/wasm` (sinon 25 Mo au lieu de 10 par ouverture, le test le signale).

**HTTPS** obligatoire hors `localhost` pour WebGPU (FigCraft retombe sinon sur WebGL 2).

**Mise à jour** : même chose avec la nouvelle archive, puis `php occ upgrade`.

## Développement

```bash
make help
```

| Commande | Effet |
|---|---|
| `make dev` | Nextcloud + MariaDB dans Docker, app activée — http://localhost:8097 (admin / admin). `NC_VERSION=33 make dev` pour une autre version. Récupère la build FigCraft si elle manque. |
| `make build` / `make watch` | Compile le frontend dans `js/` |
| `make fetch-figcraft` | Remet dans `figcraft-web/` la build web FigCraft épinglée |
| `make test` | PHPUnit + vitest, sans Nextcloud |
| `make check` | Contrôle statique + tests, avant de commiter |
| `make dist` | Archive `build/zeddfigcraft-<version>.tar.gz` (build FigCraft incluse) |
| `make l10n` | Chaque texte de l'interface est traduit dans `l10n/fr.json` (`make l10n-js` régénère `fr.js`) |
| `tests/api.sh` | 53 scénarios de l'API contre l'instance de dev (vrais utilisateurs, partages, versions, limites) |

## La build web FigCraft

`figcraft-web/` n'est **jamais commité** (environ 25 Mo de wasm). `FIGCRAFT_VERSION` épingle la release utilisée : version, tag,
commit, SHA-256 du zip publié, et SHA-256 de `ATTRIBUTION.md` et `LICENSE-brand.txt` (absents du zip, pris au commit du tag).

```bash
scripts/fetch-figcraft-web.sh
```

télécharge `figcraft-web-<version>.zip` depuis les releases GitHub de `storytold/figcraft`, refuse tout écart de SHA-256 ou toute
entrée hors de `figcraft-web-<version>/`, vérifie le contenu (un seul `.wasm`, URLs relatives, licences) puis remplace
`figcraft-web/` d'un coup. Un échec laisse l'ancienne build en place.

### Monter de version

```bash
scripts/fetch-figcraft-web.sh --update 0.19.0
```

prend le SHA-256 dans le `SHA256SUMS.txt` de la release et le commit du tag, installe la build, puis réécrit `FIGCRAFT_VERSION`.
Ensuite : relire le contrat host mode (`crates/web-host` de `storytold/craft-libs`, à la rev épinglée par
`apps/figcraft-web/Cargo.toml`), refaire les scénarios de test, puis commiter `FIGCRAFT_VERSION`.

### Construire soi-même (option B)

```bash
scripts/fetch-figcraft-web.sh --build ../figcraft
```

demande `cargo`, `trunk`, la cible `wasm32-unknown-unknown` et `craft-fonts` cloné à côté de `figcraft`. `make dist` refuse une telle
build (seule la release épinglée part en production). Ce chemin n'a pas encore été essayé.

### Servir la build

Les fichiers sont servis **en statique** par le serveur web, depuis le dossier de l'app (`/custom_apps/zeddfigcraft/figcraft-web/`),
donc sur la même origine que Nextcloud, ce que le host mode exige. Vérifié sur l'Apache de l'image `nextcloud:35-apache` :
`.wasm` en `application/wasm`, gzip, aucune CSP sur ces fichiers, `X-Frame-Options: SAMEORIGIN`. Le `.htaccess` livré par FigCraft
dans `figcraft-web/` règle le cache (`no-cache` sur `index.html`).

Vérifié aussi sur `nextcloud:33-apache` (33.0.11) : mêmes en-têtes.

nginx (**non vérifié**) : la configuration de la documentation Nextcloud devrait servir `.wasm` en `application/wasm` et
`index.html` par `try_files $uri` ; à contrôler sur une vraie instance, ainsi que `gzip_types application/wasm`.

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

## API fichiers

Routes de l'app, protégées par le jeton CSRF de Nextcloud (en-tête `requesttoken`, ajouté par `@nextcloud/axios`) et par les
droits de l'utilisateur, vérifiés à chaque requête dans sa propre vue des fichiers (partages reçus compris). Erreurs en JSON :
`{"error": "<code>", "message": "…"}`.

| Route | Réponse |
|---|---|
| `GET /apps/zeddfigcraft/api/file/{fileId}` | Octets du fichier, `ETag`. 404 hors de portée, 413 au-delà de la limite. |
| `GET /apps/zeddfigcraft/api/file/{fileId}/meta` | `fileId`, `name`, `path`, `folderId`, `etag`, `mtime`, `size`, `canUpdate`, `canCreateInFolder` |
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
