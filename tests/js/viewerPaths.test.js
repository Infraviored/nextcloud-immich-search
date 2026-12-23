/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { onEscapeInDialog } from '../../src/escapeModal.js'
import { mapTarget } from '../../src/mapTarget.js'

vi.mock('@nextcloud/l10n', () => ({ translate: (app, s) => s, translatePlural: (app, s) => s }))

const { detailRows, formatDuration, formatSize } = await import('../../src/details.js')

describe('details', () => {
	it('formats sizes and durations', () => {
		expect(formatSize(512)).toBe('512 B')
		expect(formatSize(1536)).toBe('1.5 KB')
		expect(formatSize(250 * 1024 * 1024)).toBe('250 MB')
		expect(formatDuration(7.4)).toBe('0:07')
		expect(formatDuration(308)).toBe('5:08')
		expect(formatDuration(3723)).toBe('1:02:03')
	})

	it('lists only what is known', () => {
		expect(detailRows(null)).toEqual([])
		const rows = detailRows({ name: 'a.jpg', size: 0, width: 40, height: 30, duration: null, camera: null, lens: null, exposure: null, place: 'Bregenz, Austria' })
		expect(rows.map((r) => r.key)).toEqual(['name', 'size', 'dimensions', 'place'])
		expect(rows[2].value).toBe('40 × 30')
	})
})

describe('map links', () => {
	it('takes only real coordinates', () => {
		expect(mapTarget({ lat: '47.5', lon: '9.6' })).toEqual([47.5, 9.6])
		expect(mapTarget({ lat: '0', lon: '0' })).toEqual([0, 0])
		expect(mapTarget({ lat: '91', lon: '9' })).toBeNull()
		expect(mapTarget({ lat: '', lon: '9' })).toBeNull()
		expect(mapTarget({ lat: 'x', lon: '9' })).toBeNull()
		expect(mapTarget({})).toBeNull()
	})
})

describe('Escape in a dialog’s text field', () => {
	const press = ({ inDialog = true, dropdown = false, key = 'Escape' } = {}) => {
		const dialog = { dispatchEvent: vi.fn() }
		const target = {
			matches: () => true,
			closest: (s) => (s === '.modal-mask' ? (inDialog ? dialog : null) : (dropdown ? {} : null)),
			blur: vi.fn(),
		}
		const e = { key, target, preventDefault: vi.fn(), stopPropagation: vi.fn() }
		vi.stubGlobal('KeyboardEvent', function(type, init) {
			return { type, ...init }
		})
		onEscapeInDialog(e)
		return dialog.dispatchEvent.mock.calls.length
	}

	it('is passed on to the dialog', () => {
		expect(press()).toBe(1)
	})

	it('stays with dropdowns, other keys and fields outside dialogs', () => {
		expect(press({ dropdown: true })).toBe(0)
		expect(press({ key: 'Enter' })).toBe(0)
		expect(press({ inDialog: false })).toBe(0)
	})
})
