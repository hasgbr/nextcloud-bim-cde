/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Rotas da SPA. Usa o fragmento da URL (`/apps/bimcde/#/projects/7/members`), então o servidor
 * só precisa da rota da página principal.
 */
import { createRouter, createWebHashHistory } from 'vue-router'

export const router = createRouter({
	history: createWebHashHistory(),
	routes: [
		{ path: '/', name: 'projects', component: () => import('./views/ProjectList.vue') },
		{ path: '/new', name: 'new', component: () => import('./views/ProjectWizard.vue') },
		{
			path: '/projects/:id(\\d+)',
			component: () => import('./views/ProjectView.vue'),
			props: (route) => ({ id: Number(route.params.id) }),
			children: [
				{ path: '', redirect: (to) => ({ name: 'members', params: to.params }) },
				{ path: 'issues/:guid?', name: 'issues', component: () => import('./views/IssuesTab.vue') },
				{ path: 'teams', name: 'teams', component: () => import('./views/TeamsTab.vue') },
				{ path: 'members', name: 'members', component: () => import('./views/MembersTab.vue') },
				{ path: 'permissions', name: 'permissions', component: () => import('./views/PermissionsTab.vue') },
				{ path: 'reviews', name: 'reviews', component: () => import('./views/ReviewsTab.vue') },
				{ path: 'packages', name: 'packages', component: () => import('./views/PackagesTab.vue') },
				{ path: 'naming', name: 'naming', component: () => import('./views/NamingTab.vue') },
				{ path: 'deliverables', name: 'deliverables', component: () => import('./views/DeliverablesTab.vue') },
				{ path: 'metadata', name: 'metadata', component: () => import('./views/MetadataTab.vue') },
				{ path: 'archive', name: 'archive', component: () => import('./views/ArchiveTab.vue') },
				{ path: 'trash', name: 'trash', component: () => import('./views/TrashTab.vue') },
				{ path: 'audit', name: 'audit', component: () => import('./views/AuditTab.vue') },
			],
		},
		{ path: '/:pathMatch(.*)*', redirect: '/' },
	],
})
