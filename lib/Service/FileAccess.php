<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;

/**
 * @psalm-type FileMeta = array{fileId: int, name: string, path: string, folderId: int|null, etag: string, mtime: int, size: int, canUpdate: bool, canCreateInFolder: bool, canDownload: bool}
 *
 * Finds files by id in the user's own view of the storage, so shares received and team folders work and nothing
 * outside what the user can reach is ever found. Every request goes through here.
 *
 * A share can forbid downloads (share attribute permissions.download = false). Nextcloud then still lets the content be
 * viewed, unless the admin turned that off (shareapi_allow_view_without_download), and refuses copies out of the share
 * (apps/dav ViewOnlyPlugin). The app does the same: such a file is not found when its content can't be seen, and
 * canDownload tells the editor that no copy, export or Save As may leave it.
 */
class FileAccess {
	/** The extensions the editor opens: FigCraft documents, and the raw document.json form. */
	public const EXTENSIONS = ['figcraft', 'json'];

	public function __construct(
		private readonly IRootFolder $rootFolder,
	) {
	}

	/**
	 * The file $fileId as $userId sees it, when it is a readable FigCraft document; null otherwise.
	 *
	 * @return FileMeta|null
	 */
	public function editableFile(string $userId, int $fileId): ?array {
		$file = $this->find($userId, $fileId);
		return $file === null ? null : $this->meta($userId, $file);
	}

	/**
	 * What the editor needs to know about a file.
	 *
	 * @return FileMeta
	 */
	public function meta(string $userId, File $file): array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$folderId = null;
		$canCreateInFolder = false;
		try {
			$parent = $file->getParent();
			// the parent of a file shared alone is outside the user's view: no folder to write in then
			if ($userFolder->getFirstNodeById($parent->getId()) !== null) {
				$folderId = $parent->getId();
				$canCreateInFolder = $parent->isCreatable();
			}
		} catch (NotFoundException|NotPermittedException) {
		}
		return [
			'fileId' => (int)$file->getId(),
			'name' => $file->getName(),
			// relative to the user's root, as WebDAV and the Files app show it
			'path' => '/' . ltrim((string)$userFolder->getRelativePath($file->getPath()), '/'),
			'folderId' => $folderId,
			'etag' => (string)$file->getEtag(),
			'mtime' => (int)$file->getMTime(),
			'size' => (int)$file->getSize(),
			'canUpdate' => $file->isUpdateable(),
			'canCreateInFolder' => $canCreateInFolder,
			'canDownload' => self::shareAllows($file)['download'],
		];
	}

	/** The folder $folderId as $userId sees it, or null. */
	public function findFolder(string $userId, int $folderId): ?Folder {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($folderId);
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}
		return $node instanceof Folder ? $node : null;
	}

	public function find(string $userId, int $fileId): ?File {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
		} catch (NotFoundException|NotPermittedException) {
			return null;
		}
		if (!$node instanceof File || !$node->isReadable() || !self::isDocumentName($node->getName())) {
			return null;
		}
		if (!self::shareAllows($node)['view']) {
			return null;
		}
		return $node;
	}

	/**
	 * What the share $node comes through allows, as Nextcloud's own ViewOnly checks read it: seeing its content, and
	 * downloading it (copies out of the share). Everything is allowed for a node that is not in a received share.
	 *
	 * @return array{view: bool, download: bool}
	 */
	public static function shareAllows(Node $node): array {
		try {
			$storage = $node->getStorage();
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				return ['view' => true, 'download' => true];
			}
			/** @var ISharedStorage $storage */
			$share = $storage->getShare();
			return ['view' => $share->canSeeContent(), 'download' => $share->canDownload()];
		} catch (NotFoundException) {
			// fail closed: a share that can't be read allows nothing
			return ['view' => false, 'download' => false];
		}
	}

	public static function isDocumentName(string $name): bool {
		$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return in_array($extension, self::EXTENSIONS, true);
	}
}
