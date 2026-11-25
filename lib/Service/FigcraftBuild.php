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
 * The FigCraft web build shipped in figcraft-web/: where the browser loads it from, and which release it is.
 */
class FigcraftBuild {
	public function __construct(
		private readonly IAppManager $appManager,
	) {
	}

	/**
	 * The URL path of the build's page, on the Nextcloud origin (the host mode needs the same origin),
	 * served as a static file by the web server: /custom_apps/zeddfigcraft/figcraft-web/index.html.
	 */
	public function indexPath(): string {
		return $this->appManager->getAppWebPath(Application::APP_ID) . '/' . Application::FIGCRAFT_WEB_DIR . '/index.html';
	}

	/** Whether the build is installed (scripts/fetch-figcraft-web.sh). */
	public function isInstalled(): bool {
		return is_file($this->dir() . '/index.html');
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
