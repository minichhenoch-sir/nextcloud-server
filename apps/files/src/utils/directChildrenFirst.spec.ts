/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import { describe, expect, it } from 'vitest'
import { directChildrenFirst } from './directChildrenFirst.ts'

const root = 'http://localhost/remote.php/dav/files/user'
const nodes = (...paths: string[]) => paths.map((path) => ({ source: `${root}${path}` })) as INode[]

describe('directChildrenFirst', () => {
	it('moves direct children before nodes of sub folders and keeps the order', () => {
		const input = nodes('/a/z.md', '/b.md', '/a/b/c.md', '/a.md')
		expect(directChildrenFirst(input, root)).toEqual(nodes('/b.md', '/a.md', '/a/z.md', '/a/b/c.md'))
	})

	it('supports a trailing slash of the folder', () => {
		const input = nodes('/a/z.md', '/b.md')
		expect(directChildrenFirst(input, `${root}/`)).toEqual(nodes('/b.md', '/a/z.md'))
	})
})
