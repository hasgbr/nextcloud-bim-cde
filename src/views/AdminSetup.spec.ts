/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ status: vi.fn(), serviceAccount: vi.fn(), creators: vi.fn(), retention: vi.fn(), groups: vi.fn() }))
const state = vi.hoisted(() => ({ value: null as unknown }))
vi.mock('../services/setup.ts', () => ({ setupApi: api }))
vi.mock('@nextcloud/initial-state', () => ({ loadState: () => state.value }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

const { default: AdminSetup } = await import('./AdminSetup.vue')

/**
 * Estado base da API (conta ausente, retenção insegura).
 *
 * @param over trechos a sobrescrever
 */
function status(over: Record<string, unknown> = {}) {
	return {
		ready: false,
		serviceAccount: { uid: 'cde', state: 'todo', detail: 'missing', canCreate: true, canAdopt: false },
		creators: { state: 'info', groups: [] },
		retention: { state: 'todo', values: { trashbin_retention_obligation: 'auto', versions_retention_obligation: 'auto' }, recommended: '90, 365', writable: true },
		...over,
	}
}

describe('AdminSetup', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		state.value = status()
	})

	it('offers to create the missing service account and shows the new state', async () => {
		api.serviceAccount.mockResolvedValue(status({ serviceAccount: { uid: 'cde', state: 'ok', detail: 'ok', canCreate: false, canAdopt: false } }))
		const w = mount(AdminSetup)
		expect(w.find('[data-cy=setup-account]').text()).toContain('does not exist yet')
		await w.find('[data-cy=setup-create-account]').trigger('click')
		await flushPromises()
		expect(api.serviceAccount).toHaveBeenCalledWith(false)
		expect(w.find('[data-cy=setup-create-account]').exists()).toBe(false)
		expect(w.find('[data-cy=setup-account]').text()).toContain('protected')
	})

	it('only protects an existing account after the admin confirms it', async () => {
		state.value = status({ serviceAccount: { uid: 'cde', state: 'todo', detail: 'not_protected', canCreate: false, canAdopt: true } })
		const w = mount(AdminSetup)
		expect(w.find('[data-cy=setup-create-account]').exists()).toBe(false)
		expect(w.find('[data-cy=setup-adopt]').attributes('disabled')).toBeDefined()
		await w.find('input[type=checkbox]').setValue(true)
		expect(w.find('[data-cy=setup-adopt]').attributes('disabled')).toBeUndefined()
	})

	it('applies the recommended retention and hides the button once it is safe', async () => {
		api.retention.mockResolvedValue(status({ retention: { state: 'ok', values: { trashbin_retention_obligation: '90, 365', versions_retention_obligation: '90, 365' }, recommended: '90, 365', writable: true } }))
		const w = mount(AdminSetup)
		await w.find('[data-cy=setup-apply-retention]').trigger('click')
		await flushPromises()
		expect(api.retention).toHaveBeenCalled()
		expect(w.find('[data-cy=setup-apply-retention]').exists()).toBe(false)
		expect(w.find('[data-cy=setup-retention]').text()).toContain('safe')
	})

	it('cannot apply the retention when the configuration is read-only', () => {
		state.value = status({ retention: { state: 'todo', values: { a: 'auto' }, recommended: '90, 365', writable: false } })
		const w = mount(AdminSetup)
		expect(w.find('[data-cy=setup-apply-retention]').attributes('disabled')).toBeDefined()
		expect(w.text()).toContain('read-only')
	})

	it('shows the server error', async () => {
		api.serviceAccount.mockRejectedValue(new Error('The account already exists'))
		const w = mount(AdminSetup)
		await w.find('[data-cy=setup-create-account]').trigger('click')
		await flushPromises()
		expect(w.find('[data-cy=setup-error]').text()).toContain('already exists')
	})

	it('saves the chosen groups', async () => {
		api.creators.mockResolvedValue(status({ creators: { state: 'ok', groups: [{ id: 'gestores', name: 'Gestores' }] } }))
		state.value = status({ creators: { state: 'ok', groups: [{ id: 'gestores', name: 'Gestores' }] } })
		const w = mount(AdminSetup)
		await w.find('[data-cy=setup-save-creators]').trigger('click')
		await flushPromises()
		expect(api.creators).toHaveBeenCalledWith(['gestores'])
	})
})
