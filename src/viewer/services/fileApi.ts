/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Acesso do visualizador ao conteúdo dos arquivos e ao cache de fragments (etapa 2.2).
 *
 * São rotas internas do app (sessão + token CSRF, que o `@nextcloud/axios` envia), não API pública.
 * O servidor sempre resolve o `fileId` na home do usuário: quem não enxerga o arquivo recebe 404.
 */
import axios, { isAxiosError } from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

export interface FileContent {
	data: Uint8Array
	/** Etag do arquivo no momento da leitura; volta no upload dos fragments. */
	etag: string
}

export interface CachedFragments {
	data: ArrayBuffer
	etag: string
	/** `shared` (gerado por quem edita ou gerencia) ou `user` (só deste usuário). */
	source: 'shared' | 'user'
}

/** Contrato usado pelo `modelLoader`; separado para ser trocado por um dublê nos testes. */
export interface FileApi {
	fetchContent(fileId: number, onProgress?: (fraction: number) => void): Promise<FileContent>
	fetchFragments(fileId: number): Promise<CachedFragments | null>
	uploadFragments(fileId: number, etag: string, data: ArrayBuffer): Promise<boolean>
}

/**
 * URL de uma rota do arquivo.
 *
 * @param fileId id do arquivo
 * @param what parte do arquivo
 * @return URL pronta para o axios
 */
function url(fileId: number, what: 'content' | 'fragments'): string {
	return generateUrl('/apps/bimcde/api/v1/files/{fileId}/' + what, { fileId })
}

/** Implementação real, sobre o `@nextcloud/axios`. */
export const fileApi: FileApi = {
	async fetchContent(fileId, onProgress) {
		const res = await axios.get<ArrayBuffer>(url(fileId, 'content'), {
			responseType: 'arraybuffer',
			onDownloadProgress: (event) => {
				if (onProgress && event.total) {
					onProgress(Math.min(1, event.loaded / event.total))
				}
			},
		})
		return {
			data: new Uint8Array(res.data),
			etag: String(res.headers['x-bimcde-etag'] ?? ''),
		}
	},

	async fetchFragments(fileId) {
		try {
			const res = await axios.get<ArrayBuffer>(url(fileId, 'fragments'), { responseType: 'arraybuffer' })
			return {
				data: res.data,
				etag: String(res.headers['x-bimcde-etag'] ?? ''),
				source: res.headers['x-bimcde-fragments-source'] === 'user' ? 'user' : 'shared',
			}
		} catch (error) {
			// 404 = ainda não há cache para esta versão do arquivo (ou o arquivo não é visível)
			if (isAxiosError(error) && error.response?.status === 404) {
				return null
			}
			throw error
		}
	},

	async uploadFragments(fileId, etag, data) {
		try {
			await axios.put(url(fileId, 'fragments'), data, {
				params: { etag },
				headers: { 'Content-Type': 'application/octet-stream' },
			})
			return true
		} catch (error) {
			// 409: o arquivo mudou enquanto convertíamos; 413: acima do limite do admin. Em ambos o
			// modelo já está na tela, então só deixamos de guardar o cache.
			if (isAxiosError(error) && [400, 409, 413, 429].includes(error.response?.status ?? 0)) {
				return false
			}
			throw error
		}
	},
}
