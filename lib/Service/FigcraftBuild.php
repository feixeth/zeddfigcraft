<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCP\App\AppPathNotFoundException;
use OCP\App\IAppManager;

/**
 * The FigCraft web build shipped in figcraft-web/: its page, where the browser loads its files from, and which release
 * it is.
 *
 * The build's index.html is not shipped as a page: scripts/fetch-figcraft-web.sh stores it as host-page.json, which a
 * web server never runs as HTML. The page is only served by FrameController, to signed-in users, with its own CSP.
 * The scripts and the wasm stay static files.
 */
class FigcraftBuild {
	/** The build's index.html, as {"html": "…"} (scripts/fetch-figcraft-web.sh). */
	public const PAGE_FILE = 'host-page.json';
	/** The page as the build publishes it, which must not stay in the folder (see hasStaticPage). */
	public const STATIC_PAGE_FILE = 'index.html';

	public function __construct(
		private readonly IAppManager $appManager,
	) {
	}

	/**
	 * The URL path of the build's folder, on the Nextcloud origin (the host mode needs the same origin), served as
	 * static files by the web server: /custom_apps/zeddfigcraft/figcraft-web, without a trailing slash.
	 */
	public function staticPath(): string {
		return $this->appManager->getAppWebPath(Application::APP_ID) . '/' . Application::FIGCRAFT_WEB_DIR;
	}

	/** Whether the build is installed (scripts/fetch-figcraft-web.sh). */
	public function isInstalled(): bool {
		return is_file($this->dir() . '/' . self::PAGE_FILE);
	}

	/** The build's index.html as published, or null when the build is missing or its page unreadable. */
	public function page(): ?string {
		$json = @file_get_contents($this->dir() . '/' . self::PAGE_FILE);
		if ($json === false) {
			return null;
		}
		try {
			$data = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		return is_array($data) && is_string($data['html'] ?? null) && $data['html'] !== '' ? $data['html'] : null;
	}

	/**
	 * Whether the build's page is still in the folder as a static index.html: left by a version before 0.9.0 when a
	 * new one was unpacked over the old folder. The web server then serves FigCraft from it without the page's CSP,
	 * to anyone.
	 */
	public function hasStaticPage(): bool {
		return is_file($this->dir() . '/' . self::STATIC_PAGE_FILE);
	}

	/**
	 * Deletes that leftover page.
	 *
	 * @return bool whether there was one
	 * @throws \RuntimeException when it is there and can't be deleted
	 */
	public function removeStaticPage(): bool {
		$path = $this->dir() . '/' . self::STATIC_PAGE_FILE;
		if (!is_file($path)) {
			return false;
		}
		if (!@unlink($path)) {
			throw new \RuntimeException('could not delete ' . $path);
		}
		return true;
	}

	/** The release of the installed build, as pinned in figcraft-web/FIGCRAFT_VERSION, or null. */
	public function version(): ?string {
		return $this->pins()['version'] ?? null;
	}

	/**
	 * What figcraft-web/FIGCRAFT_VERSION says about the installed build (version, tag, commit, zip_sha256,
	 * host_contract…); empty when it is missing.
	 *
	 * @return array<string, string>
	 */
	public function pins(): array {
		$text = @file_get_contents($this->dir() . '/FIGCRAFT_VERSION');
		if ($text === false) {
			return [];
		}
		$pins = [];
		foreach (explode("\n", $text) as $line) {
			if (preg_match('/^([a-z0-9_]{1,32})=([0-9A-Za-z.+_-]{1,128})$/', trim($line), $match) === 1) {
				$pins[$match[1]] = $match[2];
			}
		}
		return $pins;
	}

	private function dir(): string {
		try {
			return $this->appManager->getAppPath(Application::APP_ID) . '/' . Application::FIGCRAFT_WEB_DIR;
		} catch (AppPathNotFoundException) {
			return '/nonexistent';
		}
	}
}
