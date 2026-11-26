<!--
  - SPDX-FileCopyrightText: 2026 ZEDD
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<NcSettingsSection
			:name="t('Mockups (FigCraft)')"
			:description="t('Edit .figcraft design files in Nextcloud with the FigCraft web editor. Files stay in Nextcloud: sharing, versions and access rights apply as usual.')">
			<form class="zfc-admin__form" @submit.prevent="save">
				<NcInputField
					v-model="maxFileSizeMb"
					type="number"
					:min="1"
					:max="state.hardMaxSizeMb"
					:label="t('Largest file the editor opens or saves (MB)')"
					:helperText="t('From 1 to {max} MB. Browsers can not open more than 512 MB, and large files are slow to load.', { max: state.hardMaxSizeMb })"
					:error="!sizeValid" />

				<NcCheckboxRadioSwitch v-model="forceWebgl" type="switch">
					{{ t('Always use WebGL 2 instead of WebGPU') }}
				</NcCheckboxRadioSwitch>
				<p class="zfc-admin__hint">
					{{ t('Turn this on if the editor shows a blank or broken canvas on some computers: some graphics drivers handle WebGPU badly.') }}
				</p>

				<NcCheckboxRadioSwitch v-model="useLock" type="switch" :disabled="!state.lockAvailable">
					{{ t('Lock a file while it is edited') }}
				</NcCheckboxRadioSwitch>
				<p class="zfc-admin__hint">
					{{ state.lockAvailable
						? t('Uses the File locking app: others can read the file but not change it until the editor is closed. Set its lock timeout (occ config:app:set files_lock lock_timeout --value=60 --type=integer, in minutes) so that a lock left by a crashed browser ends by itself.')
						: t('Needs the File locking app (files_lock), which is not enabled. Without it, a save never overwrites changes made meanwhile by someone else: the editor asks first.') }}
				</p>

				<NcButton type="submit" variant="primary" :disabled="!sizeValid || saving">
					{{ t('Save') }}
				</NcButton>
			</form>
		</NcSettingsSection>

		<NcSettingsSection
			:name="t('FigCraft web build')"
			:description="t('The editor is the official FigCraft web build, unmodified, shipped with this app.')">
			<NcNoteCard v-if="state.build.staticPage" type="error">
				{{ t('An old FigCraft page (figcraft-web/index.html, from a version before 0.9.0) is still in the app folder: the web server serves FigCraft from it without its protection, to anyone. Delete this file, or run occ upgrade.') }}
			</NcNoteCard>
			<NcNoteCard v-if="!state.build.installed" type="error">
				{{ t('The FigCraft web build is missing from the app folder (figcraft-web/). Reinstall the app, or run make fetch-figcraft in a development copy.') }}
			</NcNoteCard>
			<dl v-else class="zfc-admin__build">
				<dt>{{ t('Version') }}</dt>
				<dd>
					<a :href="releaseUrl" target="_blank" rel="noreferrer noopener">{{ state.build.pins.version ?? '—' }}</a>
				</dd>
				<dt>{{ t('Commit') }}</dt>
				<dd><code>{{ (state.build.pins.commit ?? '—').slice(0, 12) }}</code></dd>
				<dt>{{ t('Host contract') }}</dt>
				<dd>{{ state.build.pins.host_contract ?? '—' }}</dd>
			</dl>

			<NcButton :disabled="!state.build.installed || checking" @click="check">
				<template #icon>
					<NcLoadingIcon v-if="checking" :size="20" />
				</template>
				{{ t('Check the editor in this browser') }}
			</NcButton>
			<ul v-if="checks.length > 0" class="zfc-admin__checks">
				<li v-for="item in checks" :key="item.label" :class="'zfc-admin__check--' + item.level">
					<strong>{{ item.label }}</strong> {{ item.detail }}
				</li>
			</ul>
			<!-- the editor started off screen for the check -->
			<div ref="probeBox" class="zfc-admin__probe" aria-hidden="true" />
		</NcSettingsSection>
	</div>
