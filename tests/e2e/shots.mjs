/**
 * SPDX-FileCopyrightText: 2026 Florian Schneider
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/*
 * Photographs every screen and state of the web UI on a live Nextcloud, desktop and phone,
 * for a usability review from the pictures alone. Pictures are NOT blurred, hence only the
 * demo account (ALLOW_USER=1 overrides). Nothing is changed: dialogs are opened and
 * cancelled, and writing requests are aborted in the browser.
 *
 *   NC_URL=… NC_USER=glimpse-demo NC_PASS=… OUT=<dir> [ONLY=<substring>] [DEVICE=desktop|phone]
 *   [PHONE_WIDTH=360] [PARALLEL=1] [STEP_TIMEOUT=15000 on a busy machine]
 *   [SHARES=1: really makes and deletes one public link] npm run shots
 */
import { mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { chromium } from 'playwright'

const { NC_URL, NC_USER, NC_PASS, OUT, ONLY = '', DEVICE = '', PHONE_WIDTH = '390', SHARES, ALLOW_USER } = process.env
if (!NC_URL || !NC_USER || !NC_PASS || !OUT) {
	console.error('Set NC_URL, NC_USER, NC_PASS and OUT.')
	process.exit(2)
}
if (NC_USER !== 'glimpse-demo' && ALLOW_USER !== '1') {
	console.error('The pictures are not blurred: only glimpse-demo (ALLOW_USER=1 to override).')
	process.exit(2)
}

const origin = NC_URL.replace(/\/$/, '')
const app = origin + '/apps/glimpse'
const out = resolve(OUT)
const authHeader = 'Basic ' + Buffer.from(`${NC_USER}:${NC_PASS}`).toString('base64')
const SIZES = { desktop: { width: 1400, height: 900 }, phone: { width: Number(PHONE_WIDTH), height: 844 } }
const PARALLEL = Number(process.env.PARALLEL ?? 4)

/** Methods that only read. Every other request is aborted … */
const READ_METHODS = new Set(['GET', 'HEAD', 'OPTIONS', 'PROPFIND', 'REPORT', 'SEARCH'])
/** … except these, which change no data: pre_auth is Nextcloud's push login. */
const READ_ONLY_POSTS = [/\/apps\/notify_push\/pre_auth$/]

// ---------------------------------------------------------------- data of the account

/** One read-only API call with the account; a 401 stops everything (throttling). */
async function api(path) {
	const res = await fetch(app + '/api/' + path, { headers: { Authorization: authHeader, 'OCS-APIRequest': 'true' }, signal: AbortSignal.timeout(40000) })
	if (res.status === 401) {
		console.error('401: wrong user or password, stopping.')
		process.exit(1)
	}
	return res.ok ? res.json() : null
}

const prefs = await api('prefs')
const [people, latest, videos] = await Promise.all([api('people'), api('timeline'), api('search?q=video&type=VIDEO')])
const persons = (people?.people ?? []).filter((p) => p.name).toSorted((a, b) => b.count - a.count)
/** Pictures to build made-up states from */
const items = (latest?.items ?? []).filter((i) => i.type === 'IMAGE')
const video = videos?.items?.[0] ?? null
/** A search whose first page is well filled: a vague one can start with empty pages */
async function findQuery() {
	for (const q of ['astronaut', 'mountain', 'beach', 'city']) {
		if ((await api('search?q=' + q))?.items?.length >= 10) {
			return q
		}
	}
	return 'photo'
}
const query = await findQuery()
/** A folder that holds pictures, looked for breadth first. */
async function findFolder() {
	const queue = ['/']
	for (let n = 0; queue.length && n < 12; n++) {
		const path = queue.shift()
		const res = await api('folder?path=' + encodeURIComponent(path))
		if (res?.items?.length > 1 || (path !== '/' && res?.items?.length)) {
			return path
		}
		queue.push(...(res?.folders ?? []).map((f) => f.path))
	}
	return null
}
const pictureFolder = await findFolder()

const warnings = []
if (prefs?.sensitive_enabled && prefs.sensitive_mode !== 'all') {
	warnings.push(`The account shows sensitive pictures as "${prefs.sensitive_mode}": most lists are (nearly) empty or filtered. Set Settings → Sensitive pictures to show all and run again.`)
}
warnings.forEach((w) => console.warn('WARNING: ' + w))

// ---------------------------------------------------------------- the pictures

const records = []
const missing = []
const started = Date.now()
/** Things noticed while operating the page. */
const notes = new Set()

/** The first line of a Playwright error, and what was in the way of a click. */
function reason(e) {
	return [e.message.split('\n')[0], e.message.split('\n').find((l) => l.includes('intercepts pointer events'))?.trim()]
		.filter(Boolean).join(' ').slice(0, 260)
}

const slug = (s) => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')

/** Wait until the page has stopped loading; returns a note if it did not. */
async function settle(page, pause = 350) {
	await page.waitForTimeout(pause)
	try {
		await page.waitForFunction(() => {
			const seen = (el) => {
				const r = el.getBoundingClientRect()
				return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < window.innerHeight && r.right > 0 && r.left < window.innerWidth
			}
			// With a dialog open, what still loads behind it does not matter
			const top = [...document.querySelectorAll('.modal-mask')].filter(seen).at(-1) ?? document
			return [...top.querySelectorAll('img')].filter(seen).every((i) => i.complete)
				&& [...top.querySelectorAll('video')].filter(seen).every((v) => v.readyState >= 2)
				&& ![...top.querySelectorAll('.loading-icon, .icon-loading, .vs__spinner')].some((el) => seen(el) && window.getComputedStyle(el).opacity !== '0')
		}, null, { timeout: 8000, polling: 200 })
	} catch {
		return 'still loading after 8 s'
	}
	await page.waitForTimeout(150)
	return ''
}

class Shooter {
	constructor(page, device, area, num, lang) {
		Object.assign(this, { page, device, area, num, lang, problems: [], trail: [] })
		page.setDefaultTimeout(Number(process.env.STEP_TIMEOUT ?? 6000))
		page.on('dialog', (d) => d.dismiss())
		page.on('pageerror', (e) => this.problems.push('script error: ' + e.message.split('\n')[0]))
		page.on('console', (m) => {
			if (m.type() === 'error' && !m.text().startsWith('Failed to load resource')) {
				this.problems.push('console: ' + m.text().split('\n')[0].slice(0, 200))
			}
		})
		page.on('response', (r) => {
			if (r.status() >= 400) {
				this.problems.push(`${r.status()} ${r.request().method()} ${r.url().replace(origin, '')}`)
			}
		})
		page.on('requestfailed', (r) => {
			const why = r.failure()?.errorText ?? ''
			if (why !== 'net::ERR_ABORTED') {
				const blocked = why.includes('ERR_BLOCKED_BY_CLIENT')
				this.problems.push(`${blocked ? 'blocked by this tool' : 'failed (' + why + ')'}: ${r.method()} ${r.url().replace(origin, '')}`)
			}
		})
	}

	/** The interface string in the language of the page. */
	t(text) {
		return this.lang[text] ?? text
	}

	button(text, root = 'body') {
		return this.page.locator(root).locator('button, a').filter({ hasText: this.t(text) }).first()
	}

	menuItem(text) {
		return this.page.locator('.v-popper__popper--shown').locator('button, a').filter({ hasText: this.t(text) }).first()
	}

	async open(path, how = 'opened') {
		for (let attempt = 0; attempt < 4; attempt++) {
			this.problems.length = 0
			try {
				await this.page.goto(path.startsWith('http') ? path : app + path, { waitUntil: 'domcontentloaded', timeout: 30000 })
			} catch (e) {
				if (attempt === 3 || !e.message.includes('ERR_NETWORK_CHANGED')) {
					throw e
				}
				await this.page.waitForTimeout(3000)
				continue
			}
			await this.page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {})
			await settle(this.page)
			// A network interface coming or going on this machine, or a busy server, can kill
			// requests for the page's own files: load once more
			if (!this.problems.some((p) => p.includes('ERR_NETWORK_CHANGED') || /ERR_FAILED\): GET \S+\.m?js/.test(p))) {
				break
			}
			await this.page.waitForTimeout(3000)
		}
		this.trail = [how + ' ' + path.replace(origin, '')]
	}

	async shot(state, how = '', pause = 350) {
		const note = await settle(this.page, pause)
		const file = `${this.device}/${String(this.num).padStart(2, '0')}-${this.area}-${slug(state)}.png`
		await this.page.screenshot({ path: join(out, file), animations: 'disabled' })
		const broken = await this.page.evaluate(() => [...document.querySelectorAll('img')]
			.filter((i) => i.getBoundingClientRect().width > 0 && i.complete && !i.naturalWidth && i.getAttribute('src'))
			.map((i) => i.getAttribute('src').slice(0, 90)))
		const problems = [...new Set(this.problems.splice(0))]
		if (note) {
			problems.push(note)
		}
		if (broken.length) {
			problems.push(`broken image(s): ${[...new Set(broken)].join(' , ')}`)
		}
		const url = new URL(this.page.url())
		console.log(file, Math.round((Date.now() - started) / 1000) + ' s')
		records.push({ file, device: this.device, route: url.pathname.replace('/index.php', '') + url.search, how: [...this.trail, how].filter(Boolean).join(' → '), problems })
	}

	/** Do something, then photograph; what cannot be reached is noted and does not stop the run. */
	async step(state, how, action) {
		try {
			await action()
			await this.shot(state, how)
			return true
		} catch (e) {
			this.miss(state, reason(e))
			return false
		}
	}

	miss(state, reason) {
		missing.push({ device: this.device, state: `${this.area}-${slug(state)}`, reason })
	}

	/** A second, tall picture of a page that scrolls. */
	async full(state) {
		const extra = await this.page.evaluate(() => Math.max(0, ...[...document.querySelectorAll('#content-vue, #content-vue main, #content-vue .app-content, html')]
			.filter((el) => el === document.documentElement || /(auto|scroll)/.test(window.getComputedStyle(el).overflowY))
			.map((el) => el.scrollHeight - el.clientHeight)))
		if (extra < 40) {
			return
		}
		const size = this.page.viewportSize()
		await this.page.setViewportSize({ width: size.width, height: Math.min(size.height + extra, 5000) })
		await this.shot(state + '-full', 'whole page (window made taller)')
		await this.page.setViewportSize(size)
	}

	/** Close menus and dialogs (not the viewer) with Escape; a dialog that stays gets its close button. */
	async escape(state = '') {
		const open = this.page.locator('.modal-mask:not(.viewer):visible, .v-popper__popper--shown:visible, .viewer-sheet:visible')
		for (let i = 0; i < 2 && await open.count(); i++) {
			await this.page.keyboard.press('Escape')
			await this.page.waitForTimeout(400)
		}
		const close = this.page.locator(`.modal-mask:not(.viewer):visible button[aria-label="${this.t('Close')}"], .modal-mask:not(.viewer):visible .header-close`)
		if (await close.count()) {
			if (state) {
				notes.add(`Escape did not close the dialog of ${this.area}-${state} (focus was in one of its fields); its close button did.`)
			}
			await close.last().click()
			await this.page.waitForTimeout(400)
		}
		if (await open.count()) {
			throw new Error('could not close the overlay')
		}
	}

	/** A dialog: open, photograph, look inside, cancel. */
	async dialog(state, how, opener, inside = null) {
		const ok = await this.step(state, how, async () => {
			await opener()
			await this.page.locator('.modal-container:visible, [role="dialog"]:visible').last().waitFor()
		})
		if (ok && inside) {
			await inside().catch((e) => this.miss(state + '-inside', e.message.split('\n')[0]))
		}
		await this.escape(state).catch((e) => this.miss(state + '-close', reason(e)))
	}

	async dropdown(state, how, select) {
		await this.step(state, how, async () => {
			await select.locator('.vs__dropdown-toggle').click()
			await this.page.locator('.vs__dropdown-menu:visible').waitFor()
		})
		await this.page.keyboard.press('Escape')
		await this.page.evaluate(() => document.activeElement?.blur())
	}

	async selectTile(n = 0) {
		await this.page.locator('.tile__check').nth(n).click({ force: true })
		await this.page.locator('.selection-bar').waitFor()
	}

	/** Closing a dialog with Escape can drop the selection too: select again if so. */
	async ensureSelected(count) {
		if (!await this.page.locator('.selection-bar').count()) {
			for (let n = 0; n < count; n++) {
				await this.selectTile(n)
			}
		}
	}

	/** The menu of the selection bar and every dialog behind it. */
	async selectionMenu(prefix, person = '') {
		const count = prefix.endsWith('several') ? 3 : 1
		const more = async () => {
			await this.ensureSelected(count)
			await this.page.locator(`.selection-bar button[aria-label="${this.t('More actions')}"]`).click()
		}
		await this.step(prefix + '-menu', 'selection bar: "More actions"', async () => {
			await more()
			await this.page.locator('.v-popper__popper--shown').waitFor()
		})
		await this.escape()
		const entry = (text) => async () => {
			await more()
			await this.menuItem(text).click()
		}
		const dialogs = [['tag', 'Tag …'], ['album', 'Add to album …'], ['delete', 'Delete']]
		if (prefix.endsWith('one')) {
			dialogs.push(['faces', 'Faces …'])
		}
		if (person) {
			dialogs.push(['not-person', 'Not {name} …'])
		}
		for (const [name, label] of dialogs) {
			const text = name === 'not-person' ? this.t(label).replace('{name}', person) : label
			await this.dialog(`${prefix}-dialog-${name}`, `menu "${label}"`, entry(text), async () => {
				const select = this.page.locator('.modal-container .v-select').first()
				if (name === 'tag' || name === 'album' || name === 'not-person' || (name === 'faces' && await select.count())) {
					await this.dropdown(`${prefix}-dialog-${name}-dropdown`, 'opened the dropdown', select)
				}
				if (name === 'not-person') {
					for (const [value, state] of [['unnamed', 'unnamed'], ['noface', 'no-face']]) {
						await this.step(`${prefix}-dialog-not-person-${state}`, `choice "${state}"`, () => this.page.locator(`.modal-container input[value="${value}"]`).check({ force: true }))
					}
				}
			})
		}
		for (const [mode, label] of [['move', 'Move'], ['copy', 'Copy']]) {
			await this.dialog(`${prefix}-dialog-${mode}`, `selection bar: "${label}"`, async () => {
				await this.ensureSelected(count)
				await this.button(label, '.selection-bar').click()
			})
		}
	}
}

