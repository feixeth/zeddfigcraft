// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { beforeEach, describe, expect, it, vi } from 'vitest'

const axios = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: axios }))
vi.mock('@nextcloud/router', () => ({
	generateUrl: (url: string, params: Record<string, unknown>) => '/index.php' + url.replace(/\{(\w+)\}/g, (_, key) => String(params[key])),
}))

const { ApiError, createFile, etagOf, readFile, writeFile } = await import('../src/api.ts')

const meta = { fileId: 7, name: 'Poster.figcraft', path: '/Poster.figcraft', folderId: 3, etag: 'e2', mtime: 1, size: 4, canUpdate: true, canCreateInFolder: true, canDownload: true }

beforeEach(() => {
	axios.get.mockReset()
	axios.put.mockReset()
})

describe('etagOf', () => {
	it('drops quotes and the weak marker', () => {
		expect(etagOf('"abc"')).toBe('abc')
		expect(etagOf('W/"abc"')).toBe('abc')
		expect(etagOf(undefined)).toBe('')
	})
})

describe('readFile', () => {
	it('returns the bytes and the etag', async () => {
		const bytes = new ArrayBuffer(4)
		axios.get.mockResolvedValue({ data: bytes, headers: { etag: '"e1"' } })
		await expect(readFile(7)).resolves.toEqual({ bytes, etag: 'e1' })
		expect(axios.get).toHaveBeenCalledWith('/index.php/apps/zeddfigcraft/api/file/7', { responseType: 'arraybuffer' })
	})

	it('reads the JSON error out of a binary error response', async () => {
		const body = new TextEncoder().encode('{"error":"too_large","message":"too big"}').buffer
		axios.get.mockRejectedValue({ response: { status: 413, data: body } })
		await expect(readFile(7)).rejects.toMatchObject({ status: 413, code: 'too_large', message: 'too big' })
	})
})

describe('writeFile', () => {
	it('sends the bytes with If-Match', async () => {
		const bytes = new ArrayBuffer(4)
		axios.put.mockResolvedValue({ data: meta })
		await expect(writeFile(7, bytes, 'e1')).resolves.toEqual(meta)
		expect(axios.put).toHaveBeenCalledWith('/index.php/apps/zeddfigcraft/api/file/7', bytes, {
			headers: { 'Content-Type': 'application/octet-stream', 'If-Match': '"e1"' },
		})
	})

	it('turns a 409 into a conflict carrying the current file', async () => {
		axios.put.mockRejectedValue({ response: { status: 409, data: { error: 'conflict', message: 'changed', file: meta } } })
		const error = await writeFile(7, new ArrayBuffer(4), 'e1').catch((e) => e)
		expect(error).toBeInstanceOf(ApiError)
		expect(error).toMatchObject({ status: 409, code: 'conflict', file: meta })
	})

	it('tells a network failure from a refusal', async () => {
		axios.put.mockRejectedValue(new Error('Network Error'))
		await expect(writeFile(7, new ArrayBuffer(4), 'e1')).rejects.toMatchObject({ status: 0, code: 'network' })
	})
})

describe('createFile', () => {
	it('puts into the folder with the name and kind as parameters', async () => {
		const bytes = new ArrayBuffer(4)
		axios.put.mockResolvedValue({ data: { ...meta, name: 'Copie (2).figcraft' } })
		await expect(createFile(3, 'Copie.figcraft', 'document', bytes)).resolves.toMatchObject({ name: 'Copie (2).figcraft' })
		expect(axios.put).toHaveBeenCalledWith('/index.php/apps/zeddfigcraft/api/folder/3/file', bytes, {
			headers: { 'Content-Type': 'application/octet-stream' },
			params: { name: 'Copie.figcraft', kind: 'document' },
		})
	})
})
