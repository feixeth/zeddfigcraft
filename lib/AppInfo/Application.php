<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\AppInfo;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\ZeddFigCraft\Listener\FillBlankDocumentListener;
use OCA\ZeddFigCraft\Listener\LoadFilesScriptsListener;
use OCA\ZeddFigCraft\Listener\RegisterTemplateCreatorListener;
use OCA\ZeddFigCraft\Preview\FigcraftPreview;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use OCP\Files\Template\RegisterTemplateCreatorEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'zeddfigcraft';

	/** Where the official FigCraft web build lives, relative to the app folder (scripts/fetch-figcraft-web.sh). */
	public const FIGCRAFT_WEB_DIR = 'figcraft-web';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadFilesScriptsListener::class);
		$context->registerEventListener(RegisterTemplateCreatorEvent::class, RegisterTemplateCreatorListener::class);
		$context->registerEventListener(FileCreatedFromTemplateEvent::class, FillBlankDocumentListener::class);
		$context->registerPreviewProvider(FigcraftPreview::class, '/^application\/x-figcraft$/');
	}

	public function boot(IBootContext $context): void {
	}
}