// ---------------------------------------------------------------- scenarios

/** Answer one API route with made-up data: states the account cannot produce itself. */
const fake = (s, path, status, body) => s.page.route((url) => url.pathname.endsWith('/apps/glimpse/api/' + path), (r) => r.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) }))
const failure = { error: 'Immich is not reachable' }

async function errorState(s, state, api, path) {
	await fake(s, api, 502, failure)
	await s.step(state, `simulated: /api/${api} answers 502`, () => s.open(path))
	await s.page.unrouteAll({ behavior: 'ignoreErrors' })
}

async function viewer(s, prefix) {
	await s.page.locator('.tile__open').first().click()
	await s.page.locator('.viewer-bar').waitFor({ timeout: 15000 })
	if (prefix === 'open' && s.area === 'viewer-video') {
		// The bar comes before the player, and a video starts on blank frames: show one from the middle
		await s.page.waitForFunction(() => [...document.querySelectorAll('.modal-mask.viewer video')].some((v) => v.getBoundingClientRect().width > 0 && v.readyState >= 2), null, { timeout: 20000 })
			.then(() => s.page.evaluate(() => new Promise((resolve, reject) => {
				const v = [...document.querySelectorAll('.modal-mask.viewer video')].find((el) => el.getBoundingClientRect().width > 0)
				// The player's poster stays on top until the video runs, so let it run for a moment
				// Count frames that were really drawn: on a busy machine that takes a while
				let frames = 0
				const drawn = () => {
					if (++frames < 30) {
						v.requestVideoFrameCallback(drawn)
						return
					}
					v.pause()
					resolve()
				}
				v.addEventListener('seeked', () => {
					v.requestVideoFrameCallback(drawn)
					v.play().catch(reject)
				}, { once: true })
				setTimeout(reject, 20000)
				v.muted = true
				v.pause()
				v.currentTime = v.duration / 2
			})))
			.catch(() => s.problems.push('no video frame was drawn within 20 s'))
	}
	await s.page.waitForTimeout(800)
	await s.shot(prefix, 'clicked a tile')
	const info = () => s.page.locator('.viewer-bar__action').filter({ hasText: s.t('Info') }).click()
	await s.step(prefix + '-info', 'viewer bar: "Info"', async () => {
		await info()
		await s.page.locator('.viewer-sheet').waitFor()
	})
	await s.escape()
	await s.step(prefix + '-menu', 'viewer header: "…"', async () => {
		await s.page.locator('.modal-mask.viewer .action-item__menutoggle').first().click()
		await s.page.locator('.v-popper__popper--shown').waitFor()
	})
	await s.page.keyboard.press('Escape')
	await s.page.waitForTimeout(300)
	if (!await s.page.locator('.viewer-bar').isVisible()) {
		return
	}
	for (const [name, label] of [['move', 'Move to folder …'], ['copy', 'Copy to folder …'], ['album', 'Add to album …'], ['tag', 'Tag …']]) {
		await s.step(`${prefix}-dialog-${name}`, `info sheet: "${label}"`, async () => {
			await info()
			await s.page.locator('.viewer-sheet__row').filter({ hasText: s.t(label) }).click()
			await s.page.locator('.modal-mask:not(.viewer) .modal-container').last().waitFor()
		})
		await s.escape(prefix + '-dialog-' + name).catch((e) => s.miss(`${prefix}-dialog-${name}-close`, reason(e)))
	}
	await s.step(prefix + '-dialog-delete', 'viewer bar: "Delete"', async () => {
		await s.page.locator('.viewer-bar__action').filter({ hasText: s.t('Delete') }).click()
		await s.page.locator('.modal-mask:not(.viewer) .modal-container').last().waitFor()
	})
}

