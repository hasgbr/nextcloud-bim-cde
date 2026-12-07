/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const archive = vi.hoisted(() => ({ retention: vi.fn(), setRetention: vi.fn(), closure: vi.fn(), archive: vi.fn(), close: vi.fn() }))
const reviews = vi.hoisted(() => ({ containers: vi.fn() }))
vi.mock('../services/archive.ts', async (orig) => ({ ...(await orig<object>()), archiveApi: archive }))
vi.mock('../services/reviews.ts', () => ({ reviewsApi: reviews }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { default: ArchiveTab } = await import('./ArchiveTab.vue')

const project = { id: 7, code: 'OBR9', name: 'Obra', roles: ['admin'], teams: [], mode: 'iso', status: 'active' } as never
const retention = { years: 5, warnDays: 90, expiring: 1, expired: 1, items: [{ id: 1, containerId: 'A-1', title: 'Planta', teamCode: 'ARQ', archivedAt: 0, expiresAt: 100, status: 'expired' }] }
const closure = { canClose: false, closed: false, blockers: ['2 reviews are pending'], counts: {}, closure: null }

describe('ArchiveTab', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		archive.retention.mockResolvedValue(retention)
		archive.closure.mockResolvedValue(closure)
		reviews.containers.mockResolvedValue({ items: [{ id: 9, containerId: 'B-2', teamId: 1, state: 'published', code: 'P01', label: 'Published', title: null }] })
	})

	it('shows the retention alerts and the archived containers', async () => {
		const w = mount(ArchiveTab, { props: { project, isAdmin: true } })
		await flushPromises()
		expect(w.find('[data-cy=retention-expired]').exists()).toBe(true)
		expect(w.find('[data-cy=retention-expiring]').exists()).toBe(true)
		expect(w.find('[data-cy=retention-table]').text()).toContain('A-1')
	})

	it('lists the blockers and keeps closing disabled', async () => {
		const w = mount(ArchiveTab, { props: { project, isAdmin: true } })
		await flushPromises()
		expect(w.text()).toContain('2 reviews are pending')
		expect(w.find('[data-cy=close-start]').attributes('disabled')).toBeDefined()
	})

	it('hides the admin actions from the team lead', async () => {
		const w = mount(ArchiveTab, { props: { project: { ...(project as object), roles: ['team_lead'] } as never, isAdmin: false } })
		await flushPromises()
		expect(archive.closure).not.toHaveBeenCalled()
		expect(w.find('[data-cy=archive-start]').exists()).toBe(false)
		expect(w.find('[data-cy=retention-save]').exists()).toBe(false)
	})

	it('saves the retention period', async () => {
		archive.setRetention.mockResolvedValue({ ...retention, years: 10 })
		const w = mount(ArchiveTab, { props: { project, isAdmin: true } })
		await flushPromises()
		await w.find('[data-cy=retention-save]').trigger('click')
		await flushPromises()
		expect(archive.setRetention).toHaveBeenCalledWith(7, 5)
	})
})
