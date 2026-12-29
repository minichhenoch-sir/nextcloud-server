/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { RouteLocationNormalizedLoaded } from 'vue-router'

import { defaultView } from './filesViews.ts'

/**
 * Get the directory the files view shows first for a route
 *
 * @param route - The route the page was opened with
 * @return The path or undefined if the route shows other contents than a directory of the files view
 */
export function getInitialDirectory(route: Pick<RouteLocationNormalizedLoaded, 'params' | 'query'>): string | undefined {
	// The root route redirects to the default view
	const view = route.params.view ?? defaultView()
	if (view !== 'files' || route.query.query) {
		return undefined
	}
	return String(route.query.dir || '/').replace(/^(.+)\/$/, '$1')
}
