// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { t } from '../src/l10n.ts'

describe('t', () => {
	it('returns the source string when no translation is loaded', () => {
		expect(t('Saved')).toBe('Saved')
	})
})
