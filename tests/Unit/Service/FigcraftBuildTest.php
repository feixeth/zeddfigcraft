<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

class FigcraftBuildTest extends TestCase {
	private string $app;
	private string $web;
	private FigcraftBuild $build;

	protected function setUp(): void {
		$this->app = sys_get_temp_dir() . '/zfc-build-' . bin2hex(random_bytes(6));
		$this->web = $this->app . '/figcraft-web';
		mkdir($this->web, 0700, true);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppPath')->willReturn($this->app);
		$apps->method('getAppWebPath')->willReturn('/custom_apps/zeddfigcraft');
		$this->build = new FigcraftBuild($apps);
	}

	protected function tearDown(): void {
		chmod($this->web, 0700);
		foreach (glob($this->web . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->web);
		rmdir($this->app);
	}

	public function testThePageIsReadFromItsJsonForm(): void {
		$this->assertFalse($this->build->isInstalled());
		$this->assertNull($this->build->page());

		file_put_contents($this->web . '/host-page.json', json_encode(['html' => '<!DOCTYPE html><p>é</p>']));
		$this->assertTrue($this->build->isInstalled());
		$this->assertSame('<!DOCTYPE html><p>é</p>', $this->build->page());
		$this->assertSame('/custom_apps/zeddfigcraft/figcraft-web', $this->build->staticPath());
	}

	public function testABrokenPageIsNoPage(): void {
		foreach (['{', '[]', '{"html": 3}', '{"html": ""}'] as $json) {
			file_put_contents($this->web . '/host-page.json', $json);
			$this->assertNull($this->build->page(), $json);
		}
	}

	public function testALeftoverStaticPageIsFoundAndRemoved(): void {
		$this->assertFalse($this->build->hasStaticPage());
		$this->assertFalse($this->build->removeStaticPage());

		file_put_contents($this->web . '/index.html', '<!DOCTYPE html>');
		$this->assertTrue($this->build->hasStaticPage());
		$this->assertTrue($this->build->removeStaticPage());
		$this->assertFileDoesNotExist($this->web . '/index.html');
		$this->assertFalse($this->build->hasStaticPage());
	}

	public function testAPageThatCanNotBeDeletedIsAnError(): void {
		file_put_contents($this->web . '/index.html', '<!DOCTYPE html>');
		chmod($this->web, 0500);
		if (is_writable($this->web)) {
			$this->markTestSkipped('running as a user who can write anywhere');
		}
		$this->expectException(\RuntimeException::class);
		$this->build->removeStaticPage();
	}
}
