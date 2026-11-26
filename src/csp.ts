// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Whether a Content-Security-Policy header lets the page connect to this server only (`connect-src 'self'`), as the
 * page of the FigCraft iframe must (lib/Service/FramePage.php): without it, FigCraft's Share ▸ Online could reach its
 * public server.
 */
export function connectsToSelfOnly(csp: string): boolean {
	const directive = csp.split(';').map((part) => part.trim()).find((part) => part.toLowerCase().startsWith('connect-src '))
	if (directive === undefined) {
		return false
	}
	const sources = directive.split(/\s+/).slice(1).filter((source) => source !== '')
	return sources.length > 0 && sources.every((source) => source === "'self'")
}
