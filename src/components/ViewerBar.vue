<!--
  - SPDX-FileCopyrightText: 2026 Florian Schneider
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Over the Nextcloud viewer: the actions of the Android app's viewer for the picture shown,
  with the same icons. Share, favorite, similar, info and delete along the bottom; the info
  sheet has when, who and where, and the rest (download, move, copy, album, tag).
-->
<template>
	<Teleport to="body">
		<template v-if="item">
			<div
				v-show="!dialog && !info"
				class="viewer-bar"
				role="toolbar"
				:aria-label="t('Picture actions')">
				<!-- Where the picture lives, always in sight; a click opens the folder in Glimpse -->
				<button type="button" class="viewer-bar__folder" @click="go('/folders', { path: folder })">
					<svg viewBox="0 0 24 24" aria-hidden="true"><path :d="folderIcon" /></svg>
					<span>{{ folder }}</span>
				</button>
				<div class="viewer-bar__row">
					<button
						v-for="a in barActions"
						:key="a.key"
						type="button"
						class="viewer-bar__action"
						:class="{ 'viewer-bar__action--on': a.pressed }"
						:disabled="a.disabled"
						:aria-pressed="a.pressed ?? undefined"
						@click="a.run">
						<svg viewBox="0 0 24 24" aria-hidden="true"><path :d="a.icon" /></svg>
						<span>{{ a.label }}</span>
					</button>
				</div>
			</div>

			<div v-if="info" class="viewer-sheet__scrim" @click="info = false" />
			<section
				v-if="info"
				ref="sheet"
				class="viewer-sheet"
				role="dialog"
				aria-modal="true"
				:aria-label="t('Info')"
				tabindex="-1">
				<div class="viewer-sheet__handle" />
				<template v-if="taken">
					<h2 class="viewer-sheet__date">
						{{ taken.date }}
					</h2>
					<p class="viewer-sheet__time">
						{{ taken.time }}
					</p>
				</template>

				<template v-if="people.length">
					<h3 class="viewer-sheet__heading">
						{{ t('In this photo') }}
					</h3>
					<ul class="viewer-sheet__people">
						<li v-for="p in people" :key="p.id">
							<button type="button" @click="go('/people/' + p.id)">
								<img :src="faceUrl(p.id)" alt="">
								<span>{{ p.name || t('Unnamed') }}</span>
							</button>
						</li>
					</ul>
				</template>

				<div class="viewer-sheet__rows">
					<button type="button" class="viewer-sheet__row" @click="go('/folders', { path: folder })">
						<span class="viewer-sheet__icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="folderIcon" /></svg></span>
						<span class="viewer-sheet__text">
							<span class="viewer-sheet__title">{{ item.name }}</span>
							<span class="viewer-sheet__subtitle">{{ folder }}</span>
						</span>
					</button>
					<a
						class="viewer-sheet__row"
						:href="fileUrl(item.fileId)"
						target="_blank"
						rel="noopener">
						<span class="viewer-sheet__icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="mdiOpenInNew" /></svg></span>
						<span class="viewer-sheet__text">
							<span class="viewer-sheet__title">{{ t('Open in Nextcloud') }}</span>
						</span>
					</a>
					<button
						v-for="r in sheetRows"
						:key="r.key"
						type="button"
						class="viewer-sheet__row"
						@click="r.run">
						<span class="viewer-sheet__icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="r.icon" /></svg></span>
						<span class="viewer-sheet__text">
							<span class="viewer-sheet__title">{{ r.label }}</span>
						</span>
					</button>
				</div>

				<template v-if="details.length">
					<h3 class="viewer-sheet__heading viewer-sheet__heading--details">
						{{ t('Details') }}
					</h3>
					<dl class="viewer-sheet__details">
						<template v-for="d in details" :key="d.key">
							<dt>{{ d.label }}</dt>
							<dd>{{ d.value }}</dd>
						</template>
					</dl>
				</template>
			</section>

			<ShareDialog
				v-if="dialog === 'share'"
				:item="item"
				@close="dialog = null" />
			<TagDialog
				v-if="dialog === 'tag'"
				:count="1"
				@close="dialog = null"
				@apply="doTag" />
			<AlbumDialog
				v-if="dialog === 'album'"
				:count="1"
				@close="dialog = null"
				@apply="doAlbum" />
			<NcDialog
				v-if="dialog === 'ignore'"
				:name="t('Ignore “{folder}”?', { folder })"
				:message="t('Glimpse and Immich stop indexing this folder and everything in it, for everyone. Its pictures disappear after the next library scan. You can take it back under Settings → What gets indexed.')"
				:buttons="ignoreButtons"
				@closing="dialog = null" />
			<NcDialog
				v-if="dialog === 'delete'"
				:name="n('Delete {count} file?', 'Delete {count} files?', 1, { count: 1 })"
				:message="t('They go to the Nextcloud trash bin and can be restored from there.')"
				:buttons="deleteButtons"
				@closing="dialog = null" />
		</template>
	</Teleport>
