// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { afterEach, describe, expect, it, vi } from 'vitest'
import { FigcraftHost, frameSrc, parseMessage, sameName, saveTarget } from '../src/figcraftHost.ts'

describe('frameSrc', () => {
	it('asks for the parent host mode and names the author', () => {
		expect(frameSrc('/custom_apps/zeddfigcraft/figcraft-web/index.html', { author: ' Félix D. ' }))
			.toBe('/custom_apps/zeddfigcraft/figcraft-web/index.html?host=parent&author=F%C3%A9lix%20D.')
	})

	it('cuts the author at 200 characters and drops an empty one', () => {
		const src = frameSrc('/x', { author: 'é'.repeat(300) })
		expect(decodeURIComponent(src.split('author=')[1])).toHaveLength(200)
		expect(frameSrc('/x', { author: '   ' })).toBe('/x?host=parent')
	})

	it('forces WebGL2 on request, never turns on the control API or a live session', () => {
		const src = frameSrc('/x', { webgl: true })
		expect(src).toBe('/x?host=parent&webgl')
		expect(src).not.toContain('control')
		expect(src).not.toContain('#')
	})
})

describe('parseMessage', () => {
	it('reads ready, with an unknown contract version taken as "1"', () => {
		// the field's name is escaped: the test build substitutes it otherwise (see RELEASE_FIELD_LOWER)
		const ready = JSON.parse('{"type":"figcraft:ready","version":"1","app\\u0056ersion":"0.18.1","file":false}')
		expect(parseMessage(ready))
			.toEqual({ type: 'figcraft:ready', version: '1', release: '0.18.1', file: false })
		expect(parseMessage({ type: 'figcraft:ready', version: '0.14.0' }))
			.toEqual({ type: 'figcraft:ready', version: '1', release: '0.14.0', file: false })
	})

	it('reads save only with a name and an ArrayBuffer', () => {
		const bytes = new ArrayBuffer(4)
		expect(parseMessage({ type: 'figcraft:save', name: 'a.figcraft', saveAs: true, bytes }))
			.toEqual({ type: 'figcraft:save', name: 'a.figcraft', saveAs: true, bytes })
		expect(parseMessage({ type: 'figcraft:save', name: 'a.figcraft', bytes: new Uint8Array(4) })).toBeNull()
		expect(parseMessage({ type: 'figcraft:save', bytes })).toBeNull()
	})

	it('ignores other apps, other kinds and junk', () => {
		expect(parseMessage({ type: 'pdfcraft:save', name: 'a', bytes: new ArrayBuffer(1) })).toBeNull()
		expect(parseMessage({ type: 'figcraft:handoff', name: 'a' })).toBeNull()
		expect(parseMessage({ type: 'figcraft:dirty', dirty: 'yes' })).toBeNull()
		expect(parseMessage('figcraft:ready')).toBeNull()
		expect(parseMessage(null)).toBeNull()
	})
})

describe('saveTarget', () => {
	it('follows FigCraft\'s rules', () => {
		expect(saveTarget({ name: 'Poster.figcraft', saveAs: false }, 'Poster.figcraft')).toBe('overwrite')
		expect(saveTarget({ name: 'poster.FIGCRAFT', saveAs: false }, 'Poster.figcraft')).toBe('overwrite')
		expect(saveTarget({ name: 'Poster 2.figcraft', saveAs: true }, 'Poster.figcraft')).toBe('create')
		expect(saveTarget({ name: 'Untitled.figcraft', saveAs: true }, null)).toBe('create')
		expect(saveTarget({ name: 'App.png', saveAs: false }, 'Poster.figcraft')).toBe('export')
		expect(saveTarget({ name: 'Poster.variables.json', saveAs: false }, 'Poster.figcraft')).toBe('export')
		expect(saveTarget({ name: 'Poster.fig', saveAs: false }, null)).toBe('export')
	})

	it('folds ASCII letters only, like eq_ignore_ascii_case', () => {
		expect(sameName('ÉCRAN.figcraft', 'écran.figcraft')).toBe(false)
		expect(sameName('Ecran.FIGCRAFT', 'ecran.figcraft')).toBe(true)
	})
})

describe('FigcraftHost', () => {
	const frames: HTMLIFrameElement[] = []
	afterEach(() => frames.splice(0).forEach((f) => f.remove()))

	function frame(): HTMLIFrameElement {
		const f = document.createElement('iframe')
		document.body.appendChild(f)
		frames.push(f)
		return f
	}

	function deliver(data: unknown, origin: string, source: Window | null): void {
		window.dispatchEvent(new MessageEvent('message', { data, origin, source }))
	}

	it('hears only its own frame, on its own origin', () => {
		const f = frame()
		const other = frame()
		const handler = vi.fn()
		const stop = new FigcraftHost(f, 'https://cloud.example').listen(handler)
		const dirty = { type: 'figcraft:dirty', dirty: true }

		deliver(dirty, 'https://evil.example', f.contentWindow)
		deliver(dirty, 'https://cloud.example', other.contentWindow)
		deliver(dirty, 'https://cloud.example', null)
		expect(handler).not.toHaveBeenCalled()

		deliver(dirty, 'https://cloud.example', f.contentWindow)
		expect(handler).toHaveBeenCalledWith({ type: 'figcraft:dirty', dirty: true })

		stop()
		deliver(dirty, 'https://cloud.example', f.contentWindow)
		expect(handler).toHaveBeenCalledTimes(1)
	})

	it('opens with an explicit target origin and transfers the bytes', () => {
		const f = frame()
		const post = vi.spyOn(f.contentWindow as Window, 'postMessage').mockImplementation(() => {})
		const bytes = new ArrayBuffer(8)
		new FigcraftHost(f, 'https://cloud.example').open('a.figcraft', bytes)
		expect(post).toHaveBeenCalledWith({ type: 'figcraft:open', name: 'a.figcraft', bytes }, 'https://cloud.example', [bytes])
	})
})
