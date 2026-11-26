// SPDX-FileCopyrightText: 2026 ZEDD
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { connectsToSelfOnly } from '../src/csp.ts'

describe('connectsToSelfOnly', () => {
	it('accepts the policy the frame page sends', () => {
		expect(connectsToSelfOnly("default-src 'none';base-uri 'none';manifest-src 'self';script-src 'self' 'sha256-x' 'wasm-unsafe-eval';connect-src 'self';frame-ancestors 'self'")).toBe(true)
	})

	it('refuses a missing header, a missing directive, or any other source', () => {
		expect(connectsToSelfOnly('')).toBe(false)
		expect(connectsToSelfOnly("default-src 'self'")).toBe(false)
		expect(connectsToSelfOnly("connect-src 'self' wss://collab.craftapps.dev/")).toBe(false)
		expect(connectsToSelfOnly('connect-src *')).toBe(false)
		expect(connectsToSelfOnly('connect-src ')).toBe(false)
	})
})
