<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\BackgroundJob\ReconcileJob;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Notification\NotificationSender;
use OCA\BimCde\Storage\ProjectMountResolver;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IGroupManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reconciliação depois que o app volta a funcionar (pendência P.1).
 *
 * Com o app desativado (travamento, atualização do Nextcloud que o desabilita por `max-version`), nada
 * do que acontece passa pela auditoria nem pela sincronização de grupos, e a máscara das obras
 * legadas some (R-11). Ao reabilitar ou atualizar o app, o passo de reparo `post-migration` chama
 * {@see schedule()}, que registra a janela e agenda {@see run()} no cron:
 *
 * - **obras ISO:** `repair` (pastas, grupos, compartilhamentos, membros) **corrigindo** o que divergiu,
 *   e a verificação de integridade normal (a mesma do job diário, que avisa os administradores da obra);
 * - **obras legadas:** lista os arquivos alterados dentro da janela, marcando os que ficam fora das
 *   pastas das equipes (áreas que a máscara deixa só leitura). Nada é desfeito: é para revisão. A
 *   máscara volta sozinha no estado gravado na obra (ligada ou não), porque o app não mexe nela;
 * - grava o resumo (`reconcile_last`), a auditoria `app.reconciled` e avisa os administradores do
 *   Nextcloud quando houve janela sem o app ou algo a revisar; o setup check mostra o resumo até
 *   `occ bimcde:reconcile --ack`.
 *
 * A janela começa em `disabled_at` (gravado por `AppDisabledListener` quando a desativação passa pelo
 * app) ou, se não houver, no último sinal do `HeartbeatJob` quando ele tem mais de {@see GAP} segundos
 * (desativação automática numa atualização, que não avisa o app). Sem nenhum dos dois, a
 * reconciliação roda do mesmo jeito (atualização comum), só sem a lista de alterações das legadas.
 */
class ReconciliationService {
	public const KEY_HEARTBEAT = 'heartbeat_at';
	public const KEY_DISABLED_AT = 'disabled_at';
	public const KEY_PENDING = 'reconcile_pending';
	public const KEY_LAST = 'reconcile_last';
	/** Segundos sem sinal do cron a partir dos quais se supõe que o app esteve fora. */
	public const GAP = 3600;

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly ProjectService $projectService,
		private readonly RepairService $repair,
		private readonly IntegrityService $integrity,
		private readonly StructureBuilder $structure,
		private readonly LegacyChangeScanner $scanner,
		private readonly AuditService $audit,
		private readonly NotificationSender $sender,
		private readonly IGroupManager $groups,
		private readonly IJobList $jobs,
		private readonly IAppConfig $config,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Janela em que o app ficou fora, se há indício dela.
	 *
	 * @return array{from: int, to: int, source: 'disabled_event'|'heartbeat'}|null
	 */
	public static function window(int $now, int $disabledAt, int $heartbeat, int $gap = self::GAP): ?array {
		if ($disabledAt > 0 && $disabledAt <= $now) {
			return ['from' => $disabledAt, 'to' => $now, 'source' => 'disabled_event'];
		}
		if ($heartbeat > 0 && $now - $heartbeat > $gap) {
			return ['from' => $heartbeat, 'to' => $now, 'source' => 'heartbeat'];
		}
		return null;
	}

	/** Sinal de vida (cron com o app ativo). */
	public function heartbeat(): void {
		$this->config->setValueInt(Application::APP_ID, self::KEY_HEARTBEAT, $this->time->getTime(), lazy: true);
	}

