<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Papel de um participante numa obra (código fixo gravado em `bimcde_members.role`; o rótulo é
 * traduzido na interface). Ver a tabela de papéis em docs/PLANO.md, fase 1.
 */
enum Role: string {
	/** Administrador do CDE (gestor da informação) */
	case Admin = 'admin';
	/** Parte requerente (contratante) */
	case Appointing = 'appointing';
	/** Parte fornecedora líder (coordenação) */
	case Lead = 'lead';
	/** Líder de uma equipe de tarefa */
	case TeamLead = 'team_lead';
	/** Membro de uma equipe de tarefa */
	case TeamMember = 'team_member';
	/** Leitor: só vê o publicado */
	case Reader = 'reader';

	/** Papéis que exigem uma equipe (`team_id`). */
	public function requiresTeam(): bool {
		return $this === self::TeamLead || $this === self::TeamMember;
	}

	/** Papéis do grupo de gestão (00_GESTAO e 04_REFERENCIA com escrita). */
	public function isManagement(): bool {
		return $this === self::Admin || $this === self::Lead;
	}
}
