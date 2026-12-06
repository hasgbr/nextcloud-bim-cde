/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Matemática pura da conversão entre o mundo do visualizador e o espaço da BCF.
 *
 * - O mundo do three.js é Y para cima; o IFC e a BCF são Z para cima. Um ponto da BCF `(x, y, z)`
 *   vira `(x, z, -y)` no three, e o inverso `(x, -z, y)`.
 * - Os modelos são deslocados pela matriz de coordenação base (`base`, no espaço Y-up do three):
 *   a coordenada BCF é a do mundo desfeita por essa matriz. Pontos usam a matriz inteira;
 *   direções, só a rotação.
 *
 * Nada aqui depende do motor nem do DOM, o que permite testar a ida e a volta com câmeras fora da
 * origem e vetores "para cima" quaisquer (a biblioteca That Open grava um up fixo e ignora isso).
 */
import { Matrix4, Plane, Vector3 } from 'three'

export interface BcfVector {
	x: number
	y: number
	z: number
}

export interface BcfCameraData {
	camera_view_point: BcfVector
	camera_direction: BcfVector
	camera_up_vector: BcfVector
}

export interface BcfPerspective extends BcfCameraData {
	field_of_view: number
}

export interface BcfOrthogonal extends BcfCameraData {
	view_to_world_scale: number
}

export interface BcfClippingPlane {
	location: BcfVector
	direction: BcfVector
}

/** Estado da câmera no mundo do visualizador. */
export interface WorldCamera {
	position: Vector3
	/** Para onde a câmera olha (vetor unitário). */
	direction: Vector3
	/** Vetor "para cima" da câmera (unitário). */
	up: Vector3
	projection: 'perspective' | 'orthographic'
	/** Campo de visão vertical, em graus (perspectiva). */
	fov: number
	/** Altura da janela em unidades do mundo (ortográfica). */
	viewHeight: number
}

const IDENTITY = new Matrix4()

/**
 * Vetor three (Y-up) → vetor BCF (Z-up), sem aplicar a matriz base.
 *
 * @param v vetor no espaço Y-up
 */
function swapToBcf(v: Vector3): BcfVector {
	return { x: v.x, y: -v.z, z: v.y }
}

/**
 * Vetor BCF (Z-up) → vetor three (Y-up).
 *
 * @param v vetor da BCF
 */
function swapFromBcf(v: BcfVector): Vector3 {
	return new Vector3(v.x, v.z, -v.y)
}

/**
 * Ponto do mundo → ponto da BCF.
 *
 * @param point ponto no mundo do visualizador
 * @param base matriz de coordenação base dos modelos
 */
export function pointToBcf(point: Vector3, base: Matrix4 = IDENTITY): BcfVector {
	return swapToBcf(point.clone().applyMatrix4(base.clone().invert()))
}

/**
 * Ponto da BCF → ponto do mundo.
 *
 * @param point ponto da BCF
 * @param base matriz de coordenação base dos modelos
 */
export function pointFromBcf(point: BcfVector, base: Matrix4 = IDENTITY): Vector3 {
	return swapFromBcf(point).applyMatrix4(base)
}

/**
 * Direção do mundo → direção da BCF (só a rotação da matriz base entra).
 *
 * @param dir direção no mundo
 * @param base matriz de coordenação base dos modelos
 */
export function directionToBcf(dir: Vector3, base: Matrix4 = IDENTITY): BcfVector {
	return swapToBcf(dir.clone().transformDirection(base.clone().invert()))
}

/**
 * Direção da BCF → direção do mundo.
 *
 * @param dir direção da BCF
 * @param base matriz de coordenação base dos modelos
 */
export function directionFromBcf(dir: BcfVector, base: Matrix4 = IDENTITY): Vector3 {
	return swapFromBcf(dir).transformDirection(base)
}

/**
 * Câmera do mundo → câmera da BCF (perspectiva ou ortogonal).
 *
 * @param cam estado da câmera no mundo
 * @param base matriz de coordenação base dos modelos
 */
export function cameraToBcf(cam: WorldCamera, base: Matrix4 = IDENTITY): { perspective_camera: BcfPerspective } | { orthogonal_camera: BcfOrthogonal } {
	const common: BcfCameraData = {
		camera_view_point: pointToBcf(cam.position, base),
		camera_direction: directionToBcf(cam.direction, base),
		camera_up_vector: directionToBcf(cam.up, base),
	}
	return cam.projection === 'perspective'
		? { perspective_camera: { ...common, field_of_view: cam.fov } }
		: { orthogonal_camera: { ...common, view_to_world_scale: cam.viewHeight } }
}

