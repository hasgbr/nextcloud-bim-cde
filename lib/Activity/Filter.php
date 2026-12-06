<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

use OCA\BimCde\AppInfo\Application;
use OCP\Activity\IFilter;
use OCP\IL10N;
use OCP\IURLGenerator;

/** Filtro "CDE BIM" na barra lateral do app Activity. */
class Filter implements IFilter {
	public function __construct(
		private readonly IL10N $l,
		private readonly IURLGenerator $urls,
	) {
	}

	public function getIdentifier(): string {
		return 'bimcde';
	}

	public function getName(): string {
		return $this->l->t('CDE BIM');
	}

	public function getPriority(): int {
		return 40;
	}

	public function getIcon(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath('bimcde', 'app-dark.svg'));
	}

	/**
	 * @param string[] $types
	 * @return string[]
	 */
	public function filterTypes(array $types): array {
		return array_values(array_intersect(ActivityTypes::all(), $types));
	}

	/** @return string[] */
	public function allowedApps(): array {
		return [Application::APP_ID];
	}
}
