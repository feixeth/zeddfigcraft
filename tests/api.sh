#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 ZEDD
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# The file API against a running dev instance (make dev), with real users, permissions, versions and limits.
#
#   tests/api.sh                          http://localhost:8097, NC 35 dev instance
#   NC_URL=http://localhost:8133 COMPOSE_PROJECT_NAME=zfc33 tests/api.sh
#   NC_URL=… COMPOSE_FILE_PATH=other.yml NC_SERVICE=app tests/api.sh   another instance (nginx, installed archive…)
#
# Needs: the dev users admin/admin and bob/Passw0rd-test-42 (bob is created if missing; both are throwaway accounts
# of the local Docker instance). Uses the FigCraft examples in tests/fixtures. Everything it creates is in
# /zfc-api-test/, removed at the end.
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NC_URL="${NC_URL:-http://localhost:8097}"
FIXTURES="${FIXTURES:-$APP_DIR/tests/fixtures}"
COMPOSE=(docker compose -f "${COMPOSE_FILE_PATH:-$APP_DIR/docker-compose.dev.yml}")
NC_SERVICE="${NC_SERVICE:-nextcloud}"
OCC=("${COMPOSE[@]}" exec -T -u www-data "$NC_SERVICE" php occ)
API="$NC_URL/index.php/apps/zeddfigcraft/api"
DAV="$NC_URL/remote.php/dav"
BOB_PASS='Passw0rd-test-42'

WORK="$(mktemp -d)"
JAR="$WORK/jar"
cleanup() {
	curl -s -o /dev/null -u admin:admin -X DELETE "$DAV/files/admin/zfc-api-test" || true
	curl -s -o /dev/null -u "bob:$BOB_PASS" -X DELETE "$DAV/files/bob/zfc-api-test-bob.figcraft" || true
	"${OCC[@]}" config:app:delete zeddfigcraft max_file_size_mb >/dev/null 2>&1 || true
	"${OCC[@]}" config:app:delete core shareapi_allow_view_without_download >/dev/null 2>&1 || true
	rm -rf -- "${WORK:?}"
}
trap cleanup EXIT

PASS=0
FAIL=0
check() { # check <label> <expected> <actual>
	if [[ "$2" == "$3" ]]; then PASS=$((PASS + 1)); echo "  ok    $1"; else FAIL=$((FAIL + 1)); echo "  FAIL  $1: expected '$2', got '$3'"; fi
}
json() { python3 -I -c 'import json,sys; d=json.load(sys.stdin); print(eval(sys.argv[1], {"d": d}))' "$1"; }

# A browser-like session: cookie + CSRF token.
curl -s -c "$JAR" -b "$JAR" -u admin:admin -o /dev/null "$NC_URL/index.php/apps/files/"
TOKEN=$(curl -s -c "$JAR" -b "$JAR" -u admin:admin "$NC_URL/index.php/csrftoken" | json 'd["token"]')
req() { curl -s -c "$JAR" -b "$JAR" -u admin:admin -H "requesttoken: $TOKEN" "$@"; }