const scenarios = [
	[1, 'search', async (s) => {
		await s.open('/')
		await s.shot('empty')
		await s.dropdown('person-filter-open', 'opened "All people"', s.page.locator('.search__person'))
		if (await s.page.locator('.search__tag').count()) {
			await s.dropdown('tag-filter-open', 'opened "All tags"', s.page.locator('.search__tag'))
		} else {
			s.miss('tag-filter-open', 'the account has no tags, so there is no tag filter')
		}
		await s.step('text-typed', 'typed into the search field', () => s.page.locator('.lens-search__input:visible').fill('sunset at the beach'))
		await s.step('lock-clicked', 'clicked the lock (a password question, or the error because this tool blocks unlocking)', async () => {
			await s.page.locator(`button[aria-label="${s.t('Show private pictures')}"]`).first().click()
			await s.page.locator('.modal-container:visible, .toastify:visible').first().waitFor()
		})
	}],
	[2, 'results', async (s) => {
		await s.open('/?q=' + query)
		await s.shot('list')
		if (s.device === 'desktop') {
			await s.step('tile-hover', 'pointer on the first tile', () => s.page.locator('.tile').first().hover())
		}
		if (await s.step('select-one', 'clicked the circle on a tile (phone: long press does the same)', () => s.selectTile(0))) {
			await s.selectionMenu('one')
		}
		await s.open('/?q=' + query)
		if (await s.page.locator('.tile').count() < 3) {
			s.miss('select-several', 'fewer than 3 results')
		} else if (await s.step('select-several', 'clicked the circles of three tiles', async () => {
			for (const n of [0, 1, 2]) {
				await s.selectTile(n)
			}
		})) {
			await s.selectionMenu('several')
			await s.step('select-all', 'selection bar: "Select all"', () => s.button('Select all', '.selection-bar').click())
		}
	}],
	[3, 'recent-folders', async (s) => {
		await s.page.addInitScript(() => window.localStorage.setItem('glimpse.recentTargets', JSON.stringify(['/Travel/Japan', '/Pets'])))
		await s.open('/?q=' + query, 'recent folders preset in the browser; opened')
		await s.step('menu', 'selected a tile, opened the arrow next to "Move"', async () => {
			await s.selectTile(0)
			await s.page.locator(`button[aria-label="${s.t('Recent folders')}"]`).click()
			await s.page.locator('.v-popper__popper--shown').waitFor()
		})
	}],
	[4, 'filter', async (s) => {
		await s.open('/?q=' + query)
		await s.step('photos', 'chip "Photos"', () => s.page.locator('.chip').nth(1).click())
		await s.step('videos', 'chip "Videos"', () => s.page.locator('.chip').nth(2).click())
		if (persons[0]) {
			await s.step('person', 'opened with a person filter', () => s.open('/?person=' + persons[0].id))
			await s.step('person-and-text', 'person filter and text', () => s.open('/?q=portrait&person=' + persons[0].id))
		} else {
			s.miss('person', 'the account has no named person')
		}
		await s.step('similar', 'hover button / menu "Similar pictures"', () => s.open(`/?similar=${items[0].id}&name=${encodeURIComponent(items[0].name)}`))
	}],
	[5, 'search-states', async (s) => {
		await fake(s, 'search', 200, { items: [], nextPage: null, person: null })
		await s.step('nothing-found', 'simulated: the search returns nothing', () => s.open('/?q=purple+giraffe'))
		await s.page.unrouteAll({ behavior: 'ignoreErrors' })
		await errorState(s, 'error-502', 'search', '/?q=' + query)
		await s.page.route((url) => url.pathname.endsWith('/api/search'), () => {})
		await s.step('loading', 'simulated: the search never answers', async () => {
			await s.page.goto(app + '/?q=' + query)
			await s.page.locator('.search__more .loading-icon').waitFor()
		})
		await s.page.unrouteAll({ behavior: 'ignoreErrors' })
		await s.page.route((url) => url.pathname.replace('/index.php', '').endsWith('/apps/glimpse/'), async (r) => {
			const res = await r.fetch()
			const body = (await res.text()).replace(/(id="initial-state-glimpse-page" value=")([^"]*)/, (all, head, value) => head + Buffer.from(JSON.stringify({ ...JSON.parse(Buffer.from(value, 'base64')), configured: false })).toString('base64'))
			await r.fulfill({ response: res, body })
		})
		await s.step('not-set-up', 'simulated: app not connected to Immich', () => s.open('/'))
	}],
	[6, 'viewer-photo', async (s) => {
		await s.open(pictureFolder ? '/folders?path=' + encodeURIComponent(pictureFolder) : '/?q=' + query)
		await viewer(s, 'open').catch((e) => s.miss('open', e.message.split('\n')[0]))
	}],
	[7, 'viewer-video', async (s) => {
		if (!video) {
			s.miss('open', 'the search returns no video for this account')
			return
		}
		await s.open('/?type=VIDEO&q=video')
		await viewer(s, 'open').catch((e) => s.miss('open', e.message.split('\n')[0]))
	}],
	[8, 'timeline', async (s) => {
		await s.open('/timeline')
		await s.shot('top')
		await s.step('scrolled', 'scrolled down', async () => {
			await s.page.mouse.move(200, 400)
			await s.page.mouse.wheel(0, 2500)
		})
		const years = s.page.locator('.rail__year')
		if (await years.count() > 1) {
			await s.step('year-jump', 'clicked a year at the edge', () => years.nth(1).click({ force: true }))
		} else {
			s.miss('year-jump', 'fewer than two years listed')
		}
		await s.open('/timeline')
		if (await s.step('select', 'selected a tile', () => s.selectTile(0))) {
			await s.step('select-menu', 'selection bar: "More actions"', () => s.page.locator(`.selection-bar button[aria-label="${s.t('More actions')}"]`).click())
		}
		if (items[0]?.date) {
			await s.step('show-in-timeline', 'menu "Show in timeline"', () => s.open('/timeline?at=' + items[0].date.slice(0, 10)))
		}
		await fake(s, 'memories', 200, [{ year: new Date().getFullYear() - 2, items: items.slice(0, 6) }])
		await s.step('memories', 'simulated: pictures "on this day"', () => s.open('/timeline'))
		await s.step('memory-open', 'clicked the memory card', () => s.page.locator('.memory').first().click())
		await fake(s, 'timeline', 200, { items: [], nextPage: null, years: [] })
		await fake(s, 'memories', 200, [])
		await s.step('empty', 'simulated: no pictures', () => s.open('/timeline'))
		await s.page.unrouteAll({ behavior: 'ignoreErrors' })
		await errorState(s, 'error-502', 'timeline', '/timeline')
	}],
	[9, 'people', async (s) => {
		await s.open('/people')
		await s.shot('list')
		await s.full('list')
		const cards = s.page.locator('.person')
		if (s.device === 'desktop') {
			await s.step('hover', 'pointer on a face', () => cards.first().hover())
		}
		await s.step('select-one', 'round button on one person', () => s.page.locator('.person__check').nth(0).click({ force: true }))
		if (await s.step('select-two', 'round button on a second person', () => s.page.locator('.person__check').nth(1).click({ force: true }))) {
			await s.dialog('dialog-merge', '"Merge"', () => s.button('Merge', '.people__selection').click())
		}
		await s.open('/people')
		await s.step('show-hidden', 'switch "Show hidden"', () => s.page.locator('.people__bar .checkbox-radio-switch').click())
		await s.step('filter-no-match', 'typed a name nobody has', () => s.page.locator('.people__filter input').fill('zzzz'))
		await s.open('/people')
		const label = s.button('Label people', '.people__bar')
		if (await label.count()) {
			await s.dialog('dialog-naming', '"Label people"', () => label.click(), () => s.dropdown('dialog-naming-dropdown', 'opened "Name"', s.page.locator('.modal-container .v-select')))
		} else {
			s.miss('dialog-naming', 'no unnamed person: the "Label people" button is not there')
		}
		await errorState(s, 'error-502', 'people', '/people')
	}],
	[10, 'person', async (s) => {
		if (!persons[0]) {
			s.miss('page', 'the account has no named person')
			return
		}
		const path = '/people/' + persons[0].id
		await s.open(path)
		await s.shot('page')
		await s.step('name-focused', 'clicked into the name (not changed)', () => s.page.locator('.person-view__name input').click())
		await s.page.evaluate(() => document.activeElement?.blur())
		if (await s.step('select-one', 'selected a tile', () => s.selectTile(0))) {
			await s.selectionMenu('one', persons[0].name)
		}
		await s.step('search-within', 'searched in this person\'s pictures', async () => {
			await s.open(path)
			await s.page.locator('.search__person-field input').fill('portrait')
			await s.page.keyboard.press('Enter')
		})
		await s.step('not-found', 'opened a person that does not exist', () => s.open('/people/00000000-0000-0000-0000-000000000000'))
	}],
	[11, 'map', async (s) => {
		await s.open('/map')
		await s.shot('overview')
		const markers = items.slice(0, 40).map((i, n) => [i.id, i.fileId, 48.1 + (n % 7) * 0.12, 11.5 + (n % 5) * 0.2, 0, Date.parse(i.date) / 1000 || n])
		await fake(s, 'map', 200, { updated: Math.floor(Date.now() / 1000), markers })
		await s.step('markers', 'simulated: pictures given made-up places', () => s.open('/map'))
		await s.full('markers')
		// Resizing moves the map, which lists its pictures again and would drop a selection
		await s.page.waitForTimeout(1500)
		if (await s.step('select', 'selected a tile below the map', () => s.selectTile(0))) {
			await s.step('select-menu', 'selection bar: "More actions"', () => s.page.locator(`.selection-bar button[aria-label="${s.t('More actions')}"]`).click())
		}
		await s.page.unrouteAll({ behavior: 'ignoreErrors' })
		await errorState(s, 'error-502', 'map', '/map')
	}],
	[12, 'folders', async (s) => {
		await s.open('/folders')
		await s.shot('root')
		await s.step('inside', 'clicked the first folder', () => s.page.locator('.folders__list button').first().click())
		if (pictureFolder) {
			await s.step('pictures', 'a folder with pictures', () => s.open('/folders?path=' + encodeURIComponent(pictureFolder)))
			if (await s.step('select', 'selected a tile', () => s.selectTile(0))) {
				await s.step('select-menu', 'selection bar: "More actions"', () => s.page.locator(`.selection-bar button[aria-label="${s.t('More actions')}"]`).click())
			}
		} else {
			s.miss('pictures', 'no folder returns pictures for this account')
		}
		await s.step('unknown', 'opened a folder that does not exist', () => s.open('/folders?path=%2Fno-such-folder'))
		await errorState(s, 'error-502', 'folder', '/folders')
	}],
	[13, 'duplicates', async (s) => {
		await s.open('/duplicates')
		await s.shot('list')
		if (items.length > 3) {
			const group = (id, list) => ({ id, keep: [list[0].id], items: list.map((i) => ({ ...i, width: 4000, height: 3000, bytes: 3200000 })) })
			await fake(s, 'duplicates', 200, [group('a', items.slice(0, 2)), group('b', items.slice(2, 5))])
			await s.step('groups', 'simulated: two groups of duplicates', () => s.open('/duplicates'))
		} else {
			s.miss('groups', 'too few pictures to simulate duplicate groups')
		}
		await errorState(s, 'error-502', 'duplicates', '/duplicates')
	}],
	[14, 'sensitive', async (s) => {
		await s.open('/sensitive')
		await s.shot('visible-side')
		await s.step('term', 'searched a term', async () => {
			await s.page.locator('.sort__search input').fill('people at the beach')
			await s.page.keyboard.press('Enter')
		})
		if (await s.page.locator('.tile__check').count()) {
			await s.step('selected', 'circle on a tile', () => s.page.locator('.tile__check').first().click({ force: true }))
		} else {
			s.miss('selected', 'the term lists no picture, so there is nothing to select')
		}
		await s.step('hidden-side', 'switch "Hidden"', () => s.page.locator('.sort__side').nth(1).click())
	}],
	...['status', 'display', 'sensitive', 'search', 'private', 'indexing', 'people', 'connection'].map((section, n) => [15 + n, 'settings-' + section, async (s) => {
		await s.open('/settings/' + section)
		const active = (await s.page.locator('.settings__body h2').textContent()).trim()
		if (section !== 'status' && active === s.t('Status')) {
			s.miss('page', 'section not offered to this account (admin only, or feature off)')
			return
		}
		await s.shot('page')
		await s.full('page')
		const selects = s.page.locator('.settings__body .v-select')
		for (let i = 0; i < await selects.count(); i++) {
			await s.dropdown('dropdown-' + (i + 1), 'opened a dropdown', selects.nth(i))
		}
		if (section === 'private') {
			const add = s.button('Add folder …', '.settings__body')
			await s.dialog('dialog-add-folder', '"Add folder …"', () => add.click())
		}
		if (section === 'status') {
			await errorState(s, 'error-502', 'status', '/settings/status')
		}
	}]),
	[23, 'files-app', async (s) => {
		const item = items[0]
		const dir = item.path.slice(0, item.path.lastIndexOf('/')) || '/'
		const url = `${origin}/apps/files/files/${item.fileId}?dir=${encodeURIComponent(dir)}`
		await s.open(url + '&opendetails=true', 'Files app, details of a picture;')
		await s.step('sidebar-people', 'sidebar tab "People"', async () => {
			await s.page.locator('aside [role="tab"], .app-sidebar [role="tab"]').filter({ hasText: s.t('People') }).click()
			// The tab also asks for similar pictures, which can take long
			await s.page.locator('.imsearch-tab h3, .imsearch-tab__hint').filter({ hasNotText: s.t('Loading …') }).first().waitFor({ timeout: 40000 })
				.catch(() => notes.add(`The "People" tab of the Files sidebar was still loading after 40 s (${s.device}).`))
		})
		await s.open(url, 'Files app;')
		await s.step('file-menu', 'menu of a picture (entry "Similar pictures")', async () => {
			await s.page.locator(`[data-cy-files-list-row-fileid="${item.fileId}"] [data-cy-files-list-row-actions] button`).last().click()
			await s.page.locator('.v-popper__popper--shown').waitFor()
		})
	}],
	[24, 'ways-filters', async (s) => {
		const chip = (label) => s.page.locator('.filter-chip').filter({ hasText: s.t(label) })
		const panel = s.page.locator('.filter-chip__panel:visible')
		const openChip = async (label) => {
			await chip(label).locator('.filter-chip__main').click()
			await panel.waitFor()
		}
		await s.open('/?q=' + query)
		await s.shot('chips')
		await s.step('date-open', 'chip "Date"', () => openChip('Date'))
		await s.page.keyboard.press('Escape')
		await s.step('place-open', 'chip "Place"', () => openChip('Place'))
		await s.page.keyboard.press('Escape')
		await s.step('color-open', 'chip "Color"', () => openChip('Color'))
		await s.step('color-set', 'picked blue', async () => {
			await s.page.locator('.swatch').nth(5).click()
			await s.page.waitForTimeout(3000)
		})
		await s.page.keyboard.press('Escape')
		await s.step('color-results', 'closed the menu', () => s.page.waitForTimeout(300))
		await s.step('favorites-empty', 'chip "Favorites" too', async () => {
			await chip('Favorites').locator('.filter-chip__main').click()
			await s.page.waitForTimeout(2500)
		})
		await s.step('several', 'opened with date and colour, no text', () => s.open('/?after=2019-01-01&before=2019-12-31&color=43a047&colorWeight=80'))
		const place = (await api('places'))?.[0]
		if (place) {
			await s.step('place-set', 'opened with a place', () => s.open('/?place=' + place.key))
		} else {
			s.miss('place-set', 'the account has no places')
		}
		await s.step('reload-back', 'Back after removing a filter', async () => {
			await s.open('/?q=' + query + '&color=e53935')
			await s.page.locator('.filter-chip__clear').first().click()
			await s.page.waitForTimeout(1500)
			await s.page.goBack()
			await s.page.waitForTimeout(2000)
		})
	}],
	[25, 'ways-viewer', async (s) => {
		await s.open('/?q=' + query)
		await s.step('open', 'clicked a tile', async () => {
			await s.page.locator('.tile__open').first().click()
			await s.page.locator('.viewer-bar').waitFor({ timeout: 15000 })
			await s.page.waitForTimeout(1500)
		})
		await s.step('info', '"Info"', async () => {
			await s.page.locator('.viewer-bar__action').filter({ hasText: s.t('Info') }).click()
			await s.page.locator('.viewer-sheet').waitFor()
			await s.page.waitForTimeout(1500)
		})
		await s.step('info-end', 'scrolled the info sheet down', () => s.page.locator('.viewer-sheet').evaluate((el) => el.scrollTo(0, el.scrollHeight)))
		await s.escape()
		await s.step('share', '"Share"', async () => {
			await s.page.locator('.viewer-bar__action').filter({ hasText: s.t('Share') }).click()
			await s.page.locator('.modal-mask:not(.viewer) .modal-container').last().waitFor()
			await s.page.waitForTimeout(1500)
		})
		if (SHARES === '1') {
			const button = (text) => s.page.locator('.modal-mask:not(.viewer) button').filter({ hasText: s.t(text) }).last()
			const made = await s.step('share-created', '"Create link" (really made)', async () => {
				await button('Create link').click()
				await s.page.locator('.share-dialog__link').waitFor()
			})
			if (made) {
				await s.step('share-deleted', '"Delete link"', async () => {
					await button('Delete link').click()
					await s.page.locator('.share-dialog__link').waitFor({ state: 'detached' })
				})
			}
		}
	}],
	[26, 'ways-links', async (s) => {
		await s.step('timeline-day', 'opened a day of the timeline', () => s.open('/timeline?date=' + items.at(-1).date.slice(0, 10)))
		await s.step('map-place', 'opened a spot on the map', () => s.open('/map?lat=48.137&lon=11.575'))
		await s.step('folder', 'a folder with "Open in Nextcloud"', () => s.open('/folders?path=' + encodeURIComponent(pictureFolder ?? '/')))
		const group = { id: 'a', keep: [items[0].id], items: items.slice(0, 2).map((i) => ({ ...i, width: 4000, height: 3000, bytes: 3200000 })) }
		await fake(s, 'duplicates', 200, [group])
		await s.open('/duplicates', 'simulated: a group of duplicates;')
		for (const [n, name] of ['delete', 'keep'].entries()) {
			await s.dialog('duplicates-ask-' + name, `button "${name}" of a group`, () => s.page.locator('.dup__actions button').nth(n).click())
		}
	}],
]

