<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\MimeTypes;
use OCP\Files\IMimeTypeLoader;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MimeTypesTest extends TestCase {
	private string $dir;
	private IMimeTypeLoader&MockObject $loader;
	private LoggerInterface&MockObject $logger;
	private MimeTypes $mimeTypes;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/zfc-mime-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->loader = $this->createMock(IMimeTypeLoader::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mimeTypes = new MimeTypes($this->loader, $this->logger, $this->dir);
	}

	protected function tearDown(): void {
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/** @return array<string, mixed>|null */
	private function read(string $name): ?array {
		$path = $this->dir . '/' . $name;
		return is_file($path) ? json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
	}

	public function testRegisterCreatesBothListsAndUpdatesTheFileCache(): void {
		$this->loader->expects($this->once())->method('getId')->with('application/x-figcraft')->willReturn(42);
		$this->loader->expects($this->once())->method('updateFilecache')->with('figcraft', 42)->willReturn(3);

		$this->assertSame(3, $this->mimeTypes->register());
		$this->assertSame(['figcraft' => ['application/x-figcraft']], $this->read('mimetypemapping.json'));
		$this->assertSame(['application/x-figcraft' => 'x-office-drawing'], $this->read('mimetypealiases.json'));
	}

	public function testRegisterKeepsTheAdminsEntriesAndIsIdempotent(): void {
		file_put_contents($this->dir . '/mimetypemapping.json', '{"drawio": ["application/x-drawio"]}');
		file_put_contents($this->dir . '/mimetypealiases.json', '{"application/x-drawio": "x-office-drawing"}');

		$this->mimeTypes->register();
		$this->mimeTypes->register();

		$this->assertSame([
			'drawio' => ['application/x-drawio'],
			'figcraft' => ['application/x-figcraft'],
		], $this->read('mimetypemapping.json'));
		$this->assertSame([
			'application/x-drawio' => 'x-office-drawing',
			'application/x-figcraft' => 'x-office-drawing',
		], $this->read('mimetypealiases.json'));
	}

	public function testAFileThatIsNotJsonIsLeftAlone(): void {
		file_put_contents($this->dir . '/mimetypemapping.json', '{ broken');
		$this->logger->expects($this->once())->method('warning');

		$this->mimeTypes->register();

		$this->assertSame('{ broken', file_get_contents($this->dir . '/mimetypemapping.json'));
		$this->assertSame(['application/x-figcraft' => 'x-office-drawing'], $this->read('mimetypealiases.json'));
	}

	public function testUnregisterRemovesOnlyThisAppsEntries(): void {
		file_put_contents($this->dir . '/mimetypemapping.json', '{"drawio": ["application/x-drawio"]}');
		$this->mimeTypes->register();

		$this->mimeTypes->unregister();

		$this->assertSame(['drawio' => ['application/x-drawio']], $this->read('mimetypemapping.json'));
		$this->assertSame([], $this->read('mimetypealiases.json'));
	}

	public function testUnregisterKeepsAnEntryAnAdminChanged(): void {
		file_put_contents($this->dir . '/mimetypealiases.json', '{"application/x-figcraft": "image"}');

		$this->mimeTypes->unregister();

		$this->assertSame(['application/x-figcraft' => 'image'], $this->read('mimetypealiases.json'));
		$this->assertNull($this->read('mimetypemapping.json'), 'no file is created just to remove nothing');
	}
}
