<!--
  - SPDX-FileCopyrightText: 2026 ZEDD
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="zfc-editor">
		<header class="zfc-editor__bar">
			<NcButton
				variant="tertiary"
				:aria-label="t('Close and go back to Files')"
				:title="t('Close and go back to Files')"
				@click="requestClose">
				<template #icon>
					<ArrowLeftIcon :size="20" />
				</template>
			</NcButton>
			<h2 class="zfc-editor__name" :title="documentPath">
				{{ documentName }}
			</h2>
			<span v-if="readOnly" class="zfc-editor__badge">{{ t('Read only') }}</span>
			<NcButton
				variant="tertiary"
				:aria-label="t('Share')"
				:title="t('Share this file (opens Files in a new tab)')"
				@click="share">
				<template #icon>
					<ShareVariantIcon :size="20" />
				</template>
			</NcButton>

			<div class="zfc-editor__save" role="status" aria-live="polite">
				<template v-if="status === 'saving'">
					<NcLoadingIcon :size="18" />
					<span>{{ t('Saving…') }}</span>
				</template>
				<template v-else-if="status === 'error'">
					<AlertCircleOutlineIcon :size="18" class="zfc-editor__save-alert" />
					<span :title="saveError">{{ t('Not saved') }}</span>
					<NcButton
						v-if="needsFolder"
						variant="secondary"
						size="small"
						:title="saveError"
						@click="pickFolder">
						{{ t('Save a copy…') }}
					</NcButton>
					<NcButton
						v-else
						variant="secondary"
						size="small"
						:title="saveError"
						@click="retry">
						{{ t('Retry') }}
					</NcButton>
				</template>
				<template v-else-if="status === 'conflict'">
					<AlertCircleOutlineIcon :size="18" class="zfc-editor__save-alert" />
					<span>{{ t('Not saved: the file changed') }}</span>
					<NcButton variant="secondary" size="small" @click="conflictOpen = true">
						{{ t('Choose…') }}
					</NcButton>
				</template>
				<span v-else-if="status === 'unsaved'">{{ t('Unsaved changes') }}</span>
				<template v-else-if="status === 'saved'">
					<CheckIcon :size="18" />
					<span>{{ t('Saved') }}</span>
				</template>
			</div>
		</header>

		<NcNoteCard v-if="!state.canDownload && phase !== 'failed'" type="warning" class="zfc-editor__note">
			{{ readOnly
				? t('This file is read-only, and its owner does not allow downloads: you can look at it here, but not save a copy or export it.')
				: t('The owner of this file does not allow downloads: Save As, copies and exports are not possible here. Saving writes into this file.') }}
		</NcNoteCard>
		<NcNoteCard v-else-if="readOnly && phase !== 'failed'" type="warning" class="zfc-editor__note">
			{{ lockedBy
				? t('{user} is editing this file. When you save, you choose a folder of yours for a copy, and you keep working on that copy.', { user: lockedBy })
				: t('This file is read-only for you. When you save, you choose a folder of yours for a copy, and you keep working on that copy.') }}
		</NcNoteCard>

		<div class="zfc-editor__stage">
			<iframe
				v-if="state.installed"
				ref="frame"
				class="zfc-editor__frame"
				:title="t('Design editor')"
				allow="fullscreen; clipboard-read; clipboard-write" />

			<div v-if="phase === 'loading'" class="zfc-editor__overlay">
				<NcLoadingIcon :size="44" />
				<p>{{ t('Loading the editor…') }}</p>
			</div>

			<NcEmptyContent
				v-else-if="phase === 'failed'"
				class="zfc-editor__overlay"
				:name="t('The editor could not start')"
				:description="failure">
				<template #icon>
					<AlertCircleOutlineIcon />
				</template>
				<template #action>
					<NcButton @click="leave">
						{{ t('Back to Files') }}
					</NcButton>
				</template>
			</NcEmptyContent>
		</div>

		<NcDialog
			v-model:open="conflictOpen"
			:name="conflictGone ? t('The file no longer exists') : t('The file was changed by someone else')"
			:message="conflictMessage"
			:buttons="conflictButtons" />

		<NcDialog
			v-model:open="leaveOpen"
			:name="t('Leave without saving?')"
			:message="leaveMessage"
			:buttons="leaveButtons" />
	</div>
</template>

<script setup lang="ts">
import type { FileMeta } from '../api.ts'
import type { DocumentFile } from '../saveManager.ts'
import type { EditorState } from '../types.ts'

