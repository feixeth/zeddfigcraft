// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import type { AdminState } from './components/AdminSettings.vue'

import { loadState } from '@nextcloud/initial-state'
import { createApp } from 'vue'
import AdminSettings from './components/AdminSettings.vue'

const state = loadState<AdminState>('zeddfigcraft', 'admin')
createApp(AdminSettings, { state }).mount('#zeddfigcraft-admin')
