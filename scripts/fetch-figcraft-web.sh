#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 ZEDD
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Puts the official FigCraft web build in figcraft-web/ (never committed: ~25 MB of wasm).
#
#   scripts/fetch-figcraft-web.sh                    the version pinned in FIGCRAFT_VERSION, checked against its pinned SHA-256
#   scripts/fetch-figcraft-web.sh --update 0.19.0    a new release, checked against its SHA256SUMS.txt; rewrites FIGCRAFT_VERSION
#   scripts/fetch-figcraft-web.sh --build ../figcraft   option B: builds a local checkout with trunk (needs cargo, trunk, the
#                                                    wasm32-unknown-unknown target and craft-fonts cloned next to the checkout)
#
# Option A (the release zip) is the normal path: the build is the one ArtCraft publishes, unmodified.
# The FigCraft licences (MIT, Apache-2.0, NOTICE, ATTRIBUTION.md, the fonts' OFL files) stay next to the build.
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PINS="$APP_DIR/FIGCRAFT_VERSION"
# The pins copied into figcraft-web/: FIGCRAFT_VERSION, or the new ones while --update runs.
PINS_FILE="$PINS"
DEST="$APP_DIR/figcraft-web"
REPO="storytold/figcraft"

die() { echo "fetch-figcraft-web: $*" >&2; exit 1; }
pin() { sed -n "s/^$1=//p" "$PINS" | head -1; }
sha256() { shasum -a 256 "$1" | cut -d' ' -f1; }
download() { curl -fsSL --retry 3 --proto '=https' -o "$2" "$1" || die "download failed: $1"; }

WORK="$(mktemp -d)"
cleanup() { rm -rf -- "${WORK:?}"; }
trap cleanup EXIT

# The site must work under any prefix and hold what the iframe loads.
check_site() {
	local site="$1"
	[[ -f "$site/index.html" ]] || die "index.html missing"
	if grep -Eq '(src|href)="/[^/]' "$site/index.html"; then
		die "index.html has root-absolute URLs: it would break under /custom_apps/zeddfigcraft/figcraft-web/"
	fi
	local wasm
	wasm=$(find "$site" -maxdepth 1 -name 'figcraft-web-*_bg.wasm' | wc -l | tr -d ' ')
	[[ "$wasm" == 1 ]] || die "expected exactly one figcraft-web-*_bg.wasm, found $wasm"
	for f in LICENSE-MIT LICENSE-APACHE NOTICE ATTRIBUTION.md; do
		[[ -f "$site/$f" ]] || die "$f missing from the build"
	done
}

# Swaps the new site in, so a failed fetch never leaves half a build behind.
install_site() {
	local site="$1"
	check_site "$site"
	if [[ -e "$DEST" ]]; then
		mv "$DEST" "$WORK/previous"
	fi
	mv "$site" "$DEST"
	echo "figcraft-web/ ready: $(sed -n 's/^version=//p' "$DEST/FIGCRAFT_VERSION") ($(du -sh "$DEST" | cut -f1))"
}

fetch_release() {
	local version="$1" zip_sha="$2" attribution_sha="$3" brand_sha="$4" commit="$5"
	local base="https://github.com/$REPO/releases/download/v$version"
	local zip="$WORK/figcraft-web-$version.zip"

	echo "downloading figcraft-web-$version.zip"
	download "$base/figcraft-web-$version.zip" "$zip"
	[[ "$(sha256 "$zip")" == "$zip_sha" ]] || die "SHA-256 mismatch for figcraft-web-$version.zip"

	# Every entry must sit in figcraft-web-<version>/, without absolute paths or "..".
	local bad
	bad=$(unzip -Z1 "$zip" | grep -Ev "^figcraft-web-$version/" || true)
	[[ -z "$bad" ]] || die "unexpected entries in the zip: $(echo "$bad" | head -3)"
	if unzip -Z1 "$zip" | grep -Eq '(^|/)\.\.(/|$)'; then die "the zip contains '..' paths"; fi

	mkdir -p "$WORK/unzip"
	unzip -q "$zip" -d "$WORK/unzip"
	local site="$WORK/unzip/figcraft-web-$version"

	# Not in the release zip: taken from the tagged commit, pinned like the zip.
	download "https://raw.githubusercontent.com/$REPO/$commit/ATTRIBUTION.md" "$site/ATTRIBUTION.md"
	[[ "$(sha256 "$site/ATTRIBUTION.md")" == "$attribution_sha" ]] || die "SHA-256 mismatch for ATTRIBUTION.md"
	download "https://raw.githubusercontent.com/$REPO/$commit/docs/brand/LICENSE-brand.txt" "$site/LICENSE-brand.txt"
	[[ "$(sha256 "$site/LICENSE-brand.txt")" == "$brand_sha" ]] || die "SHA-256 mismatch for LICENSE-brand.txt"

	cp "$PINS_FILE" "$site/FIGCRAFT_VERSION"
	install_site "$site"
}

