/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defaultGetContents, prefetchContents } from './Files.ts'

const getDirectoryContents = vi.hoisted(() => vi.fn())
const getDefaultPropfind = vi.hoisted(() => vi.fn())
vi.mock('./WebdavClient.ts', () => ({ client: { getDirectoryContents } }))
vi.mock('./WebDavSearch.ts', () => ({ searchNodes: vi.fn() }))
vi.mock('../store/files.ts', () => ({ useFilesStore: vi.fn() }))
vi.mock('../store/search.ts', () => ({ useSearchStore: vi.fn() }))
vi.mock('@nextcloud/files/dav', () => ({
	getDefaultPropfind,
	getRootPath: () => '/files/user',
	resultToNode: (stat: { filename: string }) => ({ path: stat.filename }),
}))

describe('Files service: prefetched contents', () => {
	beforeEach(() => {
		vi.useFakeTimers()
		getDefaultPropfind.mockReturnValue('<propfind/>')
		getDirectoryContents.mockReset()
		getDirectoryContents.mockImplementation(async (path: string) => ({
			data: [{ filename: path }, { filename: `${path}/a.md` }],
		}))
	})

	afterEach(async () => {
		// drop left over prefetched contents
		await defaultGetContents('/cleanup')
		vi.useRealTimers()
	})

	it('uses the prefetched response once', async () => {
		prefetchContents('/folder')
		const { folder, contents } = await defaultGetContents('/folder')
		expect(folder).toEqual({ path: '/files/user/folder' })
		expect(contents).toEqual([{ path: '/files/user/folder/a.md' }])
		expect(getDirectoryContents).toHaveBeenCalledTimes(1)

		await defaultGetContents('/folder')
		expect(getDirectoryContents).toHaveBeenCalledTimes(2)
	})

	it('requests again and cancels the prefetched request for another path', async () => {
		prefetchContents('/folder')
		const { folder } = await defaultGetContents('/other')
		expect(folder).toEqual({ path: '/files/user/other' })
		expect(getDirectoryContents.mock.calls[0]![1].signal.aborted).toBe(true)
	})

	it('requests again if properties were registered in the meantime', async () => {
		prefetchContents('/folder')
		getDefaultPropfind.mockReturnValue('<propfind><tags/></propfind>')
		await defaultGetContents('/folder')
		expect(getDirectoryContents).toHaveBeenCalledTimes(2)
		expect(getDirectoryContents.mock.lastCall![1].data).toBe('<propfind><tags/></propfind>')
	})

	it('requests again if the prefetched contents are outdated', async () => {
		prefetchContents('/folder')
		vi.advanceTimersByTime(10_001)
		await defaultGetContents('/folder')
		expect(getDirectoryContents).toHaveBeenCalledTimes(2)
	})

	it('forwards errors of the prefetched request', async () => {
		getDirectoryContents.mockRejectedValueOnce(new Error('not found'))
		prefetchContents('/folder')
		await expect(defaultGetContents('/folder')).rejects.toThrow('not found')
	})

	it('cancels the prefetched request with the signal of the consumer', async () => {
		prefetchContents('/folder')
		const controller = new AbortController()
		await defaultGetContents('/folder', { signal: controller.signal })
		controller.abort()
		expect(getDirectoryContents.mock.calls[0]![1].signal.aborted).toBe(true)
	})
})
