<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Guarda o resultado da última verificação de integridade de cada obra (`integrity_<id>` na configuração do
 * app, lazy). É o que o aviso `integrity_warning` da barra lateral e a aba "Auditoria" leem, sem refazer a
 * verificação (que lê os arquivos). O campo `at` da execução anterior é também o ponto de partida do "o que
 * mudou desde a última vez" da verificação diária.
 */
class IntegrityStore {
	public function __construct(
		private readonly IAppConfig $config,
	) {
	}

	/**
	 * @return ?array{at: int, full: bool, ok: bool, files: int, hashed: int, deferred: int, problemCount: int, problems: list<array<string, mixed>>, containers: list<int>, signature: string, watch: array<int, int>, incomplete: bool}
	 */
	public function get(int $projectId): ?array {
		$raw = $this->config->getValueString(Application::APP_ID, $this->key($projectId), '', lazy: true);
		if ($raw === '') {
			return null;
		}
		$data = json_decode($raw, true);
		if (!is_array($data) || !is_int($data['at'] ?? null) || !is_array($data['problems'] ?? null) || !is_array($data['containers'] ?? null)) {
			return null;
		}
		return [
			'at' => $data['at'],
			'full' => (bool)($data['full'] ?? false),
			'ok' => (bool)($data['ok'] ?? false),
			'files' => (int)($data['files'] ?? 0),
			'hashed' => (int)($data['hashed'] ?? 0),
			'deferred' => (int)($data['deferred'] ?? 0),
			'problemCount' => (int)($data['problemCount'] ?? 0),
			'problems' => array_values(array_filter($data['problems'], 'is_array')),
			'containers' => array_values(array_map('intval', $data['containers'])),
			'signature' => (string)($data['signature'] ?? ''),
			'watch' => is_array($data['watch'] ?? null) ? array_map('intval', array_combine(array_map('intval', array_keys($data['watch'])), array_values($data['watch']))) : [],
			'incomplete' => (bool)($data['incomplete'] ?? false),
		];
	}

	/** @param array<string, mixed> $result */
	public function save(int $projectId, array $result): void {
		$this->config->setValueString(Application::APP_ID, $this->key($projectId), json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), lazy: true);
	}

	/** O contêiner (linha do banco) falhou na última verificação? */
	public function hasWarning(int $projectId, int $containerRowId): bool {
		$r = $this->get($projectId);
		return $r !== null && !$r['ok'] && in_array($containerRowId, $r['containers'], true);
	}

	public function forget(int $projectId): void {
		$this->config->deleteKey(Application::APP_ID, $this->key($projectId));
	}

	private function key(int $projectId): string {
		return 'integrity_' . $projectId;
	}
}