# Fixtures: a folder of ours, a document in it, a file of bob's shared read-only, one he keeps.
"${OCC[@]}" user:info bob >/dev/null 2>&1 || "${COMPOSE[@]}" exec -T -u www-data -e OC_PASS="$BOB_PASS" "$NC_SERVICE" php occ user:add --password-from-env bob >/dev/null
curl -s -o /dev/null -u admin:admin -X DELETE "$DAV/files/admin/zfc-api-test" || true
curl -s -o /dev/null -u admin:admin -X MKCOL "$DAV/files/admin/zfc-api-test"
curl -s -o /dev/null -u admin:admin -T "$FIXTURES/ridgeline-app.figcraft" "$DAV/files/admin/zfc-api-test/doc.figcraft"
curl -s -o /dev/null -u "bob:$BOB_PASS" -T "$FIXTURES/ridgeline-onboarding.figcraft" "$DAV/files/bob/zfc-api-test-bob.figcraft"
propfind_id() { curl -s -u "$1" -X PROPFIND -H 'Depth: 0' --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' "$2" | sed -n 's:.*<oc\:fileid>\([0-9]*\)</oc\:fileid>.*:\1:p'; }
DOC=$(propfind_id admin:admin "$DAV/files/admin/zfc-api-test/doc.figcraft")
FOLDER=$(propfind_id admin:admin "$DAV/files/admin/zfc-api-test")
BOB_FILE=$(propfind_id "bob:$BOB_PASS" "$DAV/files/bob/zfc-api-test-bob.figcraft")
echo "doc=$DOC folder=$FOLDER bob=$BOB_FILE ($NC_URL)"

echo "read"
code=$(req -o "$WORK/read" -D "$WORK/headers" -w '%{http_code}' "$API/file/$DOC")
check "GET answers 200" 200 "$code"
check "GET returns the bytes" "$(shasum -a 256 < "$FIXTURES/ridgeline-app.figcraft")" "$(shasum -a 256 < "$WORK/read")"
ETAG=$(sed -n 's/^[Ee][Tt]ag: *"\(.*\)".*/\1/p' "$WORK/headers" | tr -d '\r')
check "GET sends the etag" yes "$([[ -n "$ETAG" ]] && echo yes || echo no)"
check "meta has the same etag" "$ETAG" "$(req "$API/file/$DOC/meta" | json 'd["etag"]')"
check "meta names the folder" "$FOLDER" "$(req "$API/file/$DOC/meta" | json 'd["folderId"]')"
check "without CSRF token: 412" 412 "$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" -u admin:admin "$API/file/$DOC")"
check "someone else's file: 404" 404 "$(req -o /dev/null -w '%{http_code}' "$API/file/$BOB_FILE")"
curl -s -o /dev/null -u admin:admin -X PUT --data-binary '' "$DAV/files/admin/zfc-api-test/empty.figcraft"
EMPTY=$(propfind_id admin:admin "$DAV/files/admin/zfc-api-test/empty.figcraft")
check "an empty file reads as 200" 200 "$(req -o "$WORK/empty" -w '%{http_code}' "$API/file/$EMPTY")"
check "with zero bytes" 0 "$(wc -c < "$WORK/empty" | tr -d ' ')"
check "missing file: 404" 404 "$(req -o /dev/null -w '%{http_code}' "$API/file/999999999")"

