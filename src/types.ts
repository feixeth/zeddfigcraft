// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

/** What the edit route gives the page (lib/Controller/EditorController.php). */
export interface EditorState {
	fileId: number
	name: string
	/** Relative to the user's root, as WebDAV shows it. */
	path: string
	canUpdate: boolean
	/** The folder of the file in the user's view, where Save As and exports go; null for a file shared alone. */
	folderId: number | null
	canCreateInFolder: boolean
	userId: string
	author: string
	/** The page of the FigCraft iframe, served by Nextcloud on this origin with its own CSP (FrameController). */
	frameUrl: string
	/** false when the file comes from a share that forbids downloads: no copy, export or Save As. */
	canDownload: boolean
	installed: boolean
	figcraftVersion: string | null
	closeUrl: string
	/** Who holds the files_lock lock, when it is someone else (the file is then read-only here). */
	lockedBy: string | null
	/** Locking is on: the page locks the files it saves to. */
	lockEnabled: boolean
	/** Admin setting: start FigCraft on WebGL2 (`?webgl`) instead of WebGPU. */
	forceWebgl: boolean
}
