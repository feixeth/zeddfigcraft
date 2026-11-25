<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// For psalm only: OCP\Image extends this private class, which nextcloud/ocp does not ship.

namespace OC;

abstract class Image implements \OCP\IImage {
	public function loadFromData(string $str): \GdImage|false {
		return false;
	}

	public function valid(): bool {
		return false;
	}

	public function scaleDownToFit(int $maxWidth, int $maxHeight): bool {
		return false;
	}
}
