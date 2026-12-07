/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type * as reviewsModule from '../services/reviews.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ fileContext: vi.fn() }))
const reviews = vi.hoisted(() => ({ containerOfFile: vi.fn() }))
vi.mock('../services/api.ts', () => ({ api }))
vi.mock('../services/reviews.ts', async (orig) => ({ ...(await orig<typeof reviewsModule>()), containerOfFile: reviews.containerOfFile }))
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
		reviews.containerOfFile.mockReset()
		reviews.containerOfFile.mockResolvedValue({ container: null, history: [] })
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

	it('mostra o estado, os metadados e a linha do tempo do contêiner', async () => {
		api.fileContext.mockResolvedValue({ ...inProject, area: 'shared', roles: ['lead'] })
		reviews.containerOfFile.mockResolvedValue({
			container: { id: 3, containerId: 'OBR1-ELE-ZZ-ZZ-M3-E-0001', teamId: 1, state: 'shared', code: 'S02', label: 'S02 — Shared', title: 'Planta', suitabilityCode: 'coordination', suitabilityLabel: 'For coordination', classificationCode: null, description: null, wipVersion: 0, sharedRev: 2, teamCode: 'ELE', teamName: 'Elétrica', wipFileId: null, sharedFileId: 20 },
			history: [
				{ id: 2, decision: 'approved', code: 'S02', revNumber: 2, versionNumber: 0, actor: 'lider', actorName: 'Líder ELE', at: 1796600000, comment: 'ok', changes: [], sha256: 'a'.repeat(64), size: 2048, fileId: 20 },
				{ id: 1, decision: 'rejected', code: 'S01', revNumber: 1, versionNumber: 0, actor: 'gone', actorName: null, at: 1796500000, comment: 'cotas erradas', changes: ['Corrigir as cotas'], sha256: null, size: null, fileId: null },
			],
		})
		const w = mount(SidebarTab, { props: { node: { fileid: 12 }, active: true } })
		await flushPromises()
		expect(reviews.containerOfFile).toHaveBeenCalledWith(12)
		expect(w.find('[data-cy="container-state"]').text()).toBe('S02 — Shared')
		expect(w.text()).toContain('For coordination')
		const rows = w.findAll('[data-cy="container-history"] > li')
		expect(rows).toHaveLength(2)
		expect(rows[0].text()).toContain('Líder ELE')
		expect(rows[0].text()).toContain('SHA-256 aaaaaaaaaaaa…')
		expect(rows[0].find('a').attributes('href')).toBe('/apps/files/files/20')
		expect(rows[1].text()).toContain('Removed user')
		expect(rows[1].text()).toContain('Corrigir as cotas')
		expect(rows[1].find('a').exists()).toBe(false)
	})

	it('não mostra o histórico quando o arquivo ainda não é um contêiner', async () => {
		api.fileContext.mockResolvedValue(inProject)
		const w = mount(SidebarTab, { props: { node: { fileid: 12 }, active: true } })
		await flushPromises()
		expect(w.find('[data-cy="container-meta"]').exists()).toBe(false)
	})
})
