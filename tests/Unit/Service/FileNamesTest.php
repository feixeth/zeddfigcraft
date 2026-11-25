<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\FileNames;
use OCP\Files\IFilenameValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileNamesTest extends TestCase {
	private function names(bool $nextcloudSays = true): FileNames {
		$validator = $this->createMock(IFilenameValidator::class);
		$validator->method('isFilenameValid')->willReturn($nextcloudSays);
		return new FileNames($validator);
	}

	/** @return array<string, array{string}> */
	public static function goodNames(): array {
		return [
			'document' => ['Poster.figcraft'],
			'export' => ['App@2x.png'],
			'accents and spaces' => ['Écran d’accueil (v2).svg'],
			'emoji' => ['🎨 palette.pdf'],
			'255 characters' => [str_repeat('é', 251) . '.png'],
		];
	}

	#[DataProvider('goodNames')]
	public function testGoodNames(string $name): void {
		$this->assertTrue($this->names()->isValid($name));
	}

	/** @return array<string, array{string}> */
	public static function badNames(): array {
		return [
			'empty' => [''],
			'dot' => ['.'],
			'dot dot' => ['..'],
			'climbing' => ['../x.png'],
			'slash' => ['a/b.png'],
			'backslash' => ['a\\b.png'],
			'leading space' => [' x.png'],
			'trailing space' => ['x.png '],
			'new line' => ["x\n.png"],
			'NUL' => ["x\0.png"],
			'DEL' => ["x\x7F.png"],
			'C1 control' => ["x\u{85}.png"],
			'right-to-left override' => ["a\u{202E}gnp.exe"],
			'isolate' => ["a\u{2066}b.png"],
			'too long' => [str_repeat('a', 252) . '.png'],
			'not UTF-8' => ["\xFF\xFE.png"],
		];
	}

	#[DataProvider('badNames')]
	public function testBadNames(string $name): void {
		$this->assertFalse($this->names()->isValid($name));
	}

	public function testNextcloudsOwnRulesApply(): void {
		$this->assertFalse($this->names(false)->isValid('desktop.ini'));
	}

	public function testDocumentsAreFigcraftOrJsonButNotSidecars(): void {
		$names = $this->names();
		$this->assertTrue($names->isDocument('Poster.figcraft'));
		$this->assertTrue($names->isDocument('Poster.JSON'));
		$this->assertFalse($names->isDocument('Poster.variables.json'));
		$this->assertFalse($names->isDocument('Poster.png'));
		$this->assertFalse($names->isDocument('Poster.fig'));
	}
}