</template>

<script setup lang="ts">
import axios from '@nextcloud/axios'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { generateUrl } from '@nextcloud/router'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { connectsToSelfOnly } from '../csp.ts'
import { FigcraftHost, frameSrc } from '../figcraftHost.ts'
import { t } from '../l10n.ts'

export interface AdminState {
	maxFileSizeMb: number
	hardMaxSizeMb: number
	forceWebgl: boolean
	useLock: boolean
	lockAvailable: boolean
	build: {
		installed: boolean
		pins: Record<string, string>
		/** The iframe's page, served by Nextcloud with its CSP (FrameController). */
		frameUrl: string
		/** The build's folder, served as static files (no trailing slash). */
		staticUrl: string
		/** A static index.html left by a version before 0.9.0 (FigcraftBuild::hasStaticPage). */
		staticPage: boolean
	}
	author: string
}

interface Check {
	label: string
	detail: string
	level: 'ok' | 'warning' | 'error'
}

const props = defineProps<{ state: AdminState }>()

const CHECK_TIMEOUT_MS = 60_000

const maxFileSizeMb = ref<string | number>(props.state.maxFileSizeMb)
const forceWebgl = ref(props.state.forceWebgl)
const useLock = ref(props.state.useLock)
const saving = ref(false)
const checking = ref(false)
const checks = ref<Check[]>([])
const probeBox = ref<HTMLElement | null>(null)

const sizeNumber = computed(() => Number(maxFileSizeMb.value))
const sizeValid = computed(() => Number.isInteger(sizeNumber.value) && sizeNumber.value >= 1 && sizeNumber.value <= props.state.hardMaxSizeMb)
const releaseUrl = computed(() => 'https://github.com/storytold/figcraft/releases/tag/' + (props.state.build.pins.tag ?? ''))

async function save(): Promise<void> {
	saving.value = true
	try {
		await axios.put(generateUrl('/apps/zeddfigcraft/api/settings'), {
			maxFileSizeMb: sizeNumber.value,
			forceWebgl: forceWebgl.value,
			useLock: props.state.lockAvailable ? useLock.value : undefined,
		})
		showSuccess(t('Settings saved'))
	} catch {
		showError(t('The settings could not be saved'))
	} finally {
		saving.value = false
	}
}

/** The server side: the page with its policy, then the wasm it loads, with the type and compression browsers need. */
async function checkServer(): Promise<void> {
	const page = await fetch(props.state.build.frameUrl, { cache: 'no-store' })
	if (!page.ok) {
		checks.value.push({ label: t('Editor page:'), detail: t('HTTP {status}: Nextcloud does not serve the editor page.', { status: page.status }), level: 'error' })
		return
	}
	checks.value.push({ label: t('Editor page:'), detail: t('served'), level: 'ok' })

	checks.value.push(connectsToSelfOnly(page.headers.get('Content-Security-Policy') ?? '')
		? { label: t('Protection:'), detail: t('the editor can only connect to this server'), level: 'ok' }
		: { label: t('Protection:'), detail: t('the editor page arrives without its Content-Security-Policy (a proxy removes it?): FigCraft could then send a design to its public server.'), level: 'error' })

	// a static index.html left by a version before 0.9.0: FigCraft without its CSP, to anyone
	const old = await fetch(props.state.build.staticUrl + '/index.html', { method: 'HEAD', cache: 'no-store' })
	if (old.ok) {
		checks.value.push({ label: t('Old page:'), detail: t('figcraft-web/index.html is still served: delete it from the app folder.'), level: 'error' })
	}

	const wasm = (await page.text()).match(/href="([^"]+_bg\.wasm)"/)?.[1]
	if (wasm === undefined || !wasm.startsWith(props.state.build.staticUrl + '/')) {
		checks.value.push({ label: t('WebAssembly file:'), detail: t('not found in the editor page'), level: 'error' })
		return
	}
	const head = await fetch(wasm, { method: 'HEAD', cache: 'no-store' })
	const type = head.headers.get('Content-Type') ?? ''
	const encoding = head.headers.get('Content-Encoding') ?? ''
	if (!head.ok) {
		checks.value.push({ label: t('WebAssembly file:'), detail: t('HTTP {status}', { status: head.status }), level: 'error' })
		return
	}
	checks.value.push(type.startsWith('application/wasm')
		? { label: t('WebAssembly file:'), detail: t('served as application/wasm'), level: 'ok' }
		: { label: t('WebAssembly file:'), detail: t('served as "{type}": add "AddType application/wasm .wasm" (Apache) or "application/wasm wasm;" (nginx).', { type }), level: 'error' })
	checks.value.push(encoding !== ''
		? { label: t('Compression:'), detail: encoding, level: 'ok' }
		: { label: t('Compression:'), detail: t('none: the editor downloads about 25 MB instead of 10. Turn on gzip or Brotli for application/wasm.'), level: 'warning' })
}

