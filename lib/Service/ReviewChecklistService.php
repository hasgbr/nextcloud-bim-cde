<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Ifc\StepHeader;
use OCP\Files\File;
use OCP\IL10N;

/**
 * Checklist de revisão da obra (etapa 5.7, ISO-13) e verificações automáticas.
 *
 * - **Configuração** (`settings.review_checklist`): os esquemas IFC aceitos e a lista de critérios, agrupados nas
 *   categorias do 19650-4 §7 (CDE, conformidade, continuidade, comunicação, consistência e completude). Os seis
 *   critérios padrão têm texto próprio do app (traduzido); o administrador liga, desliga e torna cada um
 *   obrigatório, e acrescenta critérios próprios (texto livre, até {@see self::MAX_CUSTOM}).
 * - **Automáticas**, calculadas ao congelar o arquivo: nome, metadados, integridade (tamanho e `sha256`) e, para
 *   `.ifc`, o esquema do cabeçalho STEP. Só o esquema bloqueia a aprovação, e só quando a obra restringe os
 *   esquemas aceitos; as demais são registradas.
 * - **Manuais**: o líder confirma cada critério ao aprovar; os obrigatórios precisam estar marcados.
 *
 * O resultado fica em `checklist_result` (neutro de idioma: chaves e dados, nunca texto traduzido) e vai para a
 * linha imutável da aprovação.
 */
class ReviewChecklistService {
	public const CATEGORIES = ['cde', 'conformity', 'continuity', 'communication', 'consistency', 'completeness'];
	public const DEFAULT_KEYS = ['cde_metadata', 'conformity_format', 'continuity_previous', 'communication_open', 'consistency_models', 'completeness_scope'];
	public const MAX_CUSTOM = 20;
	public const MAX_TEXT = 200;

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/** Categoria de cada critério padrão. */
	private static function defaultCategory(string $key): string {
		return match ($key) {
			'cde_metadata' => 'cde',
			'conformity_format' => 'conformity',
			'continuity_previous' => 'continuity',
			'communication_open' => 'communication',
			'consistency_models' => 'consistency',
			default => 'completeness',
		};
	}

	/**
	 * A configuração da obra: a gravada, completada com os critérios padrão que faltam (ligados e não obrigatórios).
	 *
	 * @return array{ifcSchemas: list<string>, items: list<array{key: string, category: string, required: bool, enabled: bool, custom: bool, text: ?string}>}
	 */
	public function config(Project $project): array {
		$settings = $project->getSettings();
		$stored = is_array($settings) && is_array($settings['review_checklist'] ?? null) ? $settings['review_checklist'] : [];
		$byKey = [];
		foreach (is_array($stored['items'] ?? null) ? $stored['items'] : [] as $it) {
			if (is_array($it) && is_string($it['key'] ?? null)) {
				$byKey[$it['key']] = $it;
			}
		}
		$items = [];
		foreach (self::DEFAULT_KEYS as $key) {
			$it = $byKey[$key] ?? [];
			$items[] = [
				'key' => $key,
				'category' => self::defaultCategory($key),
				'required' => ($it['required'] ?? false) === true,
				'enabled' => ($it['enabled'] ?? true) !== false,
				'custom' => false,
				'text' => null,
			];
		}
		foreach ($byKey as $key => $it) {
			if (!str_starts_with($key, 'custom-') || !is_string($it['text'] ?? null) || !in_array($it['category'] ?? null, self::CATEGORIES, true)) {
				continue;
			}
			$items[] = [
				'key' => $key,
				'category' => (string)$it['category'],
				'required' => ($it['required'] ?? false) === true,
				'enabled' => ($it['enabled'] ?? true) !== false,
				'custom' => true,
				'text' => $it['text'],
			];
		}
		$schemas = [];
		foreach (is_array($stored['ifc_schemas'] ?? null) ? $stored['ifc_schemas'] : [] as $s) {
			if (is_string($s) && in_array($s, StepHeader::KNOWN_FAMILIES, true)) {
				$schemas[] = $s;
			}
		}
		return ['ifcSchemas' => array_values(array_unique($schemas)), 'items' => $items];
	}

	/**
	 * A configuração com os rótulos no idioma de quem lê (para a interface).
	 *
	 * @return array{ifcSchemas: list<string>, knownSchemas: list<string>, categories: list<array{key: string, label: string}>, items: list<array<string, mixed>>}
	 */
	public function present(Project $project): array {
		$cfg = $this->config($project);
		return [
			'ifcSchemas' => $cfg['ifcSchemas'],
			'knownSchemas' => StepHeader::KNOWN_FAMILIES,
			'categories' => array_map(fn (string $c) => ['key' => $c, 'label' => $this->categoryLabel($c)], self::CATEGORIES),
			'items' => array_map(fn (array $it) => $it + ['categoryLabel' => $this->categoryLabel($it['category']), 'label' => $this->itemLabel($it)], $cfg['items']),
		];
	}

