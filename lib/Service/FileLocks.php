<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\OwnerLockedException;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Locks a file while someone edits it, through the File locking app (files_lock) when it is installed and the admin
 * turned the option on. Without it, the etag check on every save is the safeguard.
 *
 * A user lock: its owner keeps writing (the editor, WebDAV, the desktop client), everyone else gets the file
 * read-only until the editor releases it, or until files_lock's own timeout (lock_timeout) ends it.
 */
class FileLocks {
	public function __construct(
		private readonly ILockManager $lockManager,
		private readonly AppSettings $settings,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/** Whether files_lock is there to lock with (whatever the setting). */
	public function providerAvailable(): bool {
		return $this->lockManager->isLockProviderAvailable();
	}

	public function enabled(): bool {
		return $this->settings->useLock() && $this->providerAvailable();
	}

	/**
	 * Locks $file for $userId, or extends their lock. Returns null when the user holds the lock (or locking is off),
	 * else the display name of whoever holds it.
	 */
	public function acquire(string $userId, File $file): ?string {
		if (!$this->enabled()) {
			return null;
		}
		try {
			$this->lockManager->lock(new LockContext($file, ILock::TYPE_USER, $userId));
			return null;
		} catch (OwnerLockedException $e) {
			$lock = $e->getLock();
			if ($lock->getType() === ILock::TYPE_USER && $lock->getOwner() === $userId) {
				return null;
			}
			return $this->ownerName($lock);
		} catch (\Throwable $e) {
			// No lock is better than no editor: the etag check still guards the saves.
			$this->logger->warning('zeddfigcraft: the file could not be locked', ['exception' => $e]);
			return null;
		}
	}

	/** The display name of whoever else holds a lock on $file (locking on), or null. Takes no lock. */
	public function heldByOther(string $userId, File $file): ?string {
		if (!$this->enabled()) {
			return null;
		}
		try {
			foreach ($this->lockManager->getLocks((int)$file->getId()) as $lock) {
				if (!($lock->getType() === ILock::TYPE_USER && $lock->getOwner() === $userId)) {
					return $this->ownerName($lock);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('zeddfigcraft: the locks of a file could not be read', ['exception' => $e]);
		}
		return null;
	}

	/** Releases $userId's lock on $file, if any. */
	public function release(string $userId, File $file): void {
		if (!$this->providerAvailable()) {
			return;
		}
		try {
			foreach ($this->lockManager->getLocks((int)$file->getId()) as $lock) {
				if ($lock->getType() === ILock::TYPE_USER && $lock->getOwner() === $userId) {
					$this->lockManager->unlock(new LockContext($file, ILock::TYPE_USER, $userId));
					return;
				}
			}
		} catch (\Throwable $e) {
			$this->logger->warning('zeddfigcraft: the file could not be unlocked', ['exception' => $e]);
		}
	}

	private function ownerName(ILock $lock): string {
		if ($lock->getType() === ILock::TYPE_USER) {
			return $this->userManager->getDisplayName($lock->getOwner()) ?? $lock->getOwner();
		}
		return $lock->getOwner();
	}
}
