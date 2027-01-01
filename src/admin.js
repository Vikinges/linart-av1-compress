/*
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { generateUrl } from '@nextcloud/router'
import { translate, getCanonicalLocale, getLanguage } from '@nextcloud/l10n'
import logo from './logo.js'
import de from '../av1compress/l10n/de.json'
import ru from '../av1compress/l10n/ru.json'

/** Language of this page: the one of the Nextcloud account, or the one chosen with the switch, which this browser remembers */
const LANGS = { en: {}, de: de.translations, ru: ru.translations }
const NAMES = { en: 'English', de: 'Deutsch', ru: 'Русский' }
let lang = null, locale
function setLang(code) { lang = LANGS[code] ? code : null; locale = lang ?? getCanonicalLocale() }
const t = (text, vars) => lang ? (LANGS[lang][text] ?? text).replace(/{(\w+)}/g, (m, k) => vars?.[k] ?? m)
	: translate('av1compress', text, vars, undefined, { escape: false, sanitize: false })
function languages() {
	const now = lang ?? getLanguage().slice(0, 2)
	return h('div.langs', { role: 'group', 'aria-label': 'Language' }, Object.entries(NAMES).map(([code, name]) => h('button', { type: 'button', title: name, lang: code, 'aria-label': name, 'aria-pressed': String(now === code), onclick: () => {
		setLang(code); try { localStorage.setItem('av1c-lang', code) } catch {} draw()
	} }, code.toUpperCase())))
}
const num = (n, d = 0) => n.toLocaleString(locale, { minimumFractionDigits: d, maximumFractionDigits: d })
const gb = (b) => Math.abs(b) >= 1e12 ? num(b / 1e12, 2) + ' TB' : Math.abs(b) >= 1e9 ? num(b / 1e9, Math.abs(b) < 1e10 ? 1 : 0) + ' GB' : b > 0 && b < 1e6 ? '< 1 MB' : num(b / 1e6) + ' MB'
const pct = (before, after) => before ? Math.round(100 - after * 100 / before) : 0

