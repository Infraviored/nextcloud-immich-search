<!--
  - SPDX-FileCopyrightText: 2026 Florian Schneider
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Search with filters and results. With a fixed `person` (PersonView) it lists that
  person's pictures, newest first, optionally narrowed by text. "More like this" mode
  ranks by a picture instead of text.
-->
<template>
	<div class="search">
		<!-- The search itself is the pill in the app's bar; a person's page has its own field -->
		<LensSearch
			v-if="person"
			v-model="q"
			class="search__person-field"
			:placeholder="t('Search in these pictures')"
			@submit="submit"
			@blur="submitIfChanged"
			@clear="run(true)" />
		<h2 v-else-if="q.trim() && !similar" class="search__query g-display" :class="{ 'search__query--long': q.trim().length > 28 }">
			{{ q.trim() }}
		</h2>
		<div ref="filterRow" class="search__filters">
			<slot name="filters" />
			<NcSelect
				v-if="!person"
				v-model="personOption"
				class="search__person"
				:options="peopleOptions"
				:ariaLabelCombobox="t('Person')"
				:placeholder="t('All people')"
				label="name"
				:clearable="true"
				@update:modelValue="pickPerson" />
			<NcSelect
				v-if="tagOptions.length"
				v-model="tagOption"
				class="search__tag"
				:options="tagOptions"
				:ariaLabelCombobox="t('Filter by tag')"
				:placeholder="t('All tags')"
				label="name"
				:clearable="true"
				@update:modelValue="run(true)" />
			<div class="search__types" role="group" :aria-label="t('Type')">
				<button
					v-for="opt in typeOptions"
					:key="opt.value"
					type="button"
					class="chip"
					:class="{ 'chip--on': type === opt.value }"
					:aria-pressed="type === opt.value"
					@click="type = opt.value; run(true)">
					{{ opt.label }}
				</button>
			</div>
			<FilterChips ref="chips" :filters="filters" @change="setFilters" />
		</div>
		<!-- Nothing asked yet: the people to start from, as in the app -->
		<section v-if="idle && faces.length" class="search__people">
			<h3 class="g-heading">
				{{ t('People') }}
			</h3>
			<div class="faces">
				<a
					v-for="p in faces"
					:key="p.id"
					class="faces__person"
					:href="href('/people/' + p.id)"
					@click.prevent="navigate('/people/' + p.id)">
					<img :src="faceUrl(p.id)" alt="" loading="lazy">
					<span>{{ p.name }}</span>
				</a>
			</div>
		</section>

		<div v-if="similar" class="search__similar">
			<img :src="thumbnailUrl(similar.id)" alt="">
			<span>{{ t('Pictures similar to {name}', { name: similar.name }) }}</span>
			<NcButton variant="tertiary" @click="similar = null; run(true)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClose" />
				</template>
				{{ t('Back to the search') }}
			</NcButton>
		</div>

		<!-- A person without words to search for: their timeline, with years to jump to -->
		<TimelineView
			v-if="personTimeline"
			:key="'pt' + type"
			:person="listedPerson"
			:type="type"
			@similar="showSimilar" />
		<template v-else>
			<MediaBrowser
				:groups="[{ key: 'all', items }]"
				:person="listedPerson"
				:term="sensitiveTerm"
				@removed="drop"
				@refresh="run(true)"
				@similar="showSimilar">
				<template #status>
					<p class="search__status" aria-live="polite">
						<template v-if="resolved">
							{{ resolved.rest
								? t('Pictures of {name} matching “{text}”', { name: resolved.name, text: resolved.rest })
								: t('Pictures of {name}', { name: resolved.name }) }}
							·
							<NcButton variant="tertiary-no-background" size="small" @click="run(true, true)">
								{{ t('Search the words instead') }}
							</NcButton>
							<br>
						</template>
						{{ status }}
					</p>
				</template>
			</MediaBrowser>

			<NcEmptyContent v-if="emptyState" :name="emptyState.name" :description="emptyState.description">
				<template #icon>
					<NcIconSvgWrapper :path="emptyState.icon" />
				</template>
				<template v-if="error || (!idle && activeFilters.length)" #action>
					<NcButton v-if="error" variant="primary" @click="retry">
						{{ t('Try again') }}
					</NcButton>
					<NcButton v-if="activeFilters.length" @click="removeFilters">
						{{ t('Remove filters') }}
					</NcButton>
				</template>
			</NcEmptyContent>

			<div ref="sentinel" class="search__more">
				<NcLoadingIcon v-if="loading" :size="32" />
			</div>
		</template>
	</div>
</template>

