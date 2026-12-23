<!--
  - SPDX-FileCopyrightText: 2026 Florian Schneider
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- A public link is made only on request; a file that has one shows it, to copy or delete. -->
<template>
	<NcDialog :name="t('Public link')" :buttons="buttons" @closing="$emit('close')">
		<NcLoadingIcon v-if="loading" :size="32" />
		<template v-else>
			<p>
				{{ item.mime?.startsWith('video/')
					? t('A public link lets anyone with the link open the video.')
					: t('A public link lets anyone with the link open the picture.') }}
			</p>
			<input
				v-if="link"
				class="share-dialog__link"
				type="text"
				readonly
				:value="link.url"
				:aria-label="t('Public link')"
				@focus="$event.target.select()">
		</template>
	</NcDialog>
</template>

<script setup>
import { showError, showSuccess } from '@nextcloud/dialogs'
import { computed, onMounted, ref } from 'vue'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { createPublicLink, deleteShare, findPublicLink } from '../api.js'
import { t } from '../l10n.js'

const props = defineProps({
	/** The picture: {path, name, mime} */
	item: { type: Object, required: true },
})
const emit = defineEmits(['close'])

const link = ref(null)
const loading = ref(true)
const busy = ref(false)

/**
 * A button that keeps the dialog open (its callback returns false).
 *
 * @param {() => void} fn what the button does
 */
function stay(fn) {
	return () => {
		fn()
		return false
	}
}

const buttons = computed(() => {
	if (loading.value) {
		return [{ label: t('Cancel'), callback: () => emit('close') }]
	}
	if (link.value) {
		return [
			{ label: t('Close'), callback: () => emit('close') },
			{ label: t('Delete link'), variant: 'error', disabled: busy.value, callback: stay(remove) },
			{ label: t('Copy'), variant: 'primary', callback: stay(() => copy(link.value.url)) },
		]
	}
	return [
		{ label: t('Cancel'), callback: () => emit('close') },
		{ label: t('Create link'), variant: 'primary', disabled: busy.value, callback: stay(create) },
	]
})

function failed(e) {
	showError(t('Could not share: {error}', { error: e?.message ?? String(e) }))
}

async function copy(url) {
	try {
		await navigator.clipboard.writeText(url)
		showSuccess(t('Link copied'))
	} catch {
		// no clipboard, or writing denied: prompt instead
		window.prompt(url, url)
	}
}

/** The new link goes to the device's share sheet where there is one, else to the clipboard. */
async function create() {
	busy.value = true
	try {
		link.value = await createPublicLink(props.item.path)
		if (navigator.share) {
			try {
				await navigator.share({ title: props.item.name, url: link.value.url })
				return
			} catch (e) {
				if (e?.name === 'AbortError') {
					return
				}
				// no share sheet after all: copy instead
			}
		}
		await copy(link.value.url)
	} catch (e) {
		failed(e)
	} finally {
		busy.value = false
	}
}

async function remove() {
	busy.value = true
	try {
		await deleteShare(link.value.id)
		showSuccess(t('Link deleted'))
		// There may be a second one
		link.value = await findPublicLink(props.item.path)
	} catch (e) {
		failed(e)
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		link.value = await findPublicLink(props.item.path)
		loading.value = false
	} catch (e) {
		// Unknown whether there is a link: do not offer to make another
		failed(e)
		emit('close')
	}
})
</script>

<style scoped lang="scss">
.share-dialog__link {
	box-sizing: border-box;
	width: 100%;
	margin-bottom: 8px;
}
</style>