echo "write"
versions() { curl -s -u admin:admin -X PROPFIND -H 'Depth: 1' "$DAV/versions/admin/versions/$DOC" | grep -o '<d:response>' | wc -l | tr -d ' '; }
before=$(versions)
check "no If-Match: 428" 428 "$(req -o /dev/null -w '%{http_code}' -X PUT --data-binary @"$FIXTURES/glass-and-vectors.figcraft" "$API/file/$DOC")"
code=$(req -o "$WORK/conflict" -w '%{http_code}' -X PUT -H 'If-Match: "stale"' --data-binary @"$FIXTURES/glass-and-vectors.figcraft" "$API/file/$DOC")
check "stale etag: 409" 409 "$code"
check "409 carries the current etag" "$ETAG" "$(json 'd["file"]["etag"]' < "$WORK/conflict")"
code=$(req -o "$WORK/written" -w '%{http_code}' -X PUT -H "If-Match: \"$ETAG\"" --data-binary @"$FIXTURES/glass-and-vectors.figcraft" "$API/file/$DOC")
check "matching etag: 200" 200 "$code"
NEW_ETAG=$(json 'd["etag"]' < "$WORK/written")
check "the etag changed" yes "$([[ "$NEW_ETAG" != "$ETAG" && -n "$NEW_ETAG" ]] && echo yes || echo no)"
check "the file holds the new bytes" "$(shasum -a 256 < "$FIXTURES/glass-and-vectors.figcraft")" "$(curl -s -u admin:admin "$DAV/files/admin/zfc-api-test/doc.figcraft" | shasum -a 256)"
check "a version was kept" yes "$([[ "$(versions)" -gt "$before" ]] && echo yes || echo no)"
check "the old etag is now stale: 409" 409 "$(req -o /dev/null -w '%{http_code}' -X PUT -H "If-Match: \"$ETAG\"" --data-binary @"$FIXTURES/ridgeline-app.figcraft" "$API/file/$DOC")"
check "weak etag accepted" 200 "$(req -o "$WORK/w2" -w '%{http_code}' -X PUT -H "If-Match: W/\"$NEW_ETAG\"" --data-binary @"$FIXTURES/ridgeline-app.figcraft" "$API/file/$DOC")"
NEW_ETAG=$(json 'd["etag"]' < "$WORK/w2")
printf 'not a zip' > "$WORK/garbage"
check "garbage into a document: 400" 400 "$(req -o /dev/null -w '%{http_code}' -X PUT -H "If-Match: \"$NEW_ETAG\"" --data-binary @"$WORK/garbage" "$API/file/$DOC")"
check "empty body: 400" 400 "$(req -o /dev/null -w '%{http_code}' -X PUT -H "If-Match: \"$NEW_ETAG\"" --data-binary '' "$API/file/$DOC")"
check "the document survived both" "$(shasum -a 256 < "$FIXTURES/ridgeline-app.figcraft")" "$(curl -s -u admin:admin "$DAV/files/admin/zfc-api-test/doc.figcraft" | shasum -a 256)"
check "someone else's file: 404" 404 "$(req -o /dev/null -w '%{http_code}' -X PUT -H 'If-Match: "x"' --data-binary @"$FIXTURES/ridgeline-app.figcraft" "$API/file/$BOB_FILE")"

# bob shares his file with admin, read only
SHARE=$(curl -s -u "bob:$BOB_PASS" -H 'OCS-APIRequest: true' -X POST "$NC_URL/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json" \
	--data-urlencode 'path=/zfc-api-test-bob.figcraft' -d shareType=0 -d shareWith=admin -d permissions=1 | json 'd["ocs"]["data"]["id"]')
SHARED_ETAG=$(req "$API/file/$BOB_FILE/meta" | json 'd["etag"]')
check "a read-only share can be read" 200 "$(req -o /dev/null -w '%{http_code}' "$API/file/$BOB_FILE")"
check "meta says read only" False "$(req "$API/file/$BOB_FILE/meta" | json 'd["canUpdate"]')"
check "a read-only share can't be written: 403" 403 "$(req -o /dev/null -w '%{http_code}' -X PUT -H "If-Match: \"$SHARED_ETAG\"" --data-binary @"$FIXTURES/ridgeline-app.figcraft" "$API/file/$BOB_FILE")"
curl -s -o /dev/null -u "bob:$BOB_PASS" -H 'OCS-APIRequest: true' -X DELETE "$NC_URL/ocs/v2.php/apps/files_sharing/api/v1/shares/$SHARE"

echo "share without download"
# bob shares his file with admin, read only, download forbidden (share attribute permissions.download = false)
SHARE=$(curl -s -u "bob:$BOB_PASS" -H 'OCS-APIRequest: true' -X POST "$NC_URL/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json" \
	--data-urlencode 'path=/zfc-api-test-bob.figcraft' -d shareType=0 -d shareWith=admin -d permissions=1 \
	--data-urlencode 'attributes=[{"scope":"permissions","key":"download","value":false}]' | json 'd["ocs"]["data"]["id"]')