<script setup>
import { mdiAlertCircleOutline, mdiClose, mdiImageOffOutline, mdiImageSearchOutline } from '@mdi/js'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import FilterChips from '../components/FilterChips.vue'
import LensSearch from '../components/LensSearch.vue'
import MediaBrowser from '../components/MediaBrowser.vue'
import TimelineView from './TimelineView.vue'
import { errorMessage, faceUrl, getTags, search, thumbnailUrl } from '../api.js'
import { useInfiniteScroll } from '../composables/useInfiniteScroll.js'
import { n, t } from '../l10n.js'
import { peopleState } from '../people.js'
import { userPrefs } from '../prefs.js'
import { href, navigate, replaceQuery, route } from '../router.js'
import { filtersFromQuery, filtersToQuery, hasFilters, noFilters } from '../searchFilters.js'

const props = defineProps({
	/** Fixed person (PersonView); hides the person filter. */
	person: { type: String, default: '' },
	/** Named people for the filter: [{id, name}] */
	people: { type: Array, default: () => [] },
})

const typeOptions = [
	{ value: '', label: t('All') },
	{ value: 'IMAGE', label: t('Photos') },
	{ value: 'VIDEO', label: t('Videos') },
]

const q = ref(route.query.q || '')
const type = ref(route.query.type ?? (userPrefs.show_videos ? '' : 'IMAGE'))
const personId = ref(props.person || route.query.person || '')
/** Collaborative tag to narrow to; alone it lists all its pictures. */
const tagId = ref(route.query.tag || '')
const tagOptions = ref([])
/** Date, place, favourites, colour */
const filters = ref(filtersFromQuery(route.query))
const chips = ref(null)
const filterRow = ref(null)
const items = ref([])
const nextPage = ref(null)
const loading = ref(false)
const error = ref('')
const searched = ref(false)
/** Person recognized in the text by the server ("Tara beach"), and whether to skip that. */
const resolved = ref(null)
const literal = ref(false)
/** "More like this" mode: {id, name} of the picture, or null */
const similar = ref(route.query.similar ? { id: route.query.similar, name: route.query.name || '' } : null)
let controller = null
/** Text of the last search, so leaving the field only searches when it changed. */
let lastQ = similar.value ? null : q.value.trim()
const sentinel = ref(null)
const more = useInfiniteScroll(sentinel, () => nextPage.value && !error.value && run(false))

const peopleOptions = computed(() => props.people.filter((p) => p.name))

/** Nothing to search for yet */
/** The words of the search shown now (the field may hold a newer, not yet searched text) */
const runQ = ref(q.value.trim())
/** A person's page without words: their timeline instead of a date-ordered list */
const personTimeline = computed(() => !!props.person && runQ.value === '' && !similar.value && !tagId.value && !hasFilters(filters.value))

const idle = computed(() => !q.value.trim() && !personId.value && !similar.value && !tagId.value && !hasFilters(filters.value))
/** Named people, the most pictured first */
const faces = computed(() => peopleOptions.value.filter((p) => !p.hidden).toSorted((a, b) => (b.count ?? 0) - (a.count ?? 0)).slice(0, 24))
/** The person filter shows the picked person, or the one recognized in the text ("Tara coffee"). */
const personOption = computed({
	get: () => {
		const id = personId.value || resolved.value?.id
		return id ? peopleOptions.value.find((p) => p.id === id) ?? (resolved.value ? { id, name: resolved.value.name } : null) : null
	},
	set: (p) => {
		personId.value = p?.id ?? ''
	},
})

/**
 * A person picked in the filter. If the text named one, the name leaves the text: picking
 * someone else or "All people" keeps only the other words.
 *
 * @param {object|null} p the person, or null when cleared
 */
function pickPerson(p) {
	const named = resolved.value
	if (named && p?.id === named.id) {
		personId.value = '' // the recognized person, chosen again: stays recognized
		return
	}
	if (named) {
		q.value = named.rest
	}
	run(true)
}

const tagOption = computed({
	get: () => tagOptions.value.find((o) => String(o.id) === String(tagId.value)) ?? null,
	set: (o) => {
		tagId.value = o?.id ?? ''
	},
})

/** The person whose pictures are listed (fixed, picked or recognized in the text), {id, name} */
const listedPerson = computed(() => {
	const id = similar.value ? '' : (personId.value || resolved.value?.id || '')
	if (!id) {
		return null
	}
	const p = peopleState.people.find((x) => x.id === id)
	return { id, name: p?.name || resolved.value?.name || '' }
})

/** Is there a text or a picture to rank by? */
const ranked = computed(() => !!similar.value || !!(resolved.value ? resolved.value.rest : runQ.value).trim())

/** The words the results are ranked by (without a recognized person): "Sensitive up to here" saves them */
const sensitiveTerm = computed(() => similar.value || filters.value.color ? '' : (resolved.value ? resolved.value.rest : runQ.value).trim())

