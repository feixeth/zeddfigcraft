// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Where FigCraft's saves go, and whether they got there.
 *
 * FigCraft considers a save done once it has posted it (it sends no id), and clears its "unsaved" flag at once,
 * even if the write to Nextcloud then fails. So the page keeps its own state, keeps the bytes until they are stored,
 * and never runs two writes at the same time.
 *
 * Routing (FigCraft's rules, apps/figcraft-web/src/hostmode.rs):
 * - `saveAs: true`: a document under a new name → created in the folder; it becomes the document's file.
 * - `saveAs: false` under the name FigCraft knows its document by → overwrite that file (If-Match on its etag).
 * - anything else → a copy or an export, created beside it, never overwriting.
 * FigCraft keeps naming the document by its own name (the opened one, or the last Save As). That name maps to the
 * Nextcloud file the saves go to, whatever that file is called after " (2)" or a conflict copy.
 *
 * A file from a share that forbids downloads (`copiesAllowed: false`) never leaves through the editor: no Save As,
 * copy, export or conflict copy, only saves into the file itself when the share allows editing. Nextcloud refuses
 * copies out of such a share the same way.
 */

import type { CreateKind, FileMeta } from './api.ts'
import type { SaveMessage } from './figcraftHost.ts'

import { ApiError } from './api.ts'
import { saveTarget } from './figcraftHost.ts'

/** The Nextcloud file the document's saves go to. */
export interface DocumentFile {
	fileId: number
	name: string
	/** Relative to the user's root. */
	path: string
	etag: string
	canUpdate: boolean
}

/** Why the document's saves go to another file now. */
export type MoveReason = 'saveAs' | 'conflictCopy' | 'readOnlyCopy'

export type ServerState = 'idle' | 'saving' | 'error' | 'conflict'

interface OverwriteJob {
	kind: 'overwrite'
	bytes: ArrayBuffer
}

interface CreateJob {
	kind: 'create'
	/** document: becomes the document's file (Save As); export: a copy beside it */
	as: CreateKind
	name: string
	bytes: ArrayBuffer
}

type Job = OverwriteJob | CreateJob

export interface SaveApi {
	writeFile(fileId: number, bytes: ArrayBuffer, etag: string): Promise<FileMeta>
	createFile(folderId: number, name: string, kind: CreateKind, bytes: ArrayBuffer): Promise<FileMeta>
}

export interface SaveEvents {
	/** Any change of state, document or queue. */
	changed(): void
	/** A copy or export was stored (under `file.name`, maybe with " (2)"). */
	exported(file: FileMeta): void
	/** The document's saves now go to another file (Save As, or a conflict copy). */
	documentMoved(file: DocumentFile, reason: MoveReason): void
	/** A save was dropped: it would have put the file somewhere else, and the share forbids downloads. */
	refused?(reason: 'noDownload'): void
}

export interface SaveManagerOptions {
	api: SaveApi
	events: SaveEvents
	/** The file the editor opened, or null for a new document. */
	document: DocumentFile | null
	/** The name the document was opened under in FigCraft (what its Saves will carry). */
	figcraftName: string | null
	/** Where Save As and exports go; null when there is no folder the user can see. */
	folderId: number | null
	now?: () => Date
	/** The word in conflict copy names, translated: "<name> (conflict 2026-11-25 09h05).figcraft". */
	conflictWord?: string
	/** false when the file's share forbids downloads: nothing is written anywhere but into the file. Default true. */
	copiesAllowed?: boolean
}

export class SaveManager {
	state: ServerState = 'idle'
	/** The last failure, while state is 'error' or 'conflict'. */
	error: ApiError | null = null
	document: DocumentFile | null
	/** FigCraft's name for the document: a save under it (saveAs false) is a save of the document. */
	figcraftName: string | null

	private readonly api: SaveApi
	private readonly events: SaveEvents
	/** Where creates go: the document's folder, or the one the user picked after a refusal. */
	folderId: number | null
	private readonly now: () => Date
	private readonly conflictWord: string
	/** Whether saves may create files (Save As, copies, exports): false for a share that forbids downloads. */
	readonly copiesAllowed: boolean
	private readonly queue: Job[] = []
	private running = false
	/** Why the next document create moves the document (for documentMoved). */
	private moveReason: MoveReason = 'saveAs'

	constructor(options: SaveManagerOptions) {
		this.api = options.api
		this.events = options.events
		this.document = options.document
		this.figcraftName = options.figcraftName
		this.folderId = options.folderId
		this.now = options.now ?? (() => new Date())
		this.conflictWord = options.conflictWord ?? 'conflict'
		this.copiesAllowed = options.copiesAllowed ?? true
	}

	/** Something is not stored in Nextcloud yet (FigCraft's own unsaved changes aside). */
	get pending(): boolean {
		return this.queue.length > 0 || this.state !== 'idle'
	}

	/** What a `figcraft:save` becomes. The bytes are kept until they are stored. */
	handleSave(message: Pick<SaveMessage, 'name' | 'saveAs' | 'bytes'>): void {
		const target = saveTarget(message, this.figcraftName)
		// Only a save into the file itself, when it can be changed: anything else would create a file elsewhere.
		if (!this.copiesAllowed && (target !== 'overwrite' || this.document === null || !this.document.canUpdate)) {
			this.events.refused?.('noDownload')
			return
		}
		if (target === 'create') {
			// FigCraft already treats this name as the document's: its next Save will carry it with saveAs false.
			this.figcraftName = message.name
			this.queue.push({ kind: 'create', as: 'document', name: message.name, bytes: message.bytes })
		} else if (target === 'overwrite') {
			// Only the latest state of the document matters: a document write still waiting (not in flight) takes the
			// new bytes instead of queueing a second write. A failed one waiting for a retry or a choice counts too.
			const last = this.queue.at(-1)
			const inFlight = this.state === 'saving' ? this.queue[0] : undefined
			if (last !== undefined && last !== inFlight && (last.kind === 'overwrite' || (last.kind === 'create' && last.as === 'document'))) {
				last.bytes = message.bytes
			} else {
				this.queue.push({ kind: 'overwrite', bytes: message.bytes })
			}
		} else {
			this.queue.push({ kind: 'create', as: 'export', name: message.name, bytes: message.bytes })
		}
		// A new save after a failure is also a retry; a conflict waits for the user's choice.
		if (this.state === 'error') {
			this.state = 'idle'
			this.error = null
		}
		this.events.changed()
		void this.run()
	}

	/** Tries the failed write again. */
	retry(): void {
		if (this.state !== 'error') {
			return
		}
		this.state = 'idle'
		this.error = null
		this.events.changed()
		void this.run()
	}

	/**
	 * After a conflict: replace the file with this version anyway, or keep this version in a new file
	 * ("<name> (conflict <date>).figcraft") that the document's saves then go to.
	 */
	resolveConflict(choice: 'overwrite' | 'copy'): void {
		if (this.state !== 'conflict' || (choice === 'copy' && !this.copiesAllowed)) {
			return
		}
		const head = this.queue[0]
		if (choice === 'overwrite' && head?.kind === 'overwrite' && this.document !== null && this.error?.file) {
			this.document = { ...this.document, etag: this.error.file.etag }
		} else if (head !== undefined) {
			this.queue[0] = { kind: 'create', as: 'document', name: this.conflictName(), bytes: head.bytes }
			this.moveReason = 'conflictCopy'
		}
		this.state = 'idle'
		this.error = null
		this.events.changed()
		void this.run()
	}

	/** The write failed because the file or its folder can't be changed: picking another folder solves it. */
	get needsFolder(): boolean {
		return this.copiesAllowed && this.state === 'error' && this.error?.code === 'read_only'
	}

	/**
	 * After a refusal (read-only file, or a folder the user can't write in): the waiting write goes to $folderId
	 * instead, and so do the following creates. A refused save of the document becomes a copy of it there, which the
	 * document's saves then go to.
	 */
	saveInFolder(folderId: number): void {
		if (!this.needsFolder) {
			return
		}
		this.folderId = folderId
		const head = this.queue[0]
		if (head?.kind === 'overwrite') {
			this.queue[0] = { kind: 'create', as: 'document', name: this.document?.name ?? this.figcraftName ?? 'Untitled.figcraft', bytes: head.bytes }
			this.moveReason = 'readOnlyCopy'
		} else if (head?.kind === 'create' && head.as === 'document') {
			this.moveReason = 'saveAs'
		}
		this.state = 'idle'
		this.error = null
		this.events.changed()
		void this.run()
	}

	/** Whether the current conflict can be solved by overwriting (not when the file is gone). */
	get canOverwrite(): boolean {
		return this.state === 'conflict' && this.error?.code === 'conflict' && this.error.file !== null
	}

	private conflictName(): string {
		const base = this.document?.name ?? this.figcraftName ?? 'Untitled.figcraft'
		const dot = base.lastIndexOf('.')
		const stem = dot > 0 ? base.slice(0, dot) : base
		const extension = dot > 0 ? base.slice(dot) : '.figcraft'
		const date = this.now()
		const word = this.conflictWord
		const pad = (n: number) => String(n).padStart(2, '0')
		const stamp = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}h${pad(date.getMinutes())}`
		return `${stem} (${word} ${stamp})${extension}`
	}

	private async run(): Promise<void> {
		if (this.running) {
			return
		}
		this.running = true
		try {
			while (this.queue.length > 0 && this.state === 'idle') {
				const job = this.queue[0]
				this.state = 'saving'
				this.events.changed()
				try {
					await this.perform(job)
					this.queue.shift()
					this.state = 'idle'
				} catch (error) {
					this.fail(job, error)
				}
				this.events.changed()
			}
		} finally {
			this.running = false
		}
	}

	private async perform(job: Job): Promise<void> {
		if (job.kind === 'overwrite' && this.document !== null) {
			if (!this.document.canUpdate) {
				throw new ApiError(403, 'read_only', 'You can not change this file')
			}
			const saved = await this.api.writeFile(this.document.fileId, job.bytes, this.document.etag)
			this.document = toDocument(saved)
			return
		}

		// A create; or an overwrite of a document that has no file yet (a new one, or a Save As that failed).
		const as = job.kind === 'create' ? job.as : 'document'
		const name = job.kind === 'create' ? job.name : (this.figcraftName ?? 'Untitled.figcraft')
		if (this.folderId === null) {
			throw new ApiError(403, 'read_only', 'There is no folder to save into')
		}
		const created = await this.api.createFile(this.folderId, name, as, job.bytes)
		if (as === 'export') {
			this.events.exported(created)
			return
		}
		this.document = toDocument(created)
		const reason = this.moveReason
		this.moveReason = 'saveAs'
		this.events.documentMoved(this.document, reason)
	}

	private fail(job: Job, error: unknown): void {
		const apiError = error instanceof ApiError ? error : new ApiError(0, 'unknown', String(error))
		this.error = apiError
		const isDocumentWrite = job.kind === 'overwrite'
		// Someone changed the file, or it is gone: the user decides. Anything else can be retried as is.
		this.state = isDocumentWrite && (apiError.code === 'conflict' || apiError.code === 'not_found') ? 'conflict' : 'error'
	}
}

function toDocument(file: FileMeta): DocumentFile {
	return { fileId: file.fileId, name: file.name, path: file.path, etag: file.etag, canUpdate: file.canUpdate }
}
