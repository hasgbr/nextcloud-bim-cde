/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ list: vi.fn(), containers: vi.fn(), checklist: vi.fn(), approve: vi.fn(), saveChecklist: vi.fn(), reject: vi.fn(), cancel: vi.fn(), withdraw: vi.fn(), setSelfApproval: vi.fn(), contentUrl: vi.fn() }))
vi.mock('../services/reviews.ts', async (orig) => ({ ...(await orig<object>()), reviewsApi: api }))
vi.mock('../services/api.ts', () => ({ downloadFile: vi.fn(), ApiError: class extends Error {} }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { default: ReviewsTab } = await import('./ReviewsTab.vue')

const project = { id: 7, code: 'OBR9', name: 'Obra', roles: ['team_lead'], teams: [], mode: 'iso', status: 'active' } as never
const item = (key: string, category: string, required: boolean) => ({ key, category, categoryLabel: category, label: `Criterion ${key}`, required, enabled: true, custom: false, text: null })
const config = {
	ifcSchemas: [],
	knownSchemas: ['IFC4'],
	categories: [{ key: 'cde', label: 'CDE' }, { key: 'completeness', label: 'Completeness' }],
	items: [item('cde_metadata', 'cde', true), item('completeness_scope', 'completeness', false)],
}
function review(over: object = {}) {
	return {
		id: 5,
		containerId: 1,
		status: 'pending',
		containerCode: 'A-1',
		title: null,
		teamCode: 'ARQ',
		teamName: 'Arq',
		suitabilityCode: 'coordination',
		targetCode: 'C01',
		sha256: 'x',
		size: 1,
		submittedBy: 'arq1',
		submittedAt: 1,
		decidedBy: null,
		decidedAt: null,
		comment: null,
		error: null,
		processing: false,
		canApprove: true,
		canReject: true,
		canCancel: false,
		canView: false,
		blockers: [],
		checklistResult: { automatic: [{ key: 'name', ok: true, blocking: false }, { key: 'ifc_schema', ok: true, blocking: false, found: ['IFC4'], readable: true }] },
		...over,
	}
}

/**
 * @param w componente montado
 */
async function openApproval(w: ReturnType<typeof mount>): Promise<void> {
	await w.find('[data-cy=review-approve]').trigger('click')
	await flushPromises()
}

describe('ReviewsTab approval checklist', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		api.containers.mockResolvedValue({ items: [] })
		api.checklist.mockResolvedValue(config)
		api.list.mockResolvedValue({ items: [review()], allow_self_approval: false })
		api.approve.mockResolvedValue(review({ status: 'approved' }))
	})

	it('shows the automatic checks and keeps approval disabled until a required criterion is confirmed', async () => {
		const w = mount(ReviewsTab, { props: { project, isAdmin: false }, attachTo: document.body })
		await flushPromises()
		await openApproval(w)
		const body = document.body.textContent ?? ''
		expect(body).toContain('IFC schema: IFC4')
		expect(body).toContain('Criterion cde_metadata')
		const confirm = document.body.querySelector<HTMLButtonElement>('[data-cy=review-confirm]')!
		expect(confirm.disabled).toBe(true)
		document.body.querySelector<HTMLInputElement>('[data-cy=criterion-cde_metadata]')!.click()
		await flushPromises()
		expect(confirm.disabled).toBe(false)
		confirm.click()
		await flushPromises()
		expect(api.approve).toHaveBeenCalledWith(7, 5, '', ['cde_metadata'])
		w.unmount()
	})

	it('shows what blocks the approval and does not allow confirming', async () => {
		api.list.mockResolvedValue({ items: [review({ blockers: ['The IFC schema is not accepted.'] })], allow_self_approval: false })
		api.checklist.mockResolvedValue({ ...config, items: [] })
		const w = mount(ReviewsTab, { props: { project, isAdmin: false }, attachTo: document.body })
		await flushPromises()
		await openApproval(w)
		expect(document.body.querySelector('[data-cy=review-blocker]')?.textContent).toContain('not accepted')
		expect(document.body.querySelector<HTMLButtonElement>('[data-cy=review-confirm]')!.disabled).toBe(true)
		w.unmount()
	})

	it('offers the checklist settings only to the administrator', async () => {
		const w = mount(ReviewsTab, { props: { project, isAdmin: false } })
		await flushPromises()
		expect(w.find('[data-cy=checklist-settings]').exists()).toBe(false)
		const a = mount(ReviewsTab, { props: { project, isAdmin: true } })
		await flushPromises()
		expect(a.find('[data-cy=checklist-settings]').exists()).toBe(true)
		expect(a.findAll('[data-cy=checklist-row]')).toHaveLength(2)
	})

	it('saves the configuration with the required flags and the accepted schemas', async () => {
		api.saveChecklist.mockResolvedValue({ ...config, ifcSchemas: ['IFC4'] })
		const a = mount(ReviewsTab, { props: { project, isAdmin: true } })
		await flushPromises()
		await a.find('[data-cy=schema-IFC4]').setValue(true)
		await a.find('[data-cy=checklist-save]').trigger('click')
		await flushPromises()
		expect(api.saveChecklist).toHaveBeenCalledWith(7, expect.objectContaining({ ifc_schemas: ['IFC4'], items: expect.arrayContaining([expect.objectContaining({ key: 'cde_metadata', required: true, enabled: true })]) }))
	})
})
