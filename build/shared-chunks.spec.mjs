/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { getEntryKind, getSharedChunkName, sharedChunks } from './shared-chunks.mjs'

describe('getEntryKind', () => {
	it.each([
		['core-main', 'main'],
		['core-login', 'guest'],
		['core-public', 'guest'],
		['core-unified-search', 'user'],
		['theming-theming', 'user'],
		['theming-settings-admin', 'settings'],
		['files-settings-personal', 'settings'],
		['settings-main', 'settings'],
		['files-main', 'files'],
		['files_sharing-init-public', 'files'],
		['files-reference-files', 'other'],
		['dashboard-main', 'dashboard'],
		['appstore-main', 'other'],
	])('sorts %s into %s', (entry, kind) => {
		expect(getEntryKind(entry)).toBe(kind)
	})
})

describe('getSharedChunkName', () => {
	it.each([
		[['files', 'main', 'settings'], 'shared-main'],
		[['user', 'guest'], 'shared-guest'],
		[['settings', 'user'], 'shared-user'],
		[['settings', 'files'], 'shared-files-settings'],
		[['files'], 'shared-files'],
	])('uses one chunk for %s', (kinds, name) => {
		expect(getSharedChunkName(new Set(kinds))).toBe(name)
	})
})

describe('sharedChunks', () => {
	const graph = {
		'main.ts': { imports: ['vue', 'own'] },
		'files.ts': { imports: ['vue', 'dav'], dynamicImports: ['lazy'] },
		'sidebar.ts': { imports: ['dav', 'files.ts'], dynamicImports: ['lazy'] },
		vue: { imports: ['cycle'] },
		cycle: { imports: ['vue'] },
		dav: { imports: [] },
		own: { imports: [] },
		lazy: { imports: ['lazy-dependency'] },
		'lazy-dependency': { imports: [] },
	}
	const entries = { 'core-main': 'main.ts', 'files-main': 'files.ts', 'files-sidebar': 'sidebar.ts' }

	function getChunk(id) {
		return sharedChunks(entries)(id, {
			getModuleInfo: (id) => ({
				importedIds: graph[id].imports,
				isEntry: Object.values(entries).includes(id),
			}),
		})
	}

	it('groups modules by the pages that load them', () => {
		expect(getChunk('vue')).toBe('shared-main')
		expect(getChunk('cycle')).toBe('shared-main')
		expect(getChunk('dav')).toBe('shared-files')
	})

	it.each(['own', 'lazy', 'lazy-dependency', 'files.ts'])('leaves %s to the bundler', (id) => {
		expect(getChunk(id)).toBeUndefined()
	})
})
