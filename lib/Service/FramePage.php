<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ZeddFigCraft\Service;

use OCP\AppFramework\Http\EmptyContentSecurityPolicy;

/**
 * The page of the FigCraft iframe, served by Nextcloud with a strict Content-Security-Policy.
 *
 * FigCraft runs on the Nextcloud origin (its host mode needs it), so the page gets only what the editor needs:
 * - scripts: the build's own files, its inline start script (by hash) and WebAssembly; nothing else;
 * - connections: this server only. FigCraft's Share ▸ Online and join codes talk to a public server
 *   (wss://collab.craftapps.dev/), which would take a design out of Nextcloud: the browser refuses it;
 * - framed by Nextcloud pages only.
 *
 * The policy is an EmptyContentSecurityPolicy, so Nextcloud sends it as built here instead of merging it into its
 * default policy (CSPMiddleware), which other apps can widen. It forbids <base>, so the page's relative URLs
 * ("./figcraft-web-….js") are rewritten to the build's folder.
 */
class FramePage {
	/** @param list<string> $scriptHashes CSP sources of the inline scripts: 'sha256-…' */
	private function __construct(
		public readonly string $html,
		public readonly array $scriptHashes,
	) {
	}

	/**
	 * The page from the build's index.html, its relative URLs pointing to $staticPath (a URL path, no trailing
	 * slash).
	 *
	 * @throws \InvalidArgumentException when $staticPath is not a plain URL path, or the page has URLs this can't move
	 */
	public static function fromBuild(string $html, string $staticPath): self {
		// Written into HTML attributes and a JS string: only plain path characters.
		if (preg_match('#^(/[A-Za-z0-9._~%-]+)*$#', $staticPath) !== 1) {
			throw new \InvalidArgumentException('unexpected path for the FigCraft build: ' . $staticPath);
		}
		// Every URL the page loads is "./…" (the fetch script refuses root-absolute ones): any other relative src/href
		// would be resolved against the route and miss.
		if (preg_match('/\s(?:src|href)\s*=\s*["\'](?!\.\/|https?:|data:|#)/i', $html) === 1) {
			throw new \InvalidArgumentException('the FigCraft page has a relative URL that is not "./…"');
		}
		$moved = (string)preg_replace('/(["\'])\.\//', '$1' . $staticPath . '/', $html);
		return new self($moved, self::inlineScriptHashes($moved));
	}

	/**
	 * CSP hashes of the inline scripts of $html.
	 *
	 * @return list<string>
	 */
	public static function inlineScriptHashes(string $html): array {
		preg_match_all('#<script\b([^>]*)>(.*?)</script\s*>#is', $html, $matches, PREG_SET_ORDER);
		$hashes = [];
		foreach ($matches as [, $attributes, $body]) {
			if ($body === '' || preg_match('/\bsrc\s*=/i', $attributes) === 1) {
				continue;
			}
			$hashes[] = "'sha256-" . base64_encode(hash('sha256', $body, true)) . "'";
		}
		return array_values(array_unique($hashes));
	}

	public function policy(): EmptyContentSecurityPolicy {
		$policy = new EmptyContentSecurityPolicy();
		$policy->addAllowedScriptDomain("'self'");
		foreach ($this->scriptHashes as $hash) {
			$policy->addAllowedScriptDomain($hash);
		}
		$policy->allowEvalWasm(true);
		// the page's own <style>, and the styles egui sets on its canvas
		$policy->addAllowedStyleDomain("'self'");
		$policy->allowInlineStyle(true);
		$policy->addAllowedImageDomain("'self'");
		$policy->addAllowedImageDomain('data:');
		$policy->addAllowedImageDomain('blob:');
		$policy->addAllowedFontDomain("'self'");
		$policy->addAllowedFontDomain('data:');
		// this server only: the wasm, and later a figcraft-server proxied under the Nextcloud host
		$policy->addAllowedConnectDomain("'self'");
		$policy->addAllowedWorkerSrcDomain("'self'");
		$policy->addAllowedWorkerSrcDomain('blob:');
		$policy->addAllowedFrameAncestorDomain("'self'");
		// no form in the page; form-action is not covered by default-src
		$policy->addAllowedFormActionDomain("'none'");
		return $policy;
	}
}
