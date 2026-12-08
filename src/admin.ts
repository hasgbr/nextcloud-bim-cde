/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Entrada da página Administração › CDE BIM: monta a configuração inicial assistida em `#bimcde-admin`.
 */
import { createApp } from 'vue'
import AdminSetup from './views/AdminSetup.vue'

createApp(AdminSetup).mount('#bimcde-admin')
