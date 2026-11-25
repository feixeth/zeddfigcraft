// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

// Files app integration: "Open in Mockups" is the default action of .figcraft files.

import type { IFileAction, INode } from '@nextcloud/files'

import { getCurrentUser } from '@nextcloud/auth'
import { DefaultType, FileType, Permission, registerFileAction } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'
import { t } from './l10n.ts'

export const FIGCRAFT_MIME = 'application/x-figcraft'
/** The core icon the server-side alias uses too (lib/Service/MimeTypes.php). */
const ICON_ALIAS = 'x-office-drawing'

export const ACTION_ID = 'zeddfigcraft-open'

// the app icon (img/app-dark.svg), coloured by the Files app
const iconSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="5" width="14" height="14"/></g><g fill="currentColor"><rect x="2" y="2" width="6" height="6" rx="1"/><rect x="16" y="2" width="6" height="6" rx="1"/><rect x="2" y="16" width="6" height="6" rx="1"/><rect x="16" y="16" width="6" height="6" rx="1"/></g></svg>'

/**
 * A FigCraft document, by its type or, for files stored before the type was registered (cache not updated yet),
 * by its extension.
 */
export function isFigcraftNode(node: INode): boolean {
	return node.type === FileType.File
		&& (node.mime === FIGCRAFT_MIME || node.basename.toLowerCase().endsWith('.figcraft'))
}

export function editorUrl(fileId: number): string {
	return generateUrl('/apps/zeddfigcraft/edit/{fileId}', { fileId })
}

export const openAction: IFileAction = {
	id: ACTION_ID,
	displayName: () => t('Open in Mockups'),
	iconSvgInline: () => iconSvg,
	default: DefaultType.DEFAULT,
	order: -10,

	enabled({ nodes, view }) {
		if (getCurrentUser() === null || view?.id === 'trashbin' || nodes.length !== 1) {
			return false
		}
		const [node] = nodes
		return isFigcraftNode(node) && node.fileid !== undefined && (node.permissions & Permission.READ) !== 0
	},

	async exec({ nodes }) {
		window.location.assign(editorUrl(nodes[0].fileid as number))
		return null
	},
}

interface MimeTypeList {
	aliases?: Record<string, string>
	names?: Record<string, string>
}

/**
 * The icon and the type name the Files list shows. Set in the page rather than in core/js/mimetypelist.js
 * (occ maintenance:mimetype:update-js), so nothing outside the app folder is written.
 */
export function describeMimeType(list: MimeTypeList | undefined): void {
	if (list === undefined) {
		return
	}
	if (list.aliases !== undefined) {
		list.aliases[FIGCRAFT_MIME] ??= ICON_ALIAS
	}
	if (list.names !== undefined) {
		list.names[FIGCRAFT_MIME] ??= t('FigCraft design')
	}
}

// This module runs before core/js/mimetypelist.js (deferred scripts run in page order, and the list comes later),
// which replaces OC.MimeTypeList: describe the type once every deferred script ran, before the Files list renders.
const describeNow = () => describeMimeType((window as unknown as { OC?: { MimeTypeList?: MimeTypeList } }).OC?.MimeTypeList)
if (document.readyState !== 'complete') {
	document.addEventListener('DOMContentLoaded', describeNow, { once: true })
} else {
	describeNow()
}
registerFileAction(openAction)
