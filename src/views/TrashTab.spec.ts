/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ trash: vi.fn(), restoreTrash: vi.fn() }))
vi.mock('../services/api.ts', () => ({ api }))

const { default: TrashTab } = await import('./TrashTab.vue')

const project = { id: 7, code: 'OBR9', name: 'Obra', roles: ['team_lead'], teams: [], mode: 'iso', status: 'active' } as never

const item = { trashName: 'a.txt.d1', fileId: 42, name: 'a.txt', path: 'WIP/ELE/sub/a.txt', team: 'ELE', isDir: false, size: 1, mime: 'text/plain', deletedAt: 1, deletedBy: { uid: 'ele1', name: 'Ele Um' } }

describe('TrashTab', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('lista os itens e pede a restauração só do item clicado', async () => {
		api.trash.mockResolvedValue({ available: true, total: 1, items: [item] })
		api.restoreTrash.mockResolvedValue({ queued: true })
		const w = mount(TrashTab, { props: { project } })
		await flushPromises()
		expect(w.text()).toContain('a.txt')
		expect(w.text()).toContain('WIP/ELE/sub')
		expect(w.text()).toContain('Ele Um')
		await w.findAll('button').find((b) => b.text() === 'Restore')!.trigger('click')
		await flushPromises()
		expect(api.restoreTrash).toHaveBeenCalledWith(7, { trashName: 'a.txt.d1', fileId: 42 })
		expect(w.text()).toContain('Restore requested')
	})

	it('avisa quando o app da lixeira está desativado e mostra o erro do servidor', async () => {
		api.trash.mockResolvedValue({ available: false, total: 0, items: [] })
		const w = mount(TrashTab, { props: { project } })
		await flushPromises()
		expect(w.text()).toContain('trash bin app is disabled')

		api.trash.mockRejectedValue(new Error('Sem acesso'))
		const w2 = mount(TrashTab, { props: { project } })
		await flushPromises()
		expect(w2.text()).toContain('Sem acesso')
	})
})
