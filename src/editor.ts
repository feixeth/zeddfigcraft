// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { EditorState } from './types.ts'

import { loadState } from '@nextcloud/initial-state'
import { createApp } from 'vue'
import EditorPage from './components/EditorPage.vue'

import './editor.css'

const state = loadState<EditorState>('zeddfigcraft', 'editor')
createApp(EditorPage, { state }).mount('#zeddfigcraft-editor')
