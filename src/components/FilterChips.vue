<!--
  - SPDX-FileCopyrightText: 2026 Florian Schneider
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- The chips for date, place, favourites and colour; see searchFilters.js -->
<template>
	<FilterChip
		v-model:open="open.date"
		:label="t('Date')"
		:value="dateLabel(filters)"
		@update:open="$event && loadYears()"
		@clear="change({ after: '', before: '' })">
		<div class="choices">
			<button
				v-for="y in yearChoices"
				:key="y.year"
				type="button"
				class="choice"
				:class="{ 'choice--on': wholeYear(filters.after, filters.before) === y.year }"
				@click="pickYear(y.year)">
				{{ y.label }}
			</button>
		</div>
		<label class="field">
			<span>{{ t('From') }}</span>
			<input type="date" :value="filters.after" @change="pickDay('after', $event.target.value)">
		</label>
		<label class="field">
			<span>{{ t('To') }}</span>
			<input type="date" :value="filters.before" @change="pickDay('before', $event.target.value)">
		</label>
	</FilterChip>

	<FilterChip
		v-model:open="open.place"
		:label="t('Place')"
		:value="placeName"
		@update:open="$event && loadPlaces()"
		@clear="change({ place: '' })">
		<input
			v-model="placeSearch"
			type="search"
			class="place-search"
			:placeholder="t('Search places')"
			:aria-label="t('Search places')">
		<div class="places">
			<button
				v-for="p in foundPlaces"
				:key="p.key"
				type="button"
				class="place"
				:class="{ 'place--on': p.key === filters.place }"
				@click="open.place = false; change({ place: p.key })">
				<span>{{ p.name }}</span>
				<span class="place__count">{{ p.count }}</span>
			</button>
			<p v-if="!foundPlaces.length" class="places__none">
				{{ t('No places found') }}
			</p>
		</div>
	</FilterChip>

	<FilterChip
		toggle
		:label="t('Favorites')"
		:value="filters.favorites ? t('Favorites') : ''"
		@toggle="change({ favorites: true })"
		@clear="change({ favorites: false })" />

	<FilterChip
		v-model:open="open.color"
		:label="t('Color')"
		:value="colorName"
		:swatch="filters.color"
		@clear="change({ color: '', colorWeight: DEFAULT_WEIGHT })">
		<div class="swatches">
			<button
				v-for="c in COLORS"
				:key="c.value"
				type="button"
				class="swatch"
				:class="{ 'swatch--on': c.value === filters.color }"
				:style="{ background: '#' + c.value }"
				:title="c.name"
				:aria-label="c.name"
				:aria-pressed="c.value === filters.color"
				@click="change({ color: c.value })" />
		</div>
		<label class="weight">
			<span>{{ t('Description') }}</span>
			<input
				type="range"
				min="0"
				max="100"
				step="5"
				:value="filters.colorWeight"
				:disabled="!filters.color"
				:aria-label="t('Weigh description or color')"
				@change="change({ colorWeight: Number($event.target.value) })">
			<span>{{ t('Color') }}</span>
		</label>
	</FilterChip>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import FilterChip from './FilterChip.vue'
import { places as getPlaces, timeline } from '../api.js'
import { t } from '../l10n.js'
import { COLORS, dateLabel, DEFAULT_WEIGHT, wholeYear } from '../searchFilters.js'

const props = defineProps({
	filters: { type: Object, required: true },
})

const emit = defineEmits(['change'])

const open = reactive({ date: false, place: false, color: false })
const change = (part) => emit('change', part)

// Date: this year, last year, then each earlier year there are pictures of
const years = ref([])
let yearsAsked = false

async function loadYears() {
	if (yearsAsked) {
		return
	}
	yearsAsked = true
	try {
		years.value = (await timeline({ page: 1 })).years ?? []
	} catch {
		yearsAsked = false // the two quick choices and the fields still work
	}
}

const yearChoices = computed(() => {
	const now = new Date().getFullYear()
	return [
		{ year: String(now), label: t('This year') },
		{ year: String(now - 1), label: t('Last year') },
		...years.value.filter((y) => y < now - 1).map((y) => ({ year: String(y), label: String(y) })),
	]
})

function pickYear(year) {
	open.date = false
	change({ after: year + '-01-01', before: year + '-12-31' })
}

function pickDay(end, value) {
	const range = { after: props.filters.after, before: props.filters.before, [end]: value }
	// Entered the other way round: meant as the same range
	if (range.after && range.before && range.after > range.before) {
		[range.after, range.before] = [range.before, range.after]
	}
	change(range)
}

// Place
const places = ref([])
const placeSearch = ref('')

async function loadPlaces() {
	try {
		places.value = await getPlaces()
	} catch {
		// an empty list; the other filters still work
	}
}

const foundPlaces = computed(() => {
	const words = placeSearch.value.trim().toLocaleLowerCase()
	return places.value.filter((p) => p.name.toLocaleLowerCase().includes(words)).slice(0, 200)
})

const placeName = computed(() => {
	const key = props.filters.place
	return key ? places.value.find((p) => p.key === key)?.name ?? t('Place') : ''
})

const colorName = computed(() => {
	const color = props.filters.color
	return color ? COLORS.find((c) => c.value === color)?.name ?? '#' + color : ''
})

/** What is chosen, in words (for the empty result) */
defineExpose({
	labels: computed(() => [
		dateLabel(props.filters),
		placeName.value,
		props.filters.favorites ? t('Favorites') : '',
		colorName.value,
	].filter(Boolean)),
})

onMounted(() => {
	// The chip of a place from the address needs its name
	if (props.filters.place) {
		loadPlaces()
	}
})
</script>

<style scoped lang="scss">
.choices {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	max-height: 180px;
	overflow-y: auto;
	margin-bottom: 8px;
}

.choice, .place {
	min-height: 36px;
	margin: 0;
	border: 1px solid var(--g-line);
	background: transparent;
	color: var(--g-text);
	cursor: pointer;

	&--on {
		border-color: var(--g-accent);
		background: var(--g-accent);
		color: var(--g-on-accent);
	}
}

.choice {
	padding: 0 14px;
	border-radius: 18px;
}

.field {
	display: flex;
	align-items: center;
	gap: 8px;

	span {
		flex: 0 0 3em;
	}

	input {
		flex: 1;
	}
}

.place-search {
	width: 100%;
}

.places {
	max-height: 280px;
	overflow-y: auto;

	&__none {
		padding: 8px;
		color: var(--g-muted);
	}
}

.place {
	display: flex;
	justify-content: space-between;
	gap: 12px;
	width: 100%;
	border-color: transparent;
	border-radius: 10px;
	padding: 6px 10px;
	text-align: start;

	&__count {
		opacity: 0.7;
	}
}

.swatches {
	display: grid;
	grid-template-columns: repeat(5, 1fr);
	gap: 10px;
	justify-items: center;
	margin-bottom: 12px;
}

.swatch {
	width: 40px;
	height: 40px;
	min-height: 0;
	margin: 0;
	padding: 0;
	border: 1px solid var(--g-line);
	border-radius: 50%;
	cursor: pointer;

	&--on, &:focus-visible {
		outline: 3px solid var(--g-accent-text);
		outline-offset: 2px;
	}
}

.weight {
	display: flex;
	align-items: center;
	gap: 8px;

	input {
		flex: 1;
		min-width: 0;
		accent-color: var(--g-accent);
	}
}
</style>
