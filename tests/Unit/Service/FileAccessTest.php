<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\FileAccess;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FileAccessTest extends TestCase {
	private IRootFolder&MockObject $root;
	private Folder&MockObject $userFolder;
	private FileAccess $access;

	protected function setUp(): void {
		$this->root = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(Folder::class);
		$this->root->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->access = new FileAccess($this->root);
	}

	private function file(string $name, bool $readable = true, bool $updateable = true): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getPath')->willReturn('/alice/files/Projets/' . $name);
		$file->method('isReadable')->willReturn($readable);
		$file->method('isUpdateable')->willReturn($updateable);
		$file->method('getId')->willReturn(7);
		$file->method('getEtag')->willReturn('etag7');
		$file->method('getMTime')->willReturn(1764000000);
		$file->method('getSize')->willReturn(58167);
		$parent = $this->createMock(Folder::class);
		$parent->method('getId')->willReturn(3);
		$parent->method('isCreatable')->willReturn(false);
		$file->method('getParent')->willReturn($parent);
		return $file;
	}

	private function given(?Node $node): void {
		$this->userFolder->method('getFirstNodeById')->willReturnCallback(
			fn (int $id): ?Node => match ($id) {
				7 => $node,
				3 => $this->createMock(Folder::class),
				default => null,
			},
		);
		$this->userFolder->method('getRelativePath')->willReturnCallback(
			static fn (string $path): string => substr($path, strlen('/alice/files')),
		);
	}

	public function testAReadableDocumentIsDescribed(): void {
		$this->given($this->file('Poster.figcraft', updateable: false));

		$this->assertSame([
			'fileId' => 7,
			'name' => 'Poster.figcraft',
			'path' => '/Projets/Poster.figcraft',
			'folderId' => 3,
			'etag' => 'etag7',
			'mtime' => 1764000000,
			'size' => 58167,
			'canUpdate' => false,
			'canCreateInFolder' => false,
		], $this->access->editableFile('alice', 7));
	}

	public function testNothingIsFoundOutsideTheUsersView(): void {
		$this->given(null);
		$this->assertNull($this->access->editableFile('alice', 7));
	}

	public function testAFolderIsNotADocument(): void {
		$this->given($this->createMock(Folder::class));
		$this->assertNull($this->access->editableFile('alice', 7));
	}

	public function testAnUnreadableFileIsNotOpened(): void {
		$this->given($this->file('Poster.figcraft', readable: false));
		$this->assertNull($this->access->editableFile('alice', 7));
	}

	public function testOtherFileTypesAreNotOpened(): void {
		$this->given($this->file('Poster.png'));
		$this->assertNull($this->access->editableFile('alice', 7));
	}

	public function testAStorageRefusalIsNotFound(): void {
		$this->userFolder->method('getFirstNodeById')->willThrowException(new NotPermittedException());
		$this->assertNull($this->access->find('alice', 7));
	}

	/** @return list<array{string, bool}> */
	public static function names(): array {
		return [
			['Poster.figcraft', true],
			['POSTER.FIGCRAFT', true],
			['document.json', true],
			['Poster.fig', false],
			['Poster.figcraft.png', false],
			['figcraft', false],
		];
	}

	#[DataProvider('names')]
	public function testDocumentNames(string $name, bool $expected): void {
		$this->assertSame($expected, FileAccess::isDocumentName($name));
	}
}
