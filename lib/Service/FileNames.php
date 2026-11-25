<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCP\Files\IFilenameValidator;

/**
 * Names of files the editor creates. They come from the FigCraft frame, so from the document being edited: never a
 * path, always checked here and then by Nextcloud's own rules (forbidden names and characters, set by the admin).
 */
class FileNames {
	public const MAX_LENGTH = 255;

	public function __construct(
		private readonly IFilenameValidator $validator,
	) {
	}

	/** Whether $name may be created as is. */
	public function isValid(string $name): bool {
		if ($name === '' || $name !== trim($name) || $name === '.' || $name === '..') {
			return false;
		}
		if (mb_strlen($name) > self::MAX_LENGTH || strlen($name) > 4 * self::MAX_LENGTH || !mb_check_encoding($name, 'UTF-8')) {
			return false;
		}
		// path separators, control characters (C0, DEL, C1) and the bidi overrides that disguise an extension
		if (preg_match('/[\/\\\\\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/', $name) === 1) {
			return false;
		}
		return $this->validator->isFilenameValid($name);
	}

	/** Whether $name is a document file (what a Save As writes): .figcraft, or the raw .json form. */
	public function isDocument(string $name): bool {
		return FileAccess::isDocumentName($name) && !str_ends_with(strtolower($name), '.variables.json');
	}
}