</template>

<script setup>
import { mdiCalendarMonthOutline, mdiFolderEyeOutline, mdiFolderOffOutline, mdiHeart, mdiMapMarkerOutline, mdiOpenInNew } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import AlbumDialog from './AlbumDialog.vue'
import ShareDialog from './ShareDialog.vue'
import TagDialog from './TagDialog.vue'
import { errorMessage, excludeFolder, faceUrl, fileInfo, fileUrl, getFaces } from '../api.js'
import { usePictureActions } from '../composables/usePictureActions.js'
import { useTransfer } from '../composables/useTransfer.js'
import { detailRows } from '../details.js'
import { hideFolder } from '../hiddenFolders.js'
import { n, t } from '../l10n.js'
import { albumIcon, copyIcon, deleteIcon, downloadIcon, favoriteIcon, folderIcon, infoIcon, moveIcon, sensitiveIcon, shareIcon, similarIcon, tagIcon } from '../materialIcons.js'
import { navigate } from '../router.js'
import { markItems, sensitiveOn } from '../sensitive.js'
import { closeViewer, downloadUrl, viewerState } from '../viewer.js'

const page = loadState('glimpse', 'page', { photosEnabled: false, isAdmin: false })
const { setFavorite, tag, album, remove } = usePictureActions()
let lastRefresh = null
const { run: runTransfer } = useTransfer(() => lastRefresh?.())

const item = computed(() => viewerState.current)
const info = ref(false)
const dialog = ref(null)
const sheet = ref(null)
const people = ref([])

const folder = computed(() => item.value?.path ? item.value.path.slice(0, item.value.path.lastIndexOf('/')) || '/' : '/')

/** What /info says about the picture shown; null while loading, or if it does not answer. */
const meta = ref(null)
watch(() => item.value?.fileId, async (fileId) => {
	meta.value = null
	if (!fileId) {
		return
	}
	try {
		const res = await fileInfo(fileId)
		if (item.value?.fileId === fileId) {
			meta.value = res
		}
	} catch {
		// the sheet shows what the list knows
	}
}, { immediate: true })

const details = computed(() => detailRows(meta.value))
/** When it was taken; without Immich's answer only an Immich item's date is that. */
const takenDate = computed(() => meta.value?.date ?? (item.value?.id ? item.value.date : null))

// Immich's local time comes as if it were UTC: read it back as such, not shifted
const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'long', timeZone: 'UTC' })
const timeFormat = new Intl.DateTimeFormat(undefined, { timeStyle: 'short', timeZone: 'UTC' })
const taken = computed(() => {
	const date = takenDate.value ?? item.value?.date
	const d = date ? new Date(date) : null
	return d && !isNaN(d) ? { date: dateFormat.format(d), time: timeFormat.format(d) } : null
})

const barActions = computed(() => [
	{ key: 'share', icon: shareIcon, label: t('Share'), run: () => { dialog.value = 'share' } },
	{
		key: 'favorite',
		icon: meta.value?.favorite ? mdiHeart : favoriteIcon,
		label: t('Favorite'),
		pressed: meta.value ? meta.value.favorite : undefined,
		run: toggleFavorite,
	},
	{ key: 'similar', icon: similarIcon, label: t('Similar'), run: similar, disabled: !item.value.id },
	{ key: 'info', icon: infoIcon, label: t('Info'), run: () => { info.value = true } },
	// Only with sensitive content turned on: a toggle, lit while the picture counts as sensitive
	sensitiveOn.value && {
		key: 'sensitive',
		icon: sensitiveIcon,
		label: t('Sensitive'),
		pressed: !!item.value.sensitive,
		run: () => markItems([item.value], !item.value.sensitive),
	},
	{ key: 'delete', icon: deleteIcon, label: t('Delete'), run: () => { dialog.value = 'delete' } },
].filter(Boolean))

