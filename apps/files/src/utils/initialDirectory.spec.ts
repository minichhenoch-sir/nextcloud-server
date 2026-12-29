/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getInitialDirectory } from './initialDirectory.ts'

const defaultView = vi.hoisted(() => vi.fn())
vi.mock('./filesViews.ts', () => ({ defaultView }))

describe('getInitialDirectory', () => {
	beforeEach(() => {
		defaultView.mockReturnValue('files')
	})

	it.each([
		[{}, '/'],
		[{ dir: '/' }, '/'],
		[{ dir: '/folder/sub' }, '/folder/sub'],
		[{ dir: '/folder/' }, '/folder'],
	])('returns the directory of the files view for %o', (query, expected) => {
		expect(getInitialDirectory({ params: { view: 'files' }, query })).toBe(expected)
	})

	it('uses the default view for the root route', () => {
		expect(getInitialDirectory({ params: {}, query: {} })).toBe('/')
		defaultView.mockReturnValue('personal')
		expect(getInitialDirectory({ params: {}, query: {} })).toBeUndefined()
	})

	it('ignores other views', () => {
		expect(getInitialDirectory({ params: { view: 'recent' }, query: { dir: '/folder' } })).toBeUndefined()
	})

	it('ignores searches', () => {
		expect(getInitialDirectory({ params: { view: 'files' }, query: { query: 'invoice' } })).toBeUndefined()
	})
})