/** The editor itself, started off screen in host mode, as the editor page does. */
function checkStart(): Promise<void> {
	return new Promise((resolve) => {
		const frame = document.createElement('iframe')
		frame.title = 'FigCraft check'
		probeBox.value?.appendChild(frame)
		const host = new FigcraftHost(frame)
		const started = performance.now()
		let timer = 0
		const done = (item: Check) => {
			checks.value.push(item)
			window.clearTimeout(timer)
			host.stop()
			frame.remove()
			resolve()
		}
		timer = window.setTimeout(() => done({ label: t('Editor start:'), detail: t('no answer within a minute'), level: 'error' }), CHECK_TIMEOUT_MS)
		host.listen((message) => {
			if (message.type === 'figcraft:ready') {
				const seconds = ((performance.now() - started) / 1000).toFixed(1)
				const pinned = props.state.build.pins.version
				const same = message.release === null || pinned === undefined || message.release === pinned
				done(same
					? { label: t('Editor start:'), detail: t('FigCraft {release} started in {seconds} s (host contract {contract})', { release: message.release ?? '?', seconds, contract: message.version }), level: 'ok' }
					: { label: t('Editor start:'), detail: t('FigCraft {release} started, but the app pins {pinned}: reinstall the app.', { release: message.release ?? '?', pinned }), level: 'warning' })
			} else if (message.type === 'figcraft:failed') {
				done({ label: t('Editor start:'), detail: t('failed in this browser: {error}', { error: message.error }), level: 'error' })
			}
		})
		frame.src = frameSrc(props.state.build.frameUrl, { author: props.state.author, webgl: forceWebgl.value })
	})
}

async function check(): Promise<void> {
	checking.value = true
	checks.value = []
	try {
		await checkServer()
		if (!checks.value.some((item) => item.level === 'error')) {
			await checkStart()
		}
	} catch (error) {
		checks.value.push({ label: t('Check:'), detail: String(error), level: 'error' })
	} finally {
		checking.value = false
	}
}
</script>

<style scoped lang="scss">
.zfc-admin {
	&__form {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		gap: 12px;
		max-width: 600px;
	}

	&__hint {
		margin-top: -8px;
		color: var(--color-text-maxcontrast);
	}

	&__build {
		display: grid;
		grid-template-columns: max-content 1fr;
		gap: 4px 16px;
		margin-bottom: 12px;

		dt {
			color: var(--color-text-maxcontrast);
		}
	}

	&__checks {
		margin-top: 12px;

		li {
			padding: 2px 0;
		}
	}

	&__check--ok strong {
		color: var(--color-success-text, var(--color-success));
	}

	&__check--warning strong {
		color: var(--color-warning-text, var(--color-warning));
	}

	&__check--error strong {
		color: var(--color-error-text, var(--color-error));
	}

	&__probe {
		position: absolute;
		left: -10000px;
		top: 0;
		width: 640px;
		height: 480px;
		overflow: hidden;

		:deep(iframe) {
			width: 640px;
			height: 480px;
			border: 0;
		}
	}
}
</style>
