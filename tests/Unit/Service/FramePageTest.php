<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Tests\Unit\Service;

use OCA\ZeddFigCraft\Service\FramePage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FramePageTest extends TestCase {
	private const BASE = '/custom_apps/zeddfigcraft/figcraft-web';

	/** The shape of the page Trunk writes for FigCraft 0.18. */
	private const PAGE = <<<'HTML'
		<!DOCTYPE html>
		<html lang="en">
		<head>
		  <meta charset="utf-8">
		<script type="module">
		import init, * as bindings from './figcraft-web-f987.js';
		const wasm = await init({ module_or_path: './figcraft-web-f987_bg.wasm' });
		</script>
		  <style>html, body { margin: 0; }</style>
		<link rel="modulepreload" href="./figcraft-web-f987.js" crossorigin="anonymous" integrity="sha384-x"><link rel="preload" href="./figcraft-web-f987_bg.wasm" as="fetch" type="application/wasm"></head>
		<body><canvas id="figcraft_canvas"></canvas></body>
		</html>
		HTML;

	public function testTheRelativeUrlsPointToTheBuildsFolder(): void {
		$page = FramePage::fromBuild(self::PAGE, self::BASE);

		$this->assertStringContainsString("from '" . self::BASE . "/figcraft-web-f987.js'", $page->html);
		$this->assertStringContainsString("module_or_path: '" . self::BASE . "/figcraft-web-f987_bg.wasm'", $page->html);
		$this->assertStringContainsString('href="' . self::BASE . '/figcraft-web-f987.js"', $page->html);
		$this->assertStringContainsString('href="' . self::BASE . '/figcraft-web-f987_bg.wasm"', $page->html);
		$this->assertStringNotContainsString('./', $page->html);
	}

	public function testTheInlineScriptIsAllowedByItsHashAfterTheRewrite(): void {
		$page = FramePage::fromBuild(self::PAGE, self::BASE);

		preg_match('#<script type="module">(.*?)</script>#s', $page->html, $match);
		$expected = "'sha256-" . base64_encode(hash('sha256', $match[1], true)) . "'";
		$this->assertSame([$expected], $page->scriptHashes);
	}

	public function testScriptsWithASourceAndEmptyScriptsHaveNoHash(): void {
		$html = '<script src="./a.js"></script><script></script><script>go()</script><SCRIPT>go()</SCRIPT >';
		$this->assertSame(["'sha256-" . base64_encode(hash('sha256', 'go()', true)) . "'"], FramePage::inlineScriptHashes($html));
	}

	public function testThePolicyOnlyLetsTheBuildRunAndConnectHere(): void {
		$page = FramePage::fromBuild(self::PAGE, self::BASE);
		$policy = $page->policy()->buildPolicy();
		$directives = [];
		foreach (explode(';', $policy) as $directive) {
			$parts = preg_split('/\s+/', trim($directive)) ?: [];
			$directives[(string)array_shift($parts)] = $parts;
		}

		$this->assertSame(["'none'"], $directives['default-src']);
		$this->assertSame(["'none'"], $directives['base-uri']);
		$this->assertSame(["'self'", $page->scriptHashes[0], "'wasm-unsafe-eval'"], $directives['script-src']);
		// FigCraft's Share ▸ Online would reach wss://collab.craftapps.dev/: refused
		$this->assertSame(["'self'"], $directives['connect-src']);
		$this->assertSame(["'self'"], $directives['frame-ancestors']);
		$this->assertSame(["'none'"], $directives['form-action']);
		$this->assertSame(["'self'", 'blob:'], $directives['worker-src']);
		$this->assertArrayNotHasKey('frame-src', $directives);
		$this->assertStringNotContainsString('unsafe-eval\' ', $policy . ' ');
		$this->assertStringNotContainsString('*', $policy);
	}

	/** @return list<array{string}> */
	public static function badPaths(): array {
		return [
			['/apps/zeddfigcraft/figcraft-web"><script>'],
			["/apps/x'y"],
			['/apps/x y'],
			['apps/no-leading-slash'],
			['/apps/trailing/'],
		];
	}

	#[DataProvider('badPaths')]
	public function testAnUnexpectedBuildPathIsRefused(string $path): void {
		$this->expectException(\InvalidArgumentException::class);
		FramePage::fromBuild(self::PAGE, $path);
	}

	public function testAPathUnderAWebrootIsFine(): void {
		$page = FramePage::fromBuild(self::PAGE, '/nextcloud/apps-extra/zeddfigcraft/figcraft-web');
		$this->assertStringContainsString('href="/nextcloud/apps-extra/zeddfigcraft/figcraft-web/figcraft-web-f987.js"', $page->html);
	}

	public function testAPageWithOtherRelativeUrlsIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		FramePage::fromBuild('<link rel="icon" href="favicon.ico">', self::BASE);
	}

	public function testTheShippedBuildCanBeServed(): void {
		$file = __DIR__ . '/../../../figcraft-web/host-page.json';
		if (!is_file($file)) {
			$this->markTestSkipped('figcraft-web/ is not fetched (make fetch-figcraft)');
		}
		$html = json_decode((string)file_get_contents($file), true)['html'];
		$page = FramePage::fromBuild($html, self::BASE);

		$this->assertCount(1, $page->scriptHashes);
		$this->assertMatchesRegularExpression('#href="' . preg_quote(self::BASE, '#') . '/figcraft-web-[0-9a-f]+_bg\.wasm"#', $page->html);
		$this->assertStringNotContainsString('"./', $page->html);
		$this->assertStringNotContainsString("'./", $page->html);
	}
}