	/**
	 * Chamado pelo passo de reparo ao reabilitar ou atualizar o app: registra a janela e agenda a
	 * reconciliação. Nunca lança.
	 *
	 * @return array{from: int, to: int, source: string}|null janela encontrada
	 */
	public function schedule(string $actor): ?array {
		$now = $this->time->getTime();
		$window = self::window(
			$now,
			$this->config->getValueInt(Application::APP_ID, self::KEY_DISABLED_AT, 0, lazy: true),
			$this->config->getValueInt(Application::APP_ID, self::KEY_HEARTBEAT, 0, lazy: true),
		);
		try {
			$this->config->setValueString(Application::APP_ID, self::KEY_PENDING, (string)json_encode($window ?? ['from' => null, 'to' => $now, 'source' => 'none']), lazy: true);
			$this->config->deleteKey(Application::APP_ID, self::KEY_DISABLED_AT);
			$this->heartbeat();
			$this->audit->log(null, $actor, 'app.reenabled', 'app', Application::APP_ID, ['window' => $window]);
			$this->jobs->add(ReconcileJob::class);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: não foi possível agendar a reconciliação', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return $window;
	}

	/**
	 * Roda a reconciliação agora.
	 *
	 * @param ?int $since início da janela (null: usa a agendada; sem janela, não lista alterações das legadas)
	 * @param ?string $only código de uma obra (null: todas). Com uma obra só, a reconciliação agendada continua pendente
	 * @return array{at: int, from: ?int, to: int, source: string, iso: array<string, list<string>>, integrity: array<string, int>, legacy: array<string, array{mask: bool, total: int, outsideTeams: int, changed: list<array{path: string, mtime: int, teamArea: bool}>}>, errors: array<string, string>, findings: int}
	 */
	public function run(?int $since, string $actor, ?string $only = null): array {
		$now = $this->time->getTime();
		$pending = json_decode($this->config->getValueString(Application::APP_ID, self::KEY_PENDING, '', lazy: true), true);
		$source = 'manual';
		if ($since === null && is_array($pending)) {
			$since = isset($pending['from']) ? (int)$pending['from'] : null;
			$source = (string)($pending['source'] ?? 'none');
		}
		$summary = ['at' => $now, 'from' => $since, 'to' => $now, 'source' => $source, 'iso' => [], 'integrity' => [], 'legacy' => [], 'errors' => [], 'findings' => 0];

		foreach ($this->projects->findAll() as $project) {
			$code = $project->getCode();
			if ($only !== null && $code !== $only) {
				continue;
			}
			try {
				if ($project->getMode() === Project::MODE_ISO) {
					$fixes = $this->repair->repair($project, false, false, $actor);
					if ($fixes !== []) {
						$summary['iso'][$code] = array_map(static fn (array $f) => $f['detail'], $fixes);
						$summary['findings'] += count($fixes);
					}
					$result = $this->integrity->run($project, false, $actor);
					if ($result['problemCount'] > 0) {
						$summary['integrity'][$code] = $result['problemCount'];
						$summary['findings'] += $result['problemCount'];
					}
				} elseif ($since !== null) {
					$scan = $this->scanner->scan($this->structure->projectRoot($project), $since, $this->projectService->structuralPaths($project));
					if ($scan['total'] > 0) {
						$summary['legacy'][$code] = ['mask' => ProjectMountResolver::isMasked($project)] + $scan;
						$summary['findings'] += $scan['outsideTeams'];
					}
				}
			} catch (Throwable $e) {
				$summary['errors'][$code] = $e->getMessage();
				$summary['findings']++;
				$this->logger->warning('bimcde: falha ao reconciliar a obra ' . $code, ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}

		$this->config->setValueString(Application::APP_ID, self::KEY_LAST, (string)json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lazy: true);
		if ($only === null) {
			$this->config->deleteKey(Application::APP_ID, self::KEY_PENDING);
		}
		$this->audit->log(null, $actor, 'app.reconciled', 'app', Application::APP_ID, [
			'from' => $since,
			'to' => $now,
			'source' => $source,
			'iso_fixed' => array_map('count', $summary['iso']),
			'integrity' => $summary['integrity'],
			'legacy_changed' => array_map(static fn (array $l) => $l['total'], $summary['legacy']),
			'errors' => array_keys($summary['errors']),
		]);
		if ($summary['findings'] > 0 || $since !== null) {
			$this->notifyAdmins($summary);
		}
		return $summary;
	}

	/**
	 * Último resumo, se ainda não foi conferido.
	 *
	 * @return array<string, mixed>|null
	 */
	public function last(): ?array {
		$data = json_decode($this->config->getValueString(Application::APP_ID, self::KEY_LAST, '', lazy: true), true);
		return is_array($data) && empty($data['acknowledged']) ? $data : null;
	}

	/** A reconciliação está agendada e ainda não rodou? */
	public function isPending(): bool {
		return $this->config->getValueString(Application::APP_ID, self::KEY_PENDING, '', lazy: true) !== '';
	}

	/** Marca o último resumo como conferido (some do setup check). */
	public function acknowledge(string $actor): bool {
		$data = json_decode($this->config->getValueString(Application::APP_ID, self::KEY_LAST, '', lazy: true), true);
		if (!is_array($data) || !empty($data['acknowledged'])) {
			return false;
		}
		$data['acknowledged'] = $this->time->getTime();
		$this->config->setValueString(Application::APP_ID, self::KEY_LAST, (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lazy: true);
		$this->audit->log(null, $actor, 'app.reconciliation_acknowledged', 'app', Application::APP_ID);
		return true;
	}

	/** @param array{findings: int, from: ?int, iso: array<string, mixed>, legacy: array<string, mixed>, integrity: array<string, int>, errors: array<string, string>} $summary */
	private function notifyAdmins(array $summary): void {
		try {
			foreach ($this->groups->get('admin')?->getUsers() ?? [] as $admin) {
				$this->sender->send($admin->getUID(), 'app_reconciled', [
					'findings' => $summary['findings'],
					'window' => $summary['from'] !== null,
					'projects' => count($summary['iso']) + count($summary['legacy']) + count($summary['integrity']) + count($summary['errors']),
				], 'app', Application::APP_ID);
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: não foi possível avisar os administradores sobre a reconciliação', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
