<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Preview;

use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\MimeTypes;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\IImage;
use OCP\Image;
use OCP\Preview\IProviderV2;
use Psr\Log\LoggerInterface;

/**
 * Previews in Files: the thumbnail.png FigCraft stores in a .figcraft archive, when there is one (a new blank design
 * has none: it keeps the file type icon).
 *
 * The archive comes from users: only the entry named exactly thumbnail.png is read, after checking its size, its
 * compression ratio and its PNG signature, and only for files within the app's size limit.
 */
class FigcraftPreview implements IProviderV2 {
	public const ENTRY = 'thumbnail.png';
	/** Decompressed: a design thumbnail is a few hundred KB. */
	public const MAX_THUMBNAIL_BYTES = 8 * 1024 * 1024;
	/** Deflate rarely beats 1:20 on a PNG; far more is a zip bomb. */
	public const MAX_RATIO = 100;

	public function __construct(
		private readonly AppSettings $settings,
		private readonly LoggerInterface $logger,
	) {
	}

	public function getMimeType(): string {
		return '/^' . preg_quote(MimeTypes::MIME, '/') . '$/';
	}

	public function isAvailable(FileInfo $file): bool {
		$size = $file->getSize();
		return $size > 0 && $size <= $this->settings->maxFileBytes();
	}

	public function getThumbnail(File $file, int $maxX, int $maxY): ?IImage {
		if (!$this->isAvailable($file)) {
			return null;
		}
		try {
			// the file itself on local storage, a temporary copy otherwise
			$path = $file->getStorage()->getLocalFile($file->getInternalPath());
		} catch (\Throwable $e) {
			$this->logger->debug('zeddfigcraft: no local copy for a preview', ['exception' => $e]);
			return null;
		}
		if (!is_string($path) || $path === '') {
			return null;
		}
		$png = self::readThumbnail($path);
		if ($png === null) {
			return null;
		}
		$image = new Image();
		$image->loadFromData($png);
		if (!$image->valid()) {
			return null;
		}
		$image->scaleDownToFit($maxX, $maxY);
		return $image;
	}

	/** The PNG bytes of thumbnail.png in the archive at $path, or null when it is missing or suspicious. */
	public static function readThumbnail(string $path): ?string {
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			return null;
		}
		try {
			$stat = $zip->statName(self::ENTRY);
			if ($stat === false || $stat['name'] !== self::ENTRY) {
				return null;
			}
			$size = (int)$stat['size'];
			$compressed = max(1, (int)$stat['comp_size']);
			if ($size <= 0 || $size > self::MAX_THUMBNAIL_BYTES || $size / $compressed > self::MAX_RATIO) {
				return null;
			}
			$bytes = $zip->getFromIndex((int)$stat['index'], $size);
			if (!is_string($bytes) || strlen($bytes) !== $size || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
				return null;
			}
			return $bytes;
		} finally {
			$zip->close();
		}
	}
}
