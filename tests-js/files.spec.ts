// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { ActionContext, IView } from '@nextcloud/files'

import { File, Folder, Permission } from '@nextcloud/files'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'alice', displayName: 'Alice', isAdmin: false }) }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url: string, params: Record<string, unknown>) => '/index.php' + url.replace('{fileId}', String(params.fileId)) }))

const { describeMimeType, editorUrl, FIGCRAFT_MIME, isFigcraftNode, openAction } = await import('../src/files.ts')

const source = 'http://cloud.example/remote.php/dav/files/alice'
const view = { id: 'files' } as IView

function file(name: string, mime: string, permissions: number = Permission.ALL) {
	return new File({ source: `${source}/${name}`, root: '/files/alice', owner: 'alice', mime, permissions, id: 12 })
}

function context(nodes: ActionContext['nodes'], id = 'files'): ActionContext {
	return { nodes, view: { ...view, id } as IView, folder: new Folder({ source, root: '/files/alice', owner: 'alice' }), contents: [] }
}

describe('isFigcraftNode', () => {
	it('knows the type, and the extension of files cached before the type existed', () => {
		expect(isFigcraftNode(file('a.figcraft', FIGCRAFT_MIME))).toBe(true)
		expect(isFigcraftNode(file('B.FIGCRAFT', 'application/octet-stream'))).toBe(true)
		expect(isFigcraftNode(file('a.json', 'application/json'))).toBe(false)
		expect(isFigcraftNode(new Folder({ source: `${source}/x.figcraft`, root: '/files/alice', owner: 'alice' }))).toBe(false)
	})
})

describe('openAction', () => {
	it('is the default action of one readable .figcraft file', () => {
		expect(openAction.default).toBe('default')
		expect(openAction.enabled?.(context([file('a.figcraft', FIGCRAFT_MIME)]))).toBe(true)
	})

	it('stays out of the trash, multiple selections and unreadable files', () => {
		const doc = file('a.figcraft', FIGCRAFT_MIME)
		expect(openAction.enabled?.(context([doc], 'trashbin'))).toBe(false)
		expect(openAction.enabled?.(context([doc, file('b.figcraft', FIGCRAFT_MIME)]))).toBe(false)
		expect(openAction.enabled?.(context([file('a.figcraft', FIGCRAFT_MIME, Permission.NONE)]))).toBe(false)
		expect(openAction.enabled?.(context([file('a.png', 'image/png')]))).toBe(false)
	})

	it('opens the editor route of the file', () => {
		expect(editorUrl(12)).toBe('/index.php/apps/zeddfigcraft/edit/12')
	})
})

describe('describeMimeType', () => {
	it('adds the icon and the name without replacing what the server already says', () => {
		const list = { aliases: { 'application/x-figcraft': 'image' } as Record<string, string>, names: {} as Record<string, string> }
		describeMimeType(list)
		expect(list.aliases[FIGCRAFT_MIME]).toBe('image')
		expect(list.names[FIGCRAFT_MIME]).toBe('FigCraft design')
		expect(() => describeMimeType(undefined)).not.toThrow()
	})
})
