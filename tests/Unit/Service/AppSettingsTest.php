<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Controller\SettingsController;
use OCA\ZeddFigCraft\Service\AppSettings;
use OCP\Exceptions\AppConfigTypeConflictException;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

class AppSettingsTest extends TestCase {
	public function testAValueSetWithOccWithoutTypeStillReads(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueInt')->willThrowException(new AppConfigTypeConflictException());
		$config->method('getValueBool')->willThrowException(new AppConfigTypeConflictException());
		$config->method('getValueString')->willReturnMap([
			['zeddfigcraft', 'max_file_size_mb', '', false, ' 50 '],
			['zeddfigcraft', 'force_webgl', '', false, 'yes'],
		]);
		$settings = new AppSettings($config);
		$this->assertSame(50, $settings->maxFileSizeMb());
		$this->assertTrue($settings->forceWebgl());
	}

	public function testAnUntypedValueIsReplacedWhenSaved(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturn(true);
		$config->method('getValueType')->willReturn(IAppConfig::VALUE_STRING);
		$config->expects($this->once())->method('deleteKey')->with('zeddfigcraft', 'max_file_size_mb');
		$config->expects($this->once())->method('setValueInt')->with('zeddfigcraft', 'max_file_size_mb', 80);
		(new AppSettings($config))->setMaxFileSizeMb(80);
	}

	public function testTheControllerValidatesBeforeSaving(): void {
		$settings = $this->createMock(AppSettings::class);
		$settings->expects($this->never())->method('setMaxFileSizeMb');
		$settings->expects($this->never())->method('setForceWebgl');
		$controller = new SettingsController($this->createMock(IRequest::class), $settings);

		$this->assertSame(400, $controller->update(0)->getStatus());
		$this->assertSame(400, $controller->update(513)->getStatus());
		$this->assertSame(400, $controller->update('100')->getStatus());
		$this->assertSame(400, $controller->update(null, 'true')->getStatus());
	}

	public function testTheControllerSavesValidValues(): void {
		$settings = $this->createMock(AppSettings::class);
		$settings->expects($this->once())->method('setMaxFileSizeMb')->with(200);
		$settings->expects($this->once())->method('setForceWebgl')->with(true);
		$controller = new SettingsController($this->createMock(IRequest::class), $settings);
		$this->assertSame(200, $controller->update(200, true)->getStatus());
	}
}
