<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit;

use OCA\ZeddFigCraft\AppInfo\Application;
use PHPUnit\Framework\TestCase;

class AppInfoTest extends TestCase {
	private \SimpleXMLElement $info;

	protected function setUp(): void {
		$info = simplexml_load_file(__DIR__ . '/../../appinfo/info.xml');
		$this->assertNotFalse($info);
		$this->info = $info;
	}

	public function testTheIdIsTheOneTheCodeUses(): void {
		$this->assertSame(Application::APP_ID, (string)$this->info->id);
	}

	public function testItTargetsNextcloud33To36(): void {
		$nextcloud = $this->info->dependencies->nextcloud;
		$this->assertSame('33', (string)$nextcloud['min-version']);
		$this->assertSame('36', (string)$nextcloud['max-version']);
	}

	public function testTheVersionMatchesPackageJson(): void {
		$package = json_decode((string)file_get_contents(__DIR__ . '/../../package.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame((string)$this->info->version, $package['version']);
	}
}
