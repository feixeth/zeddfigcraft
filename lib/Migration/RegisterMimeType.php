<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Migration;

use OCA\ZeddFigCraft\Service\MimeTypes;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** On install and upgrade: Nextcloud knows .figcraft files as application/x-figcraft. */
class RegisterMimeType implements IRepairStep {
	public function __construct(
		private readonly MimeTypes $mimeTypes,
	) {
	}

	public function getName(): string {
		return 'Register the .figcraft file type';
	}

	public function run(IOutput $output): void {
		$changed = $this->mimeTypes->register();
		$output->info(MimeTypes::MIME . ' registered, ' . $changed . ' file cache entries updated');
	}
}
