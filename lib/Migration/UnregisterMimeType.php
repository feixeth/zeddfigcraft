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

/** On disable and removal: this app's entries leave the custom type lists. */
class UnregisterMimeType implements IRepairStep {
	public function __construct(
		private readonly MimeTypes $mimeTypes,
	) {
	}

	public function getName(): string {
		return 'Remove the .figcraft file type';
	}

	public function run(IOutput $output): void {
		$this->mimeTypes->unregister();
		$output->info(MimeTypes::MIME . ' removed from the custom type lists');
	}
}