	/**
	 * Grava a configuração (administrador da obra).
	 *
	 * @param array<mixed> $in `ifc_schemas` (lista de famílias conhecidas) e `items` (`key`, `category`, `required`,
	 *                         `enabled`, `text` só dos próprios)
	 * @throws ProjectException INVALID
	 */
	public function save(Project $project, array $in, string $actor): void {
		$schemas = [];
		foreach (is_array($in['ifc_schemas'] ?? null) ? $in['ifc_schemas'] : [] as $s) {
			if (!is_string($s) || !in_array($s, StepHeader::KNOWN_FAMILIES, true)) {
				throw new ProjectException($this->l->t('The IFC schema is not one of the supported ones.'), ProjectException::INVALID);
			}
			$schemas[] = $s;
		}
		$items = [];
		$custom = 0;
		foreach (is_array($in['items'] ?? null) ? $in['items'] : [] as $it) {
			if (!is_array($it) || !is_string($it['key'] ?? null)) {
				throw new ProjectException($this->l->t('The review checklist is not valid.'), ProjectException::INVALID);
			}
			$key = $it['key'];
			$row = ['key' => $key, 'required' => ($it['required'] ?? false) === true, 'enabled' => ($it['enabled'] ?? true) !== false];
			if (in_array($key, self::DEFAULT_KEYS, true)) {
				$row['category'] = self::defaultCategory($key);
			} elseif (preg_match('/^custom-[a-z0-9]{1,12}$/', $key) === 1) {
				$text = trim(is_string($it['text'] ?? null) ? $it['text'] : '');
				$category = $it['category'] ?? null;
				if ($text === '' || mb_strlen($text) > self::MAX_TEXT || !is_string($category) || !in_array($category, self::CATEGORIES, true)) {
					throw new ProjectException($this->l->t('A review criterion needs a category and a text of up to %d characters.', [self::MAX_TEXT]), ProjectException::INVALID);
				}
				if (++$custom > self::MAX_CUSTOM) {
					throw new ProjectException($this->l->t('A project can have up to %d own review criteria.', [self::MAX_CUSTOM]), ProjectException::INVALID);
				}
				$row['category'] = $category;
				$row['text'] = $text;
			} else {
				throw new ProjectException($this->l->t('The review checklist is not valid.'), ProjectException::INVALID);
			}
			if (isset($items[$key])) {
				throw new ProjectException($this->l->t('The review checklist is not valid.'), ProjectException::INVALID);
			}
			$items[$key] = $row;
		}
		$settings = $project->getSettings() ?? [];
		$settings['review_checklist'] = ['ifc_schemas' => array_values(array_unique($schemas)), 'items' => array_values($items)];
		$project->setSettings($settings);
		$this->projects->update($project);
		$this->audit->log($project->getId(), $actor, 'review.checklist_changed', 'project', (string)$project->getId(), [
			'items' => count($items),
			'required' => count(array_filter($items, static fn (array $r) => $r['required'])),
			'ifc_schemas' => array_values(array_unique($schemas)),
		]);
	}

