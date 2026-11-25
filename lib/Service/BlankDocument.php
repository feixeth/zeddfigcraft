<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

/**
 * The empty design new mockups start from (assets/blank.figcraft, saved by FigCraft itself).
 */
class BlankDocument {
	public function __construct(
		private readonly string $path = __DIR__ . '/../../assets/blank.figcraft',
	) {
	}

	public function bytes(): string {
		$bytes = @file_get_contents($this->path);
		if ($bytes === false) {
			throw new \RuntimeException('assets/blank.figcraft is missing');
		}
		if (!str_starts_with($bytes, "PK\x03\x04")) {
			throw new \RuntimeException('assets/blank.figcraft is damaged');
		}
		return $bytes;
	}
}
