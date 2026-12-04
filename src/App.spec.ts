/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import App from './App.vue'

describe('App', () => {
	it('mostra o título do CDE (string-fonte em inglês sem tradução carregada)', () => {
		const wrapper = mount(App)
		expect(wrapper.find('h2').text()).toBe('Common Data Environment')
	})
})