const status = computed(() => {
	if (!searched.value || !items.value.length) {
		return ''
	}
	const count = items.value.length + (nextPage.value ? '+' : '')
	// "1+" is more than one
	const many = nextPage.value ? 2 : items.value.length
	if (ranked.value) {
		return n('{count} result, best first', '{count} results, best first', many, { count })
	}
	return filters.value.color
		? n('{count} result, by color', '{count} results, by color', many, { count })
		: n('{count} result, newest first', '{count} results, newest first', many, { count })
})

/** Everything that narrows the search, in words */
const activeFilters = computed(() => [
	type.value ? typeOptions.find((o) => o.value === type.value)?.label : '',
	props.person ? '' : (personId.value ? listedPerson.value?.name : ''),
	tagId.value ? tagOption.value?.name : '',
	...(chips.value?.labels ?? []),
].filter(Boolean))

const emptyState = computed(() => {
	if (loading.value) {
		return null
	}
	if (error.value) {
		return { name: t('Search failed'), description: error.value, icon: mdiAlertCircleOutline }
	}
	if (idle.value) {
		return faces.value.length ? null : { name: t('Search photos by content'), description: t('Describe what should be in the picture, or pick a person or a tag.'), icon: mdiImageSearchOutline }
	}
	// With more pages to look through, nothing is decided yet
	if (searched.value && !items.value.length && !nextPage.value) {
		const description = activeFilters.value.length ? t('With these filters: {filters}', { filters: activeFilters.value.join(', ') }) : ''
		return { name: t('Nothing found'), description, icon: mdiImageOffOutline }
	}
	return null
})

/** The query of the address for what is shown */
function stateQuery() {
	const narrow = { type: type.value, tag: tagId.value, ...filtersToQuery(filters.value) }
	if (similar.value) {
		return { similar: similar.value.id, name: similar.value.name, ...narrow }
	}
	if (!props.person) {
		return { q: q.value.trim(), person: personId.value, ...narrow }
	}
	return { q: q.value.trim(), ...narrow, at: q.value.trim() || hasFilters(filters.value) ? undefined : (route.query.at || undefined) }
}

function setFilters(part) {
	filters.value = { ...filters.value, ...part }
	// On a phone the row scrolls and what is set stands first
	filterRow.value?.scrollTo?.({ left: 0 })
	run(true)
}

function removeFilters() {
	type.value = ''
	tagId.value = ''
	if (!props.person) {
		personId.value = ''
	}
	filters.value = noFilters()
	run(true)
}

function retry() {
	error.value = ''
	run(!items.value.length)
}

/** Back and forward between two searches: the view stays, so take over the address. */
function onHistory() {
	if (route.name !== (props.person ? 'person' : 'search') || (props.person && route.id !== props.person)) {
		return
	}
	const set = (query) => JSON.stringify(Object.entries(query).filter(([, v]) => v).sort())
	if (set(route.query) === set(stateQuery())) {
		return
	}
	q.value = route.query.q || ''
	type.value = route.query.type ?? (userPrefs.show_videos ? '' : 'IMAGE')
	personId.value = props.person || route.query.person || ''
	tagId.value = route.query.tag || ''
	similar.value = route.query.similar ? { id: route.query.similar, name: route.query.name || '' } : null
	filters.value = filtersFromQuery(route.query)
	run(true)
}

/**
 * @param {boolean} reset start a new search
 * @param {boolean} asText do not turn a person's name in the text into a person filter
 */
async function run(reset, asText = false) {
	if (reset) {
		literal.value = asText
		resolved.value = null
		// The aborted request skips its cleanup (it is no longer the current one), so the
		// spinner is reset here; otherwise it would stay if this search ends right below.
		controller?.abort()
		controller = null
		loading.value = false
		items.value = []
		nextPage.value = 1
		searched.value = false
		error.value = ''
		lastQ = similar.value ? null : q.value.trim()
		runQ.value = q.value.trim()
		replaceQuery(stateQuery())
	} else if (controller || !nextPage.value) {
		return
	}
	if (idle.value) {
		return
	}
	if (personTimeline.value) {
		return // TimelineView lists them
	}

	const ctrl = controller = new AbortController()
	loading.value = true
	try {
		const res = await search(similar.value
			? { similar: similar.value.id, page: nextPage.value, type: type.value, tag: tagId.value, seen: items.value.length, filters: filtersToQuery(filters.value) }
			: { q: q.value.trim(), page: nextPage.value, person: personId.value, type: type.value, literal: literal.value, tag: tagId.value, seen: items.value.length, filters: filtersToQuery(filters.value) }, ctrl.signal)
		if (ctrl !== controller) {
			return
		}
		resolved.value = res.person ?? null
		// A video can turn up again on a later page, found by another of its stills
		const shown = new Set(items.value.map((i) => i.fileId))
		items.value.push(...res.items.filter((i) => !shown.has(i.fileId)))
		nextPage.value = res.nextPage
		searched.value = true
	} catch (e) {
		if (e?.name !== 'CanceledError' && ctrl === controller) {
			error.value = errorMessage(e)
		}
	} finally {
		if (ctrl === controller) {
			controller = null
			loading.value = false
			more.check()
		}
	}
}

