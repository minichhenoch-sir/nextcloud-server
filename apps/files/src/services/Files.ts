/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { ContentsWithRoot, File, Folder } from '@nextcloud/files'
import type { FileStat, ResponseDataDetailed } from 'webdav'

import { getDefaultPropfind, getRootPath, resultToNode } from '@nextcloud/files/dav'
import { join } from 'path'
import { useFilesStore } from '../store/files.ts'
import { pinia } from '../store/index.ts'
import { useSearchStore } from '../store/search.ts'
import { logger } from '../utils/logger.ts'
import { client } from './WebdavClient.ts'
import { searchNodes } from './WebDavSearch.ts'

/**
 * Get contents implementation for the files view.
 * This also allows to fetch local search results when the user is currently filtering.
 *
 * @param path - The path to query
 * @param options - Options
 * @param options.signal - Abort signal to cancel the request
 */
export async function getContents(path = '/', options?: { signal: AbortSignal }): Promise<ContentsWithRoot> {
	const searchStore = useSearchStore(pinia)

	if (searchStore.query.length < 3) {
		return await defaultGetContents(path, options)
	}

	return await getLocalSearch(path, searchStore.query, options?.signal)
}

/** Maximum age of prefetched contents, older ones are considered outdated */
const PREFETCH_MAX_AGE = 10_000

interface PrefetchedContents {
	path: string
	payload: string
	createdAt: number
	controller: AbortController
	response: Promise<ResponseDataDetailed<FileStat[]>>
}

let prefetched: PrefetchedContents | undefined

/**
 * Request the contents of a directory before the files list is ready to show them.
 * The next call of `defaultGetContents` uses the response if it asks for the same contents.
 *
 * @param path - The path to get the contents
 */
export function prefetchContents(path: string): void {
	prefetched?.controller.abort()

	const controller = new AbortController()
	const payload = getDefaultPropfind()
	const rootedPath = join(getRootPath(), path)
	const response = requestContents(rootedPath, payload, controller.signal)
	// Errors are handled by the consumer, there might be none
	response.catch(() => {})

	prefetched = { path: rootedPath, payload, createdAt: Date.now(), controller, response }
}

/**
 * Take the prefetched response, it can be used only once.
 *
 * @param path - The path to get the contents, including the DAV root
 * @param payload - The PROPFIND body, apps might have registered more properties since prefetching
 * @param signal - Abort signal to cancel the request
 * @return The response or undefined if there is none for the same request
 */
function takePrefetched(path: string, payload: string, signal?: AbortSignal): PrefetchedContents['response'] | undefined {
	const entry = prefetched
	prefetched = undefined
	if (!entry) {
		return undefined
	}

	if (signal?.aborted
		|| entry.path !== path
		|| entry.payload !== payload
		|| Date.now() - entry.createdAt > PREFETCH_MAX_AGE) {
		entry.controller.abort()
		return undefined
	}

	signal?.addEventListener('abort', () => entry.controller.abort(), { once: true })
	return entry.response
}

/**
 * Send the PROPFIND request for a directory.
 *
 * @param path - The path to query, including the DAV root
 * @param payload - The PROPFIND body
 * @param signal - Abort signal to cancel the request
 */
function requestContents(path: string, payload: string, signal?: AbortSignal) {
	return client.getDirectoryContents(path, {
		details: true,
		data: payload,
		includeSelf: true,
		signal,
	}) as Promise<ResponseDataDetailed<FileStat[]>>
}

/**
 * Generic `getContents` implementation for the users files.
 *
 * @param path - The path to get the contents
 * @param options - Options
 * @param options.signal - Abort signal to cancel the request
 */
export async function defaultGetContents(path: string, options?: { signal: AbortSignal }): Promise<ContentsWithRoot> {
	path = join(getRootPath(), path)
	const propfindPayload = getDefaultPropfind()

	const contentsResponse = await (takePrefetched(path, propfindPayload, options?.signal)
		?? requestContents(path, propfindPayload, options?.signal))

	const root = contentsResponse.data[0]!
	const contents = contentsResponse.data.slice(1)
	if (root?.filename !== path && `${root?.filename}/` !== path) {
		logger.debug(`Exepected "${path}" but got filename "${root.filename}" instead.`)
		throw new Error('Root node does not match requested path')
	}

	return {
		folder: resultToNode(root) as Folder,
		contents: contents.map((result) => {
			try {
				return resultToNode(result)
			} catch (error) {
				logger.error(`Invalid node detected '${result.basename}'`, { error })
				return null
			}
		}).filter(Boolean) as File[],
	}
}

/**
 * Get the local search results for the current folder.
 *
 * @param path - The path
 * @param query - The current search query
 * @param signal - The aboort signal
 */
async function getLocalSearch(path: string, query: string, signal?: AbortSignal): Promise<ContentsWithRoot> {
	const filesStore = useFilesStore(pinia)
	let folder = filesStore.getDirectoryByPath('files', path)
	if (!folder) {
		const rootPath = join(getRootPath(), path)
		const stat = await client.stat(rootPath, { details: true }) as ResponseDataDetailed<FileStat>
		folder = resultToNode(stat.data) as Folder
	}
	const contents = await searchNodes(query, { dir: path, signal })
	return {
		folder,
		contents,
	}
}
