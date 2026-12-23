/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({
	translate: (app, s, vars = {}) => s.replace(/\{(\w+)\}/g, (m, k) => vars[k] ?? m),
	translatePlural: (app, s) => s,
}))

const { COLORS, dateLabel, filtersFromQuery, filtersToQuery, hasFilters, noFilters, wholeYear } = await import('../../src/searchFilters.js')

describe('search filters in the address', () => {
	it('survive a reload', () => {
		const query = { after: '2025-01-01', before: '2025-12-31', place: '0123456789abcdef', favorites: '1', color: 'e53935', colorWeight: '0' }
		expect(filtersToQuery(filtersFromQuery(query))).toEqual(query)
	})

	it('leave out what is not set', () => {
		expect(filtersToQuery(noFilters())).toEqual({})
		expect(hasFilters(noFilters())).toBe(false)
		expect(filtersToQuery({ ...noFilters(), color: 'e53935' })).toEqual({ color: 'e53935' })
		expect(filtersToQuery({ ...noFilters(), colorWeight: 80 })).toEqual({})
	})

	it('ignore nonsense', () => {
		expect(filtersFromQuery({ after: 'soon', color: 'red', colorWeight: 'x', favorites: 'yes' })).toEqual(noFilters())
		expect(filtersFromQuery({ colorWeight: '900' }).colorWeight).toBe(100)
	})

	it('has ten colours', () => {
		expect(COLORS).toHaveLength(10)
		expect(COLORS.every((c) => /^[0-9a-f]{6}$/.test(c.value))).toBe(true)
	})
})

describe('date chip', () => {
	it('names a whole year', () => {
		expect(wholeYear('2025-01-01', '2025-12-31')).toBe('2025')
		expect(wholeYear('2025-01-01', '2026-12-31')).toBe('')
		expect(dateLabel({ after: '2025-01-01', before: '2025-12-31' }, 'en-GB')).toBe('2025')
	})

	it('names a range or an open end', () => {
		expect(dateLabel({ after: '2025-03-02', before: '2025-04-01' }, 'en-GB')).toBe('02/03/2025 – 01/04/2025')
		expect(dateLabel({ after: '2025-03-02', before: '' }, 'en-GB')).toBe('From 02/03/2025')
		expect(dateLabel({ after: '', before: '2025-03-02' }, 'en-GB')).toBe('Until 02/03/2025')
		expect(dateLabel({ after: '', before: '' })).toBe('')
	})
})
