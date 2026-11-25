<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCA\ZeddFigCraft\AppInfo\Application;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;

/**
 * The admin settings (Administration settings › Mockups (FigCraft), or `occ config:app:set zeddfigcraft <key>`).
 */
class AppSettings {
	public const MAX_SIZE_KEY = 'max_file_size_mb';
	public const DEFAULT_MAX_SIZE_MB = 100;
	/** FigCraft refuses to open more than 512 MB in the browser: a larger limit would only fail later. */
	public const HARD_MAX_SIZE_MB = 512;
	public const FORCE_WEBGL_KEY = 'force_webgl';
	public const USE_LOCK_KEY = 'use_lock';

	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	/** The size limit in MB, as set (clamped). */
	public function maxFileSizeMb(): int {
		try {
			$megabytes = $this->appConfig->getValueInt(Application::APP_ID, self::MAX_SIZE_KEY, self::DEFAULT_MAX_SIZE_MB);
		} catch (AppConfigTypeConflictException) {
			// set with occ without --type=integer: stored as a string
			$raw = trim($this->appConfig->getValueString(Application::APP_ID, self::MAX_SIZE_KEY, ''));
			$megabytes = ctype_digit($raw) ? (int)$raw : self::DEFAULT_MAX_SIZE_MB;
		}
		return max(1, min(self::HARD_MAX_SIZE_MB, $megabytes));
	}

	public function setMaxFileSizeMb(int $megabytes): void {
		if ($megabytes < 1 || $megabytes > self::HARD_MAX_SIZE_MB) {
			throw new \InvalidArgumentException('the size limit must be between 1 and ' . self::HARD_MAX_SIZE_MB . ' MB');
		}
		$this->retype(self::MAX_SIZE_KEY, IAppConfig::VALUE_INT);
		$this->appConfig->setValueInt(Application::APP_ID, self::MAX_SIZE_KEY, $megabytes);
	}

	/** Start FigCraft on WebGL2 instead of WebGPU (?webgl), for drivers where WebGPU misbehaves. */
	public function forceWebgl(): bool {
		try {
			return $this->appConfig->getValueBool(Application::APP_ID, self::FORCE_WEBGL_KEY, false);
		} catch (AppConfigTypeConflictException) {
			return in_array(strtolower(trim($this->appConfig->getValueString(Application::APP_ID, self::FORCE_WEBGL_KEY, ''))), ['1', 'true', 'yes', 'on'], true);
		}
	}

	public function setForceWebgl(bool $force): void {
		$this->retype(self::FORCE_WEBGL_KEY, IAppConfig::VALUE_BOOL);
		$this->appConfig->setValueBool(Application::APP_ID, self::FORCE_WEBGL_KEY, $force);
	}

	/** Lock files while they are edited, when files_lock is installed (off by default: see FileLocks). */
	public function useLock(): bool {
		try {
			return $this->appConfig->getValueBool(Application::APP_ID, self::USE_LOCK_KEY, false);
		} catch (AppConfigTypeConflictException) {
			return in_array(strtolower(trim($this->appConfig->getValueString(Application::APP_ID, self::USE_LOCK_KEY, ''))), ['1', 'true', 'yes', 'on'], true);
		}
	}

	public function setUseLock(bool $use): void {
		$this->retype(self::USE_LOCK_KEY, IAppConfig::VALUE_BOOL);
		$this->appConfig->setValueBool(Application::APP_ID, self::USE_LOCK_KEY, $use);
	}

	/** A value stored under another type (occ without --type) can't be overwritten as this one: drop it first. */
	private function retype(string $key, int $type): void {
		if ($this->appConfig->hasKey(Application::APP_ID, $key) && $this->appConfig->getValueType(Application::APP_ID, $key) !== $type) {
			$this->appConfig->deleteKey(Application::APP_ID, $key);
		}
	}

	/** The largest file the editor reads, writes or creates, in bytes. */
	public function maxFileBytes(): int {
		return $this->maxFileSizeMb() * 1024 * 1024;
	}
}
