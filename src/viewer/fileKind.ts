/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Tipos de arquivo que o visualizador sabe abrir. */
export type FileKind = 'ifc' | 'pdf' | 'image' | 'unknown'

const IMAGE_EXTENSIONS = new Set(['png', 'jpg', 'jpeg'])

/**
 * Tipo do arquivo pela extensão (a mesma lista que a rota `/content` serve).
 *
 * @param name nome do arquivo
 * @return tipo, ou 'unknown' se o visualizador não o abre
 */
export function kindOf(name: string): FileKind {
	const dot = name.lastIndexOf('.')
	const extension = dot === -1 ? '' : name.slice(dot + 1).toLowerCase()
	if (extension === 'ifc') {
		return 'ifc'
	}
	if (extension === 'pdf') {
		return 'pdf'
	}
	return IMAGE_EXTENSIONS.has(extension) ? 'image' : 'unknown'
}