check "viewing without download is allowed by default: 200" 200 "$(req -o /dev/null -w '%{http_code}' "$API/file/$BOB_FILE")"
check "meta says no download" False "$(req "$API/file/$BOB_FILE/meta" | json 'd["canDownload"]')"
check "an ordinary file can be downloaded" True "$(req "$API/file/$DOC/meta" | json 'd["canDownload"]')"
check "the editor page says no download" 200 "$(req -o "$WORK/edit" -w '%{http_code}' "$NC_URL/index.php/apps/zeddfigcraft/edit/$BOB_FILE")"
check "its state says no download" False "$(python3 -I -c 'import base64,json,re,sys; v=re.search(r"id=\"initial-state-zeddfigcraft-editor\" value=\"([^\"]*)\"", open(sys.argv[1]).read()).group(1); print(json.loads(base64.b64decode(v))["canDownload"])' "$WORK/edit")"
"${OCC[@]}" config:app:set core shareapi_allow_view_without_download --value=no >/dev/null
# app config reaches the web server late (APCu): wait for WebDAV to refuse it too
for _ in $(seq 1 15); do
	[[ "$(curl -s -o /dev/null -w '%{http_code}' -u admin:admin "$DAV/files/admin/zfc-api-test-bob.figcraft")" == 403 ]] && break
	sleep 2
done
check "WebDAV refuses it once viewing without download is off" 403 "$(curl -s -o /dev/null -w '%{http_code}' -u admin:admin "$DAV/files/admin/zfc-api-test-bob.figcraft")"
check "so does the API: 404" 404 "$(req -o /dev/null -w '%{http_code}' "$API/file/$BOB_FILE")"
check "and the editor page: 404" 404 "$(req -o /dev/null -w '%{http_code}' "$NC_URL/index.php/apps/zeddfigcraft/edit/$BOB_FILE")"
"${OCC[@]}" config:app:delete core shareapi_allow_view_without_download >/dev/null
curl -s -o /dev/null -u "bob:$BOB_PASS" -H 'OCS-APIRequest: true' -X DELETE "$NC_URL/ocs/v2.php/apps/files_sharing/api/v1/shares/$SHARE"

echo "frame page"
FRAME="$NC_URL/index.php/apps/zeddfigcraft/frame"
check "served to a signed-in user: 200" 200 "$(req -o "$WORK/frame" -D "$WORK/frame-headers" -w '%{http_code}' "$FRAME")"
CSP=$(sed -n 's/^[Cc]ontent-[Ss]ecurity-[Pp]olicy: *//p' "$WORK/frame-headers" | tr -d '\r')
check "connects to this server only" yes "$([[ ";$CSP;" == *";connect-src 'self';"* ]] && echo yes || echo no)"
check "framed by Nextcloud only" yes "$([[ ";$CSP;" == *";frame-ancestors 'self';"* ]] && echo yes || echo no)"
check "no form target" yes "$([[ ";$CSP;" == *";form-action 'none';"* ]] && echo yes || echo no)"
check "runs WebAssembly, no eval" yes "$([[ "$CSP" == *"'wasm-unsafe-eval'"* && "$CSP" != *"'unsafe-eval'"* ]] && echo yes || echo no)"
check "default-src none" yes "$([[ "$CSP" == "default-src 'none';"* ]] && echo yes || echo no)"
check "no relative URL left" 0 "$(grep -c -E "[\"']\./" "$WORK/frame" || true)"
WASM=$(grep -o -E 'href="[^"]+_bg\.wasm"' "$WORK/frame" | head -1 | sed 's/^href="//; s/"$//')
check "the wasm it names is served" 200 "$(curl -s -o /dev/null -w '%{http_code}' "$NC_URL$WASM")"
check "not served without a session" yes "$(code=$(curl -s -o /dev/null -w '%{http_code}' "$FRAME"); [[ "$code" != 200 ]] && echo yes || echo "no ($code)")"
STATIC="$NC_URL$(dirname "$WASM")"
check "no static index.html" 404 "$(curl -s -o /dev/null -w '%{http_code}' "$STATIC/index.html")"
# Nextcloud's rules don't serve .json from an app folder (404); a server that does must not send it as HTML
check "the stored page is never a page" yes "$(r=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$STATIC/host-page.json"); [[ "$r" != 200* || "$r" != *html* ]] && echo yes || echo "no ($r)")"

