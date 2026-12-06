<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use InvalidArgumentException;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Naming\NamingConvention;
use OCA\BimCde\Naming\NamingMessages;
use OCA\BimCde\Naming\NamingValidator;
use OCP\IL10N;

/**
 * Convenção de nomenclatura de cada obra (etapa 5.2): leitura (com o padrão quando a obra não configurou),
 * gravação com auditoria e validação de nomes de arquivo, com mensagens no idioma de quem lê.
 */
class NamingService {
	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly NamingValidator $validator,
		private readonly NamingMessages $messages,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/** A convenção da obra: a gravada ou, na falta, a padrão com o código da obra. */
	public function convention(Project $project): NamingConvention {
		$settings = $project->getSettings();
		$stored = is_array($settings) ? ($settings['naming'] ?? null) : null;
		if (is_array($stored)) {
			try {
				return NamingConvention::fromArray($stored);
			} catch (InvalidArgumentException) {
				// configuração antiga ou adulterada: volta ao padrão em vez de recusar todos os arquivos
			}
		}
		return NamingConvention::default($project->getCode());
	}

	/** A obra já tem convenção própria gravada? */
	public function isCustom(Project $project): bool {
		$settings = $project->getSettings();
		return is_array($settings) && is_array($settings['naming'] ?? null);
	}

	/**
	 * Grava a convenção da obra.
	 *
	 * @param array<mixed> $data formato de `NamingConvention::toArray()`
	 * @throws ProjectException INVALID quando a configuração não é aceita
	 */
	public function save(Project $project, array $data, string $actor): NamingConvention {
		try {
			$convention = NamingConvention::fromArray($data);
		} catch (InvalidArgumentException $e) {
			throw new ProjectException($this->invalidMessage($e->getMessage()), ProjectException::INVALID, $e);
		}
		$settings = $project->getSettings() ?? [];
		$settings['naming'] = $convention->toArray();
		$project->setSettings($settings);
		$this->projects->update($project);
		$this->audit->log($project->getId(), $actor, 'naming.changed', 'project', (string)$project->getId(), ['fields' => count($convention->fields), 'delimiter' => $convention->delimiter]);
		return $convention;
	}

	/**
	 * Confere o nome contra a convenção da obra.
	 *
	 * @param string $lang idioma de quem lê (`pt_BR`, `en`…), para os rótulos dos campos
	 * @return array{valid: bool, errors: list<array{field: ?string, kind: string, value: ?string, message: string}>}
	 */
	public function validate(Project $project, string $filename, string $lang): array {
		$convention = $this->convention($project);
		$errors = [];
		foreach ($this->validator->validate($convention, $filename) as $e) {
			$errors[] = $this->messages->describe($e, $convention, $this->l, $lang);
		}
		return ['valid' => $errors === [], 'errors' => $errors];
	}

	private function invalidMessage(string $reason): string {
		return match ($reason) {
			'delimiter' => $this->l->t('The delimiter must be "-" or "_".'),
			'fields' => $this->l->t('The convention needs between 1 and %d fields.', [NamingConvention::MAX_FIELDS]),
			'key' => $this->l->t('Each field needs a unique key of lowercase letters, digits and underscore, starting with a letter.'),
			'length' => $this->l->t('Each field needs a valid character set and a length between 1 and 64.'),
			'codes' => $this->l->t('Codes must be letters and digits only (no delimiter), at most 64 characters, at most %d per field.', [NamingConvention::MAX_CODES]),
			default => $this->l->t('Each field needs a label in at least one language, with at most 64 characters.'),
		};
	}
}