case "${1:-}" in
	"")
		[[ -f "$PINS" ]] || die "FIGCRAFT_VERSION missing"
		fetch_release "$(pin version)" "$(pin zip_sha256)" "$(pin attribution_sha256)" "$(pin brand_licence_sha256)" "$(pin commit)"
		;;

	--update)
		version="${2:-}"
		[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "usage: $0 --update <x.y.z>"
		sums="$WORK/SHA256SUMS.txt"
		download "https://github.com/$REPO/releases/download/v$version/SHA256SUMS.txt" "$sums"
		zip_sha=$(awk -v f="figcraft-web-$version.zip" '$2 == f || $2 == "*" f { print $1 }' "$sums")
		[[ "$zip_sha" =~ ^[0-9a-f]{64}$ ]] || die "figcraft-web-$version.zip is not in SHA256SUMS.txt"
		commit=$(git ls-remote "https://github.com/$REPO.git" "refs/tags/v$version^{}" "refs/tags/v$version" | awk 'NR==1 { print $1 }')
		[[ "$commit" =~ ^[0-9a-f]{40}$ ]] || die "tag v$version not found"
		download "https://raw.githubusercontent.com/$REPO/$commit/ATTRIBUTION.md" "$WORK/ATTRIBUTION.md"
		download "https://raw.githubusercontent.com/$REPO/$commit/docs/brand/LICENSE-brand.txt" "$WORK/LICENSE-brand.txt"
		{
			sed -n '/^#/p' "$PINS"
			echo "version=$version"
			echo "tag=v$version"
			echo "commit=$commit"
			echo "zip_sha256=$zip_sha"
			echo "attribution_sha256=$(sha256 "$WORK/ATTRIBUTION.md")"
			echo "brand_licence_sha256=$(sha256 "$WORK/LICENSE-brand.txt")"
			echo "host_contract=1"
		} > "$WORK/pins"
		PINS_FILE="$WORK/pins"
		fetch_release "$version" "$zip_sha" "$(sha256 "$WORK/ATTRIBUTION.md")" "$(sha256 "$WORK/LICENSE-brand.txt")" "$commit"
		# Pinned only once the new build is in place.
		cp "$WORK/pins" "$PINS"
		echo "FIGCRAFT_VERSION now pins $version: check the host contract (crates/web-host in craft-libs), test, then commit."
		;;

	--build)
		src="${2:-}"
		[[ -d "$src/apps/figcraft-web" ]] || die "usage: $0 --build <figcraft checkout>"
		src="$(cd "$src" && pwd)"
		command -v trunk >/dev/null || die "trunk not found (cargo install trunk --locked)"
		[[ -d "$src/../craft-fonts" ]] || die "craft-fonts must be cloned next to the figcraft checkout"
		(cd "$src/apps/figcraft-web" && trunk build --release)
		site="$WORK/site"
		cp -R "$src/dist/web" "$site"
		cp "$src/packaging/web/.htaccess" "$src/packaging/web/_headers" "$site/"
		cp "$src/LICENSE-MIT" "$src/LICENSE-APACHE" "$src/NOTICE" "$src/ATTRIBUTION.md" "$src/docs/brand/LICENSE-brand.txt" "$site/"
		{
			echo "# Local build (option B), not the pinned release"
			echo "version=$(sed -n 's/^version = "\(.*\)"/\1/p' "$src/Cargo.toml" | head -1)"
			echo "commit=$(git -C "$src" rev-parse HEAD)"
			echo "zip_sha256=local-build"
			echo "host_contract=1"
		} > "$site/FIGCRAFT_VERSION"
		install_site "$site"
		echo "warning: local build. FIGCRAFT_VERSION is unchanged and 'make dist' refuses this build." >&2
		;;

	*)
		die "usage: $0 [--update <x.y.z> | --build <figcraft checkout>]"
		;;
esac
