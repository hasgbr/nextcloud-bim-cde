/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * O que as ferramentas do visualizador precisam do motor, sem conhecerem o `IfcEngine` inteiro
 * (facilita trocar por dublês nos testes).
 */
import type { FragmentsModel } from '@thatopen/fragments'
import type { OrthographicCamera, PerspectiveCamera, Scene, WebGLRenderer } from 'three'

export interface EngineContext {
	/** Modelos carregados, por id (o id é o do arquivo no Nextcloud). */
	models(): Map<string, FragmentsModel>
	/** Câmera ativa (muda ao alternar perspectiva e ortográfica). */
	camera(): PerspectiveCamera | OrthographicCamera
	/** Canvas onde a cena é desenhada. */
	canvas(): HTMLCanvasElement
	scene(): Scene
	/** Renderizador WebGL (recebe os planos de corte). */
	renderer(): WebGLRenderer
	/** Pede ao núcleo de fragments para reavaliar o que está visível. */
	refresh(): void
}

/** Itens por modelo (id local do item dentro do modelo). */
export type ItemMap = Map<string, Set<number>>

/** Emissor mínimo de eventos, para a interface reagir às ferramentas. */
export class Emitter<T> {
	private readonly listeners = new Set<(value: T) => void>()

	/**
	 * Registra um ouvinte.
	 *
	 * @param listener função chamada a cada emissão
	 * @return função que cancela o registro
	 */
	on(listener: (value: T) => void): () => void {
		this.listeners.add(listener)
		return () => this.listeners.delete(listener)
	}

	/**
	 * Avisa todos os ouvintes.
	 *
	 * @param value valor emitido
	 */
	emit(value: T): void {
		for (const listener of this.listeners) {
			listener(value)
		}
	}
}
