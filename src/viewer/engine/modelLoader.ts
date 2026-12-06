/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Fluxo de carga de um IFC com cache de fragments (etapa 2.2).
 *
 * 1. Tenta o `.frag` em cache no servidor: abrir fica em segundos, sem baixar nem converter o IFC.
 * 2. Sem cache (ou com cache recusado), baixa o IFC, converte no navegador e **depois** de mostrar
 *    o modelo envia o `.frag` ao servidor, em segundo plano, para as próximas aberturas.
 *
 * O módulo não conhece Three.js nem That Open: recebe essas operações por `ModelOps`, o que
 * permite testar o fluxo todo (acerto, falha e etag velho) sem WebGL.
 */
import type { FileApi } from '../services/fileApi.ts'

/** Etapas mostradas ao usuário. */
export type LoadStage = 'download' | 'convert' | 'prepare' | 'save'

export interface LoadProgress {
	stage: LoadStage
	/** 0 a 1 quando a etapa informa progresso; ausente quando é indeterminado. */
	fraction?: number
}

/** Operações do motor 3D de que o fluxo precisa. */
export interface ModelOps {
	/** Carrega um `.frag` (já comprimido) no visualizador. */
	loadFragments(buffer: ArrayBuffer, modelId: string, onProgress: (fraction: number) => void): Promise<void>
	/** Converte o IFC; devolve um acessor para exportar o `.frag` do modelo já na tela. */
	convertIfc(bytes: Uint8Array, modelId: string): Promise<{ exportFragments(): Promise<ArrayBuffer> }>
}

export interface LoadOptions {
	/** Ignora o cache e converte a partir do IFC original (opção "recarregar do original"). */
	fromOriginal?: boolean
	onProgress?: (progress: LoadProgress) => void
}

export interface LoadResult {
	/** De onde o modelo veio. */
	source: 'cache' | 'ifc'
	/** Quando veio do cache: o cache era compartilhado ou do próprio usuário. */
	cacheSource?: 'shared' | 'user'
	/** O cache existia mas não pôde ser aberto (corrompido ou incompatível) e foi ignorado. */
	cacheRejected: boolean
	/**
	 * Termina quando o envio do cache ao servidor acaba: `true` se foi guardado. Sempre resolve
	 * (nunca rejeita) e já vem `false` quando não havia o que enviar.
	 */
	saving: Promise<boolean>
}

/**
 * Carrega um IFC na tela.
 *
 * @param fileId id do arquivo no Nextcloud
 * @param ops operações do motor 3D
 * @param api acesso ao servidor
 * @param options opções da carga
 * @throws {Error} se o modelo não pôde ser carregado nem do cache nem do original
 */
export async function loadModel(fileId: number, ops: ModelOps, api: FileApi, options: LoadOptions = {}): Promise<LoadResult> {
	const modelId = String(fileId)
	const report = options.onProgress ?? (() => {})
	let cacheRejected = false

	if (!options.fromOriginal) {
		const cached = await api.fetchFragments(fileId)
		if (cached !== null) {
			report({ stage: 'prepare' })
			try {
				await ops.loadFragments(cached.data, modelId, (fraction) => report({ stage: 'prepare', fraction }))
				return { source: 'cache', cacheSource: cached.source, cacheRejected, saving: Promise.resolve(false) }
			} catch {
				// um .frag que não abre (corrompido, de outra versão da biblioteca) não pode impedir o
				// usuário de ver o modelo: cai para o IFC original
				cacheRejected = true
			}
		}
	}

	report({ stage: 'download', fraction: 0 })
	const content = await api.fetchContent(fileId, (fraction) => report({ stage: 'download', fraction }))
	report({ stage: 'convert' })
	const model = await ops.convertIfc(content.data, modelId)

	const saving = (async (): Promise<boolean> => {
		try {
			report({ stage: 'save' })
			const buffer = await model.exportFragments()
			return await api.uploadFragments(fileId, content.etag, buffer)
		} catch {
			// o cache é só uma otimização: falhar em guardá-lo não deve incomodar quem já vê o modelo
			return false
		}
	})()
	return { source: 'ifc', cacheRejected, saving }
}
