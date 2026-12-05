<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use InvalidArgumentException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ProjectTemplate;
use OCP\IL10N;

/**
 * Templates de estrutura de obra embutidos no app (lib/Resources/templates/<id>.json).
 */
class TemplateService {
	public const DEFAULT_ID = 'iso-ptbr';
	private const DIR = __DIR__ . '/../Resources/templates';

	public function __construct(
		private readonly IL10N $l,
	) {
	}

	/** @return list<string> ids disponíveis, em ordem alfabética */
	public function ids(): array {
		$ids = array_map(static fn (string $f) => basename($f, '.json'), glob(self::DIR . '/*.json') ?: []);
		sort($ids);
		return $ids;
	}

	/** @throws ProjectException se o template não existir ou for inválido */
	public function get(string $id): ProjectTemplate {
		if (!in_array($id, $this->ids(), true)) {
			throw new ProjectException($this->l->t('Unknown project template "%s".', [$id]), ProjectException::INVALID);
		}
		try {
			$data = json_decode((string)file_get_contents(self::DIR . '/' . $id . '.json'), true, 16, JSON_THROW_ON_ERROR);
			if (!is_array($data)) {
				throw new InvalidArgumentException('Template não é um objeto JSON');
			}
			return ProjectTemplate::fromArray($data);
		} catch (\JsonException|InvalidArgumentException $e) {
			throw new ProjectException($this->l->t('The project template "%s" is invalid.', [$id]), ProjectException::FAILED, $e);
		}
	}
}