// ---------------------------------------------------------------- run

async function runDevice(browser, device) {
	mkdirSync(join(out, device), { recursive: true })
	for (const f of readdirSync(join(out, device))) {
		if (/^\d\d-.*\.png$/.test(f) && f.includes(ONLY)) {
			rmSync(join(out, device, f))
		}
	}
	const ctx = await browser.newContext({
		viewport: SIZES[device],
		isMobile: device === 'phone',
		hasTouch: device === 'phone',
		locale: 'de-DE',
		serviceWorkers: 'block',
		extraHTTPHeaders: { Authorization: authHeader },
	})
	// Nextcloud's "what's new" window would cover every page; closing it for good would be a write
	await ctx.route('**/*', (route) => {
		const req = route.request()
		if (req.url().includes('/firstrunwizard/') && req.resourceType() === 'script') {
			return route.abort('aborted')
		}
		// Only loads the search model; answered here, as parallel pages would run into its rate limit
		if (req.url().endsWith('/apps/glimpse/api/warmup')) {
			return route.fulfill({ json: {} })
		}
		if (READ_METHODS.has(req.method()) || (req.method() === 'POST' && READ_ONLY_POSTS.some((r) => r.test(new URL(req.url()).pathname)))) {
			return route.continue()
		}
		if (SHARES === '1' && /\/files_sharing\/api\/v1\/shares(\/\d+)?$/.test(new URL(req.url()).pathname)) {
			return route.continue()
		}
		return route.abort('blockedbyclient')
	})
	const probe = await ctx.newPage()
	const res = await probe.goto(app + '/', { timeout: 60000, waitUntil: 'domcontentloaded' })
	if (res.status() === 401) {
		console.error('401: wrong user or password, stopping.')
		process.exit(1)
	}
	const code = (await probe.evaluate(() => document.documentElement.lang)).replace('-', '_')
	await probe.close()
	let lang = {}
	for (const file of [code, code.split('_')[0]]) {
		try {
			lang = JSON.parse(readFileSync(new URL(`../../l10n/${file}.json`, import.meta.url))).translations
			break
		} catch {
			// English is the source language
		}
	}

	const queue = scenarios.filter(([, area]) => area.includes(ONLY))
	await Promise.all(Array.from({ length: PARALLEL }, async () => {
		for (let next = queue.shift(); next; next = queue.shift()) {
			const [num, area, run] = next
			const mine = (r) => r.device === device && r.file.includes(`-${area}-`)
			const begun = Date.now()
			// A network interface coming or going on this machine kills requests: do that area again, once
			for (let attempt = 0; attempt < 2; attempt++) {
				const before = missing.length
				const s = new Shooter(await ctx.newPage(), device, area, num, lang)
				try {
					await run(s)
				} catch (e) {
					s.miss('rest', 'scenario stopped: ' + e.message.split('\n').slice(0, 2).join(' ').slice(0, 220))
				}
				await s.page.close()
				if (attempt || !records.some((r) => mine(r) && r.problems.some((p) => p.includes('ERR_NETWORK_CHANGED')))) {
					break
				}
				for (let i = records.length - 1; i >= 0; i--) {
					if (mine(records[i])) {
						rmSync(join(out, records[i].file))
						records.splice(i, 1)
					}
				}
				for (let i = missing.length - 1; i >= before; i--) {
					if (missing[i].device === device && missing[i].state.startsWith(area + '-')) {
						missing.splice(i, 1)
					}
				}
				console.log(device, area, 'again after a network change')
			}
			console.log(device, area, 'done after', Math.round((Date.now() - begun) / 1000) + ' s')
		}
	}))
	await ctx.close()
}

