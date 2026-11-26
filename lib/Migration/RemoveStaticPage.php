<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Migration;

use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * On install and upgrade: no figcraft-web/index.html in the app folder.
 *
 * Since 0.9.0 Nextcloud serves the FigCraft page itself, with a strict CSP, to signed-in users (FrameController). A
 * version unpacked over an older one keeps the old static index.html, which the web server would still serve, without
 * that CSP and to anyone.
 */
class RemoveStaticPage implements IRepairStep {
	public function __construct(
		private readonly FigcraftBuild $build,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getName(): string {
		return 'Remove the static FigCraft page left by an older version';
	}

	public function run(IOutput $output): void {
		try {
			if ($this->build->removeStaticPage()) {
				$output->info('figcraft-web/index.html removed: the FigCraft page is served by Nextcloud only');
			}
		} catch (\RuntimeException $e) {
			$message = 'figcraft-web/index.html, left by an older version, could not be deleted: delete it by hand, '
				. 'the web server serves FigCraft from it without its Content-Security-Policy';
			$output->warning($message);
			$this->logger->warning('zeddfigcraft: ' . $message, ['exception' => $e]);
		}
	}
}
