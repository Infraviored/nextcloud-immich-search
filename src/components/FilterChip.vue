<!--
  - SPDX-FileCopyrightText: 2026 Florian Schneider
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  One filter as a chip: unset its name, set its value and an x. With `toggle` a click switches
  it; otherwise it opens the slot's choices in a popover.
-->
<template>
	<div class="filter-chip" :class="{ 'filter-chip--on': value }">
		<button
			v-if="toggle"
			type="button"
			class="filter-chip__main"
			:aria-pressed="!!value"
			@click="$emit(value ? 'clear' : 'toggle')">
			{{ value || label }}
		</button>
		<NcPopover
			v-else
			:shown="open"
			popupRole="dialog"
			@update:shown="$emit('update:open', $event)">
			<template #trigger="{ attrs }">
				<button
					type="button"
					class="filter-chip__main"
					v-bind="attrs"
					:aria-label="value ? label + ': ' + value : undefined">
					<span v-if="swatch" class="filter-chip__swatch" :style="{ background: '#' + swatch }" />
					{{ value || label }}
				</button>
			</template>
			<template #default>
				<div class="filter-chip__panel" role="dialog" :aria-label="label">
					<slot />
				</div>
			</template>
		</NcPopover>
		<button
			v-if="value"
			type="button"
			class="filter-chip__clear"
			:aria-label="t('Remove filter: {name}', { name: label })"
			@click="$emit('clear')">
			<svg
				viewBox="0 0 24 24"
				width="16"
				height="16"
				aria-hidden="true"><path fill="currentColor" :d="mdiClose" /></svg>
		</button>
	</div>
</template>

<script setup>
import { mdiClose } from '@mdi/js'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import { t } from '../l10n.js'

defineProps({
	label: { type: String, required: true },
	/** What is chosen, '' when the filter is off */
	value: { type: String, default: '' },
	/** A colour (rrggbb) to show before the value */
	swatch: { type: String, default: '' },
	toggle: { type: Boolean, default: false },
	open: { type: Boolean, default: false },
})

defineEmits(['update:open', 'toggle', 'clear'])
</script>

<style scoped lang="scss">
.filter-chip {
	display: flex;
	flex: 0 0 auto;
	align-items: center;
	height: 36px;
	border: 1px solid var(--g-line);
	border-radius: 18px;
	color: var(--g-muted);

	&--on {
		border-color: var(--g-accent);
		background: var(--g-accent);
		color: var(--g-on-accent);
	}

	button {
		display: flex;
		align-items: center;
		justify-content: center;
		gap: 6px;
		height: 34px;
		min-height: 0;
		margin: 0;
		border: 0;
		border-radius: 17px;
		background: transparent;
		color: inherit;
		font-weight: 600;
		white-space: nowrap;
		cursor: pointer;
	}

	&__main {
		padding: 0 16px;
	}

	&--on &__main {
		padding-inline-end: 6px;
	}

	&__clear {
		width: 34px;
		padding: 0;
	}

	&__swatch {
		width: 14px;
		height: 14px;
		border: 1px solid var(--g-on-accent);
		border-radius: 50%;
	}

	&__panel {
		width: min(300px, calc(100vw - 32px));
		padding: 12px;
	}
}
</style>
