<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Migration;

use OCA\ZeddFigCraft\Migration\RemoveStaticPage;
use OCA\ZeddFigCraft\Service\FigcraftBuild;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RemoveStaticPageTest extends TestCase {
	public function testARemovedPageIsReported(): void {
		$build = $this->createMock(FigcraftBuild::class);
		$build->expects($this->once())->method('removeStaticPage')->willReturn(true);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info');
		$output->expects($this->never())->method('warning');

		(new RemoveStaticPage($build, $this->createMock(LoggerInterface::class)))->run($output);
	}

	public function testNothingToRemoveSaysNothing(): void {
		$build = $this->createMock(FigcraftBuild::class);
		$build->method('removeStaticPage')->willReturn(false);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->never())->method('info');
		$output->expects($this->never())->method('warning');

		(new RemoveStaticPage($build, $this->createMock(LoggerInterface::class)))->run($output);
	}

	public function testAPageThatStaysIsAWarningNotAFailedUpgrade(): void {
		$build = $this->createMock(FigcraftBuild::class);
		$build->method('removeStaticPage')->willThrowException(new \RuntimeException('could not delete'));
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with($this->stringContains('delete it by hand'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		(new RemoveStaticPage($build, $logger))->run($output);
	}
}
