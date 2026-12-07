/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type * as packagesModule from '../services/packages.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const packagesApi = vi.hoisted(() => ({ list: vi.fn(), accept: vi.fn(), reject: vi.fn(), transmittalUrl: vi.fn(() => '/x') }))
const showSuccess = vi.hoisted(() => vi.fn())
vi.mock('../services/packages.ts', async (importOriginal) => ({ ...(await importOriginal<typeof packagesModule>()), packagesApi }))
vi.mock('../services/api.ts', () => ({ downloadFile: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess }))

const { default: PackagesTab } = await import('./PackagesTab.vue')

const project = (roles: string[]) => ({ id: 7, code: 'OBR9', name: 'Obra', roles, teams: [], mode: 'iso', status: 'active' }) as never

const actions = (over: Record<string, boolean> = {}) => ({ edit: false, submit: false, delete: false, authorize: false, accept: false, reject: false, report: true, ...over })
function pkg(status: string, a = actions()) {
	return {
		id: 5,
		title: 'Entrega 1',
		milestone: null,
		status,
		createdBy: 'coord1',
		createdByName: 'Coord',
		createdAt: 1,
		submittedAt: 1,
		authorizedBy: null,
		authorizedByName: null,
		authorizedAt: null,
		authorizeComment: null,
		decidedBy: null,
		decidedByName: null,
		decidedAt: null,
		decisionComment: null,
		rejectStage: null,
		error: null,
		actions: a,
		items: [{ id: 1, containerId: 3, containerName: 'OBR9-ARQ-0001', title: 'Planta', teamCode: 'ARQ', revNumber: 1, revCode: 'S01', sha256: 'abc', size: 5, publishedRev: null, publishedCode: null }],
	}
}

describe('PackagesTab', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		document.body.innerHTML = ''
	})

	it('shows only the actions the server allows and hides "New package" from the appointing party', async () => {
		packagesApi.list.mockResolvedValue({ items: [pkg('authorized', actions({ accept: true, reject: true }))], candidates: [] })
		const w = mount(PackagesTab, { props: { project: project(['appointing']), isAdmin: false } })
		await flushPromises()
		const buttons = w.findAll('button').map((b) => b.text())
		expect(buttons).toContain('Accept and publish')
		expect(buttons).toContain('Reject')
		expect(buttons).not.toContain('Authorize')
		expect(buttons).not.toContain('New package')
		expect(w.text()).toContain('OBR9-ARQ-0001')
		expect(w.text()).toContain('S01')
	})

	it('offers "New package" to the lead supplier and shows the server error', async () => {
		packagesApi.list.mockRejectedValue(new Error('Sem acesso'))
		const w = mount(PackagesTab, { props: { project: project(['lead']), isAdmin: false } })
		await flushPromises()
		expect(w.findAll('button').map((b) => b.text())).toContain('New package')
		expect(w.text()).toContain('Sem acesso')
	})

	it('confirms an acceptance with the matching message, not the dialog default', async () => {
		packagesApi.list.mockResolvedValue({ items: [pkg('authorized', actions({ accept: true, reject: true }))], candidates: [] })
		packagesApi.accept.mockResolvedValue(pkg('accepted'))
		const w = mount(PackagesTab, { props: { project: project(['appointing']), isAdmin: false }, attachTo: document.body })
		await flushPromises()
		await w.find('[data-cy="package-accept"]').trigger('click')
		await flushPromises()
		const confirm = document.body.querySelector('[data-cy="package-confirm"]') as HTMLButtonElement
		expect(confirm).not.toBeNull()
		confirm.click()
		await flushPromises()
		expect(packagesApi.accept).toHaveBeenCalledWith(7, 5, '')
		expect(showSuccess).toHaveBeenCalledWith('Accept and publish')
		w.unmount()
	})
})
