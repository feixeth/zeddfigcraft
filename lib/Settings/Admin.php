<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Settings;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCA\ZeddFigCraft\Service\FileLocks;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Administration settings › Mockups (FigCraft): the size limit, the WebGL2 switch, and which FigCraft build the app
 * ships, with a button that starts it in this browser to check it is served right.
 */
class Admin implements ISettings {
	public function __construct(
		private readonly AppSettings $settings,
		private readonly FigcraftBuild $build,
		private readonly FileLocks $locks,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse {
		$this->initialState->provideInitialState('admin', [
			'maxFileSizeMb' => $this->settings->maxFileSizeMb(),
			'hardMaxSizeMb' => AppSettings::HARD_MAX_SIZE_MB,
			'forceWebgl' => $this->settings->forceWebgl(),
			'useLock' => $this->settings->useLock(),
			'lockAvailable' => $this->locks->providerAvailable(),
			'build' => [
				'installed' => $this->build->isInstalled(),
				'pins' => $this->build->pins(),
				'frameUrl' => $this->urlGenerator->linkToRoute(Application::APP_ID . '.frame.page'),
				'staticUrl' => $this->build->staticPath(),
				'staticPage' => $this->build->hasStaticPage(),
			],
			'author' => $this->userSession->getUser()?->getDisplayName() ?? '',
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		return new TemplateResponse(Application::APP_ID, 'admin');
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