	/**
	 * Verificações automáticas do arquivo congelado.
	 *
	 * @param string $ext extensão do arquivo (sem ponto)
	 * @return list<array<string, mixed>> `key`, `ok`, `blocking` e dados (`found`, `allowed`, `sha256`, `size`)
	 */
	public function automatic(Project $project, File $frozen, string $ext, string $sha256, int $size): array {
		$out = [
			['key' => 'name', 'ok' => true, 'blocking' => false],
			['key' => 'metadata', 'ok' => true, 'blocking' => false],
			['key' => 'integrity', 'ok' => true, 'blocking' => false, 'sha256' => $sha256, 'size' => $size],
		];
		if (strtolower($ext) === 'ifc') {
			$out[] = $this->schemaCheck($project, $frozen);
		}
		return $out;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function schemaCheck(Project $project, File $frozen): array {
		$allowed = $this->config($project)['ifcSchemas'];
		$head = '';
		$h = $frozen->fopen('r');
		if (is_resource($h)) {
			try {
				$head = (string)stream_get_contents($h, StepHeader::MAX_BYTES);
			} finally {
				fclose($h);
			}
		}
		$parsed = StepHeader::parse($head);
		$found = $parsed['families'] ?? [];
		return [
			'key' => 'ifc_schema',
			'ok' => $parsed !== null && ($allowed === [] || array_diff($found, $allowed) === []),
			'blocking' => $allowed !== [],
			'found' => $found,
			'allowed' => $allowed,
			'system' => $parsed['system'] ?? null,
			'views' => $parsed['descriptions'] ?? [],
			'readable' => $parsed !== null,
		];
	}

	/**
	 * Falhas que impedem a aprovação, no idioma de quem lê. O esquema é reavaliado com a configuração de agora
	 * (o administrador pode ter mudado os esquemas aceitos depois do envio).
	 *
	 * @param array<mixed>|null $result `checklist_result` do pedido
	 * @return list<string>
	 */
	public function blockers(Project $project, ?array $result): array {
		$allowed = $this->config($project)['ifcSchemas'];
		$out = [];
		foreach (is_array($result['automatic'] ?? null) ? $result['automatic'] : [] as $c) {
			if (!is_array($c)) {
				continue;
			}
			if (($c['key'] ?? null) === 'ifc_schema') {
				$found = is_array($c['found'] ?? null) ? array_values(array_filter($c['found'], 'is_string')) : [];
				if ($allowed !== [] && (($c['readable'] ?? false) !== true || array_diff($found, $allowed) !== [])) {
					$out[] = ($c['readable'] ?? false) === true
						? $this->l->t('The IFC schema of the file (%1$s) is not one the project accepts (%2$s).', [implode(', ', $found), implode(', ', $allowed)])
						: $this->l->t('The header of the IFC file could not be read, so its schema cannot be checked (accepted: %s).', [implode(', ', $allowed)]);
				}
			} elseif (($c['blocking'] ?? false) === true && ($c['ok'] ?? true) === false) {
				$out[] = $this->l->t('An automatic check failed.');
			}
		}
		return $out;
	}

	/**
	 * Confere o que o líder marcou contra os critérios obrigatórios e monta o registro manual.
	 *
	 * @param list<mixed> $checked chaves dos critérios confirmados
	 * @return list<array{key: string, category: string, required: bool, checked: bool, text?: string}>
	 * @throws ProjectException INVALID se falta algum obrigatório ou há chave desconhecida
	 */
	public function manual(Project $project, array $checked): array {
		$cfg = $this->config($project);
		$active = [];
		foreach ($cfg['items'] as $it) {
			if ($it['enabled']) {
				$active[$it['key']] = $it;
			}
		}
		$marked = [];
		foreach ($checked as $k) {
			if (!is_string($k) || !isset($active[$k])) {
				throw new ProjectException($this->l->t('The review checklist is not valid.'), ProjectException::INVALID);
			}
			$marked[$k] = true;
		}
		$missing = [];
		$rows = [];
		foreach ($active as $key => $it) {
			$ok = isset($marked[$key]);
			if ($it['required'] && !$ok) {
				$missing[] = $this->itemLabel($it);
			}
			$row = ['key' => $key, 'category' => $it['category'], 'required' => $it['required'], 'checked' => $ok];
			if ($it['custom']) {
				$row['text'] = (string)$it['text'];
			}
			$rows[] = $row;
		}
		if ($missing !== []) {
			throw new ProjectException($this->l->t('Confirm the required review criteria first: %s', [implode('; ', $missing)]), ProjectException::INVALID);
		}
		return $rows;
	}

	/** @param array{key: string, text: ?string, custom: bool, ...} $it */
	private function itemLabel(array $it): string {
		if ($it['custom']) {
			return (string)$it['text'];
		}
		return match ($it['key']) {
			'cde_metadata' => $this->l->t('The container ID, title and metadata are correct'),
			'conformity_format' => $this->l->t('The file is in the agreed format and schema version'),
			'continuity_previous' => $this->l->t('The content follows from the previous revision and nothing was lost'),
			'communication_open' => $this->l->t('The file opens without errors and its size is reasonable for exchange'),
			'consistency_models' => $this->l->t('The content is consistent with the information of the other disciplines'),
			default => $this->l->t('The content is complete for its purpose and suitability code'),
		};
	}

	private function categoryLabel(string $category): string {
		return match ($category) {
			'cde' => $this->l->t('CDE'),
			'conformity' => $this->l->t('Conformity'),
			'continuity' => $this->l->t('Continuity'),
			'communication' => $this->l->t('Communication'),
			'consistency' => $this->l->t('Consistency'),
			default => $this->l->t('Completeness'),
		};
	}
}
