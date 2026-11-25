<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Listener;

use OCA\ZeddFigCraft\Service\BlankDocument;
use OCA\ZeddFigCraft\Service\MimeTypes;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use Psr\Log\LoggerInterface;

/**
 * A mockup created without a template is an empty file: FigCraft can't open zero bytes, so it gets the blank design.
 * A mockup created from one of the user's templates already holds that template's content and is left alone.
 *
 * @template-implements IEventListener<Event>
 */
class FillBlankDocumentListener implements IEventListener {
	public function __construct(
		private readonly BlankDocument $blank,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof FileCreatedFromTemplateEvent || $event->getTemplate() !== null) {
			return;
		}
		$target = $event->getTarget();
		if (strtolower(pathinfo($target->getName(), PATHINFO_EXTENSION)) !== MimeTypes::EXTENSION || $target->getSize() > 0) {
			return;
		}
		try {
			$target->putContent($this->blank->bytes());
		} catch (\Throwable $e) {
			// The file stays empty; the editor opens an empty .figcraft as a blank design anyway.
			$this->logger->warning('zeddfigcraft: could not fill a new mockup with the blank design', ['exception' => $e]);
		}
	}
}
