<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Model\Role;

/**
 * Quem pode o quê nos apontamentos (PHP puro; etapa 3.2). O servidor revalida tudo; o bloco
 * `authorization` devolvido à interface é só uma dica para esconder botões.
 *
 * - **Ver, criar apontamento, comentar e criar ponto de vista:** todo participante com papel
 *   diferente de `reader` (o leitor só enxerga o Publicado e um apontamento pode citar o WIP).
 * - **Editar o apontamento:** o autor, `lead` e `admin`. O **responsável** só muda o status.
 * - **Excluir o apontamento:** `admin`.
 * - **Comentário:** só o autor edita; autor, `lead` e `admin` excluem.
 * - **Ponto de vista:** autor, `lead` e `admin` excluem.
 * - **Obra encerrada** (`readOnly`): só leitura; todas as ações de escrita são negadas.
 */
final class BcfPolicy {
	/** @param list<Role> $roles papéis do usuário na obra */
	public function __construct(
		private readonly string $uid,
		private readonly array $roles,
		/** Obra encerrada: só leitura, nenhuma ação de escrita é permitida. */
		private readonly bool $readOnly = false,
	) {
	}

	public function canView(): bool {
		foreach ($this->roles as $role) {
			if ($role !== Role::Reader) {
				return true;
			}
		}
		return false;
	}

	public function canCreate(): bool {
		return !$this->readOnly && $this->canView();
	}

	private function manages(): bool {
		return in_array(Role::Admin, $this->roles, true) || in_array(Role::Lead, $this->roles, true);
	}

	/** Edição completa do apontamento. */
	public function canEditTopic(string $author): bool {
		return !$this->readOnly && $this->canView() && ($this->manages() || $author === $this->uid);
	}

	/** Só o status (e o comentário que o acompanha). */
	public function canChangeStatus(string $author, ?string $assignedTo): bool {
		return $this->canEditTopic($author) || (!$this->readOnly && $this->canView() && $assignedTo !== null && $assignedTo === $this->uid);
	}

	public function canDeleteTopic(): bool {
		return !$this->readOnly && in_array(Role::Admin, $this->roles, true);
	}

	public function canEditComment(string $author): bool {
		return !$this->readOnly && $this->canView() && $author === $this->uid;
	}

	public function canDeleteComment(string $author): bool {
		return !$this->readOnly && $this->canView() && ($this->manages() || $author === $this->uid);
	}

	public function canDeleteViewpoint(string $author): bool {
		return !$this->readOnly && $this->canView() && ($this->manages() || $author === $this->uid);
	}

	/** @return list<string> ações permitidas no apontamento, nos nomes da BCF-API */
	public function topicActions(string $author, ?string $assignedTo): array {
		$actions = [];
		if ($this->canChangeStatus($author, $assignedTo)) {
			$actions[] = 'update';
		}
		if ($this->canEditTopic($author)) {
			array_push($actions, 'updateRelatedTopics', 'updateDocumentReferences', 'updateFiles');
		}
		if ($this->canCreate()) {
			array_push($actions, 'createComment', 'createViewpoint');
		}
		if ($this->canDeleteTopic()) {
			$actions[] = 'delete';
		}
		return $actions;
	}

	/** @return list<string> ações permitidas no comentário */
	public function commentActions(string $author): array {
		$actions = [];
		if ($this->canEditComment($author)) {
			$actions[] = 'update';
		}
		if ($this->canDeleteComment($author)) {
			$actions[] = 'delete';
		}
		return $actions;
	}
}
