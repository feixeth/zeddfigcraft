<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Controller;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCA\ZeddFigCraft\Service\FramePage;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The page of the FigCraft iframe (the editor page and the admin check load it): signed-in users only, with the
 * strict policy of FramePage. Plain GET, changes nothing: no CSRF token (an iframe can't send one).
 */
class FrameController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly FigcraftBuild $build,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/frame')]
	public function page(): DataDisplayResponse {
		$html = $this->build->page();
		if ($html === null) {
			return self::text(Http::STATUS_NOT_FOUND, 'The FigCraft web build is not installed.');
		}
		try {
			$page = FramePage::fromBuild($html, $this->build->staticPath());
		} catch (\InvalidArgumentException $e) {
			$this->logger->error('zeddfigcraft: the FigCraft page can not be served', ['exception' => $e]);
			return self::text(Http::STATUS_INTERNAL_SERVER_ERROR, 'The FigCraft page can not be served.');
		}
		$response = new DataDisplayResponse($page->html, Http::STATUS_OK, [
			'Content-Type' => 'text/html; charset=utf-8',
			// the page names the build's files, which change with each FigCraft release
			'Cache-Control' => 'no-cache',
		]);
		$response->setContentSecurityPolicy($page->policy());
		return $response;
	}

	/** @param Http::STATUS_* $status */
	private static function text(int $status, string $message): DataDisplayResponse {
		return new DataDisplayResponse($message, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
	}
}