const sheetRows = computed(() => [
	takenDate.value && { key: 'timeline', icon: mdiCalendarMonthOutline, label: t('Show this day in the timeline'), run: () => go('/timeline', { date: takenDate.value.slice(0, 10) }) },
	typeof meta.value?.lat === 'number' && typeof meta.value?.lon === 'number' && { key: 'map', icon: mdiMapMarkerOutline, label: t('Show on the map'), run: () => go('/map', { lat: meta.value.lat, lon: meta.value.lon }) },
	item.value.id && { key: 'similar', icon: similarIcon, label: t('Show similar photos'), run: similar },
	{ key: 'download', icon: downloadIcon, label: t('Download'), run: download },
	{ key: 'move', icon: moveIcon, label: t('Move to folder …'), run: () => transfer('move') },
	{ key: 'copy', icon: copyIcon, label: t('Copy to folder …'), run: () => transfer('copy') },
	page.photosEnabled && { key: 'album', icon: albumIcon, label: t('Add to album …'), run: () => openDialog('album') },
	{ key: 'tag', icon: tagIcon, label: t('Tag …'), run: () => openDialog('tag') },
	{ key: 'show-only-folder', icon: mdiFolderEyeOutline, label: t('Show only this folder'), run: () => go('/folders', { path: folder.value }) },
	folder.value !== '/' && { key: 'hide-folder', icon: mdiFolderOffOutline, label: t('Hide this folder'), run: onHideFolder },
	page.isAdmin && folder.value !== '/' && { key: 'ignore', icon: mdiFolderOffOutline, label: t('Ignore this folder …'), run: () => openDialog('ignore') },
].filter(Boolean))

async function onHideFolder() {
	const fileId = item.value?.fileId
	closeViewer()
	if (fileId) {
		try {
			await hideFolder(fileId)
		} catch {
			// handled in hideFolder
		}
	}
}

/** Who is in the picture, loaded when the info sheet opens. */
let loads = 0
watch([info, () => item.value?.id], async ([open, id]) => {
	const mine = ++loads
	people.value = []
	if (!open || !id) {
		return
	}
	try {
		const faces = (await getFaces(id)).faces ?? []
		const seen = new Map()
		for (const f of faces) {
			if (f.personId && f.known && !seen.has(f.personId)) {
				seen.set(f.personId, { id: f.personId, name: f.personName })
			}
		}
		if (mine === loads) {
			people.value = [...seen.values()]
		}
	} catch {
		// no faces: the sheet shows the rest
	}
})

watch(() => item.value?.fileId, () => {
	info.value = false
	dialog.value = null
})

watch(info, async (open) => {
	if (open) {
		await nextTick()
		sheet.value?.focus()
	}
})

/**
 * The viewer pages on the arrows and closes on Escape wherever focus is. While the sheet or
 * one of our dialogs is open, those keys belong to it: Escape closes just that, the arrows do
 * not page behind it. In a text field they stay with the field (the viewer ignores fields).
 * Caught on window before anyone else, so stopping a key here stops it everywhere.
 *
 * @param {KeyboardEvent} e
 */
function onKey(e) {
	if (!['ArrowLeft', 'ArrowRight', 'Escape'].includes(e.key) || !(info.value || dialog.value)) {
		return
	}
	if (e.key !== 'Escape' && e.target?.closest?.('input, textarea, [contenteditable="true"]')) {
		return
	}
	if (e.key === 'Escape') {
		info.value = false
		dialog.value = null
	}
	e.stopImmediatePropagation()
	e.preventDefault()
}
window.addEventListener('keydown', onKey, true)
onBeforeUnmount(() => window.removeEventListener('keydown', onKey, true))

function openDialog(name) {
	info.value = false
	dialog.value = name
}

/**
 * Leave the viewer for one of Glimpse's own views.
 *
 * @param path
 * @param query
 */
function go(path, query = {}) {
	closeViewer()
	navigate(path, query)
}

function similar() {
	go('/', { similar: item.value.id, name: item.value.name })
}

/**
 * The picture left the view it was opened from: tell that view, and close.
 *
 * @param {number} fileId
 * @param {(fileIds: number[]) => void} [onRemoved]
 */
function gone(fileId, onRemoved = viewerState.onRemoved) {
	onRemoved?.([fileId])
	closeViewer()
}

