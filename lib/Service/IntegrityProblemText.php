<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCP\IL10N;

/** Texto (no idioma de quem lê) de cada problema da verificação de integridade. */
class IntegrityProblemText {
	public function __construct(
		private readonly IL10N $l,
	) {
	}

	/** @param array<string, mixed> $p problema como guardado por `IntegrityService` */
	public function describe(array $p): string {
		$id = (string)($p['container'] ?? '');
		$path = (string)($p['path'] ?? '');
		return match ($p['code'] ?? '') {
			IntegrityService::MISSING => $this->l->t('The file of the container %s is missing or cannot be read.', [$id]),
			IntegrityService::SIZE => $this->l->t('The size of the file of the container %s differs from the recorded one.', [$id]),
			IntegrityService::HASH => $this->l->t('The content of the file of the container %s differs from its recorded checksum.', [$id]),
			IntegrityService::NO_RECORD => $this->l->t('The container %s has no recorded checksum to check its file against.', [$id]),
			IntegrityService::ORPHAN => $this->l->t('"%s" is in a controlled area but no container refers to it.', [$path]),
			IntegrityService::MISPLACED => $this->l->t('The file of the container %1$s is not where it should be: "%2$s".', [$id, $path]),
			IntegrityService::FOLDER_MISSING => $this->l->t('The folder of the project was not found.'),
			default => $this->l->t('Unknown problem.'),
		};
	}
}
