<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\SuitabilityCode;
use OCA\BimCde\Db\SuitabilityCodeMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\SuitabilityCatalog;
use OCP\IL10N;

/**
 * Códigos de adequação de uma obra: os padrão (traduzidos na exibição) mais os próprios da obra.
 */
class SuitabilityService {
	public const MAX_LABEL = 128;

	public function __construct(
		private readonly SuitabilityCodeMapper $codes,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Todos os códigos da obra, no idioma de $l (o da pessoa que lê).
	 *
	 * @param string $lang `pt_BR`, `en` ou outro (o rótulo próprio da obra cai em inglês quando não há)
	 * @return list<array{code: string, state: string, label: string, builtIn: bool}>
	 */
	public function forProject(int $projectId, string $lang): array {
		$out = [];
		foreach (SuitabilityCatalog::builtIn() as $code => $state) {
			$out[] = ['code' => $code, 'state' => $state->value, 'label' => (string)SuitabilityCatalog::label($code, $this->l), 'builtIn' => true];
		}
		foreach ($this->codes->findByProject($projectId) as $c) {
			$out[] = ['code' => $c->getCode(), 'state' => $c->getState(), 'label' => self::customLabel($c, $lang), 'builtIn' => false];
		}
		return $out;
	}

	/** O código existe na obra (padrão ou próprio) e se aplica ao estado dado? */
	public function isValid(int $projectId, string $code, ContainerState $state): bool {
		foreach ($this->forProject($projectId, 'en') as $c) {
			if ($c['code'] === $code) {
				return $c['state'] === $state->value;
			}
		}
		return false;
	}

	/**
	 * Cria um código próprio.
	 *
	 * @throws ProjectException INVALID (código mal formado, estado que não aceita adequação, rótulo vazio ou longo) ou CONFLICT (já existe)
	 */
	public function add(int $projectId, string $code, ContainerState $state, string $labelPt, string $labelEn): SuitabilityCode {
		if (preg_match('/^[a-z][a-z0-9_]{1,31}$/', $code) !== 1) {
			throw new ProjectException($this->l->t('The code must have 2 to 32 characters: lowercase letters, digits and underscore, starting with a letter.'), ProjectException::INVALID);
		}
		if (!in_array($state, [ContainerState::Shared, ContainerState::Published], true)) {
			throw new ProjectException($this->l->t('Suitability only applies to shared and published containers.'), ProjectException::INVALID);
		}
		foreach ([$labelPt, $labelEn] as $label) {
			if (trim($label) === '' || mb_strlen($label) > self::MAX_LABEL) {
				throw new ProjectException($this->l->t('Both labels are required and have at most %d characters.', [self::MAX_LABEL]), ProjectException::INVALID);
			}
		}
		if (SuitabilityCatalog::isBuiltIn($code)) {
			throw new ProjectException($this->l->t('This code already exists.'), ProjectException::CONFLICT);
		}
		$c = new SuitabilityCode();
		$c->setProjectId($projectId);
		$c->setCode($code);
		$c->setState($state->value);
		$c->setLabelPt(trim($labelPt));
		$c->setLabelEn(trim($labelEn));
		try {
			return $this->codes->insert($c);
		} catch (\OCP\DB\Exception $e) {
			if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ProjectException($this->l->t('This code already exists.'), ProjectException::CONFLICT, $e);
			}
			throw $e;
		}
	}

	private static function customLabel(SuitabilityCode $c, string $lang): string {
		$pt = (string)$c->getLabelPt();
		$en = (string)$c->getLabelEn();
		return str_starts_with($lang, 'pt') ? ($pt !== '' ? $pt : $en) : ($en !== '' ? $en : $pt);
	}
}
