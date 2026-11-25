<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Preview;

use OCA\ZeddFigCraft\Preview\FigcraftPreview;
use PHPUnit\Framework\TestCase;

class FigcraftPreviewTest extends TestCase {
	private const PNG = "\x89PNG\r\n\x1a\n";

	/** @var list<string> */
	private array $files = [];

	protected function tearDown(): void {
		foreach ($this->files as $file) {
			@unlink($file);
		}
	}

	/** @param array<string, string> $entries */
	private function zip(array $entries): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'zfc-zip');
		$this->files[] = $path;
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		foreach ($entries as $name => $bytes) {
			$zip->addFromString($name, $bytes);
		}
		$zip->close();
		return $path;
	}

	public function testItReadsTheThumbnailOfARealExample(): void {
		$example = __DIR__ . '/../../fixtures/ridgeline-app.figcraft';
		$png = FigcraftPreview::readThumbnail($example);
		$this->assertNotNull($png);
		$this->assertStringStartsWith(self::PNG, $png);
	}

	public function testNoThumbnailMeansNoPreview(): void {
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['document.json' => '{}'])));
		$blank = __DIR__ . '/../../../assets/blank.figcraft';
		$this->assertNull(FigcraftPreview::readThumbnail($blank));
	}

	public function testOnlyTheExactEntryIsRead(): void {
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['images/thumbnail.png' => self::PNG . 'x'])));
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['THUMBNAIL.PNG' => self::PNG . 'x'])));
	}

	public function testSomethingElseNamedThumbnailIsRefused(): void {
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['thumbnail.png' => '<svg onload="x"/>'])));
	}

	public function testAZipBombIsRefused(): void {
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['thumbnail.png' => self::PNG . str_repeat("\0", 4 * 1024 * 1024)])));
	}

	public function testAnOversizedThumbnailIsRefused(): void {
		$this->assertNull(FigcraftPreview::readThumbnail($this->zip(['thumbnail.png' => self::PNG . random_bytes(FigcraftPreview::MAX_THUMBNAIL_BYTES)])));
	}

	public function testNotAZipIsNoPreview(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'zfc-zip');
		$this->files[] = $path;
		file_put_contents($path, '{"format":"figcraft"}');
		$this->assertNull(FigcraftPreview::readThumbnail($path));
	}
}
