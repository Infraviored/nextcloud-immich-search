/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from './l10n.js'

/** @param {number} bytes */
export function formatSize(bytes) {
	const units = ['B', 'KB', 'MB', 'GB', 'TB']
	let value = bytes
	let unit = 0
	while (value >= 1024 && unit < units.length - 1) {
		value /= 1024
		unit++
	}
	return `${unit && value < 100 ? value.toFixed(1) : Math.round(value)} ${units[unit]}`
}

/**
 * "0:07", "5:08", "1:02:03"
 *
 * @param {number} seconds
 */
export function formatDuration(seconds) {
	const total = Math.round(seconds)
	const h = Math.floor(total / 3600)
	const m = Math.floor(total / 60) % 60
	const two = (v) => String(v).padStart(2, '0')
	return h ? `${h}:${two(m)}:${two(total % 60)}` : `${m}:${two(total % 60)}`
}

/**
 * The lines of the info sheet's details block; only what is known.
 *
 * @param {?object} info the answer of /api/files/{fileId}/info
 * @return {Array<{key: string, label: string, value: string}>}
 */
export function detailRows(info) {
	if (!info) {
		return []
	}
	return [
		['name', t('File name'), info.name],
		['size', t('Size'), typeof info.size === 'number' && formatSize(info.size)],
		['dimensions', t('Dimensions'), info.width && info.height && `${info.width} × ${info.height}`],
		['duration', t('Duration'), info.duration && formatDuration(info.duration)],
		['camera', t('Camera'), [info.camera, info.lens].filter(Boolean).join(' · ')],
		['exposure', t('Exposure'), info.exposure],
		['place', t('Place'), info.place],
	].filter(([, , value]) => value).map(([key, label, value]) => ({ key, label, value }))
}
