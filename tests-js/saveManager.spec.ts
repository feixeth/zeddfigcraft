// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { CreateKind, FileMeta } from '../src/api.ts'
import type { SaveApi, SaveEvents } from '../src/saveManager.ts'

import { describe, expect, it, vi } from 'vitest'
import { ApiError } from '../src/api.ts'
import { SaveManager } from '../src/saveManager.ts'

interface Call {
	kind: 'write' | 'create'
	args: unknown[]
	resolve: (meta: FileMeta) => void
	reject: (error: unknown) => void
}

/** An API whose calls wait until the test answers them, so the order of writes can be checked. */
function fakeApi() {
	const calls: Call[] = []
	const api: SaveApi = {
		writeFile: (...args) => new Promise((resolve, reject) => calls.push({ kind: 'write', args, resolve, reject })),
		createFile: (...args) => new Promise((resolve, reject) => calls.push({ kind: 'create', args, resolve, reject })),
	}
	return { api, calls }
}

function meta(fileId: number, name: string, etag: string, canUpdate = true): FileMeta {
	return { fileId, name, path: '/' + name, folderId: 3, etag, mtime: 0, size: 1, canUpdate, canCreateInFolder: true, canDownload: true }
}

function bytes(text: string): ArrayBuffer {
	return new TextEncoder().encode(text).buffer as ArrayBuffer
}

function text(buffer: unknown): string {
	return new TextDecoder().decode(buffer as ArrayBuffer)
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 0))

function setup(options: { canUpdate?: boolean, folderId?: number | null, copiesAllowed?: boolean } = {}) {
	const { api, calls } = fakeApi()
	const events: SaveEvents = { changed: vi.fn(), exported: vi.fn(), documentMoved: vi.fn(), refused: vi.fn() }
	const saves = new SaveManager({
		api,
		events,
		document: { fileId: 7, name: 'Poster.figcraft', path: '/Poster.figcraft', etag: 'e1', canUpdate: options.canUpdate ?? true },
		figcraftName: 'Poster.figcraft',
		folderId: options.folderId === undefined ? 3 : options.folderId,
		now: () => new Date(2026, 10, 25, 9, 5),
		copiesAllowed: options.copiesAllowed,
	})
	return { saves, calls, events }
}

describe('routing', () => {
	it('overwrites the opened file under its name, case aside, with its etag', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'poster.FIGCRAFT', saveAs: false, bytes: bytes('v2') })
		await tick()
		expect(calls).toHaveLength(1)
		expect(calls[0].kind).toBe('write')
		expect(calls[0].args.slice(0, 1)).toEqual([7])
		expect(text(calls[0].args[1])).toBe('v2')
		expect(calls[0].args[2]).toBe('e1')
		expect(saves.state).toBe('saving')

		calls[0].resolve(meta(7, 'Poster.figcraft', 'e2'))
		await tick()
		expect(saves.state).toBe('idle')
		expect(saves.pending).toBe(false)

		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v3') })
		await tick()
		expect(calls[1].args[2]).toBe('e2')
	})

	it('creates a Save As in the folder, then saves there under FigCraft\'s name', async () => {
		const { saves, calls, events } = setup()
		saves.handleSave({ name: 'Poster v2.figcraft', saveAs: true, bytes: bytes('as') })
		await tick()
		expect(calls[0].kind).toBe('create')
		expect(calls[0].args).toEqual([3, 'Poster v2.figcraft', 'document' satisfies CreateKind, expect.anything()])

		// the folder already had one: Nextcloud picked " (2)"
		calls[0].resolve(meta(12, 'Poster v2 (2).figcraft', 'n1'))
		await tick()
		expect(events.documentMoved).toHaveBeenCalledWith({ fileId: 12, name: 'Poster v2 (2).figcraft', path: '/Poster v2 (2).figcraft', etag: 'n1', canUpdate: true }, 'saveAs')

		saves.handleSave({ name: 'Poster v2.figcraft', saveAs: false, bytes: bytes('next') })
		await tick()
		expect(calls[1].kind).toBe('write')
		expect(calls[1].args[0]).toBe(12)
		expect(calls[1].args[2]).toBe('n1')
	})

	it('stores copies and exports beside the document without moving it', async () => {
		const { saves, calls, events } = setup()
		for (const name of ['App.png', 'Poster.fig', 'Poster.variables.json', 'Other.figcraft']) {
			saves.handleSave({ name, saveAs: false, bytes: bytes(name) })
		}
		for (let i = 0; i < 4; i++) {
			await tick()
			expect(calls[i].kind).toBe('create')
			expect(calls[i].args[2]).toBe('export')
			calls[i].resolve(meta(20 + i, String(calls[i].args[1]), 'x'))
		}
		await tick()
		expect(events.exported).toHaveBeenCalledTimes(4)
		expect(events.documentMoved).not.toHaveBeenCalled()
		expect(saves.document?.fileId).toBe(7)
	})
})

