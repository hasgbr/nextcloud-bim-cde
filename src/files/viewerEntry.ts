/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Pontos de entrada do visualizador (etapa 2.5): quais arquivos têm a ação "Abrir no visualizador
 * BIM" no Files e como montar o endereço. Contas puras, testadas com vitest.
 */

/** Extensões que o visualizador abre (as mesmas que a rota `/content` serve). */
const EXTENSIONS = new Set(['ifc', 'pdf', 'png', 'jpg', 'jpeg'])

/** Pasta onde o app monta as áreas de cada obra na home do usuário. */
const CDE_FOLDER = '/CDE/'

/**
 * A ação aparece para arquivos que o visualizador abre e que estão dentro de uma obra.
 * O Files só informa o caminho (a obra exata é resolvida pelo servidor ao abrir), e as áreas das
 * obras ficam montadas em `/CDE/<código> – <área>`.
 *
 * @param path caminho do arquivo a partir da raiz do usuário (ex.: `/CDE/OBR1 – Publicado/a.pdf`)
 * @param name nome do arquivo
 */
export function canOpenInViewer(path: string, name: string): boolean {
	if (!path.startsWith(CDE_FOLDER)) {
		return false
	}
	const dot = name.lastIndexOf('.')
	return dot > 0 && EXTENSIONS.has(name.slice(dot + 1).toLowerCase())
}

/**
 * Caminho da página do visualizador (sem o prefixo da instalação).
 *
 * @param fileIds arquivos a abrir (vazio: só a lista de modelos da obra)
 * @param project código da obra (opcional)
 * @param issue apontamento (e ponto de vista) a abrir quando os modelos carregarem (opcional)
 * @param issue.topic
 * @param issue.viewpoint
 */
export function viewerPath(fileIds: number[], project = '', issue?: { topic: string, viewpoint?: string }): string {
	const query = new URLSearchParams()
	if (project !== '') {
		query.set('project', project)
	}
	if (fileIds.length > 0) {
		query.set('files', fileIds.join(','))
	}
	if (issue) {
		query.set('issue', issue.topic)
		if (issue.viewpoint) {
			query.set('viewpoint', issue.viewpoint)
		}
	}
	const text = query.toString()
	return '/apps/bimcde/viewer' + (text === '' ? '' : `?${text}`)
}
