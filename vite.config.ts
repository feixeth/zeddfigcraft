// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'
import { join, resolve } from 'node:path'

export default createAppConfig({
	files: resolve(join('src', 'files.ts')),
	editor: resolve(join('src', 'editor.ts')),
	admin: resolve(join('src', 'admin.ts')),
}, {
	// one stylesheet per entry, injected by the script itself
	inlineCSS: { relativeCSSInjection: true },
	config: {
		// the blank design (src/blank.ts) is imported with ?inline
		assetsInclude: ['**/*.figcraft'],
		test: {
			environment: 'jsdom',
			include: ['tests-js/**/*.spec.ts'],
			globals: false,
			server: { deps: { inline: [/@nextcloud\/vue/] } },
		},
	},
})