import { FilePickerClosed, getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { Permission } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AlertCircleOutlineIcon from 'vue-material-design-icons/AlertCircleOutline.vue'
import ArrowLeftIcon from 'vue-material-design-icons/ArrowLeft.vue'
import CheckIcon from 'vue-material-design-icons/Check.vue'
import ShareVariantIcon from 'vue-material-design-icons/ShareVariant.vue'
import { ApiError, lockFile, readFile, unlockFile } from '../api.ts'
import * as api from '../api.ts'
import { documentToOpen } from '../blank.ts'
import { FigcraftHost, frameSrc } from '../figcraftHost.ts'
import { t } from '../l10n.ts'
import { SaveManager } from '../saveManager.ts'

const props = defineProps<{ state: EditorState }>()

/** The wasm is about 10 MB once compressed: a slow link needs time, a missing `ready` means a dead page. */
const READY_TIMEOUT_MS = 60_000

const frame = ref<HTMLIFrameElement | null>(null)
const phase = ref<'loading' | 'ready' | 'failed'>('loading')
const failure = ref('')
/** FigCraft's own "unsaved changes" flag. It goes false once FigCraft posted a save, stored or not. */
const figcraftDirty = ref(false)
const savedOnce = ref(false)
const conflictOpen = ref(false)
const leaveOpen = ref(false)
/** Bumped on every SaveManager change: the computed values below read the manager through it. */
const tick = ref(0)
const documentName = ref(props.state.name)
const folderPath = ref(props.state.path.slice(0, props.state.path.lastIndexOf('/')) || '/')
const currentFileId = ref(props.state.fileId)
let picking = false
/** Who holds the lock, when someone else does (the file opened read-only). */
const lockedBy = ref(props.state.lockedBy)
/** The file this page holds a files_lock lock on, if any. */
let lockedFileId: number | null = null
let lockTimer = 0
/** files_lock extends a lock taken again; a refresh also restores a lock lost on the way. */
const LOCK_REFRESH_MS = 2 * 60_000
const closeUrl = ref(props.state.closeUrl)
let stopListening: (() => void) | null = null
let timeout = 0
let lastShownError: unknown = null

const saves = new SaveManager({
	api,
	document: { fileId: props.state.fileId, name: props.state.name, path: props.state.path, etag: '', canUpdate: props.state.canUpdate },
	conflictWord: t('conflict'),
	figcraftName: props.state.name,
	folderId: props.state.canCreateInFolder ? props.state.folderId : null,
	copiesAllowed: props.state.canDownload,
	events: {
		changed() {
			tick.value++
			if (saves.state === 'conflict') {
				conflictOpen.value = true
			}
			// a read-only file, or a folder the user can't write in: ask where the copy goes
			if (saves.needsFolder) {
				void pickFolder()
			}
		},
		refused() {
			showError(t('Not saved: the owner of this file does not allow downloads, so nothing can be saved outside it.'))
		},
		exported(file: FileMeta) {
			showSuccess(t('Export saved: {name}', { name: file.name }))
		},
		documentMoved(file: DocumentFile, reason) {
			documentName.value = file.name
			currentFileId.value = file.fileId
			folderPath.value = file.path.slice(0, file.path.lastIndexOf('/')) || '/'
			closeUrl.value = filesUrl(file.fileId)
			moveLock(file.fileId)
			window.history.replaceState(null, '', generateUrl('/apps/zeddfigcraft/edit/{fileId}', { fileId: file.fileId }))
			if (reason === 'conflictCopy') {
				showSuccess(t('Your version was saved as "{name}". Your next saves go to this file.', { name: file.name }))
			} else if (reason === 'readOnlyCopy') {
				showSuccess(t('Your copy was saved as "{name}". Your next saves go to this copy.', { name: file.path }))
			} else {
				showSuccess(t('Saved as "{name}"', { name: file.name }))
			}
		},
	},
})

const readOnly = computed(() => {
	void tick.value
	return saves.document !== null && !saves.document.canUpdate
})

const documentPath = computed(() => (folderPath.value === '/' ? '' : folderPath.value) + '/' + documentName.value)

const needsFolder = computed(() => {
	void tick.value
	return saves.needsFolder
})

/** The file in Files, highlighted in its folder; with the details sidebar open when asked. */
function filesUrl(fileId: number, details = false): string {
	return generateUrl('/apps/files/files/{fileId}', { fileId })
		+ '?dir=' + encodeURIComponent(folderPath.value)
		+ (details ? '&opendetails=true' : '')
}

const status = computed<'saving' | 'error' | 'conflict' | 'unsaved' | 'saved' | 'none'>(() => {
	void tick.value
	if (saves.state !== 'idle') {
		return saves.state
	}
	if (figcraftDirty.value) {
		return 'unsaved'
	}
	return savedOnce.value ? 'saved' : 'none'
})

const unsaved = computed(() => {
	void tick.value
	return figcraftDirty.value || saves.pending
})

const saveError = computed(() => {
	void tick.value
	const error = saves.error
	if (error === null) {
		return ''
	}
	switch (error.code) {
		case 'network':
			return t('The server could not be reached. Your changes are kept in this page: retry once you are back online.')
		case 'read_only':
			return t('You can not write here. Choose a folder of yours for a copy.')
		case 'too_large':
			return t('The file is larger than the server accepts.')
		case 'locked':
			return t('The file is locked by someone else. Retry in a moment.')
		default:
			return t('The file could not be saved ({error}).', { error: error.message })
	}
})

// A failure is never silent, even with the bar out of sight: a toast, once per failure.
watch(tick, () => {
	if (saves.state === 'error' && !saves.needsFolder && saves.error !== lastShownError) {
		lastShownError = saves.error
		showError(saveError.value)
	}
})

const conflictGone = computed(() => {
	void tick.value
	return saves.state === 'conflict' && !saves.canOverwrite
})

const conflictMessage = computed(() => {
	if (!saves.copiesAllowed) {
		return conflictGone.value
			? t('The file you are editing was deleted or moved out of your reach. Its owner does not allow copies, so your version can not be kept.')
			: t('Someone saved "{name}" after you opened it. Its owner does not allow copies: overwrite their version with yours, or leave theirs.', { name: documentName.value })
	}
	return conflictGone.value
		? t('The file you are editing was deleted or moved out of your reach. Save your version as a new file in the same folder.')
		: t('Someone saved "{name}" after you opened it. Overwrite their version with yours, or keep yours in a new file?', { name: documentName.value })
})

interface DialogButton {
	label: string
	variant: 'primary' | 'error'
	callback: () => unknown
}

const conflictButtons = computed(() => {
	const buttons: DialogButton[] = []
	if (saves.copiesAllowed) {
		buttons.push({
			label: t('Save a copy'),
			variant: 'primary',
			callback: () => saves.resolveConflict('copy'),
		})
	} else if (conflictGone.value) {
		buttons.push({ label: t('Close'), variant: 'primary', callback: () => undefined })
	}
	if (!conflictGone.value) {
		buttons.push({
			label: t('Overwrite'),
			variant: 'error',
			callback: () => saves.resolveConflict('overwrite'),
		})
	}
	return buttons
})

const leaveMessage = computed(() => {
	void tick.value
	return saves.pending
		? t('Some changes are not stored in Nextcloud yet. If you leave now, they are lost.')
		: t('You have changes you did not save. If you leave now, they are lost.')
})

const leaveButtons = computed<DialogButton[]>(() => [
	{ label: t('Stay'), variant: 'primary', callback: () => undefined },
	{ label: t('Leave'), variant: 'error', callback: () => leave() },
])

function fail(message: string): void {
	phase.value = 'failed'
	failure.value = message
	window.clearTimeout(timeout)
}

function retry(): void {
	saves.retry()
}

/** Asks for a folder the user can write in, then sends the refused write there. */
async function pickFolder(): Promise<void> {
	if (picking || !saves.needsFolder) {
		return
	}
	picking = true
	try {
		const picker = getFilePickerBuilder(t('Where should your copy go?'))
			.setMultiSelect(false)
			.allowDirectories(true)
			.setMimeTypeFilter(['httpd/unix-directory'])
			.setCanPick((node) => (node.permissions & Permission.CREATE) !== 0)
			.addButton({ label: t('Save here'), variant: 'primary', callback: () => undefined })
			.build()
		const [folder] = await picker.pickNodes()
		if (folder?.fileid !== undefined) {
			saves.saveInFolder(folder.fileid)
		}
	} catch (error) {
		if (!(error instanceof FilePickerClosed)) {
			showError(t('The folder could not be chosen.'))
		}
	} finally {
		picking = false
	}
}

/** The lock follows the document: released on the old file, taken on the one the saves go to now. */
function moveLock(fileId: number): void {
	if (!props.state.lockEnabled || lockedFileId === fileId) {
		return
	}
	if (lockedFileId !== null) {
		void unlockFile(lockedFileId)
	}
	lockedFileId = fileId
	lockFile(fileId).catch(() => {
		lockedFileId = null
	})
}

/** Takes the lock on the opened file, or switches to read-only when someone else got it first. */
function takeLock(): void {
	if (!props.state.lockEnabled || !props.state.canUpdate) {
		return
	}
	lockedFileId = props.state.fileId
	lockFile(props.state.fileId).catch((error) => {
		lockedFileId = null
		if (error instanceof ApiError && error.lockedBy !== null && saves.document?.fileId === props.state.fileId) {
			lockedBy.value = error.lockedBy
			saves.document = { ...saves.document, canUpdate: false }
			tick.value++
		}
	})
}

function refreshLock(): void {
	if (lockedFileId !== null) {
		// a failure is not fatal: the etag check still guards the saves
		lockFile(lockedFileId).catch(() => undefined)
	}
}

function releaseLock(): void {
	if (lockedFileId !== null) {
		void unlockFile(lockedFileId, true)
		lockedFileId = null
	}
}

function share(): void {
	window.open(filesUrl(currentFileId.value, true), '_blank', 'noopener')
}

function leave(): void {
	window.removeEventListener('beforeunload', onBeforeUnload)
	releaseLock()
	window.location.assign(closeUrl.value)
}

function requestClose(): void {
	if (unsaved.value && phase.value === 'ready') {
		leaveOpen.value = true
		return
	}
	leave()
}

function onBeforeUnload(event: BeforeUnloadEvent): void {
	if (unsaved.value && phase.value === 'ready') {
		event.preventDefault()
		// older browsers want a return value; the text itself is not shown any more
		event.returnValue = ''
	}
}

onMounted(() => {
	window.addEventListener('beforeunload', onBeforeUnload)
	// pagehide, not beforeunload: it only fires when the page really goes (not when the user chose to stay)
	window.addEventListener('pagehide', releaseLock)
	if (props.state.lockEnabled) {
		takeLock()
		lockTimer = window.setInterval(refreshLock, LOCK_REFRESH_MS)
	}
	if (!props.state.installed || frame.value === null) {
		fail(t('The FigCraft web build is missing from the app. Ask your administrator to reinstall the app.'))
		return
	}
	const iframe = frame.value
	const host = new FigcraftHost(iframe)

	stopListening = host.listen(async (message) => {
		switch (message.type) {
			case 'figcraft:ready':
				window.clearTimeout(timeout)
				try {
					const file = await readFile(props.state.fileId)
					if (saves.document !== null) {
						saves.document = { ...saves.document, etag: file.etag }
					}
					host.open(props.state.name, documentToOpen(props.state.name, file.bytes))
					phase.value = 'ready'
				} catch (error) {
					fail(error instanceof ApiError && error.code === 'too_large'
						? t('This file is larger than the editor accepts. Ask your administrator about the size limit.')
						: t('The file could not be read.'))
				}
				break
			case 'figcraft:failed':
				fail(t('Your browser cannot run the editor: it needs WebGPU or WebGL 2 and WebAssembly SIMD. Use a recent Chrome, Edge, Firefox or Safari (16.4 or later). Details: {error}', { error: message.error || '—' }))
				break
			case 'figcraft:save':
				savedOnce.value = true
				saves.handleSave(message)
				break
			case 'figcraft:dirty':
				figcraftDirty.value = message.dirty
				break
		}
	})

	timeout = window.setTimeout(() => fail(t('The editor did not start within a minute. Check your connection and reload the page.')), READY_TIMEOUT_MS)
	iframe.src = frameSrc(props.state.frameUrl, { author: props.state.author, webgl: props.state.forceWebgl })
})

onBeforeUnmount(() => {
	stopListening?.()
	window.clearTimeout(timeout)
	window.removeEventListener('beforeunload', onBeforeUnload)
	window.removeEventListener('pagehide', releaseLock)
	window.clearInterval(lockTimer)
})

</script>

<style scoped lang="scss">
.zfc-editor {
	display: flex;
	flex-direction: column;
	width: 100%;
	height: 100%;
	min-height: 0;

	&__bar {
		display: flex;
		align-items: center;
		gap: 8px;
		height: 50px;
		padding: 0 8px;
		border-bottom: 1px solid var(--color-border);
		flex: 0 0 auto;
	}

	&__name {
		margin: 0;
		font-size: 16px;
		font-weight: 600;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__badge {
		padding: 2px 8px;
		border-radius: var(--border-radius-pill);
		background: var(--color-warning);
		color: var(--color-warning-text, #000);
		font-size: 13px;
		white-space: nowrap;
	}

	&__save {
		display: flex;
		align-items: center;
		gap: 6px;
		margin-inline-start: auto;
		color: var(--color-text-maxcontrast);
		font-size: 14px;
		white-space: nowrap;
	}

	&__save-alert {
		color: var(--color-error-text, var(--color-error));
	}

	&__note {
		margin: 8px;
		flex: 0 0 auto;
	}

	&__stage {
		position: relative;
		flex: 1 1 auto;
		min-height: 0;
	}

	&__frame {
		display: block;
		width: 100%;
		height: 100%;
		border: 0;
	}

	&__overlay {
		position: absolute;
		inset: 0;
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		gap: 12px;
		margin: 0;
		background: var(--color-main-background);
	}
}
</style>