/** h('div.card', {onclick}, child, …): attributes, on… handlers and children; null and false are left out */
function h(tag, props, ...children) {
	if (props instanceof Node || typeof props !== 'object' || Array.isArray(props) || props === null) { children.unshift(props); props = {} }
	const [name, ...cls] = tag.split('.')
	const e = document.createElement(name || 'div')
	if (cls.length) e.className = cls.join(' ')
	for (const [k, v] of Object.entries(props)) {
		if (v === undefined || v === null || v === false) continue
		if (k.startsWith('on') || ['checked', 'value', 'disabled', 'open'].includes(k)) e[k] = v
		else e.setAttribute(k, v === true ? '' : v)
	}
	e.append(...children.flat(3).filter((c) => c !== null && c !== undefined && c !== false))
	return e
}
function svg(tag, attrs, ...children) {
	const e = document.createElementNS('http://www.w3.org/2000/svg', tag)
	for (const [k, v] of Object.entries(attrs)) e.setAttribute(k, v)
	e.append(...children)
	return e
}
async function api(path, body) {
	const r = await fetch(generateUrl('/apps/av1compress/api/' + path), { method: body === undefined ? 'GET' : 'POST',
		headers: { 'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken },
		body: body === undefined ? undefined : JSON.stringify(body) })
	if (!r.ok) throw new Error('HTTP ' + r.status)
	return r.json()
}

const STATUS = () => ({ done: t('Compressed'), replaced: t('Replaced'), queued: t('Waiting'), running: t('Encoding'), skipped: t('Not worth it'), failed: t('Failed'), cancelled: t('Cancelled') })
const SOUND = () => ({ ok: t('Sound plays in web browsers'), added: t('Browser sound added'), browser: t('No sound in web browsers'), none: t('No sound track'), silent: t('Sound track is silent'), broken: t('Sound is damaged'), addfail: t('Browser sound could not be added'), unchecked: t('Not checked yet') })
const TABS = () => [['home', t('Overview')], ['folders', t('Folders and automation')], ['queue', t('Queue')], ['options', t('Settings')]]

let root, body, state, stats, tab = 'home', soundOpen = false, timer

function toast(text, bad) {
	document.querySelector('.av1c-toast')?.remove()
	const e = h('div.av1c-toast' + (bad ? '.bad' : ''), { role: 'status' }, text)
	document.body.append(e)
	clearTimeout(timer); timer = setTimeout(() => e.remove(), bad ? 6000 : 2500)
}
async function act(call) {
	try { return await call() } catch (e) { toast(t('That did not work: {error}', { error: e.message }), true) }
}
async function save(settings, text) {
	const s = await act(() => api('settings', { settings: { ...settings, timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone } }))
	if (s) { state = s; toast(text ?? t('Saved')) }
	draw()
	return s
}
const esc = (e) => { if (e.key === 'Escape') { e.stopPropagation(); e.currentTarget.close() } }
function ask(title, text, yes) {
	return new Promise((done) => {
		const d = h('dialog.av1c-dialog', { onkeydown: esc, onclose: () => { d.remove(); done(d.returnValue === 'yes') } },
			h('h3', title), h('p', text),
			h('div.row.end', h('button', { type: 'button', onclick: () => d.close('no') }, t('Cancel')), h('button.primary', { type: 'button', onclick: () => d.close('yes') }, yes)))
		document.body.append(d); d.showModal()
	})
}

const folderIcon = () => svg('svg', { viewBox: '0 0 24 24', width: 20, height: 20, class: 'ficon', 'aria-hidden': 'true' }, svg('path', { d: 'M10 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-8z' }))
/** The worker reports in English; the common reasons are shown in the user's language */
function message(m) {
	let x
	if ((x = m.match(/^The original is incomplete: it ends at (\d+) of (\d+) minutes$/))) return t('The original is incomplete: it ends at {a} of {b} minutes', { a: x[1], b: x[2] })
	if ((x = m.match(/^Not worth it: about (-?\d+) % smaller/))) return t('Would only be {n} percent smaller', { n: x[1] })
	if (/^(Not worth it: AV1 would be|AV1 would be) larger/.test(m)) return t('AV1 would be larger than the original')
	if (m === 'Already AV1') return t('Is already AV1')
	if (m === 'Not enough free disk space') return t('Not enough free disk space')
	return m
}

/* Folder picker */
function pick() {
	let path = [], info = null, turn = 0
	const list = h('div.list'), crumbs = h('nav.crumbs'), foot = h('p.hint'), ok = h('button.primary', { type: 'button' }, t('Watch this folder'))
	const d = h('dialog.av1c-dialog.wide', { onkeydown: esc, onclose: () => d.remove() }, h('h3', t('Choose a folder')), crumbs, list, foot,
		h('div.row.end', h('button', { type: 'button', onclick: () => d.close() }, t('Cancel')), ok))
	const full = () => '/' + path.join('/')
	async function open(next) {
		path = next
		const my = ++turn
		ok.disabled = true; info = null; foot.textContent = ''
		crumbs.replaceChildren(...[t('All files'), ...path].flatMap((name, i) => [i ? ' / ' : null, h('button', { type: 'button', onclick: () => open(path.slice(0, i)) }, name)]).filter(Boolean))
		list.replaceChildren(h('p.hint', t('Loading …')))
		try {
			const r = await api('folders?path=' + encodeURIComponent(full()))
			if (my !== turn) return
			list.replaceChildren(...r.folders.length ? r.folders.map((f) => h('button.folder', { type: 'button', onclick: () => open([...path, f.name]) }, folderIcon(), h('span.name', f.name), h('span.size', gb(f.size)))) : [h('p.hint', t('No folders inside'))])
			if (!path.length) { foot.textContent = t('Open the folder you want to watch.'); return }
			const known = state.folders.some((f) => f.user === state.me && (f.path === full() || full().startsWith(f.path.replace(/\/$/, '') + '/')))
			if (known) { foot.textContent = t('This folder is already being watched.'); return }
			foot.textContent = t('Counting videos …'); ok.disabled = false
			info = await api('folder?path=' + encodeURIComponent(full()))
			if (my === turn) foot.textContent = t('Videos here and in all subfolders: {n} ({size})', { n: num(info.videos), size: gb(info.size) })
		} catch (e) { if (my === turn) list.replaceChildren(h('p.hint', t('That did not work: {error}', { error: e.message }))) }
	}
	ok.onclick = async () => { const p = full(); d.close(); await watch([...state.folders.map((f) => [f.user, f.path]), [state.me, p]], t('The folder is being watched. New videos start by themselves.')) }
	document.body.append(d); d.showModal(); open([])
}
const watch = (list, text) => save({ watch: list.map(([u, p]) => u + ':' + p).join('\n') }, text)

/* Parts */
function bar(totals) {
	const done = (totals.done?.count ?? 0) + (totals.replaced?.count ?? 0), wait = (totals.queued?.count ?? 0) + (totals.running?.count ?? 0)
	const rows = [['good', t('Compressed'), done], ['wait', t('Waiting'), wait], ['skip', t('Not worth it'), totals.skipped?.count ?? 0], ['bad', t('Failed'), totals.failed?.count ?? 0]].filter((x) => x[2])
	if (!rows.length) return h('p.hint', t('No videos found yet'))
	return [h('div.bar', { 'aria-hidden': 'true' }, rows.map(([c, , n]) => h('i.' + c, { style: 'flex-grow:' + n }))),
		h('div.legend', rows.map(([c, label, n]) => h('span', h('i.' + c), label + ' ' + num(n))))]
}
function chart(days) {
	const small = innerWidth < 600, W = 720, H = small ? 320 : 190, L = small ? 92 : 54, B = small ? 36 : 24, T = 14, top = Math.max(...days.map((d) => d.saved), 1e9)
	const unit = 10 ** Math.floor(Math.log10(top)), step = [0.25, 0.5, 1, 2].map((x) => x * unit).find((x) => top / x <= 4) ?? unit * 2.5
	const max = Math.ceil(top / step) * step, y = (v) => T + (H - T - B) * (1 - Math.max(0, v) / max), w = (W - L) / days.length
	const every = innerWidth < 600 ? 10 : 5
	const date = (d) => new Date(d + 'T12:00:00').toLocaleDateString(locale, { day: 'numeric', month: 'short' })
	const tip = h('div.tip', { hidden: true })
	const s = svg('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': t('Space saved per day') })
	for (let v = 0; v <= max + 1; v += step) {
		s.append(svg('line', { x1: L, x2: W, y1: y(v), y2: y(v), class: v ? 'grid' : 'axis' }), svg('text', { x: L - 8, y: y(v) + 4, 'text-anchor': 'end' }, v ? gb(v) : '0'))
	}
	days.forEach((d, i) => {
		const x = L + i * w, bw = Math.min(w - 4, 22), h0 = y(0) - y(d.saved), r = Math.min(4, h0)
		const g = svg('g', { class: 'day' }, svg('rect', { x, y: T, width: w, height: H - T - B, class: 'hit' }))
		if (h0 > 0.5) { const a = x + (w - bw) / 2, b = y(0), c = y(d.saved); g.append(svg('path', { class: 'mark', d: `M${a},${b}V${c + r}q0,${-r} ${r},${-r}H${a + bw - r}q${r},0 ${r},${r}V${b}z` })) }
		g.onmouseenter = () => { tip.hidden = false; tip.replaceChildren(h('b', gb(d.saved)), h('br'), date(d.day) + ' · ' + t('Videos: {n}', { n: num(d.count) })); tip.style.insetInlineStart = Math.min(86, Math.max(8, (x + w / 2) / W * 100)) + '%' }
		g.onmouseleave = () => { tip.hidden = true }
		s.append(g)
		if (i % every === every - 1 || (i === 0 && every === 5)) s.append(svg('text', { x: i === days.length - 1 ? W : x + w / 2, y: H - 6, 'text-anchor': i === days.length - 1 ? 'end' : 'middle' }, date(d.day)))
	})
	return h('div.chart', s, tip, h('details', h('summary', t('Show as table')), h('table', h('tr', h('th', t('Day')), h('th.num', t('Videos')), h('th.num', t('Saved'))), days.filter((d) => d.count).reverse().map((d) => h('tr', h('td', date(d.day)), h('td.num', num(d.count)), h('td.num', gb(d.saved)))))))
}
function jobs(title, list, buttons, empty) {
	if (!list.length) return empty ? [h('h3', title), h('p.hint', empty)] : null
	const names = STATUS()
	return [h('h3', title), h('div.jobs', list.map((j) => h('div.job', h('div.what', h('div.path', j.path), j.message && h('div.hint', message(j.message)),
		j.status === 'running' && h('div.run', h('progress', { max: 100, value: j.progress }), num(j.progress) + ' %')),
	j.status !== 'running' && h('div.side', names[j.status] ?? j.status),
	h('div.side', gb(j.before) + (j.after ? ' → ' + gb(j.after) + ' (−' + pct(j.before, j.after) + ' %)' : '')),
	buttons.length ? h('div.side', buttons.map(([a, label]) => h('button', { type: 'button', onclick: async (e) => { e.target.disabled = true; const s = await act(() => api('job/' + j.id + '/' + a, {})); if (s) state = s; draw() } }, label))) : null)))]
}
const toggle = (key, title, text, before) => h('label.switch', h('input', { type: 'checkbox', checked: state.settings[key], onchange: async (e) => {
	const on = e.target.checked
	if (before && !await before(on)) { draw(); return }
	save({ [key]: on })
} }), h('span', h('b', title), text && h('small', text)))
const choice = (key, title, text, options) => h('label.field', h('b', title), text && h('small', text), h('select', { onchange: (e) => save({ [key]: +e.target.value }) },
	(options.some(([v]) => v === state.settings[key]) ? options : [[state.settings[key], num(state.settings[key])], ...options]).map(([v, label]) => h('option', { value: v, selected: v === state.settings[key] }, label))))

