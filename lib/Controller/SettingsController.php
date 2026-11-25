<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Controller;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Saves the admin settings. Admins only: no #[NoAdminRequired].
 */
class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly AppSettings $settings,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function update(mixed $maxFileSizeMb = null, mixed $forceWebgl = null, mixed $useLock = null): JSONResponse {
		if ($maxFileSizeMb !== null) {
			if (!is_int($maxFileSizeMb) || $maxFileSizeMb < 1 || $maxFileSizeMb > AppSettings::HARD_MAX_SIZE_MB) {
				return new JSONResponse([
					'error' => 'bad_size',
					'message' => 'The size limit must be a whole number of MB between 1 and ' . AppSettings::HARD_MAX_SIZE_MB,
				], Http::STATUS_BAD_REQUEST);
			}
			$this->settings->setMaxFileSizeMb($maxFileSizeMb);
		}
		if ($forceWebgl !== null) {
			if (!is_bool($forceWebgl)) {
				return new JSONResponse(['error' => 'bad_webgl', 'message' => 'forceWebgl must be true or false'], Http::STATUS_BAD_REQUEST);
			}
			$this->settings->setForceWebgl($forceWebgl);
		}
		if ($useLock !== null) {
			if (!is_bool($useLock)) {
				return new JSONResponse(['error' => 'bad_lock', 'message' => 'useLock must be true or false'], Http::STATUS_BAD_REQUEST);
			}
			$this->settings->setUseLock($useLock);
		}
		return new JSONResponse([
			'maxFileSizeMb' => $this->settings->maxFileSizeMb(),
			'forceWebgl' => $this->settings->forceWebgl(),
			'useLock' => $this->settings->useLock(),
		]);
	}
}
