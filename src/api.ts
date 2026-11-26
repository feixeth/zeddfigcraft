// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

// The app's file API (lib/Controller/FileApiController.php). @nextcloud/axios adds the CSRF token.

import type { AxiosError } from '@nextcloud/axios'

import { getRequestToken } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/** A file as the server describes it (FileAccess::meta). */
export interface FileMeta {
	fileId: number
	name: string
	path: string
	folderId: number | null
	etag: string
	mtime: number
	size: number
	canUpdate: boolean
	canCreateInFolder: boolean
	/** false for a share that forbids downloads (FileAccess::shareAllows). */
	canDownload: boolean
}

export type ErrorCode = 'not_found' | 'too_large' | 'locked' | 'etag_required' | 'read_only' | 'conflict' | 'bad_kind'
	| 'bad_name' | 'no_body' | 'not_a_document' | 'not_created' | 'network' | 'unknown'

export class ApiError extends Error {
	constructor(
		readonly status: number,
		readonly code: ErrorCode,
		message: string,
		/** On a conflict: the file as it is now on the server. */
		readonly file: FileMeta | null = null,
		/** On a refused lock: who holds it. */
		readonly lockedBy: string | null = null,
	) {
		super(message)
		this.name = 'ApiError'
	}
}

/** Where a created file goes: a document (Save As) or a copy/export beside it. */
export type CreateKind = 'document' | 'export'

const binary = { 'Content-Type': 'application/octet-stream' }

function fileUrl(fileId: number): string {
	return generateUrl('/apps/zeddfigcraft/api/file/{fileId}', { fileId })
}

/** The etag from an ETag header, without quotes or weak marker. */
export function etagOf(header: unknown): string {
	return typeof header === 'string' ? header.replace(/^W\//, '').replace(/^"|"$/g, '') : ''
}

function toApiError(error: unknown): ApiError {
	const response = (error as AxiosError<unknown>)?.response
	if (response === undefined) {
		return new ApiError(0, 'network', 'The server could not be reached')
	}
	let data = response.data as { error?: string, message?: string, file?: FileMeta } | ArrayBuffer | undefined
	// a read asks for an ArrayBuffer, so its JSON error arrives as one (tested by tag: buffers may come from another realm)
	if (Object.prototype.toString.call(data) === '[object ArrayBuffer]') {
		try {
			data = JSON.parse(new TextDecoder().decode(data as ArrayBuffer))
		} catch {
			data = undefined
		}
	}
	const body = (data ?? {}) as { error?: string, message?: string, file?: FileMeta, lockedBy?: string }
	return new ApiError(
		response.status,
		(typeof body.error === 'string' ? body.error : 'unknown') as ErrorCode,
		typeof body.message === 'string' ? body.message : `HTTP ${response.status}`,
		body.file ?? null,
		typeof body.lockedBy === 'string' ? body.lockedBy : null,
	)
}

export async function readFile(fileId: number): Promise<{ bytes: ArrayBuffer, etag: string }> {
	try {
		const response = await axios.get<ArrayBuffer>(fileUrl(fileId), { responseType: 'arraybuffer' })
		return { bytes: response.data, etag: etagOf(response.headers.etag) }
	} catch (error) {
		throw toApiError(error)
	}
}

export async function fileMeta(fileId: number): Promise<FileMeta> {
	try {
		return (await axios.get<FileMeta>(fileUrl(fileId) + '/meta')).data
	} catch (error) {
		throw toApiError(error)
	}
}

/**
 * Replaces the file, only if it still has $etag. A 409 ApiError carries the file as it is now.
 * The buffer is sent as a copy: the caller keeps it for a retry.
 */
export async function writeFile(fileId: number, bytes: ArrayBuffer, etag: string): Promise<FileMeta> {
	try {
		const response = await axios.put<FileMeta>(fileUrl(fileId), bytes, { headers: { ...binary, 'If-Match': `"${etag}"` } })
		return response.data
	} catch (error) {
		throw toApiError(error)
	}
}

/** Creates a file in a folder, never overwriting: the answer has the name actually used. */
export async function createFile(folderId: number, name: string, kind: CreateKind, bytes: ArrayBuffer): Promise<FileMeta> {
	try {
		const url = generateUrl('/apps/zeddfigcraft/api/folder/{folderId}/file', { folderId })
		const response = await axios.put<FileMeta>(url, bytes, { headers: binary, params: { name, kind } })
		return response.data
	} catch (error) {
		throw toApiError(error)
	}
}

/** Takes or extends the user's lock on the file (files_lock). A 409 ApiError means someone else holds it. */
export async function lockFile(fileId: number): Promise<boolean> {
	try {
		return (await axios.put<{ locked: boolean }>(fileUrl(fileId) + '/lock')).data.locked
	} catch (error) {
		throw toApiError(error)
	}
}

/**
 * Releases the user's lock. With keepalive, the request outlives the page (closing the tab, leaving for Files).
 */
export function unlockFile(fileId: number, keepalive = false): Promise<unknown> {
	return fetch(fileUrl(fileId) + '/lock', {
		method: 'DELETE',
		keepalive,
		credentials: 'same-origin',
		headers: { requesttoken: getRequestToken() ?? '' },
	}).catch(() => undefined)
}
