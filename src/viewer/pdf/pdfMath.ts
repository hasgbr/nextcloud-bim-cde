/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Contas do visualizador de PDF e imagens (módulo puro, testado com vitest, sem pdf.js nem DOM).
 */

export const MIN_ZOOM = 0.25
export const MAX_ZOOM = 5
/** Passo multiplicativo de cada clique em "+" ou "−". */
const ZOOM_STEP = 1.25

/**
 * Limita o zoom ao intervalo permitido.
 *
 * @param zoom zoom desejado (1 = tamanho natural)
 * @return zoom dentro de [MIN_ZOOM, MAX_ZOOM]
 */
export function clampZoom(zoom: number): number {
	if (!Number.isFinite(zoom)) {
		return 1
	}
	return Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom))
}

/**
 * Próximo zoom ao aproximar ou afastar.
 *
 * @param zoom zoom atual
 * @param direction +1 aproxima, -1 afasta
 * @return novo zoom, arredondado a 2 casas
 */
export function stepZoom(zoom: number, direction: 1 | -1): number {
	return Math.round(clampZoom(direction === 1 ? zoom * ZOOM_STEP : zoom / ZOOM_STEP) * 100) / 100
}

/**
 * Rotação em graus, sempre 0, 90, 180 ou 270.
 *
 * @param degrees rotação desejada (aceita negativos e múltiplos de 360)
 * @return rotação normalizada
 */
export function normalizeRotation(degrees: number): 0 | 90 | 180 | 270 {
	const turns = Math.round(degrees / 90)
	return ((((turns % 4) + 4) % 4) * 90) as 0 | 90 | 180 | 270
}

/**
 * Zoom que faz a página caber na largura disponível.
 *
 * @param available largura útil do contêiner (px)
 * @param pageWidth largura da página no zoom 1 (px), sem rotação
 * @param pageHeight altura da página no zoom 1 (px), sem rotação
 * @param rotation rotação atual
 * @return zoom que enche a largura
 */
export function fitWidthZoom(available: number, pageWidth: number, pageHeight: number, rotation: number): number {
	const width = normalizeRotation(rotation) % 180 === 0 ? pageWidth : pageHeight
	return width > 0 ? clampZoom(available / width) : 1
}

/**
 * Texto sem acentos e em minúsculas, para a busca ignorar caixa e diacríticos.
 *
 * @param text texto original
 */
export function foldText(text: string): string {
	return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase()
}

/**
 * Quantas vezes o termo aparece em cada página.
 *
 * @param pages texto de cada página, em ordem
 * @param query termo buscado (vazio ou só espaços não encontra nada)
 * @return páginas (a partir de 1) com ocorrências e a contagem
 */
export function searchPages(pages: string[], query: string): Array<{ page: number, count: number }> {
	const needle = foldText(query.trim())
	if (needle === '') {
		return []
	}
	const found: Array<{ page: number, count: number }> = []
	pages.forEach((text, index) => {
		const haystack = foldText(text)
		let count = 0
		let at = haystack.indexOf(needle)
		while (at !== -1) {
			count++
			at = haystack.indexOf(needle, at + needle.length)
		}
		if (count > 0) {
			found.push({ page: index + 1, count })
		}
	})
	return found
}

/**
 * Página vizinha, sem sair do documento.
 *
 * @param current página atual (a partir de 1)
 * @param delta deslocamento
 * @param total número de páginas
 * @return página resultante entre 1 e `total`
 */
export function movePage(current: number, delta: number, total: number): number {
	return Math.min(Math.max(1, total), Math.max(1, current + delta))
}

/** Limite de pixels de um canvas (evita estourar a memória da aba em zoom alto de pranchas grandes). */
export const MAX_CANVAS_PIXELS = 16_000_000

/**
 * Fator de resolução do canvas: o `devicePixelRatio`, reduzido se a página passaria do limite.
 *
 * @param width largura da página em px CSS
 * @param height altura da página em px CSS
 * @param deviceRatio `devicePixelRatio` do navegador
 * @return fator entre 0 (exclusive) e `deviceRatio`
 */
export function canvasRatio(width: number, height: number, deviceRatio: number): number {
	const ratio = deviceRatio > 0 ? deviceRatio : 1
	const area = width * height * ratio * ratio
	if (area <= MAX_CANVAS_PIXELS || area === 0) {
		return ratio
	}
	return ratio * Math.sqrt(MAX_CANVAS_PIXELS / area)
}

/**
 * Transformação SVG que leva o espaço da página sem rotação (viewBox 0..1) para a página girada.
 * As marcações da fase 3 são gravadas sempre no espaço sem rotação, então sobrevivem a girar a vista.
 *
 * @param rotation rotação total da página (a do arquivo mais a escolhida pelo usuário)
 * @return valor do atributo `transform` ('' para 0°)
 */
export function overlayTransform(rotation: number): string {
	switch (normalizeRotation(rotation)) {
		case 90:
			return 'translate(1 0) rotate(90)'
		case 180:
			return 'translate(1 1) rotate(180)'
		case 270:
			return 'translate(0 1) rotate(270)'
		default:
			return ''
	}
}
