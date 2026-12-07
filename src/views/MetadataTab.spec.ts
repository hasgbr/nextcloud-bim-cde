/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ import: vi.fn() }))
const download = vi.hoisted(() => vi.fn())
vi.mock('../services/metadata.ts', async (orig) => ({ ...(await orig<object>()), metadataApi: api }))
vi.mock('../services/api.ts', async (orig) => ({ ...(await orig<object>()), downloadFile: download }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { default: MetadataTab } = await import('./MetadataTab.vue')

const project = { id: 7, code: 'OBR9', name: 'Obra', roles: ['admin'], teams: [], mode: 'iso', status: 'active' } as never
function report(o: object = {}) {
	return {
		dryRun: true,
		applied: false,
		changed: 1,
		unchanged: 0,
		errors: 0,
		rows: [{ line: 2, action: 'update', containerId: 'OBR9-ARQ-ZZ-ZZ-M3-A-0001', changes: [{ field: 'title', from: 'A', to: 'B' }], messages: [] }],
		...o,
	}
}

/** Escolhe um arquivo no campo (o jsdom não deixa atribuir `files` direto). */
async function pick(w: ReturnType<typeof mount>, name: string, content = 'container_id,title\nX,Y\n') {
	const input = w.find('[data-cy=meta-file]')
	const file = new File([content], name)
	Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
	await input.trigger('change')
	await flushPromises()
}

describe('MetadataTab', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		api.import.mockResolvedValue(report())
	})

	it('offers the export to everyone and the import only to the admin of an active project', async () => {
		const viewer = mount(MetadataTab, { props: { project, isAdmin: false } })
		expect(viewer.find('[data-cy=meta-export-csv]').exists()).toBe(true)
		expect(viewer.find('[data-cy=meta-export-xlsx]').exists()).toBe(true)
		expect(viewer.find('[data-cy=meta-file]').exists()).toBe(false)
		const closed = mount(MetadataTab, { props: { project: { ...(project as object), status: 'closed' } as never, isAdmin: true } })
		expect(closed.find('[data-cy=meta-file]').exists()).toBe(false)
		const admin = mount(MetadataTab, { props: { project, isAdmin: true } })
		expect(admin.find('[data-cy=meta-file]').exists()).toBe(true)
		expect(admin.find('[data-cy=meta-file]').attributes('aria-label')).toBeTruthy()
	})

	it('downloads through the session with the chosen format', async () => {
		const w = mount(MetadataTab, { props: { project, isAdmin: true } })
		await w.find('[data-cy=meta-export-xlsx]').trigger('click')
		await flushPromises()
		expect(download).toHaveBeenCalledWith(expect.stringContaining('/projects/7/metadata/export?format=xlsx'), 'registry.xlsx')
	})

	it('simulates first and only applies after the confirmation', async () => {
		const w = mount(MetadataTab, { props: { project, isAdmin: true } })
		await pick(w, 'registry.csv')
		expect(api.import).toHaveBeenCalledWith(7, 'csv', 'container_id,title\nX,Y\n', true)
		expect(w.find('[data-cy=meta-report-rows]').text()).toContain('OBR9-ARQ-ZZ-ZZ-M3-A-0001')
		expect(w.find('[data-cy=meta-report-rows]').text()).toContain('A → B')
		api.import.mockResolvedValue(report({ dryRun: false, applied: true }))
		await w.find('[data-cy=meta-apply]').trigger('click')
		await flushPromises()
		expect(api.import).toHaveBeenLastCalledWith(7, 'csv', 'container_id,title\nX,Y\n', false)
		expect(w.find('[data-cy=meta-report]').text()).toContain('Import done')
		expect(w.find('[data-cy=meta-apply]').exists()).toBe(false)
	})

	it('does not offer to apply when the simulation has errors or nothing to change', async () => {
		api.import.mockResolvedValue(report({ errors: 1, changed: 0, rows: [{ line: 2, action: 'error', containerId: 'Z', changes: [], messages: ['There is no container "Z" in this project.'] }] }))
		const w = mount(MetadataTab, { props: { project, isAdmin: true } })
		await pick(w, 'registry.csv')
		expect(w.find('[data-cy=meta-report-rows]').text()).toContain('There is no container')
		expect(w.find('[data-cy=meta-apply]').exists()).toBe(false)
		api.import.mockResolvedValue(report({ changed: 0, unchanged: 1, rows: [] }))
		await pick(w, 'registry.csv')
		expect(w.find('[data-cy=meta-apply]').exists()).toBe(false)
	})

	it('sends an XLSX file in base64', async () => {
		const w = mount(MetadataTab, { props: { project, isAdmin: true } })
		await pick(w, 'registry.xlsx', 'PK')
		expect(api.import).toHaveBeenCalledWith(7, 'xlsx', btoa('PK'), true)
	})

	it('shows the server error', async () => {
		api.import.mockRejectedValue(new Error('Nope'))
		const w = mount(MetadataTab, { props: { project, isAdmin: true } })
		await pick(w, 'registry.csv')
		expect(w.text()).toContain('Nope')
	})
})
