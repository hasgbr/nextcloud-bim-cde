/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Permissions, Project } from '../types.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))
vi.mock('@nextcloud/auth', () => ({ getCurrentUser: () => ({ uid: 'gestor1', displayName: 'Gestor 1' }) }))
const api = vi.hoisted(() => ({ permissions: vi.fn(), members: vi.fn(async () => []), access: vi.fn(), setRule: vi.fn(), removeRule: vi.fn(), setAreaPermission: vi.fn() }))
vi.mock('../services/api.ts', () => ({ api }))

const { default: PermissionsTab } = await import('./PermissionsTab.vue')

function project(mode: 'iso' | 'legacy'): Project {
	return {
		id: 7,
		code: 'OBR1',
		name: 'Obra',
		description: null,
		status: 'active',
		mode,
		createdAt: 0,
		createdBy: 'gestor1',
		mask: mode === 'legacy',
		roles: ['admin'],
		teams: [{ id: 1, code: 'ELE', name: 'Elétrica', organization: null }],
	}
}

describe('PermissionsTab', () => {
	it('obra ISO: matriz papel × área vinda do servidor', async () => {
		const iso: Permissions = {
			mode: 'iso',
			mask: false,
			rules: [],
			structural: [],
			columns: [{ key: 'shared', path: 'Obra/01_COMPARTILHADO' }, { key: 'wip_own', path: 'WIP/<…>' }],
			rows: [{ role: 'team_member', cells: [1, 15] }, { role: 'reader', cells: [null, null] }],
		}
		api.permissions.mockResolvedValue(iso)
		const w = mount(PermissionsTab, { props: { project: project('iso'), isAdmin: false } })
		await flushPromises()
		const rows = w.findAll('table.bimcde-matrix tbody tr').map((r) => r.findAll('th,td').map((c) => c.text()))
		expect(rows).toEqual([
			['Task team member', 'read', 'read, change, create, delete'],
			['Reader', 'no access', 'no access'],
		])
		expect(w.text()).toContain('Obra/01_COMPARTILHADO')
	})

	it('obra legada: regras; só o administrador remove e cria', async () => {
		const legacy: Permissions = {
			mode: 'legacy',
			mask: true,
			columns: [],
			rows: [],
			structural: ['ELE'],
			rules: [{ subject: 'team:ELE', path: 'ELE', permissions: 'rwcd' }],
		}
		api.permissions.mockResolvedValue(legacy)
		const admin = mount(PermissionsTab, { props: { project: project('legacy'), isAdmin: true } })
		await flushPromises()
		expect(admin.text()).toContain('Team ELE')
		expect(admin.text()).toContain('read, change, create, delete')
		expect(admin.text()).toContain('The storage mask is enabled')
		expect(admin.findAll('button').some((b) => b.text() === 'Remove')).toBe(true)
		expect(admin.text()).toContain('New rule')

		const member = mount(PermissionsTab, { props: { project: project('legacy'), isAdmin: false } })
		await flushPromises()
		expect(member.findAll('button').some((b) => b.text() === 'Remove')).toBe(false)
		expect(member.text()).not.toContain('New rule')
	})

	const editable: Permissions = {
		mode: 'iso',
		mask: false,
		rules: [],
		structural: [],
		sensitive: ['shared', 'published', 'archived', 'wip_other'],
		columns: [{ key: 'mgmt', path: 'Obra/00_GESTAO' }, { key: 'published', path: 'Obra/02_PUBLICADO' }],
		rows: [
			{ role: 'admin', cells: [15, 1], levels: ['write', 'read'], options: [[], ['read', 'write']] },
			{ role: 'team_member', cells: [1, 1], levels: ['read', 'read'], options: [['read', 'write'], ['read', 'write']] },
		],
	}

	it('obra ISO: só o administrador vê as células editáveis', async () => {
		api.permissions.mockResolvedValue(editable)
		const member = mount(PermissionsTab, { props: { project: project('iso'), isAdmin: false } })
		await flushPromises()
		expect(member.findAll('select')).toHaveLength(0)

		const admin = mount(PermissionsTab, { props: { project: project('iso'), isAdmin: true } })
		await flushPromises()
		expect(admin.findAll('select')).toHaveLength(3)
		expect(admin.find('[data-cy="cell-admin-mgmt"]').exists()).toBe(false)
	})

	it('Gestão muda sem diálogo', async () => {
		api.permissions.mockResolvedValue(editable)
		api.setAreaPermission.mockResolvedValue(editable)
		const w = mount(PermissionsTab, { props: { project: project('iso'), isAdmin: true }, attachTo: document.body })
		await flushPromises()
		await w.find('[data-cy="cell-team_member-mgmt"]').setValue('write')
		await flushPromises()
		expect(api.setAreaPermission).toHaveBeenCalledWith(7, { role: 'team_member', area: 'mgmt', level: 'write', confirmed: false })
		w.unmount()
	})

	it('área sensível só muda depois da confirmação expressa', async () => {
		api.setAreaPermission.mockClear()
		api.permissions.mockResolvedValue(editable)
		api.setAreaPermission.mockResolvedValue(editable)
		const w = mount(PermissionsTab, { props: { project: project('iso'), isAdmin: true }, attachTo: document.body })
		await flushPromises()
		await w.find('[data-cy="cell-team_member-published"]').setValue('write')
		await flushPromises()
		expect(api.setAreaPermission).not.toHaveBeenCalled()
		expect(document.body.textContent).toContain('Change a protected area?')
		const confirm = document.querySelector('[data-cy="sensitive-confirm"]') as HTMLButtonElement
		expect(confirm.disabled).toBe(true)
		;(document.querySelector('[data-cy="sensitive-confirm-check"] input, input[type="checkbox"]') as HTMLInputElement).click()
		await flushPromises()
		expect(confirm.disabled).toBe(false)
		confirm.click()
		await flushPromises()
		expect(api.setAreaPermission).toHaveBeenCalledWith(7, { role: 'team_member', area: 'published', level: 'write', confirmed: true })
		w.unmount()
	})
})
