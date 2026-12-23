/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The spot a link to the map asks for.
 *
 * @param {{lat?: string, lon?: string}} query
 * @return {?[number, number]} [lat, lon], null without valid coordinates
 */
export function mapTarget(query) {
	const number = (v, max) => (String(v ?? '').trim() !== '' && Math.abs(Number(v)) <= max ? Number(v) : null)
	const lat = number(query?.lat, 90)
	const lon = number(query?.lon, 180)
	return lat === null || lon === null ? null : [lat, lon]
}
