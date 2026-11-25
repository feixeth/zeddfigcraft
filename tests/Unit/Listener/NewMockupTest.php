<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Listener;

use OCA\ZeddFigCraft\Listener\FillBlankDocumentListener;
use OCA\ZeddFigCraft\Listener\RegisterTemplateCreatorListener;
use OCA\ZeddFigCraft\Service\BlankDocument;
use OCP\Files\File;
use OCP\Files\Template\FileCreatedFromTemplateEvent;
use OCP\Files\Template\ITemplateManager;
use OCP\Files\Template\RegisterTemplateCreatorEvent;
use OCP\Files\Template\TemplateFileCreator;
use OCP\IL10N;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class NewMockupTest extends TestCase {
	public function testTheBlankDesignIsAFigcraftZip(): void {
		$bytes = (new BlankDocument())->bytes();
		$zip = new \ZipArchive();
		$path = (string)tempnam(sys_get_temp_dir(), 'zfc-blank');
		file_put_contents($path, $bytes);
		$this->assertTrue($zip->open($path) === true);
		$document = json_decode((string)$zip->getFromName('document.json'), true, 512, JSON_THROW_ON_ERROR);
		$zip->close();
		unlink($path);
		$this->assertSame('figcraft', $document['format']);
		$this->assertSame(1, $document['version']);
		$this->assertArrayHasKey('next_id', $document, 'FigCraft refuses a document without it');
	}

	public function testADamagedBlankDesignIsReported(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'zfc-blank');
		file_put_contents($path, 'not a zip');
		try {
			$this->expectException(\RuntimeException::class);
			(new BlankDocument($path))->bytes();
		} finally {
			unlink($path);
		}
	}

	public function testTheNewMenuOffersAMockup(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$creators = [];
		$manager = $this->createMock(ITemplateManager::class);
		$manager->method('registerTemplateFileCreator')->willReturnCallback(static function (callable $callback) use (&$creators): void {
			$creators[] = $callback;
		});

		(new RegisterTemplateCreatorListener($factory))->handle(new RegisterTemplateCreatorEvent($manager));

		$this->assertCount(1, $creators);
		$creator = $creators[0]();
		$this->assertInstanceOf(TemplateFileCreator::class, $creator);
		$data = $creator->jsonSerialize();
		$this->assertSame('zeddfigcraft', $data['app']);
		$this->assertSame('New mockup', $data['label']);
		$this->assertSame('.figcraft', $data['extension']);
		$this->assertSame(['application/x-figcraft'], $data['mimetypes']);
	}

	private function target(string $name, int $size): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getSize')->willReturn($size);
		return $file;
	}

	private function fill(?File $template, File $target): void {
		(new FillBlankDocumentListener(new BlankDocument(), $this->createMock(LoggerInterface::class)))
			->handle(new FileCreatedFromTemplateEvent($template, $target, []));
	}

	public function testAnEmptyNewMockupGetsTheBlankDesign(): void {
		$target = $this->target('New mockup.figcraft', 0);
		$target->expects($this->once())->method('putContent')->with($this->callback(
			static fn ($bytes): bool => is_string($bytes) && str_starts_with($bytes, "PK\x03\x04"),
		));
		$this->fill(null, $target);
	}

	public function testAMockupFromAUserTemplateIsLeftAsCopied(): void {
		$target = $this->target('New mockup.figcraft', 4096);
		$target->expects($this->never())->method('putContent');
		$this->fill($this->createMock(File::class), $target);
	}

	public function testOtherAppsNewFilesAreLeftAlone(): void {
		$target = $this->target('New document.odt', 0);
		$target->expects($this->never())->method('putContent');
		$this->fill(null, $target);
	}
}
