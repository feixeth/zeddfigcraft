<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\AppSettings;
use OCA\ZeddFigCraft\Service\BodyTooLargeException;
use OCA\ZeddFigCraft\Service\RequestBody;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class RequestBodyTest extends TestCase {
	private string $source;

	protected function setUp(): void {
		$this->source = (string)tempnam(sys_get_temp_dir(), 'zfc-body');
	}

	protected function tearDown(): void {
		unlink($this->source);
	}

	public function testABodyUpToTheLimitIsReadWhole(): void {
		file_put_contents($this->source, str_repeat('x', 100));
		$body = (new RequestBody($this->source))->read(100);
		$this->assertSame(str_repeat('x', 100), stream_get_contents($body));
	}

	public function testOneByteMoreIsTooLarge(): void {
		file_put_contents($this->source, str_repeat('x', 101));
		$this->expectException(BodyTooLargeException::class);
		(new RequestBody($this->source))->read(100);
	}

	public function testTheSizeLimitIsClampedToWhatTheBrowserOpens(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willReturnOnConsecutiveCalls(100, 0, 4096);
		$settings = new AppSettings($config);
		$this->assertSame(100 * 1024 * 1024, $settings->maxFileBytes());
		$this->assertSame(1024 * 1024, $settings->maxFileBytes(), 'at least 1 MB');
		$this->assertSame(512 * 1024 * 1024, $settings->maxFileBytes(), 'FigCraft opens 512 MB at most');
	}
}