/**
 * Câmera da BCF → câmera do mundo.
 *
 * O vetor "para cima" que a BCF traz pode ser nulo ou paralelo à direção (a That Open importa
 * `{0,0,0}`); nesse caso usa-se o eixo vertical do mundo, e o vetor final é sempre ortogonalizado
 * em relação à direção.
 *
 * @param bcf câmera da BCF
 * @param bcf.perspective_camera
 * @param bcf.orthogonal_camera
 * @param base matriz de coordenação base dos modelos
 * @return a câmera, ou null se a direção é nula
 */
export function cameraFromBcf(bcf: { perspective_camera?: BcfPerspective, orthogonal_camera?: BcfOrthogonal }, base: Matrix4 = IDENTITY): WorldCamera | null {
	const source = bcf.perspective_camera ?? bcf.orthogonal_camera
	if (!source) {
		return null
	}
	const direction = directionFromBcf(source.camera_direction, base)
	if (direction.lengthSq() < 1e-12) {
		return null
	}
	direction.normalize()
	let up = directionFromBcf(source.camera_up_vector, base)
	// remove a componente paralela à direção; se sobrar nada, cai no eixo vertical do mundo
	up.addScaledVector(direction, -up.dot(direction))
	if (up.lengthSq() < 1e-10) {
		up = new Vector3(0, 1, 0)
		up.addScaledVector(direction, -up.dot(direction))
		if (up.lengthSq() < 1e-10) {
			up = new Vector3(0, 0, -1)
			up.addScaledVector(direction, -up.dot(direction))
		}
	}
	up.normalize()
	return {
		position: pointFromBcf(source.camera_view_point, base),
		direction,
		up,
		projection: bcf.perspective_camera ? 'perspective' : 'orthographic',
		fov: bcf.perspective_camera?.field_of_view ?? 60,
		viewHeight: bcf.orthogonal_camera?.view_to_world_scale ?? 0,
	}
}

/**
 * Plano de corte do mundo (lado mantido = distância assinada ≥ 0) → plano da BCF.
 *
 * Na BCF, `direction` aponta para o lado **removido** (a seção é cortada "para onde a seta
 * aponta"); no three, o lado mantido é o da normal. Por isso a direção é a normal invertida.
 *
 * @param plane plano do three
 * @param base matriz de coordenação base dos modelos
 */
export function clippingPlaneToBcf(plane: Plane, base: Matrix4 = IDENTITY): BcfClippingPlane {
	const location = plane.coplanarPoint(new Vector3())
	return {
		location: pointToBcf(location, base),
		direction: directionToBcf(plane.normal.clone().negate(), base),
	}
}

/**
 * Plano da BCF → plano do three.
 *
 * @param bcf plano da BCF
 * @param base matriz de coordenação base dos modelos
 * @return o plano, ou null se a direção é nula
 */
export function clippingPlaneFromBcf(bcf: BcfClippingPlane, base: Matrix4 = IDENTITY): Plane | null {
	const direction = directionFromBcf(bcf.direction, base)
	if (direction.lengthSq() < 1e-12) {
		return null
	}
	return new Plane().setFromNormalAndCoplanarPoint(direction.normalize().negate(), pointFromBcf(bcf.location, base))
}

/**
 * Cor BCF (`RRGGBB` ou `AARRGGBB`) → `#rrggbb` e opacidade.
 *
 * @param value cor em hexadecimal, sem `#`
 * @return cor CSS e opacidade de 0 a 1, ou null se o formato é inválido
 */
export function parseBcfColor(value: string): { hex: string, opacity: number } | null {
	const match = /^([0-9a-f]{2})?([0-9a-f]{6})$/i.exec(value)
	if (!match) {
		return null
	}
	return { hex: `#${match[2].toLowerCase()}`, opacity: match[1] === undefined ? 1 : Number.parseInt(match[1], 16) / 255 }
}

/**
 * Cor CSS `#rrggbb` → cor BCF `RRGGBB` (maiúsculas, sem alfa).
 *
 * @param hex cor `#rrggbb`
 */
export function toBcfColor(hex: string): string {
	return hex.replace('#', '').toUpperCase()
}
