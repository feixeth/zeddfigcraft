<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Listener;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\MimeTypes;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\Files\Template\TemplateFileCreator;
use OCP\L10N\IFactory;

/**
 * "New mockup" in the New menu of Files. Nextcloud creates the file (from a .figcraft the user keeps in their
 * Templates folder, or empty) and then opens it with its default action, the editor. An empty one is filled with the
 * blank design by FillBlankDocumentListener.
 *
 * @template-implements IEventListener<Event>
 */
class RegisterTemplateCreatorListener implements IEventListener {
	/** The app icon (img/app-dark.svg), coloured by the Files app. */
	public const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="5" width="14" height="14"/></g><g fill="currentColor"><rect x="2" y="2" width="6" height="6" rx="1"/><rect x="16" y="2" width="6" height="6" rx="1"/><rect x="2" y="16" width="6" height="6" rx="1"/><rect x="16" y="16" width="6" height="6" rx="1"/></g></svg>';

	public function __construct(
		private readonly IFactory $l10nFactory,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof RegisterTemplateCreatorEvent) {
			return;
		}
		$event->getTemplateManager()->registerTemplateFileCreator(function (): TemplateFileCreator {
			$l10n = $this->l10nFactory->get(Application::APP_ID);
			// The label is also the name Files proposes: "New mockup.figcraft".
			$creator = new TemplateFileCreator(Application::APP_ID, $l10n->t('New mockup'), '.' . MimeTypes::EXTENSION);
			$creator->addMimetype(MimeTypes::MIME);
			$creator->setIconSvgInline(self::ICON);
			// design canvases are landscape: the template previews use this ratio
			$creator->setRatio(16 / 9);
			$creator->setOrder(60);
			return $creator;
		});
	}
}