/** Enter: always search for the text (also leaves "more like this"). */
function submit() {
	similar.value = null
	run(true)
}

/** Leaving the field searches only if the text changed since the last search. */
function submitIfChanged() {
	if (q.value.trim() !== lastQ) {
		submit()
	}
}

function drop(fileIds) {
	const gone = new Set(fileIds)
	items.value = items.value.filter((i) => !gone.has(i.fileId))
}

/**
 * "More like this" for one picture.
 *
 * @param item
 */
function showSimilar(item) {
	if (!item?.id) {
		return
	}
	similar.value = { id: item.id, name: item.name }
	window.scrollTo({ top: 0 })
	run(true)
}

watch(() => props.person, (p) => {
	personId.value = p
	run(true)
})

onMounted(async () => {
	// After the router's own listener, which has read the address by then
	window.addEventListener('popstate', onHistory)
	run(true)
	try {
		tagOptions.value = await getTags(true)
	} catch {
		// no tag filter then; the search itself works without it
	}
})
onBeforeUnmount(() => {
	window.removeEventListener('popstate', onHistory)
	controller?.abort()
})
</script>

<style scoped lang="scss">
.search {
	&__person-field {
		max-width: 560px;
		margin-bottom: 12px;
	}

	&__query {
		margin: 8px 0 14px;
		font-size: clamp(40px, 6vw, 64px);
		overflow-wrap: anywhere;

		// A whole sentence stays a heading, not a wall
		&--long {
			max-width: 24ch;
			font-size: clamp(30px, 3.6vw, 44px);
			line-height: 1;
		}
	}

	&__filters {
		display: flex;
		flex-wrap: wrap;
		gap: 8px 10px;
		align-items: center;
		margin-bottom: 10px;

		:deep(.v-select) {
			margin-block: 0;
		}
	}

	&__person, &__tag {
		min-width: 200px;
	}

	&__types {
		display: flex;
		flex: 0 0 auto;
		gap: 6px;
	}

	&__people {
		margin-top: 20px;

		h3 {
			margin: 0 0 14px;
			font-size: 24px;
		}
	}

	&__status {
		min-height: 1.4em;
		margin: 4px 0 8px;
		color: var(--g-muted);
	}

	&__similar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 8px 12px;
		margin-bottom: 8px;

		img {
			width: 48px;
			height: 48px;
			border-radius: 10px;
			object-fit: cover;
		}
	}

	&__more {
		display: flex;
		justify-content: center;
		min-height: 48px;
		padding: 16px 0;
	}
}

.chip {
	height: 36px;
	min-height: 0;
	margin: 0;
	padding: 0 16px;
	border: 1px solid var(--g-line);
	border-radius: 18px;
	background: transparent;
	color: var(--g-muted);
	font-weight: 600;
	cursor: pointer;

	&:hover, &:focus-visible {
		color: var(--g-text);
	}

	&--on {
		border-color: var(--g-accent);
		background: var(--g-accent);
		color: var(--g-on-accent);

		&:hover, &:focus-visible {
			color: var(--g-on-accent);
		}
	}
}

.faces {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
	gap: 18px 10px;

	&__person {
		display: flex;
		flex-direction: column;
		align-items: center;
		gap: 8px;
		padding: 4px;
		border-radius: 16px;
		color: var(--g-text);
		font-weight: 600;
		text-decoration: none;

		img {
			width: 86%;
			aspect-ratio: 1;
			border-radius: 50%;
			object-fit: cover;
			background: var(--g-raised);
			transition: transform 0.15s ease;
		}

		span {
			max-width: 100%;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}

		&:hover img, &:focus-visible img {
			transform: scale(1.04);
		}
	}
}

@media (max-width: 600px) {
	.search {
		&__filters {
			flex-wrap: nowrap;
			overflow-x: auto;
			padding-block: 3px;

			:deep(.v-select) {
				flex: 0 0 auto;
			}

			// A set filter must not hide beyond the edge
			:deep(.filter-chip--on) {
				order: -1;
			}
		}

		&__query, &__filters, &__people, &__status, &__similar, &__person-field {
			margin-inline: 16px;
		}
	}

	.faces {
		grid-template-columns: repeat(auto-fill, minmax(84px, 1fr));
	}
}
</style>