/* Tabs */
function home() {
	const T = state.totals, sum = (k) => (T.done?.[k] ?? 0) + (T.replaced?.[k] ?? 0), saved = sum('before') - sum('after'), held = (T.done?.before ?? 0)
	const wait = (T.queued?.before ?? 0) + (T.running?.before ?? 0), eta = stats?.speed && wait ? wait / stats.speed / 3600 : 0
	if (!sum('count') && !state.folders.length && !wait) {
		return h('div.card.start', h('h3', t('Welcome')), h('p', t('Choose a folder with videos. The app compresses them on your graphics card and shows here how much space you save. Your originals stay where they are.')), h('button.primary', { type: 'button', onclick: pick }, t('Choose a folder')))
	}
	return [
		jobs(t('Right now'), state.running, [['cancel', t('Cancel')]]),
		h('div.tiles',
			h('div.card.hero', h('small', t('Saved by compressing')), h('strong', gb(saved)), h('span', gb(sum('before')) + ' → ' + gb(sum('after')) + ' (−' + pct(sum('before'), sum('after')) + ' %)')),
			h('div.card', h('small', t('Videos compressed')), h('strong', num(sum('count'))), h('span', t('Not worth it: {n}', { n: num(T.skipped?.count ?? 0) }))),
			h('div.card', h('small', t('Waiting')), h('strong', num((T.queued?.count ?? 0) + (T.running?.count ?? 0))), h('span', eta ? (eta < 1 ? t('Less than an hour') : t('About {n} hours', { n: num(Math.ceil(eta)) })) : wait ? gb(wait) : t('All done'))),
			h('div.card', h('small', t('Failed')), h('strong', num(T.failed?.count ?? 0)), T.failed?.count ? h('button.link', { type: 'button', onclick: () => go('queue') }, t('Show')) : h('span', t('No problems')))),
		held > 0 && !state.settings.replace && h('div.note', h('span', t('The originals are still there and take up {size}. The space becomes free when you replace them and empty the trash bin.', { size: gb(held) })), h('button', { type: 'button', onclick: () => go('options') }, t('Go to replacing'))),
		stats && h('div.card', h('h3', t('Space saved per day, last 30 days')), chart(stats.days)),
		state.folders.length ? h('div.card', h('h3', t('Watched folders')), state.folders.map((f) => h('div.sum', h('b', f.path), h('span', gb(folderSaved(f))), bar(f.totals)))) : null,
		stats?.best.length ? jobs(t('Saved the most'), stats.best, []) : null,
	]
}
const folderSaved = (f) => ['done', 'replaced'].reduce((s, k) => s + (f.totals[k]?.before ?? 0) - (f.totals[k]?.after ?? 0), 0)
function folders() {
	const S = state.settings, hours = [...Array(24).keys()], always = S.fromHour === S.toHour
	const hour = (v) => new Date(2000, 0, 1, v).toLocaleTimeString(locale, { hour: 'numeric', minute: '2-digit' })
	const sel = (key) => h('select', { 'aria-label': key === 'fromHour' ? t('From') : t('To'), onchange: (e) => save({ [key]: +e.target.value }) }, hours.map((v) => h('option', { value: v, selected: S[key] === v }, hour(v))))
	return [
		h('div.row.between', h('h3', t('Watched folders')), h('button.primary', { type: 'button', onclick: pick }, '+ ' + t('Choose a folder'))),
		h('p.hint', t('Videos in these folders and their subfolders are compressed by themselves, new ones too.')),
		state.folders.length ? h('div.grid', state.folders.map((f) => h('div.card.fold', h('div.row.between', h('b.path', folderIcon(), ' ' + f.path), h('button.link', { type: 'button', 'aria-label': t('Stop watching {path}', { path: f.path }), onclick: async () => {
			if (await ask(t('Stop watching this folder?'), t('New videos in {path} will no longer be compressed. Nothing is deleted.', { path: f.path }), t('Stop watching'))) watch(state.folders.filter((x) => x !== f && !(x.user === f.user && x.path === f.path)).map((x) => [x.user, x.path]))
		} }, t('Remove'))), h('small', t('User: {name}', { name: f.user }) + ' · ' + t('Saved: {size}', { size: gb(folderSaved(f)) })), bar(f.totals)))) : h('div.card.start', h('p', t('No folder is watched yet.')), h('button.primary', { type: 'button', onclick: pick }, t('Choose a folder'))),
		h('details', h('summary', t('Folder of another user')), h('form.row', { onsubmit: (e) => { e.preventDefault(); const [u, p] = [...e.target.querySelectorAll('input')].map((i) => i.value.trim()); if (u && p) watch([...state.folders.map((f) => [f.user, f.path]), [u, p]]) } },
			h('input', { type: 'text', placeholder: t('User name'), 'aria-label': t('User name'), required: true }), h('input', { type: 'text', placeholder: '/Videos', 'aria-label': t('Folder'), required: true }), h('button', { type: 'submit' }, t('Add')))),
		h('div.row', h('button', { type: 'button', onclick: async () => { if (await act(() => api('scan', {}))) toast(t('Looking for new videos, this takes up to a minute')) } }, t('Look for new videos now'))),
		h('h3', t('Automation')),
		h('div.card',
			h('label.switch', h('input', { type: 'checkbox', checked: !always, onchange: (e) => save(e.target.checked ? { fromHour: 22, toHour: 7 } : { fromHour: 0, toHour: 0 }) }), h('span', h('b', t('Only work at certain hours')), h('small', t('For example at night, when nobody needs the server. A video that has started is finished.')))),
			!always && h('div.row.inset', t('From'), sel('fromHour'), t('To'), sel('toHour'), h('small', S.timeZone)),
			choice('waitHours', t('Start with a new video'), t('Waiting helps if you still want to edit or sort new videos.'), [[0, t('Right away')], [24, t('After one day')], [168, t('After one week')], [720, t('After one month')]]),
			choice('minSizeMb', t('Ignore videos smaller than'), null, [[0, t('Compress all')], [50, '50 MB'], [200, '200 MB'], [500, '500 MB'], [1000, '1 GB']]),
			toggle('notify', t('Tell me when everything is done'), t('You get a Nextcloud notification with the number of videos and the space saved.'))),
	]
}
function queue() {
	const S = state.sound, N = SOUND(), parts = Object.entries(N).filter(([k]) => S[k])
	return [
		jobs(t('Encoding'), state.running, [['cancel', t('Cancel')]]),
		jobs(t('Next in the queue'), state.queued, [['first', t('Do first')], ['cancel', t('Cancel')]], state.running.length ? null : t('Nothing is waiting')),
		jobs(t('Failed'), state.problems, [['retry', t('Try again')]]),
		parts.length ? [h('h3', t('Sound check')), h('div.card', h('div.legend', parts.map(([k, n]) => h('span', h('i.' + (['ok', 'added'].includes(k) ? 'good' : k === 'unchecked' ? 'skip' : 'bad')), n + ' ' + num(S[k])))),
			state.soundList.length ? h('details', { open: soundOpen, ontoggle: (e) => { soundOpen = e.target.open } }, h('summary', t('Show files')), h('table', state.soundList.map((j) => h('tr', h('td', j.out ?? j.path), h('td', (j.codecs ?? '').toUpperCase()), h('td', N[j.sound] ?? j.sound))))) : null)] : null,
		jobs(t('Recently finished'), state.recent, []),
	]
}
function options() {
	return [
		h('h3', t('Originals')),
		h('div.card', toggle('replace', t('Replace the original with the AV1 file'), t('The original moves to the Nextcloud trash bin. This also applies to files that are already compressed. When off, results go to a separate folder ending in _AV1.'),
			(on) => !on || ask(t('Replace the originals?'), t('Videos already compressed: {n}. Their originals ({size}) move to the trash bin within a few minutes. Nextcloud deletes old files from the trash bin by itself, usually after 30 days. Please play a few compressed videos on your devices first.', { n: num(state.totals.done?.count ?? 0), size: gb(state.totals.done?.before ?? 0) }), t('Replace'))),
		choice('minSaving', t('Keep the original if it saves less than'), null, [[5, '5 %'], [10, '10 %'], [15, '15 %'], [20, '20 %'], [30, '30 %']])),
		h('h3', t('Picture and sound')),
		h('div.card', choice('quality', t('Quality'), null, [[24, t('High (recommended)')], [28, t('Medium, smaller files')], [32, t('Low, smallest files')]]),
			toggle('browserSound', t('Add sound for web browsers'), t('Browsers cannot play AC3, E-AC3 and DTS: the video runs without sound. This adds a second track in AAC stereo, about 70 MB per hour. The original sound stays and remains the first choice on a TV. This also applies to files that are already compressed.'))),
	]
}

