/*
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
const A = 'av1compress'
const $ = (id) => document.getElementById('av1c-' + id)
const gb = (b) => (b / 1e9).toFixed(b < 1e10 ? 2 : 1) + ' GB'
async function api(path, body) {
	const r = await fetch(generateUrl('/apps/av1compress/api/' + path), { method: body === undefined ? 'GET' : 'POST',
		headers: { 'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken },
		body: body === undefined ? undefined : JSON.stringify(body) })
	if (!r.ok) throw new Error('HTTP ' + r.status)
	return r.json()
}
const names = () => ({ queued: t(A, 'Waiting'), running: t(A, 'Encoding'), done: t(A, 'Done'), replaced: t(A, 'Replaced'), skipped: t(A, 'Skipped'), failed: t(A, 'Failed'), cancelled: t(A, 'Cancelled') })
function table(title, list, buttons) {
	if (!list.length) return []
	const h = document.createElement('h3'); h.textContent = title
	const tb = document.createElement('table')
	for (const j of list) {
		const tr = tb.insertRow()
		const n = tr.insertCell(); n.textContent = j.path
		if (j.message) { const m = document.createElement('div'); m.className = 'msg'; m.textContent = j.message; n.append(m) }
		const s = tr.insertCell(); s.className = 'num'
		if (j.status === 'running') { const p = document.createElement('progress'); p.max = 100; p.value = j.progress; s.append(p, ' ' + j.progress + ' %') } else s.textContent = names()[j.status] ?? j.status
		const z = tr.insertCell(); z.className = 'num'
		z.textContent = gb(j.before) + (j.after ? ' → ' + gb(j.after) + ' (−' + Math.round(100 - j.after * 100 / j.before) + ' %)' : '')
		const b = tr.insertCell(); b.className = 'num'
		for (const [act, label] of buttons) {
			const x = document.createElement('button'); x.type = 'button'; x.textContent = label
			x.onclick = async () => { x.disabled = true; show(await api('job/' + j.id + '/' + act, {})) }
			b.append(x)
		}
	}
	return [h, tb]
}
const soundNames = () => ({ ok: t(A, 'Sound plays in web browsers'), added: t(A, 'Browser sound added'), browser: t(A, 'No sound in web browsers'), none: t(A, 'No sound track'), silent: t(A, 'Sound track is silent'), broken: t(A, 'Sound is damaged'), addfail: t(A, 'Browser sound could not be added'), unchecked: t(A, 'Not checked yet') })
let open = false
function sound(s) {
	const S = s.sound, N = soundNames()
	const parts = Object.entries(N).filter(([k]) => S[k]).map(([k, n]) => n + ': ' + S[k])
	if (!parts.length) return []
	const h = document.createElement('h3'); h.textContent = t(A, 'Sound check')
	const p = document.createElement('p'); p.textContent = parts.join(' · ')
	if (!s.soundList.length) return [h, p]
	const d = document.createElement('details'); d.open = open; d.ontoggle = () => { open = d.open }
	const c = document.createElement('summary'); c.textContent = t(A, 'Show files')
	const tb = document.createElement('table')
	for (const j of s.soundList) {
		const tr = tb.insertRow()
		tr.insertCell().textContent = j.out ?? j.path
		const a = tr.insertCell(); a.className = 'num'; a.textContent = (j.codecs ?? '').toUpperCase()
		const b = tr.insertCell(); b.textContent = N[j.sound] ?? j.sound
	}
	d.append(c, tb)
	return [h, p, d]
}
let filled = false
function show(s) {
	if (!filled) {
		$('replace').checked = s.settings.replace; $('paused').checked = s.settings.paused; $('sound').checked = s.settings.browserSound
		$('quality').value = s.settings.quality; $('min').value = s.settings.minSaving; $('watch').value = s.settings.watch
		filled = true
	}
	const w = s.worker, ok = w.online && w.gpuOk
	$('worker').className = 'av1c-badge ' + (ok ? 'ok' : 'bad')
	$('worker').textContent = !w.online ? t(A, 'The worker is offline: files wait in the queue') : (w.gpuOk ? t(A, 'Graphics card ready') : t(A, 'No graphics card with AV1 encoding found')) + (w.gpu ? ': ' + w.gpu : '')
	$('help').hidden = ok
	const T = s.totals, sum = (k) => (T.done?.[k] ?? 0) + (T.replaced?.[k] ?? 0)
	$('totals').textContent = Object.entries(names()).filter(([k]) => T[k]).map(([k, n]) => n + ': ' + T[k].count).join(' · ')
		+ (sum('count') ? ' — ' + gb(sum('before')) + ' → ' + gb(sum('after')) : '')
	$('soundbox').replaceChildren(...sound(s))
	$('lists').replaceChildren(
		...table(t(A, 'Encoding'), s.running, [['cancel', t(A, 'Cancel')]]),
		...table(t(A, 'Failed'), s.problems, [['retry', t(A, 'Try again')]]),
		...table(t(A, 'Next in the queue'), s.queued, [['first', t(A, 'Do first')], ['cancel', t(A, 'Cancel')]]),
		...table(t(A, 'Recently finished'), s.recent, []))
}
function start() {
	if (!$('form')) return
	$('form').onsubmit = async (e) => {
		e.preventDefault()
		filled = false
		show(await api('settings', { replace: $('replace').checked, paused: $('paused').checked, browserSound: $('sound').checked, quality: +$('quality').value, minSaving: +$('min').value, watch: $('watch').value }))
		$('saved').hidden = false; setTimeout(() => { $('saved').hidden = true }, 3000)
	}
	const load = () => api('state').then(show).catch((e) => { $('worker').className = 'av1c-badge bad'; $('worker').textContent = e.message })
	load(); setInterval(() => { if (!document.hidden) load() }, 15000)
}
document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start()
