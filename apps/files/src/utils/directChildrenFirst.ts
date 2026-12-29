/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { INode } from '@nextcloud/files'

import { dirname } from 'path'

/**
 * Move the direct children of a folder before all other nodes and keep the order otherwise
 *
 * @param nodes - The sorted nodes
 * @param folderSource - The source of the folder
 */
export function directChildrenFirst(nodes: INode[], folderSource: string): INode[] {
	const parent = folderSource.replace(/\/+$/, '')
	const children: INode[] = []
	const others: INode[] = []
	for (const node of nodes) {
		(dirname(node.source) === parent ? children : others).push(node)
	}
	return [...children, ...others]
}
