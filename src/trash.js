/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { showMessage, ToastType } from '@nextcloud/dialogs'
import { trashUrl } from './api.js'
import { n, t } from './l10n.js'

/**
 * The outcome of a delete as a toast, with the way into the trash bin.
 *
 * @param {{done: number, failed?: Array}} res
 */
export function showTrashed(res) {
	const failed = res.failed?.length ?? 0
	const toast = document.createElement('span')
	let text = n('{count} file moved to the trash bin', '{count} files moved to the trash bin', res.done, { count: res.done })
	if (failed) {
		text += ' · ' + n('{count} not allowed', '{count} not allowed', failed, { count: failed })
	}
	toast.textContent = text + ' · '
	if (res.done > 0) {
		const link = document.createElement('a')
		link.href = trashUrl()
		link.target = '_blank'
		link.rel = 'noopener'
		link.textContent = t('Open trash bin')
		link.style.textDecoration = 'underline'
		toast.appendChild(link)
	}
	showMessage(toast, { type: failed ? ToastType.WARNING : ToastType.SUCCESS, timeout: 10000 })
}