describe('one write at a time', () => {
	it('queues saves behind the running write and keeps only the latest document state', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v1') })
		await tick()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v2') })
		saves.handleSave({ name: 'App.png', saveAs: false, bytes: bytes('png') })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v3') })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v4') })
		await tick()
		expect(calls).toHaveLength(1)

		calls[0].resolve(meta(7, 'Poster.figcraft', 'e2'))
		await tick()
		expect(text(calls[1].args[1])).toBe('v2')
		calls[1].resolve(meta(7, 'Poster.figcraft', 'e3'))
		await tick()
		expect(calls[2].args[1]).toBe('App.png')
		calls[2].resolve(meta(30, 'App.png', 'p'))
		await tick()
		// v3 and v4 arrived while v1 was running and waited behind the export: one write, the latest bytes
		expect(text(calls[3].args[1])).toBe('v4')
		expect(calls[3].args[2]).toBe('e3')
		calls[3].resolve(meta(7, 'Poster.figcraft', 'e4'))
		await tick()
		expect(calls).toHaveLength(4)
		expect(saves.pending).toBe(false)
	})
})

describe('failures', () => {
	it('keeps the bytes after a network failure and sends them again on retry', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v1') })
		await tick()
		calls[0].reject(new ApiError(0, 'network', 'offline'))
		await tick()
		expect(saves.state).toBe('error')
		expect(saves.error?.code).toBe('network')
		expect(saves.pending).toBe(true)

		saves.retry()
		await tick()
		expect(text(calls[1].args[1])).toBe('v1')
		calls[1].resolve(meta(7, 'Poster.figcraft', 'e2'))
		await tick()
		expect(saves.state).toBe('idle')
	})

	it('a new save after a failure retries with the newer bytes', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v1') })
		await tick()
		calls[0].reject(new ApiError(423, 'locked', 'locked'))
		await tick()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v2') })
		await tick()
		expect(calls).toHaveLength(2)
		expect(text(calls[1].args[1])).toBe('v2')
	})

	it('a failed Save As is created again by the next Save, which FigCraft sends under the new name', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Copie.figcraft', saveAs: true, bytes: bytes('as') })
		await tick()
		calls[0].reject(new ApiError(0, 'network', 'offline'))
		await tick()
		saves.handleSave({ name: 'Copie.figcraft', saveAs: false, bytes: bytes('as2') })
		await tick()
		expect(calls[1].kind).toBe('create')
		expect(calls[1].args.slice(1, 3)).toEqual(['Copie.figcraft', 'document'])
		expect(text(calls[1].args[3])).toBe('as2')
	})

	it('never writes a read-only file', async () => {
		const { saves, calls } = setup({ canUpdate: false })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v1') })
		await tick()
		expect(calls).toHaveLength(0)
		expect(saves.state).toBe('error')
		expect(saves.error?.code).toBe('read_only')
	})

	it('has nowhere to create without a folder', async () => {
		const { saves, calls } = setup({ folderId: null })
		saves.handleSave({ name: 'App.png', saveAs: false, bytes: bytes('png') })
		await tick()
		expect(calls).toHaveLength(0)
		expect(saves.error?.code).toBe('read_only')
	})
})

