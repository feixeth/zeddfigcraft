<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Controller;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCA\ZeddFigCraft\Service\FileAccess;
use OCA\ZeddFigCraft\Service\FileLocks;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

/**
 * The editor page: the FigCraft build framed in host mode on the Nextcloud origin, for one file the user can read.
 */
class EditorController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly FigcraftBuild $build,
		private readonly AppSettings $settings,
		private readonly FileAccess $files,
		private readonly FileLocks $locks,
		private readonly IInitialState $initialState,
		private readonly IUserSession $userSession,
		private readonly IURLGenerator $urlGenerator,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/edit/{fileId}', requirements: ['fileId' => '\d+'])]
	public function edit(int $fileId): TemplateResponse {
		$user = $this->userSession->getUser();
		$file = $user === null ? null : $this->files->editableFile($user->getUID(), $fileId);
		if ($user === null || $file === null) {
			// The same answer for "missing" and "not yours": nothing tells a file id exists.
			$response = new TemplateResponse('core', '404', [], TemplateResponse::RENDER_AS_GUEST);
			$response->setStatus(Http::STATUS_NOT_FOUND);
			return $response;
		}

		// Only reported here: the page takes the lock once loaded. Taken now, it could be released right after by the
		// previous page of a reload, whose release request arrives late.
		$lockedBy = null;
		if ($file['canUpdate'] && $this->locks->enabled()) {
			$node = $this->files->find($user->getUID(), $fileId);
			$lockedBy = $node === null ? null : $this->locks->heldByOther($user->getUID(), $node);
		}

		$folderPath = dirname($file['path']);
		$this->initialState->provideInitialState('editor', [
			'fileId' => $file['fileId'],
			'name' => $file['name'],
			'path' => $file['path'],
			'canUpdate' => $file['canUpdate'] && $lockedBy === null,
			'lockedBy' => $lockedBy,
			'lockEnabled' => $this->locks->enabled(),
			'folderId' => $file['folderId'],
			'canCreateInFolder' => $file['canCreateInFolder'],
			'userId' => $user->getUID(),
			'author' => $user->getDisplayName(),
			// the page Nextcloud serves for the iframe, with its own CSP (FrameController)
			'frameUrl' => $this->urlGenerator->linkToRoute(Application::APP_ID . '.frame.page'),
			'canDownload' => $file['canDownload'],
			'installed' => $this->build->isInstalled(),
			'figcraftVersion' => $this->build->version(),
			'forceWebgl' => $this->settings->forceWebgl(),
			// Back to the folder with the file highlighted; no "openfile", which would open the editor again.
			'closeUrl' => $this->urlGenerator->linkToRoute('files.view.indexViewFileid', [
				'view' => 'files',
				'fileid' => $file['fileId'],
				'dir' => $folderPath === '.' ? '/' : $folderPath,
			]),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-editor');

		$response = new TemplateResponse(Application::APP_ID, 'editor');
		$csp = new ContentSecurityPolicy();
		// The build is served from this origin; the host mode only works same-origin.
		$csp->addAllowedFrameDomain("'self'");
		$response->setContentSecurityPolicy($csp);
		return $response;
	}
}
