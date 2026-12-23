/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Nextcloud's dialogs ignore Escape while a text field has the focus, which the folder
 * picker, album, tag and merge dialogs mostly do. Leave the field and press Escape again
 * on the dialog, which then closes as usual.
 *
 * @param {KeyboardEvent} e
 */
export function onEscapeInDialog(e) {
	const field = e.target
	if (e.key !== 'Escape' || e.isComposing || !field?.matches?.('input, textarea')) {
		return
	}
	const dialog = field.closest('.modal-mask')
	// An open dropdown gets this Escape for itself
	if (!dialog || field.closest('.vs--open')) {
		return
	}
	e.preventDefault()
	e.stopPropagation()
	field.blur()
	dialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
}
