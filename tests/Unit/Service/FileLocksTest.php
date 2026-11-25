<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\FileLocks;
use OCP\Files\File;
use OCP\Files\Lock\ILock;
use OCP\Files\Lock\ILockManager;
use OCP\Files\Lock\LockContext;
use OCP\Files\Lock\NoLockProviderException;
use OCP\Files\Lock\OwnerLockedException;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileLocksTest extends TestCase {
	private ILockManager&MockObject $manager;
	private File&MockObject $file;

	protected function setUp(): void {
		$this->manager = $this->createMock(ILockManager::class);
		$this->manager->method('isLockProviderAvailable')->willReturn(true);
		$this->file = $this->createMock(File::class);
		$this->file->method('getId')->willReturn(7);
	}

	private function locks(bool $setting = true): FileLocks {
		$settings = $this->createMock(AppSettings::class);
		$settings->method('useLock')->willReturn($setting);
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnMap([['bob', 'Bob Martin']]);
		return new FileLocks($this->manager, $settings, $users, $this->createMock(LoggerInterface::class));
	}

	private function lock(string $owner, int $type = ILock::TYPE_USER): ILock {
		$lock = $this->createMock(ILock::class);
		$lock->method('getOwner')->willReturn($owner);
		$lock->method('getType')->willReturn($type);
		return $lock;
	}

	public function testTheEditorTakesAUserLock(): void {
		$this->manager->expects($this->once())->method('lock')->with($this->callback(
			fn (LockContext $context): bool => $context->getType() === ILock::TYPE_USER && $context->getOwner() === 'alice' && $context->getNode() === $this->file,
		))->willReturn($this->lock('alice'));
		$this->assertNull($this->locks()->acquire('alice', $this->file));
	}

	public function testSomeoneElsesLockNamesThem(): void {
		$this->manager->method('lock')->willThrowException(new OwnerLockedException($this->lock('bob')));
		$this->assertSame('Bob Martin', $this->locks()->acquire('alice', $this->file));
	}

	public function testOffMeansNoLock(): void {
		$this->manager->expects($this->never())->method('lock');
		$this->assertNull($this->locks(false)->acquire('alice', $this->file));
		$this->assertFalse($this->locks(false)->enabled());
	}

	public function testALockingFailureNeverBlocksTheEditor(): void {
		$this->manager->method('lock')->willThrowException(new NoLockProviderException());
		$this->assertNull($this->locks()->acquire('alice', $this->file));
	}

	public function testOnlyTheUsersOwnLockIsReleased(): void {
		$this->manager->method('getLocks')->with(7)->willReturn([$this->lock('bob')]);
		$this->manager->expects($this->never())->method('unlock');
		$this->locks()->release('alice', $this->file);
	}

	public function testTheUsersLockIsReleased(): void {
		$this->manager->method('getLocks')->willReturn([$this->lock('alice')]);
		$this->manager->expects($this->once())->method('unlock');
		$this->locks()->release('alice', $this->file);
	}

	public function testOthersLocksAreReportedWithoutLocking(): void {
		$this->manager->method('getLocks')->willReturn([$this->lock('alice'), $this->lock('bob')]);
		$this->manager->expects($this->never())->method('lock');
		$this->assertSame('Bob Martin', $this->locks()->heldByOther('alice', $this->file));
		$this->assertNull($this->locks(false)->heldByOther('alice', $this->file));
	}

	public function testOwnLockIsNotSomeoneElses(): void {
		$this->manager->method('getLocks')->willReturn([$this->lock('alice')]);
		$this->assertNull($this->locks()->heldByOther('alice', $this->file));
	}
}
