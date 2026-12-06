<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

use InvalidArgumentException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;

/**
 * Como os números de revisão e de versão andam (ABNT PR 1015 §6.1 e §6.3). Só aritmética, sem letras nem
 * idioma: quem exibe é o `StateFormatter`.
 *
 * - cada aprovação para compartilhamento cria a revisão compartilhada seguinte e zera a versão de WIP;
 * - cada publicação cria a revisão publicada seguinte e só vale sobre uma revisão compartilhada;
 * - cada versão nova do trabalho em andamento soma 1 à versão de WIP, que é relativa à *próxima* revisão;
 * - arquivar mantém os números e guarda em qual revisão o contêiner estava.
 * Um contêiner arquivado é somente leitura: nenhuma operação o altera.
 */
final class RevisionCalculator {
	/** Nova versão do trabalho em andamento (uma gravação no WIP). */
	public function newWipVersion(RevisionState $s): RevisionState {
		$this->assertOpen($s);
		return new RevisionState(ContainerState::Wip, $s->sharedRev, $s->publishedRev, $s->wipVersion + 1);
	}

	/** Aprovação para compartilhamento (decisão A): revisão compartilhada seguinte. */
	public function share(RevisionState $s): RevisionState {
		$this->assertOpen($s);
		return new RevisionState(ContainerState::Shared, $s->sharedRev + 1, $s->publishedRev, 0);
	}

	/**
	 * Aceitação do pacote (decisão B): revisão publicada seguinte.
	 *
	 * @throws InvalidArgumentException se ainda não há revisão compartilhada para publicar
	 */
	public function publish(RevisionState $s): RevisionState {
		$this->assertOpen($s);
		if ($s->sharedRev < 1) {
			throw new InvalidArgumentException('Nothing shared to publish');
		}
		return new RevisionState(ContainerState::Published, $s->sharedRev, $s->publishedRev + 1, 0);
	}

	/** Arquivamento: qualquer estado, uma vez só; a revisão de arquivamento é a do estado em que estava. */
	public function archive(RevisionState $s): RevisionState {
		$this->assertOpen($s);
		$rev = match ($s->state) {
			ContainerState::Published => $s->publishedRev,
			ContainerState::Shared => $s->sharedRev,
			default => 0,
		};
		return new RevisionState(ContainerState::Archived, $s->sharedRev, $s->publishedRev, $s->wipVersion, $rev);
	}

	private function assertOpen(RevisionState $s): void {
		if ($s->state === ContainerState::Archived) {
			throw new InvalidArgumentException('An archived container is read-only');
		}
	}
}