describe('conflicts', () => {
	async function conflicted() {
		const context = setup()
		context.saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine') })
		await tick()
		context.calls[0].reject(new ApiError(409, 'conflict', 'changed', meta(7, 'Poster.figcraft', 'theirs')))
		await tick()
		return context
	}

	it('waits for the user, even when FigCraft saves again', async () => {
		const { saves, calls } = await conflicted()
		expect(saves.state).toBe('conflict')
		expect(saves.canOverwrite).toBe(true)
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine2') })
		await tick()
		expect(calls).toHaveLength(1)
		expect(saves.state).toBe('conflict')
	})

	it('overwrites with the etag the server reported', async () => {
		const { saves, calls } = await conflicted()
		saves.resolveConflict('overwrite')
		await tick()
		expect(calls[1].kind).toBe('write')
		expect(calls[1].args[2]).toBe('theirs')
		expect(text(calls[1].args[1])).toBe('mine')
	})

	it('keeps the user\'s version in a dated copy that later saves go to', async () => {
		const { saves, calls, events } = await conflicted()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine2') })
		saves.resolveConflict('copy')
		await tick()
		expect(calls[1].kind).toBe('create')
		expect(calls[1].args.slice(0, 3)).toEqual([3, 'Poster (conflict 2026-11-25 09h05).figcraft', 'document'])
		expect(text(calls[1].args[3])).toBe('mine2')
		calls[1].resolve(meta(40, 'Poster (conflict 2026-11-25 09h05).figcraft', 'c1'))
		await tick()
		expect(events.documentMoved).toHaveBeenCalledWith(expect.objectContaining({ fileId: 40 }), 'conflictCopy')

		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine3') })
		await tick()
		expect(calls[2].args.slice(0, 1)).toEqual([40])
		expect(calls[2].args[2]).toBe('c1')
	})

	it('only offers a copy when the file is gone', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine') })
		await tick()
		calls[0].reject(new ApiError(404, 'not_found', 'gone'))
		await tick()
		expect(saves.state).toBe('conflict')
		expect(saves.canOverwrite).toBe(false)
	})
})

describe('read-only files and folders', () => {
	it('saves a refused document as a copy in the folder the user picks, and keeps saving there', async () => {
		const { saves, calls, events } = setup({ canUpdate: false })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine') })
		await tick()
		expect(saves.needsFolder).toBe(true)

		saves.saveInFolder(50)
		await tick()
		expect(calls[0].kind).toBe('create')
		expect(calls[0].args.slice(0, 3)).toEqual([50, 'Poster.figcraft', 'document'])
		expect(text(calls[0].args[3])).toBe('mine')
		calls[0].resolve(meta(51, 'Poster.figcraft', 'm1'))
		await tick()
		expect(events.documentMoved).toHaveBeenCalledWith(expect.objectContaining({ fileId: 51, canUpdate: true }), 'readOnlyCopy')

		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine2') })
		saves.handleSave({ name: 'App.png', saveAs: false, bytes: bytes('png') })
		await tick()
		expect(calls[1].kind).toBe('write')
		expect(calls[1].args[0]).toBe(51)
		calls[1].resolve(meta(51, 'Poster.figcraft', 'm2'))
		await tick()
		expect(calls[2].args.slice(0, 3)).toEqual([50, 'App.png', 'export'])
	})

	it('sends an export refused by its folder to the picked one, as an export', async () => {
		const { saves, calls, events } = setup()
		saves.handleSave({ name: 'App.png', saveAs: false, bytes: bytes('png') })
		await tick()
		calls[0].reject(new ApiError(403, 'read_only', 'no'))
		await tick()
		saves.saveInFolder(60)
		await tick()
		expect(calls[1].args.slice(0, 3)).toEqual([60, 'App.png', 'export'])
		calls[1].resolve(meta(61, 'App.png', 'x'))
		await tick()
		expect(events.exported).toHaveBeenCalled()
		expect(events.documentMoved).not.toHaveBeenCalled()
	})

	it('only asks for a folder after a refusal', async () => {
		const { saves, calls } = setup()
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v1') })
		await tick()
		calls[0].reject(new ApiError(0, 'network', 'offline'))
		await tick()
		expect(saves.needsFolder).toBe(false)
		saves.saveInFolder(50)
		expect(calls).toHaveLength(1)
	})

	it('names conflict copies in the user\'s language', async () => {
		const { api, calls } = fakeApi()
		const saves = new SaveManager({
			api,
			events: { changed: vi.fn(), exported: vi.fn(), documentMoved: vi.fn() },
			document: { fileId: 7, name: 'Poster.figcraft', path: '/Poster.figcraft', etag: 'e1', canUpdate: true },
			figcraftName: 'Poster.figcraft',
			folderId: 3,
			now: () => new Date(2026, 10, 25, 9, 5),
			conflictWord: 'conflit',
		})
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('mine') })
		await tick()
		calls[0].reject(new ApiError(409, 'conflict', 'changed', meta(7, 'Poster.figcraft', 'theirs')))
		await tick()
		saves.resolveConflict('copy')
		await tick()
		expect(calls[1].args[1]).toBe('Poster (conflit 2026-11-25 09h05).figcraft')
	})
})

