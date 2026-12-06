/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ fileContext: vi.fn() }))
vi.mock('../services/api.ts', () => ({ api }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => p }))

import SidebarTab from './SidebarTab.vue'

const inProject = {
	inProject: true,
	project: { id: 7, code: 'OBR1', name: 'Obra Exemplo', mode: 'iso' },
	area: 'wip',
	team: { code: 'ELE', name: 'Elétrica' },
	roles: ['team_member'],
	permissions: 31,
	canWrite: true,
	isDir: false,
	name: 'a.txt',
}

describe('SidebarTab', () => {
	beforeEach(() => {
		api.fileContext.mockReset()
	})

	it('mostra obra, área, equipe e acesso', async () => {
		api.fileContext.mockResolvedValue(inProject)
		const w = mount(SidebarTab, { props: { node: { fileid: 12 }, active: true } })
		await flushPromises()
		expect(api.fileContext).toHaveBeenCalledWith(12)
		expect(w.text()).toContain('OBR1 – Obra Exemplo')
		expect(w.text()).toContain('ELE – Elétrica')
		expect(w.find('a').attributes('href')).toBe('/apps/bimcde/#/projects/7')
	})

	it('estado vazio fora de obra', async () => {
		api.fileContext.mockResolvedValue({ ...inProject, inProject: false, project: null, area: null, team: null, roles: [] })
		const w = mount(SidebarTab, { props: { node: { fileid: 1 }, active: true } })
		await flushPromises()
		expect(w.text()).toContain('Outside a CDE project')
		expect(w.find('dl').exists()).toBe(false)
	})

	it('não consulta o servidor enquanto a aba está inativa, e consulta ao ativar', async () => {
		api.fileContext.mockResolvedValue(inProject)
		const w = mount(SidebarTab, { props: { node: { fileid: 3 }, active: false } })
		await flushPromises()
		expect(api.fileContext).not.toHaveBeenCalled()
		await w.setProps({ active: true })
		await flushPromises()
		expect(api.fileContext).toHaveBeenCalledTimes(1)
	})

	it('mostra o erro do servidor', async () => {
		api.fileContext.mockRejectedValue(new Error('File not found.'))
		const w = mount(SidebarTab, { props: { node: { fileid: 9 }, active: true } })
		await flushPromises()
		expect(w.text()).toContain('File not found.')
	})
})
