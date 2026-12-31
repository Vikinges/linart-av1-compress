/*
 * SPDX-FileCopyrightText: 2026 LinArt Labs, Vladimir Linartas <vladimir@linart.club>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { registerFileAction } from '@nextcloud/files'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
const icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm1 2v10h14V7H5zm3 5 3-3v2h2V9l3 3-3 3v-2h-2v2z"/></svg>'
const app = 'av1compress'
function toast(msg, bad) {
	const T = window.OCP?.Toast
	if (T) return bad ? T.error(msg) : T.success(msg)
	const d = document.createElement('div')
	d.textContent = msg
	d.setAttribute('role', 'status')
	d.style.cssText = 'position:fixed;top:60px;inset-inline-end:20px;z-index:10000;padding:12px 18px;border-radius:8px;background:var(--color-main-background);color:var(--color-main-text);box-shadow:0 2px 10px var(--color-box-shadow)'
	document.body.append(d)
	setTimeout(() => d.remove(), 6000)
}
async function send(nodes) {
	try {
		const r = await fetch(generateUrl('/apps/av1compress/api/enqueue'), { method: 'POST',
			headers: { 'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken },
			body: JSON.stringify({ ids: nodes.map((n) => Number(n.id ?? n.fileid)) }) })
		if (!r.ok) throw new Error(r.status)
		const j = await r.json()
		if (!j.added) toast(t(app, 'Nothing to add: already in the queue, already compressed, or not your file'))
		else if (!j.worker.online || !j.worker.gpuOk) toast(t(app, 'Added to the queue, but no graphics card is available right now'), true)
		else toast(t(app, 'Added to the AV1 queue: {n}', { n: j.added }))
		return true
	} catch (e) {
		toast(t(app, 'Could not add to the AV1 queue'), true)
		return false
	}
}
registerFileAction({
	id: 'av1compress',
	displayName: () => t(app, 'Compress to AV1'),
	iconSvgInline: () => icon,
	order: 60,
	enabled: ({ nodes, view }) => nodes.length > 0 && view?.id !== 'trashbin' && nodes.every((n) => n.type === 'folder' || (n.mime?.startsWith('video/') && !n.basename.endsWith('.AV1.mkv'))),
	exec: async ({ nodes }) => { await send(nodes); return null },
	execBatch: async ({ nodes }) => { await send(nodes); return nodes.map(() => null) },
})