async function toggleFavorite() {
	const current = meta.value
	const on = !current?.favorite
	const res = await setFavorite([item.value.fileId], on)
	if (current && res?.done > 0) {
		current.favorite = on
	}
}

function download() {
	info.value = false
	const a = document.createElement('a')
	a.href = downloadUrl(item.value)
	a.download = item.value.name
	document.body.appendChild(a)
	a.click()
	a.remove()
}

async function transfer(mode) {
	info.value = false
	const fileId = item.value?.fileId
	const onRemoved = viewerState.onRemoved
	lastRefresh = viewerState.onRefresh
	const res = await runTransfer([fileId], mode)
	if (res && mode === 'move' && !res.failedIds.includes(fileId)) {
		gone(fileId, onRemoved)
	}
}

function doTag(tagIds, newTags) {
	dialog.value = null
	tag([item.value.fileId], tagIds, newTags)
}

function doAlbum(name, isNew, recipients = []) {
	dialog.value = null
	album([item.value], name, isNew, recipients)
}

async function doDelete() {
	dialog.value = null
	const fileId = item.value?.fileId
	const onRemoved = viewerState.onRemoved
	const res = await remove([fileId])
	if (res && res.done > 0) {
		gone(fileId, onRemoved)
	}
}

const deleteButtons = computed(() => [
	{ label: t('Cancel'), callback: () => { dialog.value = null } },
	{ label: t('Delete'), variant: 'error', callback: doDelete },
])

/** Admins: the folder leaves the index; the pictures go once Immich has scanned again. */
async function doIgnore() {
	dialog.value = null
	try {
		const res = await excludeFolder(item.value.fileId)
		showSuccess(t('“{folder}” is ignored from now on', { folder: res?.folder || folder.value }))
	} catch (e) {
		showError(errorMessage(e))
	}
}

const ignoreButtons = [
	{ label: t('Cancel'), callback: () => { dialog.value = null } },
	{ label: t('Ignore folder'), variant: 'error', callback: doIgnore },
]
</script>

<style lang="scss">
// Teleported to <body>, so not scoped: everything is prefixed.

// Buttons are nested one class deeper than needed: Nextcloud styles every
// button:not(.button-vue), which outranks a single class.

// Room for the bar: the picture, and a video's controls, end above it (50px: viewer header)
body.glimpse-viewer-bar .viewer .modal-container {
	max-height: calc(100% - 50px - 68px);
}

// Phones: the viewer's backdrop is not quite opaque, and Glimpse's dock would show through the bar
body.glimpse-viewer-bar .dock {
	visibility: hidden;
}

// A dialog over the viewer (folder picker, tags, delete …) covers the bar too
body:has(.modal-mask:not(.viewer)) .viewer-bar {
	display: none;
}

