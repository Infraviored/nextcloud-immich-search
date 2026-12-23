/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

export const url = (path) => generateUrl('/apps/glimpse' + path)

/**
 * One path segment: ids can come from the address bar (?similar=, /people/<id>), so they
 * must not be able to change the request path.
 *
 * @param {string|number} value
 */
export const seg = (value) => encodeURIComponent(String(value))

/**
 * Error message from our JSON errors, or a generic one.
 *
 * @param e
 */
export function errorMessage(e) {
	return e?.response?.data?.error || e?.message || String(e)
}

export const thumbnailUrl = (id, size = 'thumbnail') => url(`/api/assets/${seg(id)}/thumbnail`) + (size === 'preview' ? '?size=preview' : '')
export const faceUrl = (id, asset = '') => url(`/api/people/${seg(id)}/face`) + (asset ? '?asset=' + seg(asset) : '')
export const fileUrl = (fileId) => generateUrl('/f/' + seg(fileId))
/**
 * A folder of the user's files, in the Files app.
 *
 * @param {string} dir the folder, relative to the user's files
 */
export const filesFolderUrl = (dir) => generateUrl('/apps/files/files?dir={dir}', { dir: dir || '/' })
export const trashUrl = () => generateUrl('/apps/files/trashbin')
export const previewUrl = (fileId) => generateUrl('/core/preview?fileId={fileId}&x=256&y=256&a=1&mimeFallback=true', { fileId })

// seen: results already loaded; with a filter set (tag, only sensitive) the server stops once all are found
// filters: after, before, place, favorites, color, colorWeight (searchFilters.js), only those set
export async function search({ q = '', page = 1, person = '', type = '', literal = false, similar = '', tag = '', seen = 0, filters = {} }, signal) {
	const { data } = await axios.get(url('/api/search'), { params: { q, page, person, type, literal: literal ? 1 : 0, similar, tag, seen, ...filters }, signal })
	return data
}

/** Where the user's pictures were taken: [{key, name, count}] */
export async function places() {
	return (await axios.get(url('/api/places'))).data
}

let lastWarm = 0

/** Lets Immich load its search model before the first search; fire and forget. */
export function warmUp() {
	const now = Date.now()
	if (now - lastWarm < 60_000) {
		return
	}
	lastWarm = now
	axios.post(url('/api/warmup')).catch(() => {})
}

export async function listPeople() {
	return (await axios.get(url('/api/people'))).data
}

export async function updatePerson(id, changes) {
	return (await axios.put(url(`/api/people/${seg(id)}`), changes)).data
}

export async function mergePeople(target, ids) {
	return (await axios.post(url(`/api/people/${seg(target)}/merge`), { ids })).data
}

export async function transfer(fileIds, target, mode) {
	return (await axios.post(url('/api/files/transfer'), { fileIds, target, mode })).data
}

export async function saveSettings(settings) {
	return (await axios.put(url('/api/settings'), settings)).data
}

export async function testSettings(settings) {
	return (await axios.post(url('/api/settings/test'), settings)).data
}

export async function reindexPeople() {
	return (await axios.post(url('/api/settings/reindex'))).data
}

export async function getStatus() {
	return (await axios.get(url('/api/status'))).data
}

export async function getPrefs() {
	return (await axios.get(url('/api/prefs'))).data
}

export async function savePrefs(prefs) {
	return (await axios.put(url('/api/prefs'), { prefs })).data
}

export async function getAdminSettings() {
	return (await axios.get(url('/api/admin/settings'))).data
}

export async function saveAdminSettings(settings) {
	return (await axios.put(url('/api/admin/settings'), { settings })).data
}

export async function getLibraries() {
	return (await axios.get(url('/api/admin/libraries'))).data
}

export async function createLibrary(uid) {
	return (await axios.post(url('/api/admin/libraries'), { uid })).data
}

export async function getFolderSuggestions() {
	return (await axios.get(url('/api/admin/folder-suggestions'))).data
}

/**
 * Admins: stop indexing the folder this file is in (Immich drops its pictures on the next scan).
 *
 * @param {number} fileId
 */
export async function excludeFolder(fileId) {
	return (await axios.post(url('/api/admin/exclude-folder'), { fileId })).data
}

export async function queueMissing() {
	return (await axios.post(url('/api/admin/queue-missing'))).data
}

export async function scanLibraries() {
	return (await axios.post(url('/api/admin/scan'))).data
}

export async function pruneSmall() {
	return (await axios.post(url('/api/admin/prune'))).data
}

export async function undoMove(moves) {
	return (await axios.post(url('/api/files/undo'), { moves })).data
}

export async function favorite(fileIds, on) {
	return (await axios.post(url('/api/files/favorite'), { fileIds, on })).data
}