function go(name) { tab = name; try { sessionStorage.setItem('av1c-tab', name) } catch {} draw() }
function draw() {
	if (!state) return
	const w = state.worker, ok = w.online && w.gpuOk, S = state.settings
	const text = !w.online ? t('The worker is offline: files wait in the queue') : !w.gpuOk ? t('No graphics card with AV1 encoding found') : S.paused ? t('Paused') : !state.mayStart && state.totals.queued ? t('Waiting for the working hours') : t('Graphics card ready')
	const mark = h('span.mark'); mark.innerHTML = logo
	const focus = document.activeElement?.dataset?.tab
	root.replaceChildren(
		h('div.top', h('a.brand', { href: 'https://linart.club', target: '_blank', rel: 'noreferrer noopener', title: 'linart.club' }, mark, h('span', h('b', 'AV1 Compress'), h('small', 'by LINART · ' + state.version))), languages(),
			h('div.state', h('span.pill' + (ok && !S.paused ? '.ok' : ok ? '.wait' : '.bad'), h('b', text), w.gpu && ok ? h('small', w.gpu) : null), h('button', { type: 'button', onclick: () => save({ paused: !S.paused }, S.paused ? t('Running again') : t('Paused')) }, S.paused ? t('Continue') : t('Pause')))),
		!ok && h('div.note', h('span', t('The app needs a worker on a machine with a graphics card.'), w.gpu && w.online ? h('small', w.gpu) : null), h('a', { href: 'https://github.com/Vikinges/linart-av1-compress#installation', target: '_blank', rel: 'noreferrer noopener' }, t('How to set it up') + ' ↗')) || '',
		h('div.tabs', { role: 'tablist' }, TABS().map(([id, label]) => h('button', { type: 'button', role: 'tab', 'data-tab': id, 'aria-selected': String(tab === id), onclick: () => go(id) }, label, id === 'queue' && state.totals.failed?.count ? h('i.dot', num(state.totals.failed.count)) : null))),
		body = h('div.body', { role: 'tabpanel' }, ({ home, folders, queue, options }[tab] ?? home)()))
	if (focus) root.querySelector(`[data-tab="${focus}"]`)?.focus()
}
async function load(all) {
	try {
		[state, stats] = await Promise.all([api('state'), all || !stats ? api('stats') : stats])
		// Do not pull an open list or a half-typed name away
		if (!body || !body.contains(document.activeElement) || document.activeElement.tagName === 'BUTTON') draw()
	} catch (e) { if (!state) root.replaceChildren(h('p', t('That did not work: {error}', { error: e.message }))) }
}
function start() {
	root = document.getElementById('av1c')
	if (!root) return
	try { setLang(localStorage.getItem('av1c-lang')) } catch { setLang(null) }
	try { tab = sessionStorage.getItem('av1c-tab') || 'home' } catch {}
	load(true)
	let n = 0
	setInterval(() => { if (!document.hidden) load(++n % 8 === 0) }, 15000)
}
document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start()