.viewer-bar {
	position: fixed;
	z-index: 10002;
	inset: auto 0 0 0;
	padding: 20px 8px max(8px, env(safe-area-inset-bottom));
	background: linear-gradient(transparent, rgba(0, 0, 0, 0.7) 24px);
	pointer-events: none;

	// The folder, quiet, above the actions
	& &__folder {
		display: flex;
		align-items: center;
		gap: 6px;
		max-width: min(560px, 100%);
		min-height: 0;
		margin: 0 auto 6px;
		padding: 2px 10px;
		border: 0;
		border-radius: 12px;
		background: none;
		color: rgba(255, 255, 255, 0.78);
		font-family: inherit;
		font-size: 12px;
		pointer-events: auto;
		cursor: pointer;

		svg {
			flex: 0 0 auto;
			width: 16px;
			height: 16px;
			fill: currentColor;
		}

		span {
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		&:hover, &:focus-visible {
			background: rgba(255, 255, 255, 0.12);
			color: #fff;
		}
	}

	&__row {
		display: flex;
		justify-content: space-evenly;
		max-width: 560px;
		margin: 0 auto;
	}

	& &__action {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 4px;
		min-width: 64px;
		min-height: 0;
		margin: 0;
		padding: 6px 10px;
		border: 0;
		border-radius: 16px;
		background: none;
		color: #fff;
		font-family: inherit;
		font-size: 12px;
		font-weight: 500;
		line-height: 16px;
		letter-spacing: 0.5px;
		cursor: pointer;
		pointer-events: auto;

		svg {
			width: 24px;
			height: 24px;
			fill: currentColor;
		}

		span {
			color: rgba(255, 255, 255, 0.85);
		}

		&:hover:not(:disabled), &:focus-visible {
			background: rgba(255, 255, 255, 0.12);
		}

		&:focus-visible {
			outline: 2px solid #fff;
			outline-offset: -2px;
		}

		&:disabled {
			opacity: 0.4;
			cursor: default;
		}

		// Marked as sensitive: the icon in the app's accent
		&--on svg {
			fill: var(--g-accent, #ffb27a);
		}
	}
}

.viewer-sheet__scrim {
	position: fixed;
	z-index: 10003;
	inset: 0;
	background: rgba(0, 0, 0, 0.32);
}

.viewer-sheet {
	position: fixed;
	z-index: 10004;
	inset-block-end: 0;
	inset-inline-start: 50%;
	box-sizing: border-box;
	width: min(100%, 560px);
	max-height: 85vh;
	overflow-y: auto;
	padding: 0 20px max(24px, env(safe-area-inset-bottom));
	border-radius: 28px 28px 0 0;
	background: var(--g-raised);
	color: var(--g-text);
	transform: translateX(-50%);
	animation: viewer-sheet-in 220ms cubic-bezier(0.2, 0, 0, 1);
	outline: none;

	&__handle {
		width: 32px;
		height: 4px;
		margin: 16px auto 18px;
		border-radius: 2px;
		background: var(--g-muted);
		opacity: 0.4;
	}

	&__date {
		margin: 0;
		color: var(--g-text);
		font-size: 24px;
		font-weight: 400;
		line-height: 32px;
	}

	&__time {
		margin: 0 0 16px;
		color: var(--g-muted);
		font-size: 14px;
	}

	&__heading {
		margin: 0 0 10px;
		color: var(--g-text);
		font-size: 16px;
		font-weight: 500;
	}

	& &__people {
		display: flex;
		gap: 12px;
		margin: 0 0 16px;
		padding: 0;
		overflow-x: auto;
		list-style: none;

		button {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 4px;
			width: 68px;
			min-height: 0;
			margin: 0;
			padding: 0;
			border: 0;
			border-radius: 12px;
			background: none;
			color: var(--g-text);
			cursor: pointer;
		}

		img {
			width: 56px;
			height: 56px;
			border-radius: 50%;
			background: var(--g-line);
			object-fit: cover;
		}

		span {
			max-width: 100%;
			overflow: hidden;
			font-size: 12px;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
	}

	&__heading--details {
		margin-top: 16px;
	}

	&__details {
		display: grid;
		grid-template-columns: max-content minmax(0, 1fr);
		gap: 6px 16px;
		margin: 0;
		font-size: 14px;

		dt {
			color: var(--g-muted);
		}

		dd {
			margin: 0;
			overflow-wrap: anywhere;
			user-select: text;
		}
	}

	& &__row {
		display: flex;
		align-items: center;
		gap: 14px;
		width: 100%;
		min-height: 0;
		margin: 0;
		padding: 12px 4px;
		border: 0;
		border-radius: 14px;
		background: none;
		color: var(--g-text);
		font-weight: normal;
		text-align: start;
		text-decoration: none;
		cursor: pointer;

		&:hover, &:focus-visible {
			background: color-mix(in srgb, var(--g-line) 55%, transparent);
		}
	}

	&__icon {
		display: flex;
		flex: none;
		align-items: center;
		justify-content: center;
		width: 40px;
		height: 40px;
		border-radius: 12px;
		background: var(--g-line);

		svg {
			width: 22px;
			height: 22px;
			fill: var(--g-accent-text);
		}
	}

	&__text {
		display: flex;
		flex-direction: column;
		min-width: 0;
	}

	&__title, &__subtitle {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	&__title {
		font-size: 16px;
		font-weight: 500;
		line-height: 24px;
	}

	&__subtitle {
		color: var(--g-muted);
		font-size: 12px;
		font-weight: normal;
	}
}

@keyframes viewer-sheet-in {
	from { transform: translate(-50%, 100%); }
}

// Narrow phones: the actions share the width, so Delete stays on screen
@media (max-width: 440px) {
	.viewer-bar .viewer-bar__action {
		flex: 1 1 0;
		min-width: 0;
		padding-inline: 0;
		font-size: 11px;
		letter-spacing: 0;

		span {
			max-width: 100%;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
	}
}

@media (prefers-reduced-motion: reduce) {
	.viewer-sheet { animation: none; }
}
</style>
