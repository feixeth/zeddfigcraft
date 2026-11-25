<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCP\Files\IMimeTypeLoader;
use Psr\Log\LoggerInterface;

/**
 * Teaches Nextcloud the .figcraft type, the way admins do it by hand: entries in config/mimetypemapping.json and
 * config/mimetypealiases.json (read by Nextcloud on top of its own lists), then the file cache updated for the
 * files already stored. No file of the Nextcloud core is changed, so the integrity check stays clean.
 */
class MimeTypes {
	public const MIME = 'application/x-figcraft';
	public const EXTENSION = 'figcraft';
	/** A core icon (core/img/filetypes/): a dedicated one would mean writing into the core folder. */
	public const ICON_ALIAS = 'x-office-drawing';

	private const MAPPING_FILE = 'mimetypemapping.json';
	private const ALIASES_FILE = 'mimetypealiases.json';

	private readonly string $configDir;

	public function __construct(
		private readonly IMimeTypeLoader $mimeTypeLoader,
		private readonly LoggerInterface $logger,
		?string $configDir = null,
	) {
		// The config folder has no public accessor; Nextcloud's type detection reads custom lists from this one.
		$this->configDir = rtrim($configDir ?? \OC::$configDir, '/');
	}

	/**
	 * Adds the type (idempotent) and updates the files already known. Returns the number of cache entries changed.
	 */
	public function register(): int {
		$this->update(self::MAPPING_FILE, static function (array $mapping): array {
			$mapping[self::EXTENSION] = [self::MIME];
			return $mapping;
		});
		$this->update(self::ALIASES_FILE, static function (array $aliases): array {
			$aliases[self::MIME] = self::ICON_ALIAS;
			return $aliases;
		});
		return $this->mimeTypeLoader->updateFilecache(self::EXTENSION, $this->mimeTypeLoader->getId(self::MIME));
	}

	/**
	 * Removes this app's entries, and only them. Files keep their cached type (harmless, and right again if the app
	 * comes back): Nextcloud runs this on every disable, not only on removal.
	 */
	public function unregister(): void {
		$this->update(self::MAPPING_FILE, static function (array $mapping): array {
			if (($mapping[self::EXTENSION] ?? null) === [self::MIME]) {
				unset($mapping[self::EXTENSION]);
			}
			return $mapping;
		});
		$this->update(self::ALIASES_FILE, static function (array $aliases): array {
			if (($aliases[self::MIME] ?? null) === self::ICON_ALIAS) {
				unset($aliases[self::MIME]);
			}
			return $aliases;
		});
	}

	/**
	 * Rewrites one of the custom JSON files through $change, keeping every other entry. A file that is not valid
	 * JSON is left alone (an admin's file: never overwrite what we can't read).
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $change
	 */
	private function update(string $name, callable $change): void {
		$path = $this->configDir . '/' . $name;
		$current = [];
		if (is_file($path)) {
			$raw = file_get_contents($path);
			$decoded = $raw === false ? null : json_decode($raw, true);
			if (!is_array($decoded)) {
				$this->logger->warning('{file} is not valid JSON: the .figcraft type was not changed in it', ['file' => $path]);
				return;
			}
			$current = $decoded;
		}

		$next = $change($current);
		if ($next === $current && is_file($path)) {
			return;
		}
		if ($next === [] && !is_file($path)) {
			return;
		}

		$json = json_encode($next === [] ? new \stdClass() : $next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
		$tmp = $path . '.zeddfigcraft.tmp';
		if (file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
			@unlink($tmp);
			throw new \RuntimeException('could not write ' . $path);
		}
	}
}
