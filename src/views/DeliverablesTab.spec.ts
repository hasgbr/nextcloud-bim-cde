/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ plan: vi.fn(), create: vi.fn(), update: vi.fn(), remove: vi.fn(), import: vi.fn() }))
vi.mock('../services/deliverables.ts', async (orig) => ({ ...(await orig<object>()), deliverablesApi: api }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { default: DeliverablesTab } = await import('./DeliverablesTab.vue')

const project = { id: 7, code: 'OBR9', name: 'Obra', roles: ['admin'], teams: [], mode: 'iso', status: 'active' } as never
const counts = (o: object) => ({ total: 0, delivered: 0, late: 0, overdue: 0, pending: 0, ...o })
const item = (o: object) => ({ id: 1, teamId: 1, teamCode: 'ARQ', containerId: 'OBR9-ARQ-ZZ-ZZ-M3-A-0001', title: 'Planta', milestone: 'M1', dueDate: '2099-01-01', responsible: null, targetState: 'shared', status: 'pending', deliveredAt: null, late: false, ...o })
function plan(o: object = {}) {
	return {
		items: [item({}), item({ id: 2, teamId: 2, teamCode: 'ELE', containerId: 'OBR9-ELE-ZZ-ZZ-M3-A-0002', status: 'delivered', deliveredAt: '2099-01-01' })],
		indicators: { total: counts({ total: 2, delivered: 1, pending: 1 }), byMilestone: [{ milestone: 'M1', ...counts({ total: 2, delivered: 1, pending: 1 }) }], byTeam: [] },
		teams: [{ id: 1, code: 'ARQ', name: 'Arquitetura', canEdit: true }, { id: 2, code: 'ELE', name: 'Elétrica', canEdit: false }],
		canEdit: true,
		canSeeAll: true,
		today: '2026-12-07',
		...o,
	}
}

describe('DeliverablesTab', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		api.plan.mockResolvedValue(plan())
	})

	it('shows the indicators, the milestone table and every item', async () => {
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		expect(w.find('[data-cy=dl-indicators]').text()).toContain('2')
		expect(w.find('[data-cy=dl-milestones]').text()).toContain('M1')
		expect(w.findAll('[data-cy=dl-row]')).toHaveLength(2)
		expect(w.findAll('[data-cy=dl-row]')[1].attributes('data-status')).toBe('delivered')
	})

	it('only offers edit and remove for the teams the user can edit', async () => {
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		const rows = w.findAll('[data-cy=dl-row]')
		expect(rows[0].find('[data-cy=dl-edit]').exists()).toBe(true)
		expect(rows[1].find('[data-cy=dl-edit]').exists()).toBe(false)
	})

	it('hides the editing tools from read-only users but keeps the export', async () => {
		api.plan.mockResolvedValue(plan({ canEdit: false, canSeeAll: false, teams: [{ id: 1, code: 'ARQ', name: 'Arquitetura', canEdit: false }] }))
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		expect(w.find('[data-cy=dl-add]').exists()).toBe(false)
		expect(w.find('[data-cy=dl-file]').exists()).toBe(false)
		expect(w.find('[data-cy=dl-export-csv]').exists()).toBe(true)
	})

	it('filters by team', async () => {
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		await w.find('[data-cy=dl-team-filter]').setValue('ELE')
		expect(w.findAll('[data-cy=dl-row]')).toHaveLength(1)
	})

	it('shows an empty state when nothing is planned', async () => {
		api.plan.mockResolvedValue(plan({ items: [] }))
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		expect(w.find('[data-cy=dl-table]').exists()).toBe(false)
	})

	it('shows the server error', async () => {
		api.plan.mockRejectedValue(new Error('Nope'))
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		expect(w.text()).toContain('Nope')
	})

	it('removes an item and reloads', async () => {
		api.remove.mockResolvedValue({})
		const w = mount(DeliverablesTab, { props: { project } })
		await flushPromises()
		await w.find('[data-cy=dl-delete]').trigger('click')
		await flushPromises()
		expect(api.remove).toHaveBeenCalledWith(7, 1)
		expect(api.plan).toHaveBeenCalledTimes(2)
	})
})
