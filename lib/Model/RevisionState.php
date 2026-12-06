<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Retrato dos números de um contêiner (neutro de idioma): estado, última revisão compartilhada e publicada,
 * versão de WIP desde a última revisão e, se arquivado, a revisão em que foi arquivado. Imutável: o
 * `RevisionCalculator` devolve sempre um retrato novo.
 */
final class RevisionState {
	public function __construct(
		public readonly ContainerState $state = ContainerState::Wip,
		public readonly int $sharedRev = 0,
		public readonly int $publishedRev = 0,
		public readonly int $wipVersion = 0,
		public readonly int $archivedRev = 0,
	) {
	}
}
