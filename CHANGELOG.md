# Changelog

## 0.8.0 — 2026-11-25

- Verrouillage optionnel avec l'application Verrouillage de fichiers (files_lock), désactivé par défaut : verrou
  utilisateur pris par la page une fois chargée, rafraîchi toutes les 2 minutes, relâché à la fermeture (requête
  keepalive) et déplacé avec le document (Enregistrer sous, copie). Un autre utilisateur ouvre alors le fichier en
  lecture seule, « X modifie ce fichier », et ne peut pas l'écrire (423).
- Interrupteur dans l'administration, grisé sans files_lock, avec le conseil de régler `lock_timeout`.
- README : installation sur un serveur (archive, `occ app:enable`, test de l'éditeur), notes Apache et HTTPS.
- `tests/api.sh` couvre aussi les routes de verrou (53 scénarios).

## 0.7.0 — non publié

- Aperçus dans Fichiers : la miniature `thumbnail.png` que FigCraft range dans le `.figcraft` (une maquette vide n'en
  a pas et garde l'icône). Lecture limitée à cette entrée exacte, avec plafond de taille (8 Mo), de taux de
  compression et contrôle de la signature PNG.

## 0.6.0 — non publié

- Lecture seule : bandeau ; un enregistrement refusé (fichier ou dossier en lecture seule) ouvre un sélecteur de
  dossier, la copie y est créée et devient la cible des enregistrements suivants (exports compris).
- Réglages d'administration « Maquettes (FigCraft) » : taille maximale, WebGL 2 forcé, version embarquée, et test de
  l'éditeur dans le navigateur (page servie, wasm en application/wasm, compression, démarrage de FigCraft).
- Bouton Partager (Fichiers avec le panneau de détails, dans un nouvel onglet).
- Interface en français (l10n/fr.json, 81 textes, contrôle `make l10n`), nom des copies de conflit traduit.
- Réglages lus même s'ils ont été posés avec occ sans --type.
- Le bandeau lecture seule disparaît une fois la copie créée.

## 0.5.0 — non publié

- « New mockup » dans le menu Nouveau de Fichiers (créateur de modèles de Nextcloud) : nom proposé, choix parmi les
  `.figcraft` du dossier Modèles de l'utilisateur s'il en a, ouverture directe dans l'éditeur.
- Une maquette créée sans modèle reçoit la maquette vide `assets/blank.figcraft` (enregistrée par FigCraft lui-même) ;
  un `.figcraft` vide créé autrement s'ouvre aussi comme maquette vide, et son premier Save l'écrit sur place.
- Correctif : la lecture d'un fichier vide répondait 400 (le `StreamResponse` de Nextcloud refuse un flux vide).

## 0.4.0 — non publié

- Enregistrement dans Nextcloud (`src/saveManager.ts`), selon les règles `saveAs` de FigCraft :
  - Save du fichier ouvert → écrasement avec `If-Match` ;
  - Save As → nouveau fichier dans le dossier, qui devient la cible des Save suivants (FigCraft garde son propre nom :
    il est relié au fichier Nextcloud, même renommé en ` (2)`) ; l'URL et le nom affiché suivent ;
  - exports et copies (PNG, SVG, PDF, `.fig`, variables) → créés à côté, jamais d'écrasement, toast avec le nom réel.
- Un seul envoi à la fois ; des Save rapprochés n'envoient que le dernier état du document.
- État propre à l'hôte (FigCraft se croit enregistré dès qu'il a posté) : indicateur « Modifications non enregistrées »
  / « Enregistrement… » / « Enregistré » / « Non enregistré — Réessayer », toast d'erreur, octets gardés jusqu'au succès ;
  un nouveau Save après un échec relance l'envoi.
- Conflit (409) ou fichier disparu (404) : dialogue « Enregistrer une copie » (`<nom> (conflict <date>).figcraft`, qui
  devient la cible) / « Écraser ».
- Garde-fou de sortie (bouton Fermer et fermeture de l'onglet) tant que FigCraft a des modifications ou qu'un envoi
  n'a pas abouti.

## 0.3.0 — non publié

- API fichiers (jeton CSRF exigé partout) :
  - `GET /api/file/{fileId}` : octets + `ETag` ; `GET /api/file/{fileId}/meta` : nom, chemin, dossier, etag, droits ;
  - `PUT /api/file/{fileId}` avec `If-Match` obligatoire (428 sans, 409 + état actuel si périmé, 403 lecture seule,
    423 verrouillé) : nouvelle version dans l'onglet Versions ;
  - `PUT /api/folder/{folderId}/file?name=…&kind=document|export` : création sans jamais écraser (` (2)`…).
- Limite de taille `max_file_size_mb` (défaut 100, bornée à 512), vérifiée sur l'en-tête et sur les octets reçus (413).
- Noms validés (séparateurs, `..`, caractères de contrôle et bidi, 255 caractères, règles de Nextcloud) ; un document
  doit ressembler à un document (ZIP ou JSON) : un envoi tronqué ou corrompu ne remplace jamais une maquette.
- L'éditeur lit le fichier par l'API.
- `tests/api.sh` : 47 scénarios contre l'instance de dev.

## 0.2.0 — non publié

- Type `application/x-figcraft` pour `.figcraft` (repair steps install / mise à jour / désinstallation, cache des fichiers existants mis à jour, icône « dessin » du cœur, aucun fichier du cœur modifié).
- Action par défaut « Ouvrir dans Maquettes » dans Fichiers.
- Route `/apps/zeddfigcraft/edit/{fileId}` : éditeur plein écran (lecture seule pour l'instant : l'enregistrement arrive aux étapes 5 et 6), bandeau lecture seule pour les partages sans écriture, bouton Fermer vers le dossier du fichier.
- Le spike de l'étape 3 est retiré.

## 0.1.0

- Squelette de l'app (Nextcloud 33 à 36).
- Build web FigCraft 0.18.1 épinglée (`FIGCRAFT_VERSION`), récupérée et vérifiée par `scripts/fetch-figcraft-web.sh`, embarquée par `make dist`.
- Spike host mode (admins, `/apps/zeddfigcraft/spike?path=/fichier.figcraft`) : iframe de même origine, `open` depuis les fichiers de l'utilisateur, journal des `save`/`dirty`. Module `src/figcraftHost.ts` (contrat des messages, contrôle origine + source, règles `saveAs`) testé.
