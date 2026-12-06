<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Evento sobre um contêiner de informação (fase 5). Neutro de idioma: estado e revisão são números e
 * códigos; a letra (C01/S01) é montada na exibição (5.1).
 */
abstract class ContainerEvent extends BimCdeEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		private readonly int $containerId,
		private readonly string $containerCode,
		private readonly ?int $teamId,
		private readonly ?int $revision,
		private readonly ?string $author = null,
	) {
		parent::__construct($projectId, $projectCode, $actor);
	}

	public function getContainerId(): int {
		return $this->containerId;
	}

	/** o ID padronizado do contêiner (nome do arquivo sem extensão) */
	public function getContainerCode(): string {
		return $this->containerCode;
	}

	/** equipe dona do contêiner */
	public function getTeamId(): ?int {
		return $this->teamId;
	}

	/** número da revisão em jogo (sem letra); nulo se ainda não há */
	public function getRevision(): ?int {
		return $this->revision;
	}

	/** uid de quem enviou o contêiner para revisão (recebe o resultado da decisão A) */
	public function getAuthor(): ?string {
		return $this->author;
	}
}
