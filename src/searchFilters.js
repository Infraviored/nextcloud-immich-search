/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The search filters beyond words, type, person and tag, as they live in the address:
// ?after=&before=&place=&favorites=1&color=rrggbb&colorWeight=0..100

import { t } from './l10n.js'

export const DEFAULT_WEIGHT = 50

/** The ten swatches (the Android app has the same) */
export const COLORS = [
	{ value: 'e53935', name: t('Red') },
	{ value: 'fb8c00', name: t('Orange') },
	{ value: 'fdd835', name: t('Yellow') },
	{ value: '43a047', name: t('Green') },
	{ value: '00acc1', name: t('Turquoise') },
	{ value: '1e88e5', name: t('Blue') },
	{ value: '8e24aa', name: t('Purple') },
	{ value: 'f06292', name: t('Pink') },
	{ value: '795548', name: t('Brown') },
	{ value: 'ffffff', name: t('White') },
]

export const noFilters = () => ({ after: '', before: '', place: '', favorites: false, color: '', colorWeight: DEFAULT_WEIGHT })

const isDay = (v) => /^\d{4}-\d{2}-\d{2}$/.test(v || '') && !Number.isNaN(Date.parse(v))

/**
 * @param {Object<string, string>} query the address's query; invalid values are ignored
 */
export function filtersFromQuery(query) {
	const weight = /^\d{1,3}$/.test(query.colorWeight ?? '') ? Math.min(100, Number(query.colorWeight)) : DEFAULT_WEIGHT
	return {
		after: isDay(query.after) ? query.after : '',
		before: isDay(query.before) ? query.before : '',
		place: query.place || '',
		favorites: query.favorites === '1',
		color: /^[0-9a-f]{6}$/i.test(query.color || '') ? query.color.toLowerCase() : '',
		colorWeight: weight,
	}
}

/**
 * Only what is set; the same for the address and for the API
 *
 * @param f
 */
export function filtersToQuery(f) {
	return Object.fromEntries(Object.entries({
		after: f.after,
		before: f.before,
		place: f.place,
		favorites: f.favorites ? '1' : '',
		color: f.color,
		colorWeight: f.color && f.colorWeight !== DEFAULT_WEIGHT ? String(f.colorWeight) : '',
	}).filter(([, v]) => v !== ''))
}

export const hasFilters = (f) => Object.keys(filtersToQuery(f)).length > 0

/**
 * The year, if the range is exactly one; else ''
 *
 * @param after
 * @param before
 */
export function wholeYear(after, before) {
	const year = after.slice(0, 4)
	return year && after === year + '-01-01' && before === year + '-12-31' ? year : ''
}

/**
 * What the date chip says, '' without a date.
 *
 * @param {{after: string, before: string}} f
 * @param {string} [locale] for the dates
 */
export function dateLabel({ after, before }, locale) {
	const year = wholeYear(after, before)
	if (year) {
		return year
	}
	const day = (v) => new Date(v + 'T00:00:00Z').toLocaleDateString(locale, { timeZone: 'UTC' })
	if (after && before) {
		return after === before ? day(after) : day(after) + ' – ' + day(before)
	}
	if (after) {
		return t('From {date}', { date: day(after) })
	}
	return before ? t('Until {date}', { date: day(before) }) : ''
}