export async function deleteFiles(fileIds) {
	return (await axios.post(url('/api/files/delete'), { fileIds })).data
}

/**
 * @param {boolean} visible every tag the user can see (to filter by), not only those they may assign
 */
export async function getTags(visible = false) {
	return (await axios.get(url('/api/tags'), { params: visible ? { visible: 1 } : {} })).data
}

export async function tagFiles(fileIds, tagIds, newTags) {
	return (await axios.post(url('/api/files/tag'), { fileIds, tagIds, newTags })).data
}

export async function timeline({ page = 1, before = '', after = '', type = '', person = '', seen = 0 }, signal) {
	return (await axios.get(url('/api/timeline'), { params: { page, before, after, type, person, seen }, signal })).data
}

/**
 * YYYY-MM-DD in the browser's time zone (toISOString would give UTC: shortly after
 * midnight, "today" would still be yesterday east of Greenwich).
 *
 * @param {Date} date
 */
export function localDate(date = new Date()) {
	const pad = (v) => String(v).padStart(2, '0')
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

/**
 * The picture's day as Memories numbers it: days since 1970 of the local capture time.
 * Immich's localDateTime and Memories both store that time as if it were UTC.
 *
 * @param {string} date the item's date (Immich localDateTime)
 */
export const memoriesDay = (date) => Math.floor(Date.parse(date) / 86400000)

/**
 * Memories' timeline with this picture open; closing it leaves the timeline at that day.
 *
 * @param {{date: string, fileId: number}} item
 */
export const memoriesUrl = (item) => generateUrl('/apps/memories/') + `#v/${memoriesDay(item.date)}/${seg(item.fileId)}`

/**
 * Whether Memories' timeline has the picture: it shows only its own folders.
 *
 * @param {string} path the picture, relative to the user's files ("/Photos/a.jpg")
 * @param {string[]} roots Memories' timeline folders ("/Photos", "/" for all)
 */
export function inMemories(path, roots) {
	const file = '/' + String(path || '').replace(/^\/+/, '')
	return (roots || []).some((root) => {
		const dir = '/' + root.replace(/^\/+|\/+$/g, '')
		return dir === '/' || file.startsWith(dir + '/')
	})
}

/**
 * Where our timeline starts for "show in timeline": after the picture's day.
 * Immich filters by the UTC time, the day is local time; 14 hours more cover every time
 * zone, so the day is complete at the cost of a few pictures of the next one on top.
 *
 * @param {string} day YYYY-MM-DD
 * @return {string} ISO time, '' for an invalid day
 */
export function timelineStart(day) {
	const t = /^\d{4}-\d{2}-\d{2}$/.test(day || '') ? Date.parse(day + 'T00:00:00Z') : NaN
	return Number.isNaN(t) ? '' : new Date(t + (24 + 14) * 3600000).toISOString()
}

export async function memories() {
	return (await axios.get(url('/api/memories'), { params: { date: localDate() } })).data
}

export async function duplicates() {
	return (await axios.get(url('/api/duplicates'))).data
}

export async function dismissDuplicate(id) {
	return (await axios.delete(url('/api/duplicates/' + seg(id)))).data
}

export async function folder(path) {
	return (await axios.get(url('/api/folder'), { params: { path } })).data
}

export async function itemsFor(fileIds) {
	return (await axios.get(url('/api/items'), { params: { ids: fileIds.join(',') } })).data
}

export async function mapMarkers() {
	return (await axios.get(url('/api/map'))).data
}

// Leaflet fills in {z}/{x}/{y}; generateUrl would drop them as unknown parameters.
export const tileUrl = () => url('/api/tiles') + '/{z}/{x}/{y}'

export async function getFaces(assetId) {
	return (await axios.get(url(`/api/assets/${seg(assetId)}/faces`))).data
}

export async function reassignFace(faceId, assetId, { personId = '', newName = '' }) {
	return (await axios.put(url(`/api/faces/${seg(faceId)}`), { assetId, personId, newName })).data
}

/**
 * "Not this person" for many pictures: their faces of `id` go elsewhere.
 *
 * @param {string} id the person the faces are taken from
 * @param {string[]} assetIds
 * @param {{personId?: string, newName?: string, unnamed?: boolean, notAFace?: boolean}} target
 * @return {Promise<{moved: string[], faces: number, failed: string[], personId: ?string}>}
 */
export async function moveFaces(id, assetIds, { personId = '', newName = '', unnamed = false, notAFace = false }) {
	return (await axios.post(url(`/api/people/${seg(id)}/move-faces`), { assetIds, personId, newName, unnamed, notAFace })).data
}

export async function deleteFace(faceId, assetId) {
	return (await axios.delete(url(`/api/faces/${seg(faceId)}`), { params: { assetId } })).data
}

export async function assetForFile(fileId) {
	return (await axios.get(url(`/api/files/${seg(fileId)}/asset`))).data
}

/**
 * Details of one file: favorite, size, camera data, place …
 *
 * @param {number} fileId
 */
export async function fileInfo(fileId) {
	return (await axios.get(url(`/api/files/${seg(fileId)}/info`))).data
}

export async function personSamples(id) {
	return (await axios.get(url(`/api/people/${seg(id)}/samples`))).data
}

const shares = (id = '') => generateOcsUrl('apps/files_sharing/api/v1/shares') + (id ? '/' + seg(id) : '')

/**
 * Nextcloud's own message for a failed sharing request, if it sent one.
 *
 * @param {object} e the request's error
 */
const shareError = (e) => new Error(e?.response?.data?.ocs?.meta?.message || errorMessage(e), { cause: e })

/**
 * The public link a file already has.
 *
 * @param {string} path the file, relative to the user's files
 * @return {Promise<?{id: string, url: string}>} null if it has none
 */
export async function findPublicLink(path) {
	try {
		const { data } = await axios.get(shares(), { params: { path, reshares: false, format: 'json' } })
		const link = (data.ocs.data ?? []).find((s) => Number(s.share_type) === 3 && s.url)
		return link ? { id: String(link.id), url: link.url } : null
	} catch (e) {
		throw shareError(e)
	}
}

/**
 * @param {string} path the file, relative to the user's files
 * @return {Promise<{id: string, url: string}>} the new link
 */
export async function createPublicLink(path) {
	try {
		const link = (await axios.post(shares(), { path, shareType: 3 }, { params: { format: 'json' } })).data.ocs.data
		return { id: String(link.id), url: link.url }
	} catch (e) {
		throw shareError(e)
	}
}

export async function deleteShare(id) {
	try {
		await axios.delete(shares(id), { params: { format: 'json' } })
	} catch (e) {
		throw shareError(e)
	}
}

export async function getSensitive() {
	return (await axios.get(url('/api/sensitive'))).data
}

/**
 * @param {Object<number, boolean|null>} marks fileId => true (sensitive), false (not), null (back to what the terms say)
 */
export async function markSensitive(marks) {
	return (await axios.post(url('/api/sensitive/marks'), { marks })).data
}

/**
 * "Sensitive up to here": the term counts down to this picture.
 *
 * @param {string} q the search text
 * @param {string} assetId the picture's Immich id (for a video found through a still, the still's)
 */
export async function setSensitiveTerm(q, assetId) {
	return (await axios.post(url('/api/sensitive/terms'), { q, assetId })).data
}

export async function removeSensitiveTerm(q) {
	return (await axios.post(url('/api/sensitive/terms/remove'), { q })).data
}

/**
 * One page of training the sensitive filter.
 *
 * @param {{side: 'hidden'|'visible', q?: string, page?: number}} params page: where the previous answer said the next starts
 * @param {AbortSignal} [signal]
 */
export async function reviewSensitive({ side, q = '', page = 0 }, signal) {
	return (await axios.get(url('/api/sensitive/review'), { params: { side, q, page }, signal })).data
}

export async function rebuildSensitive() {
	return (await axios.post(url('/api/sensitive/rebuild'))).data
}

export async function inviteSensitiveMember(uid, role = 'editor') {
	return (await axios.post(url('/api/sensitive/filter/members'), { uid, role })).data
}

export async function updateSensitiveMemberRole(memberUid, role) {
	return (await axios.put(url(`/api/sensitive/filter/members/${seg(memberUid)}`), { role })).data
}

export async function removeSensitiveMember(memberUid) {
	return (await axios.delete(url(`/api/sensitive/filter/members/${seg(memberUid)}`))).data
}

export async function leaveSensitiveFilter() {
	return (await axios.post(url('/api/sensitive/filter/leave'))).data
}

export async function switchSensitiveFilter(id) {
	return (await axios.post(url('/api/sensitive/filter/switch'), { filterId: id, id })).data
}

export async function acceptSensitiveInvitation(id) {
	return (await axios.post(url('/api/sensitive/invitations/accept'), { id })).data
}

export async function declineSensitiveInvitation(id) {
	return (await axios.post(url('/api/sensitive/invitations/decline'), { id })).data
}

export async function checkSensitive() {
	return (await axios.get(url('/api/admin/sensitive-check'))).data
}

export async function getHiddenFolders() {
	return (await axios.get(url('/api/hidden-folders'))).data
}

export async function hideFolder(fileId) {
	return (await axios.post(url('/api/hidden-folders'), { fileId })).data
}

export async function setHiddenFolders(folders) {
	return (await axios.put(url('/api/hidden-folders'), { folders })).data
}
