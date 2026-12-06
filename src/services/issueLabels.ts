/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Rótulos traduzidos dos códigos de apontamento (status, tipo, prioridade, ações do histórico).
 * Os códigos ficam no banco e na API; só a exibição segue o idioma do usuário (D7). Valores
 * personalizados pelo administrador (fora da lista padrão) aparecem como foram escritos.
 */
import { t } from '@nextcloud/l10n'

/**
 *
 * @param code
 */
export function statusLabel(code: string | null): string {
	switch (code) {
		case 'open': return t('bimcde', 'Open')
		case 'in_progress': return t('bimcde', 'In progress')
		case 'resolved': return t('bimcde', 'Resolved')
		case 'closed': return t('bimcde', 'Closed')
		default: return code ?? ''
	}
}

/**
 *
 * @param code
 */
export function typeLabel(code: string | null): string {
	switch (code) {
		case 'clash': return t('bimcde', 'Clash')
		case 'question': return t('bimcde', 'Question')
		case 'request': return t('bimcde', 'Request')
		case 'comment': return t('bimcde', 'Comment')
		case 'rfi': return t('bimcde', 'Request for information')
		default: return code ?? ''
	}
}

/**
 *
 * @param code
 */
export function priorityLabel(code: string | null): string {
	switch (code) {
		case 'low': return t('bimcde', 'Low')
		case 'normal': return t('bimcde', 'Normal')
		case 'high': return t('bimcde', 'High')
		case 'critical': return t('bimcde', 'Critical')
		default: return code ?? ''
	}
}

/**
 * Descrição de uma linha do histórico do apontamento.
 *
 * @param type
 */
export function eventLabel(type: string): string {
	switch (type) {
		case 'created': return t('bimcde', 'created the issue')
		case 'updated': return t('bimcde', 'edited the issue')
		case 'status_updated': return t('bimcde', 'changed the status')
		case 'assigned_to_updated': return t('bimcde', 'changed the assignee')
		case 'comment_added': return t('bimcde', 'added a comment')
		case 'comment_updated': return t('bimcde', 'edited a comment')
		case 'comment_deleted': return t('bimcde', 'deleted a comment')
		case 'viewpoint_deleted': return t('bimcde', 'deleted a viewpoint')
		case 'viewpoint_added': return t('bimcde', 'added a viewpoint')
		case 'imported': return t('bimcde', 'imported this issue from a BCF file')
		case 'file_updated': return t('bimcde', 'changed the linked files')
		case 'related_updated': return t('bimcde', 'changed the related issues')
		default: return type
	}
}
