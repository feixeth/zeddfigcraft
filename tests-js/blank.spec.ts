// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { blankDocument, documentToOpen } from '../src/blank.ts'

// assets/blank.figcraft (its content is checked by tests/Unit/Listener/NewMockupTest.php); update both together
const ASSET_FNV1A = 'acf643ab'
const ASSET_SIZE = 381

/** FNV-1a 32-bit: enough to tell two files apart here, and free of WebCrypto's buffer realm checks under jsdom. */
function fnv1a(buffer: ArrayBuffer): string {
	let hash = 0x811C9DC5
	for (const byte of new Uint8Array(buffer)) {
		hash = Math.imul(hash ^ byte, 0x01000193) >>> 0
	}
	return hash.toString(16).padStart(8, '0')
}

describe('blankDocument', () => {
	it('is the shared asset', () => {
		expect(blankDocument().byteLength).toBe(ASSET_SIZE)
		expect(fnv1a(blankDocument())).toBe(ASSET_FNV1A)
	})

	it('is a fresh copy each time (it may be transferred)', () => {
		expect(blankDocument()).not.toBe(blankDocument())
	})
})

describe('documentToOpen', () => {
	it('opens an empty .figcraft as the blank design', () => {
		expect(documentToOpen('Nouvelle maquette.FIGCRAFT', new ArrayBuffer(0)).byteLength).toBe(ASSET_SIZE)
	})

	it('leaves real documents and empty .json files as they are', () => {
		const doc = new ArrayBuffer(10)
		expect(documentToOpen('a.figcraft', doc)).toBe(doc)
		const json = new ArrayBuffer(0)
		expect(documentToOpen('a.json', json)).toBe(json)
	})
})
