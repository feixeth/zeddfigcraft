// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The page side of FigCraft's host mode (`?host=parent`): the messages of the craft-web-host contract
 * (storytold/craft-libs, crates/web-host, contract version "1"), exchanged with a same-origin iframe.
 *
 * Only messages from the iframe's own window, on this page's origin, are heard; every message goes out with
 * this origin as its target, never '*'.
 */

/** The contract version this page speaks. A `ready` with a version it doesn't know is treated as this one. */
export const HOST_CONTRACT = '1'

export interface ReadyMessage {
	type: 'figcraft:ready'
	version: string
	/** The app's release (the message's appversion field, camel-cased), e.g. "0.18.1". */
	release: string | null
	/** true: the app reads a File/Blob; FigCraft 0.18 says false and reads bytes. */
	file: boolean
}

export interface SaveMessage {
	type: 'figcraft:save'
	name: string
	saveAs: boolean
	bytes: ArrayBuffer
}

export interface DirtyMessage {
	type: 'figcraft:dirty'
	dirty: boolean
}

export interface FailedMessage {
	type: 'figcraft:failed'
	error: string
}

export type FigcraftMessage = ReadyMessage | SaveMessage | DirtyMessage | FailedMessage

const MAX_AUTHOR_CHARS = 200

// The `ready` field with the app's release, compared in lower case: @nextcloud/vite-config defines a global named like
// the field, and the dev and test builds substitute that name everywhere, strings included.
const RELEASE_FIELD_LOWER = 'appversion'

function releaseField(data: Record<string, unknown>): unknown {
	return Object.entries(data).find(([key]) => key.toLowerCase() === RELEASE_FIELD_LOWER)?.[1]
}

/**
 * The iframe's address: the FigCraft page (FrameController) in host mode, with the user's name for comments
 * (`&author=`, cut like FigCraft cuts it) and, when asked, the WebGL2 backend (`&webgl`).
 * Never `?control` (the page command API) nor `#join=` (live sessions): not used here.
 */
export function frameSrc(indexPath: string, options: { author?: string, webgl?: boolean } = {}): string {
	const params = ['host=parent']
	const author = Array.from((options.author ?? '').trim()).slice(0, MAX_AUTHOR_CHARS).join('')
	if (author !== '') {
		params.push('author=' + encodeURIComponent(author))
	}
	if (options.webgl) {
		params.push('webgl')
	}
	return indexPath + '?' + params.join('&')
}

function isRecord(value: unknown): value is Record<string, unknown> {
	return typeof value === 'object' && value !== null
}

/**
 * A message from the app, or null when `data` is not one this page handles (another kind, a malformed payload).
 */
export function parseMessage(data: unknown): FigcraftMessage | null {
	if (!isRecord(data) || typeof data.type !== 'string') {
		return null
	}
	switch (data.type) {
		case 'figcraft:ready': {
			const release = releaseField(data)
			return {
				type: data.type,
				// Bridges before craft-web-host put the app's release here: unknown versions are "1".
				version: HOST_CONTRACT,
				release: typeof release === 'string' ? release : (typeof data.version === 'string' && data.version !== HOST_CONTRACT ? data.version : null),
				file: data.file === true,
			}
		}
		case 'figcraft:save':
			if (typeof data.name !== 'string' || !(data.bytes instanceof ArrayBuffer)) {
				return null
			}
			return { type: data.type, name: data.name, saveAs: data.saveAs === true, bytes: data.bytes }
		case 'figcraft:dirty':
			return typeof data.dirty === 'boolean' ? { type: data.type, dirty: data.dirty } : null
		case 'figcraft:failed':
			return { type: data.type, error: typeof data.error === 'string' ? data.error : '' }
		default:
			return null
	}
}

/**
 * Talks to one FigCraft iframe.
 */
export class FigcraftHost {
	private listener: ((event: MessageEvent) => void) | null = null

	constructor(
		private readonly frame: HTMLIFrameElement,
		private readonly origin: string = window.location.origin,
		private readonly win: Window = window,
	) {
	}

	/** Starts hearing the app; returns the function that stops it. */
	listen(handler: (message: FigcraftMessage) => void): () => void {
		this.stop()
		this.listener = (event: MessageEvent) => {
			if (event.origin !== this.origin || event.source === null || event.source !== this.frame.contentWindow) {
				return
			}
			const message = parseMessage(event.data)
			if (message !== null) {
				handler(message)
			}
		}
		this.win.addEventListener('message', this.listener)
		return () => this.stop()
	}

	stop(): void {
		if (this.listener !== null) {
			this.win.removeEventListener('message', this.listener)
			this.listener = null
		}
	}

	/**
	 * Opens a document in the app, as File › Open would. The buffer is transferred: it is empty here afterwards.
	 */
	open(name: string, bytes: ArrayBuffer): void {
		const target = this.frame.contentWindow
		if (target === null) {
			throw new Error('the FigCraft frame is not loaded')
		}
		target.postMessage({ type: 'figcraft:open', name, bytes }, this.origin, [bytes])
	}
}

/** What the host does with a `save`, by FigCraft's own rules (apps/figcraft-web/src/hostmode.rs). */
export type SaveTarget = 'overwrite' | 'create' | 'export'

/**
 * - `saveAs: true`: a document file under a new name: create it, it becomes the document's file.
 * - `saveAs: false` under the document file's name (case ignored): overwrite that file.
 * - anything else: a copy or an export (images, SVG, PDF, .fig, variables): create it beside, never overwrite.
 */
export function saveTarget(message: Pick<SaveMessage, 'name' | 'saveAs'>, documentName: string | null): SaveTarget {
	if (message.saveAs) {
		return 'create'
	}
	if (documentName !== null && sameName(message.name, documentName)) {
		return 'overwrite'
	}
	return 'export'
}

/**
 * Names compared as FigCraft compares them: Rust's eq_ignore_ascii_case, so only A-Z/a-z fold
 * ("Écran" and "écran" differ, as they do for the app).
 */
export function sameName(a: string, b: string): boolean {
	const fold = (s: string) => s.replace(/[A-Z]/g, (c) => c.toLowerCase())
	return fold(a) === fold(b)
}