echo "lock"
check "lock while locking is off: 200" 200 "$(req -o "$WORK/lock" -w '%{http_code}' -X PUT "$API/file/$DOC/lock")"
check "nothing is locked then" False "$(json 'd["locked"]' < "$WORK/lock")"
check "release: 200" 200 "$(req -o /dev/null -w '%{http_code}' -X DELETE "$API/file/$DOC/lock")"
check "someone else's file: 404" 404 "$(req -o /dev/null -w '%{http_code}' -X PUT "$API/file/$BOB_FILE/lock")"

echo "create"
create() { req -o "$WORK/created" -w '%{http_code}' -X PUT --data-binary @"$2" "$API/folder/$FOLDER/file?$1"; }
check "Save As: 201" 201 "$(create 'name=Copie.figcraft&kind=document' "$FIXTURES/ridgeline-app.figcraft")"
check "under the asked name" Copie.figcraft "$(json 'd["name"]' < "$WORK/created")"
check "never overwrites: 201" 201 "$(create 'name=Copie.figcraft&kind=document' "$FIXTURES/ridgeline-app.figcraft")"
check "the name gets (2)" 'Copie (2).figcraft' "$(json 'd["name"]' < "$WORK/created")"
check "the created file is editable" True "$(json 'd["canUpdate"]' < "$WORK/created")"
printf '\x89PNG\r\n\x1a\nfake' > "$WORK/app.png"
check "export: 201" 201 "$(create 'name=App.png&kind=export' "$WORK/app.png")"
check "a non-ASCII name" 201 "$(create 'name=%C3%89cran%20d%E2%80%99accueil.svg&kind=export' "$WORK/app.png")"
check "a sidecar is no document: 400" 400 "$(create 'name=doc.variables.json&kind=document' "$WORK/app.png")"
check "an image is no document: 400" 400 "$(create 'name=App.png&kind=document' "$WORK/app.png")"
check "garbage as a document: 400" 400 "$(create 'name=x.figcraft&kind=document' "$WORK/garbage")"
for bad in '..%2Fx.png' 'a%2Fb.png' 'a%5Cb.png' '.htaccess' '' '%20x.png' 'x%0A.png' 'a%E2%80%AEgnp.exe'; do
	check "bad name '$bad': 400" 400 "$(create "name=$bad&kind=export" "$WORK/app.png")"
done
check "bad kind: 400" 400 "$(create 'name=a.png&kind=overwrite' "$WORK/app.png")"
check "someone else's folder: 404" 404 "$(req -o /dev/null -w '%{http_code}' -X PUT --data-binary @"$WORK/app.png" "$API/folder/$BOB_FILE/file?name=a.png&kind=export")"

echo "limits"
"${OCC[@]}" config:app:set zeddfigcraft max_file_size_mb --value=1 --type=integer >/dev/null
head -c $((2 * 1024 * 1024)) /dev/urandom > "$WORK/big"
# A change made with occ reaches the web server late when app config is cached in APCu: wait for it (probes land in
# the test folder, removed at the end).
for _ in $(seq 1 15); do
	[[ "$(create 'name=probe.png&kind=export' "$WORK/big")" == 413 ]] && break
	sleep 2
done
check "write over the limit: 413" 413 "$(req -o /dev/null -w '%{http_code}' -X PUT -H "If-Match: \"$NEW_ETAG\"" --data-binary @"$WORK/big" "$API/file/$DOC")"
check "create over the limit: 413" 413 "$(create 'name=big.png&kind=export' "$WORK/big")"
# a body larger than announced (chunked: no Content-Length) is still cut at the limit
check "chunked body over the limit: 413" 413 "$(req -o /dev/null -w '%{http_code}' -X PUT -H 'Transfer-Encoding: chunked' --data-binary @"$WORK/big" "$API/folder/$FOLDER/file?name=big2.png&kind=export")"
"${OCC[@]}" config:app:delete zeddfigcraft max_file_size_mb >/dev/null

echo
echo "$PASS passed, $FAIL failed"
[[ "$FAIL" -eq 0 ]]
