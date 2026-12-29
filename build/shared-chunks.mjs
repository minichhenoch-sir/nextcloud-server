/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Entries by the kind of page that loads them. The first kind that matches is used.
 */
const ENTRY_KINDS = [
	// loaded on every page
	['main', /^core-(main|initial-state)$/],
	['guest', /^core-(ajax-cron|install|login|login_flow|maintenance|public|public-page-menu|public-page-user-menu|public_share_auth|recommendedapps|twofactor-request-token|unsupported-browser|unsupported-browser-redirect|update)$/],
	// loaded on every page of a logged-in user
	['user', /^(core-(appmenu|unified-search|viewer-init)|theming-theming|updatenotification-init|user_status-menu)$/],
	['dashboard', /^(dashboard-main|weather_status-weather-status)$/],
	['settings', /settings|^(encryption-encryption|files_external-(auth_rsa|init_settings)|systemtags-admin|workflowengine-workflowengine|files_versions-workflow|updatenotification-(view-changelog-page|update-notification-legacy))/],
	['files', /^(comments|federatedfilesharing|files|files_external|files_reminders|files_sharing|files_trashbin|files_versions|systemtags)-(?!reference)/],
]

/**
 * @param {string} entryName name of the entry, e.g. "files-main"
 */
export function getEntryKind(entryName) {
	return ENTRY_KINDS.find(([, pattern]) => pattern.test(entryName))?.[0] ?? 'other'
}

/**
 * Get the shared chunk for a module that is used by multiple entries.
 *
 * Everything a module imports is used by at least the same kinds of entries,
 * so it ends up in the same chunk or in one of an earlier step here.
 * Because of that the shared chunks never import each other in a circle.
 *
 * @param {Set<string>} kinds the kinds of the entries that use the module
 */
export function getSharedChunkName(kinds) {
	for (const kind of ['main', 'guest', 'user']) {
		if (kinds.has(kind)) {
			return `shared-${kind}`
		}
	}
	return `shared-${[...kinds].sort().join('-')}`
}

/**
 * Create a `manualChunks` function that combines the modules shared by multiple
 * entries into one chunk per kind of page, instead of one for every
 * combination of entries. Modules only used by one entry or only loaded on
 * demand are not affected.
 *
 * @param {Record<string, string>} entries entry names and the paths of their modules
 */
export function sharedChunks(entries) {
	/** @type {Map<string, Set<string>>|undefined} module id => names of the entries that import it statically */
	let usedBy

	return (id, { getModuleInfo }) => {
		if (!usedBy) {
			usedBy = new Map()
			for (const [name, path] of Object.entries(entries)) {
				const pending = [path]
				while (pending.length > 0) {
					const module = pending.pop()
					const names = usedBy.get(module) ?? new Set()
					if (!names.has(name)) {
						usedBy.set(module, names.add(name))
						pending.push(...getModuleInfo(module)?.importedIds ?? [])
					}
				}
			}
		}

		const names = usedBy.get(id)
		if (!names || names.size < 2 || getModuleInfo(id).isEntry) {
			return undefined
		}
		return getSharedChunkName(new Set([...names].map(getEntryKind)))
	}
}
