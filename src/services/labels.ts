/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Rótulos traduzidos dos códigos gravados no banco (papéis, áreas, permissões, ações da
 * auditoria). Os códigos nunca mudam; só a exibição segue o idioma do usuário (D7).
 */
import type { Role } from '../types.ts'

import { t } from '@nextcloud/l10n'

/**
 * Nome do papel na interface.
 *
 * @param role código do papel
 */
export function roleLabel(role: string): string {
	switch (role as Role) {
		case 'admin': return t('bimcde', 'CDE administrator')
		case 'appointing': return t('bimcde', 'Appointing party')
		case 'lead': return t('bimcde', 'Lead appointed party')
		case 'team_lead': return t('bimcde', 'Task team leader')
		case 'team_member': return t('bimcde', 'Task team member')
		case 'reader': return t('bimcde', 'Reader')
		default: return role
	}
}

/**
 * Nome da coluna da matriz de permissões (obra ISO).
 *
 * @param key chave da coluna (PermissionMatrixService::COLUMNS)
 */
export function areaLabel(key: string): string {
	switch (key) {
		case 'mgmt': return t('bimcde', 'Management')
		case 'shared': return t('bimcde', 'Shared')
		case 'published': return t('bimcde', 'Published')
		case 'archived': return t('bimcde', 'Archived')
		case 'reference': return t('bimcde', 'Reference')
		case 'wip_own': return t('bimcde', 'Work in progress (own team)')
		case 'wip_other': return t('bimcde', 'Work in progress (other teams)')
		default: return key
	}
}

/**
 * Área de um arquivo dentro da obra (aba CDE do Files): WIP, Compartilhado etc.
 *
 * @param area código devolvido por FileContextService
 */
export function contextAreaLabel(area: string | null): string {
	switch (area) {
		case 'wip': return t('bimcde', 'Work in progress')
		case 'root': return t('bimcde', 'Project folder')
		case 'staging': return t('bimcde', 'Under review (staging)')
		case 'legacy': return t('bimcde', 'Legacy structure')
		case null: return t('bimcde', 'Other folder of the project')
		default: return areaLabel(area)
	}
}

export const PERM = { READ: 1, UPDATE: 2, CREATE: 4, DELETE: 8, SHARE: 16 } as const

/**
 * Permissões em palavras ("ler, criar"), ou "sem acesso".
 *
 * @param bits bits de OCP\Constants::PERMISSION_* (null = sem acesso)
 */
export function permissionText(bits: number | null): string {
	if (bits === null || (bits & PERM.READ) === 0) {
		return t('bimcde', 'no access')
	}
	const parts = [t('bimcde', 'read')]
	if (bits & PERM.UPDATE) {
		parts.push(t('bimcde', 'change'))
	}
	if (bits & PERM.CREATE) {
		parts.push(t('bimcde', 'create'))
	}
	if (bits & PERM.DELETE) {
		parts.push(t('bimcde', 'delete'))
	}
	if (bits & PERM.SHARE) {
		parts.push(t('bimcde', 'share'))
	}
	return parts.join(', ')
}

/**
 * Permissões de uma regra (letras rwcd) em palavras.
 *
 * @param letters letras r, w, c, d
 */
export function letterText(letters: string): string {
	let bits = 0
	for (const ch of letters) {
		bits |= ({ r: PERM.READ, w: PERM.UPDATE, c: PERM.CREATE, d: PERM.DELETE } as Record<string, number>)[ch] ?? 0
	}
	return permissionText(bits | PERM.READ)
}

/**
 * Sujeito de uma regra da máscara em texto legível.
 *
 * @param subject team:X, role:r ou role:r@team:X
 */
export function subjectText(subject: string): string {
	const m = /^role:([a-z_]+)@team:(.+)$/.exec(subject)
	if (m) {
		return t('bimcde', '{role} of team {team}', { role: roleLabel(m[1]), team: m[2] })
	}
	if (subject.startsWith('team:')) {
		return t('bimcde', 'Team {team}', { team: subject.slice(5) })
	}
	if (subject.startsWith('role:')) {
		return roleLabel(subject.slice(5))
	}
	return subject
}

/**
 * Descrição da ação registrada na auditoria.
 *
 * @param action código da ação
 */
export function actionLabel(action: string): string {
	switch (action) {
		case 'project.created': return t('bimcde', 'Project created')
		case 'review.submitted': return t('bimcde', 'File sent for review')
		case 'review.approved': return t('bimcde', 'Review approved: container shared')
		case 'review.rejected': return t('bimcde', 'Review rejected')
		case 'review.cancelled': return t('bimcde', 'Review request cancelled')
		case 'review.failed': return t('bimcde', 'Review step failed')
		case 'review.self_approved': return t('bimcde', 'Submission approved by its own author')
		case 'review.revision_archived': return t('bimcde', 'Previous revision archived')
		case 'review.previous_missing': return t('bimcde', 'Previous shared file not found')
		case 'review.integrity_mismatch': return t('bimcde', 'Shared file does not match its recorded checksum')
		case 'container.withdrawn': return t('bimcde', 'Container taken back to work in progress')
		case 'workflow.settings_changed': return t('bimcde', 'Review settings changed')
		case 'naming.changed': return t('bimcde', 'Naming convention changed')
		case 'classification.imported': return t('bimcde', 'Classification table imported')
		case 'project.create_failed': return t('bimcde', 'Project creation failed')
		case 'project.updated': return t('bimcde', 'Project changed')
		case 'project.repaired': return t('bimcde', 'Project repaired')
		case 'project.permissions_changed': return t('bimcde', 'Permission by role and area changed')
		case 'project.imported': return t('bimcde', 'Legacy project registered')
		case 'project.mask_enabled': return t('bimcde', 'Storage mask enabled')
		case 'project.mask_disabled': return t('bimcde', 'Storage mask disabled')
		case 'project.migrated': return t('bimcde', 'Legacy project migrated')
		case 'team.created': return t('bimcde', 'Team created')
		case 'team.create_failed': return t('bimcde', 'Team creation failed')
		case 'group.external_change': return t('bimcde', 'Managed group changed outside the app')
		case 'member.added': return t('bimcde', 'Participation added')
		case 'member.ended': return t('bimcde', 'Participation ended')
		case 'acl.set': return t('bimcde', 'Rule saved')
		case 'acl.removed': return t('bimcde', 'Rule removed')
		case 'trash.restore_requested': return t('bimcde', 'Restore from the trash requested')
		case 'trash.restore_done': return t('bimcde', 'Restored from the trash')
		case 'trash.restore_failed': return t('bimcde', 'Restore from the trash failed')
		default: return action
	}
}

/**
 * Data e hora no formato do navegador.
 *
 * @param ts segundos desde 1970
 */
export function dateTime(ts: number): string {
	return new Date(ts * 1000).toLocaleString()
}