describe('a share that forbids downloads', () => {
	it('drops Save As, copies and exports, and says so', async () => {
		const { saves, calls, events } = setup({ copiesAllowed: false })
		saves.handleSave({ name: 'Poster v2.figcraft', saveAs: true, bytes: bytes('as') })
		saves.handleSave({ name: 'Poster.png', saveAs: false, bytes: bytes('png') })
		saves.handleSave({ name: 'Poster.variables.json', saveAs: false, bytes: bytes('{}') })
		await tick()
		expect(calls).toHaveLength(0)
		expect(events.refused).toHaveBeenCalledTimes(3)
		expect(events.refused).toHaveBeenCalledWith('noDownload')
		expect(saves.pending).toBe(false)
		// FigCraft still knows its document by the opened name: a later Save is still a save of the file
		expect(saves.figcraftName).toBe('Poster.figcraft')
	})

	it('still saves into the file when the share allows editing', async () => {
		const { saves, calls, events } = setup({ copiesAllowed: false })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v2') })
		await tick()
		expect(calls).toHaveLength(1)
		expect(calls[0].kind).toBe('write')
		expect(events.refused).not.toHaveBeenCalled()
	})

	it('never turns a read-only file into a copy elsewhere', async () => {
		const { saves, calls, events } = setup({ copiesAllowed: false, canUpdate: false })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v2') })
		await tick()
		expect(calls).toHaveLength(0)
		expect(events.refused).toHaveBeenCalledWith('noDownload')
		expect(saves.needsFolder).toBe(false)
	})

	it('asks for no folder when a write is refused, and keeps no conflict copy', async () => {
		const { saves, calls } = setup({ copiesAllowed: false })
		saves.handleSave({ name: 'Poster.figcraft', saveAs: false, bytes: bytes('v2') })
		await tick()
		calls[0].reject(new ApiError(403, 'read_only', 'You can not change this file'))
		await tick()
		expect(saves.state).toBe('error')
		expect(saves.needsFolder).toBe(false)

		saves.retry()
		await tick()
		calls[1].reject(new ApiError(409, 'conflict', 'changed', meta(7, 'Poster.figcraft', 'e9')))
		await tick()
		expect(saves.state).toBe('conflict')
		saves.resolveConflict('copy')
		await tick()
		expect(saves.state).toBe('conflict')
		expect(calls).toHaveLength(2)

		saves.resolveConflict('overwrite')
		await tick()
		expect(calls).toHaveLength(3)
		expect(calls[2].kind).toBe('write')
		expect(calls[2].args[2]).toBe('e9')
	})
})