const cell = (s) => String(s).replaceAll('|', '\\|')

const browser = await chromium.launch()
await Promise.all(Object.keys(SIZES).filter((d) => !DEVICE || d === DEVICE).map((d) => runDevice(browser, d)))
await browser.close()

records.sort((a, b) => a.file.localeCompare(b.file))
writeFileSync(join(out, 'index.md'), [
	'# Glimpse web UI screenshots',
	'',
	`${records.length} pictures, ${missing.length} states missing, ${new Date().toISOString()}${ONLY ? `, ONLY=${ONLY}` : ''}${DEVICE ? `, DEVICE=${DEVICE}` : ''}`,
	'',
	'"simulated" in the last column of "how" means the server answer was replaced in the browser; the account cannot produce that state itself.',
	...warnings.map((w) => '\n**Warning:** ' + w),
	'',
	'| File | Device | Route | How it was reached | Script errors and failed requests |',
	'|---|---|---|---|---|',
	...records.map((r) => `| ${[r.file, r.device, r.route, r.how, r.problems.join('; ')].map(cell).join(' | ')} |`),
	'',
	...(notes.size ? ['## Observations', '', ...[...notes].sort().map((n) => '- ' + n), ''] : []),
	'## Missing',
	'',
	'| Device | State | Reason |',
	'|---|---|---|',
	...missing.map((m) => `| ${[m.device, m.state, m.reason].map(cell).join(' | ')} |`),
	'',
].join('\n'))
console.log(`${records.length} pictures, ${missing.length} missing, ${Math.round((Date.now() - started) / 1000)} s → ${out}/index.md`)
