<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Controller;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\BodyTooLargeException;
use OCA\ZeddFigCraft\Service\FileAccess;
use OCA\ZeddFigCraft\Service\FileLocks;
use OCA\ZeddFigCraft\Service\FileNames;
use OCA\ZeddFigCraft\Service\RequestBody;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\Files\File;
use OCP\Files\ForbiddenException;
use OCP\Files\InvalidPathException;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Reads, writes and creates the files the editor works on. Everything goes by file or folder id in the user's own view
 * (FileAccess), with Nextcloud's permissions checked on each request; CSRF protected (requesttoken header).
 *
 * Errors are JSON: {"error": "<code>", "message": "<text>"}; a conflict also carries the file as it is now.
 * File contents are never logged.
 */
class FileApiController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly FileAccess $files,
		private readonly FileNames $names,
		private readonly AppSettings $settings,
		private readonly RequestBody $body,
		private readonly FileLocks $locks,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * The bytes of a document, with its etag in the ETag header.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/file/{fileId}', requirements: ['fileId' => '\d+'])]
	public function read(int $fileId): Response {
		$uid = $this->uid();
		$file = $uid === null ? null : $this->files->find($uid, $fileId);
		if ($uid === null || $file === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		if ($file->getSize() > $this->settings->maxFileBytes()) {
			return $this->error(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, 'too_large', 'The file is larger than the editor accepts');
		}
		$headers = [
			'Content-Type' => 'application/octet-stream',
			'Content-Disposition' => 'attachment',
			'ETag' => '"' . $file->getEtag() . '"',
			'Cache-Control' => 'no-store',
		];
		if ($file->getSize() === 0) {
			// StreamResponse answers 400 for an empty stream (Output::setReadfile counts 0 bytes as a failure)
			return new DataDisplayResponse('', Http::STATUS_OK, $headers);
		}
		try {
			$stream = $file->fopen('rb');
		} catch (LockedException) {
			return $this->error(Http::STATUS_LOCKED, 'locked', 'The file is locked');
		} catch (NotPermittedException|NotFoundException) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		if ($stream === false) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		$response = new StreamResponse($stream);
		foreach ($headers as $name => $value) {
			$response->addHeader($name, $value);
		}
		return $response;
	}

	/**
	 * What the editor knows about a file (after a conflict, for example).
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/file/{fileId}/meta', requirements: ['fileId' => '\d+'])]
	public function meta(int $fileId): JSONResponse {
		$uid = $this->uid();
		$file = $uid === null ? null : $this->files->find($uid, $fileId);
		if ($uid === null || $file === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		return new JSONResponse($this->files->meta($uid, $file));
	}

	/**
	 * Replaces a document, only if it is still the version the editor read (If-Match: its etag). A new version
	 * appears in the Versions tab, as for any write.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/file/{fileId}', requirements: ['fileId' => '\d+'])]
	public function write(int $fileId): JSONResponse {
		$uid = $this->uid();
		$file = $uid === null ? null : $this->files->find($uid, $fileId);
		if ($uid === null || $file === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		$expected = self::etag($this->request->getHeader('If-Match'));
		if ($expected === '') {
			return $this->error(Http::STATUS_PRECONDITION_REQUIRED, 'etag_required', 'If-Match with the etag of the file is required');
		}
		if (!$file->isUpdateable()) {
			return $this->error(Http::STATUS_FORBIDDEN, 'read_only', 'You can not change this file');
		}
		if ($expected !== (string)$file->getEtag()) {
			return $this->conflict($uid, $file);
		}

		$body = $this->readBody();
		if ($body instanceof JSONResponse) {
			return $body;
		}
		try {
			if (($invalid = $this->checkDocument($file->getName(), $body)) !== null) {
				return $invalid;
			}
			$file->putContent($body);
		} catch (LockedException) {
			return $this->error(Http::STATUS_LOCKED, 'locked', 'The file is locked by someone else');
		} catch (NotPermittedException|ForbiddenException) {
			return $this->error(Http::STATUS_FORBIDDEN, 'read_only', 'You can not change this file');
		} finally {
			// Nextcloud closes a stream it wrote from; one we returned early with is still open
			if (is_resource($body)) {
				fclose($body);
			}
		}

		$saved = $this->files->find($uid, $fileId);
		return new JSONResponse($saved === null ? null : $this->files->meta($uid, $saved));
	}

	/**
	 * Creates a file in a folder: a document (kind=document, what a Save As writes) or a copy/export (kind=export).
	 * Never overwrites: a name in use gets " (2)", " (3)"… The answer says which name was used.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/folder/{folderId}/file', requirements: ['folderId' => '\d+'])]
	public function create(int $folderId, string $name = '', string $kind = 'export'): JSONResponse {
		$uid = $this->uid();
		$folder = $uid === null ? null : $this->files->findFolder($uid, $folderId);
		if ($uid === null || $folder === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'Folder not found');
		}
		if (!in_array($kind, ['document', 'export'], true)) {
			return $this->error(Http::STATUS_BAD_REQUEST, 'bad_kind', 'kind must be "document" or "export"');
		}
		if (!$this->names->isValid($name)) {
			return $this->error(Http::STATUS_BAD_REQUEST, 'bad_name', 'This file name is not allowed');
		}
		if ($kind === 'document' && !$this->names->isDocument($name)) {
			return $this->error(Http::STATUS_BAD_REQUEST, 'bad_name', 'A document must be a .figcraft or .json file');
		}
		if (!$folder->isCreatable()) {
			return $this->error(Http::STATUS_FORBIDDEN, 'read_only', 'You can not create files in this folder');
		}

		$body = $this->readBody();
		if ($body instanceof JSONResponse) {
			return $body;
		}
		try {
			if ($kind === 'document' && ($invalid = $this->checkDocument($name, $body)) !== null) {
				return $invalid;
			}
			$created = $folder->newFile($folder->getNonExistingName($name), $body);
		} catch (LockedException) {
			return $this->error(Http::STATUS_LOCKED, 'locked', 'The folder is locked');
		} catch (NotPermittedException|ForbiddenException) {
			return $this->error(Http::STATUS_FORBIDDEN, 'read_only', 'You can not create files in this folder');
		} catch (InvalidPathException) {
			return $this->error(Http::STATUS_BAD_REQUEST, 'bad_name', 'This file name is not allowed');
		} finally {
			// Nextcloud closes a stream it wrote from; one we returned early with is still open
			if (is_resource($body)) {
				fclose($body);
			}
		}
		if (!$created instanceof File) {
			return $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, 'not_created', 'The file was not created');
		}

		return new JSONResponse($this->files->meta($uid, $created), Http::STATUS_CREATED);
	}

	/**
	 * Takes or extends the user's lock while the editor is open (when locking is on). 409 with lockedBy when someone
	 * else holds it.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/file/{fileId}/lock', requirements: ['fileId' => '\d+'])]
	public function lock(int $fileId): JSONResponse {
		$uid = $this->uid();
		$file = $uid === null ? null : $this->files->find($uid, $fileId);
		if ($uid === null || $file === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		if (!$this->locks->enabled() || !$file->isUpdateable()) {
			return new JSONResponse(['locked' => false]);
		}
		$lockedBy = $this->locks->acquire($uid, $file);
		if ($lockedBy !== null) {
			return new JSONResponse(['error' => 'locked', 'message' => 'The file is locked by someone else', 'lockedBy' => $lockedBy], Http::STATUS_CONFLICT);
		}
		return new JSONResponse(['locked' => true]);
	}

	/** Releases the user's lock when the editor closes or moves to another file. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/file/{fileId}/lock', requirements: ['fileId' => '\d+'])]
	public function unlock(int $fileId): JSONResponse {
		$uid = $this->uid();
		$file = $uid === null ? null : $this->files->find($uid, $fileId);
		if ($uid === null || $file === null) {
			return $this->error(Http::STATUS_NOT_FOUND, 'not_found', 'File not found');
		}
		$this->locks->release($uid, $file);
		return new JSONResponse(['locked' => false]);
	}

	private function uid(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	/**
	 * @return resource|JSONResponse
	 */
	private function readBody() {
		$max = $this->settings->maxFileBytes();
		$length = $this->request->getHeader('Content-Length');
		if ($length !== '' && ctype_digit($length) && (int)$length > $max) {
			return $this->error(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, 'too_large', 'The file is larger than the editor accepts');
		}
		try {
			$body = $this->body->read($max);
		} catch (BodyTooLargeException) {
			return $this->error(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, 'too_large', 'The file is larger than the editor accepts');
		} catch (\RuntimeException $e) {
			$this->logger->warning('zeddfigcraft: request body unreadable', ['exception' => $e]);
			return $this->error(Http::STATUS_BAD_REQUEST, 'no_body', 'The file was not received');
		}
		$stat = fstat($body);
		if ($stat === false || $stat['size'] === 0) {
			fclose($body);
			// an empty document is never a save: most likely a body lost on the way
			return $this->error(Http::STATUS_BAD_REQUEST, 'no_body', 'The file was not received');
		}
		return $body;
	}

	/**
	 * A document file must look like one (a ZIP, or the raw JSON form), so a broken upload never replaces a good
	 * document.
	 *
	 * @param resource $body at offset 0, left there
	 */
	private function checkDocument(string $name, $body): ?JSONResponse {
		if (!FileAccess::isDocumentName($name)) {
			return null;
		}
		$head = (string)fread($body, 64);
		rewind($body);
		if (str_starts_with($head, "PK\x03\x04")) {
			return null;
		}
		// the raw JSON form, maybe after a byte order mark or white space
		if (str_starts_with(ltrim($head, "\xEF\xBB\xBF \t\r\n"), '{')) {
			return null;
		}
		return $this->error(Http::STATUS_BAD_REQUEST, 'not_a_document', 'This is not a FigCraft document');
	}

	private function conflict(string $uid, File $file): JSONResponse {
		return new JSONResponse([
			'error' => 'conflict',
			'message' => 'The file was changed by someone else',
			'file' => $this->files->meta($uid, $file),
		], Http::STATUS_CONFLICT);
	}

	/** An etag from an If-Match header: without quotes and weak marker. */
	public static function etag(string $header): string {
		$value = trim($header);
		if (str_starts_with($value, 'W/')) {
			$value = substr($value, 2);
		}
		return trim($value, '"');
	}

	/**
	 * @param Http::STATUS_* $status
	 */
	private function error(int $status, string $code, string $message): JSONResponse {
		return new JSONResponse(['error' => $code, 'message' => $message], $status);
	}
}
