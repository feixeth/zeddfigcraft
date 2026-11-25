// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

// The blank design (assets/blank.figcraft, shared with the server), inlined at build time as a data URL.
import blankDataUrl from '../assets/blank.figcraft?inline'

/** A fresh copy of the blank design's bytes (the caller may transfer it). */
export function blankDocument(): ArrayBuffer {
	const base64 = blankDataUrl.slice(blankDataUrl.indexOf(',') + 1)
	const binary = atob(base64)
	const bytes = new Uint8Array(binary.length)
	for (let i = 0; i < binary.length; i++) {
		bytes[i] = binary.charCodeAt(i)
	}
	return bytes.buffer
}

/**
 * What the editor sends FigCraft for a file: an empty .figcraft (created by hand or by another app, or a new mockup
 * the server could not fill) opens as the blank design; its first Save then writes a real document into it.
 */
export function documentToOpen(name: string, bytes: ArrayBuffer): ArrayBuffer {
	return bytes.byteLength === 0 && name.toLowerCase().endsWith('.figcraft') ? blankDocument() : bytes
}
