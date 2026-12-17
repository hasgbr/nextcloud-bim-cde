/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Formatos da API interna (espelho de lib/ResponseDefinitions.php; contrato em openapi.json).
 */

export type Role = 'admin' | 'appointing' | 'lead' | 'team_lead' | 'team_member' | 'reader'

export const ROLES: Role[] = ['admin', 'appointing', 'lead', 'team_lead', 'team_member', 'reader']

/** Papéis que exigem equipe. */
export const TEAM_ROLES: Role[] = ['team_lead', 'team_member']

export interface Team {
	id: number
	code: string
	name: string
	organization: string | null
}

export interface Project {
	id: number
	code: string
	name: string
	description: string | null
	status: 'active' | 'closed'
	mode: 'iso' | 'legacy'
	createdAt: number
	createdBy: string
	mask: boolean
	roles: Role[]
	teams: Team[]
}

export interface Member {
	id: number
	principalType: 'user' | 'group'
	principalId: string
	displayName: string
	role: Role
	teamId: number | null
	addedAt: number
	addedBy: string
	endedAt: number | null
	endedBy: string | null
	endReason: string | null
}

export interface AccessShare {
	kind: string
	team: string | null
	group: string
	source: string
	permissions: number
	member: boolean
}

export interface Access {
	path: string
	exists: boolean
	isDir: boolean
	memberships: string[]
	groups: string[]
	shares: AccessShare[]
	effective: number | null
	userPath: string | null
	layer2: number
	layer2Active: boolean
	structural: boolean
}

export interface AuditEntry {
	id: number
	actor: string | null
	action: string
	objectType: string | null
	objectId: string | null
	data: Record<string, unknown>
	createdAt: number
}

export interface TrashItem {
	trashName: string
	fileId: number
	name: string
	/** Caminho relativo à pasta da obra (`WIP/ELE/pasta/arquivo`). */
	path: string
	team: string | null
	isDir: boolean
	size: number
	mime: string
	deletedAt: number
	deletedBy: { uid: string, name: string } | null
}

export interface TrashPage {
	/** Falso quando o app da lixeira está desativado para a conta de serviço. */
	available: boolean
	total: number
	items: TrashItem[]
}

export interface AuditPage {
	total: number
	entries: AuditEntry[]
}

export interface MatrixColumn {
	key: string
	path: string
}

export interface Rule {
	subject: string
	path: string
	permissions: string
}

export interface Permissions {
	mode: 'iso' | 'legacy'
	mask: boolean
	columns: MatrixColumn[]
	rows: MatrixRow[]
	rules: Rule[]
	structural: string[]
	/** Áreas que só mudam com confirmação expressa (obra ISO). */
	sensitive?: string[]
}

/** Nível de permissão de uma célula editável da matriz ISO (ADR-011). */
export type AreaLevel = 'none' | 'read' | 'write'

/** Linha da matriz ISO: bits efetivos, nível configurado e níveis que o administrador pode escolher. */
export interface MatrixRow {
	role: Role
	cells: (number | null)[]
	levels?: (AreaLevel | null)[]
	/** Vazio = célula não editável. */
	options?: AreaLevel[][]
}

/** Conta ou grupo escolhido na interface (busca do núcleo). */
export interface Principal {
	type: 'user' | 'group'
	id: string
	label: string
	subline: string
}

/** Participação a criar; `teamCode` serve ao assistente (equipe ainda sem id). */
export interface MemberDraft {
	principal: Principal
	role: Role
	teamId: number | null
	teamCode: string | null
}

/** Configuração da página (estado inicial `config`, PageController). */
export interface PageConfig {
	canCreate: boolean
	/** Administrador do Nextcloud e a configuração inicial está incompleta. */
	setupPending?: boolean
	/** Endereço de Administração › CDE BIM (só para administradores). */
	setupUrl?: string
	templates: { id: string, teams: { code: string, name: string }[] }[]
}

/** Contexto CDE de um arquivo ou pasta (GET /files/{id}/context). */
export interface FileContext {
	inProject: boolean
	project: { id: number, code: string, name: string, mode: 'iso' | 'legacy' } | null
	area: string | null
	team: { code: string, name: string } | null
	roles: Role[]
	permissions: number
	canWrite: boolean
	isDir: boolean
	/** Nome do arquivo ou pasta (o viewer escolhe o leitor pela extensão). */
	name: string
}

/** Modelo IFC de uma obra que o usuário pode abrir no visualizador (GET /models?project=). */
export interface ModelFile {
	fileId: number
	name: string
	/** Caminho relativo à pasta da obra. */
	path: string
	area: string | null
	team: { code: string, name: string } | null
	size: number
	mtime: number
}
