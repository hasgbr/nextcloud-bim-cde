<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Spreadsheet\Csv;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Relatório de participação (etapa 5.10, ISO-16): o que um membro fez, acessou e recebeu na obra, **tirado da
 * trilha de auditoria** (que é selada e só de inserção), para o encerramento da participação (ISO 19650-5).
 *
 * - **Fez:** os registros em que ele é o autor (contagem por ação, primeiro e último, e os últimos {@see ENTRIES}).
 * - **Acessou:** as leituras de arquivos (`file.read`), só existem se a obra é sensível e tem a auditoria de leituras
 *   ligada; sem ela o relatório diz que o acesso aos arquivos não foi registrado.
 * - **Recebeu:** o histórico da participação (entrada, papel, equipe, grupos, encerramento), de `member.*`.
 *
 * Só para usuários: uma participação de grupo não tem autor próprio na auditoria.
 */
class ParticipationReportService {
	/** Quantos registros do autor entram na lista (o resumo conta todos, até {@see SCAN}). */
	public const ENTRIES = 500;
	/** Quantos registros do autor são lidos no máximo. */
	public const SCAN = 5000;

	public function __construct(
		private readonly AuditEntryMapper $audit,
		private readonly TeamMapper $teams,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function build(Member $m, int $now): array {
		$teamCode = null;
		if ($m->getTeamId() !== null) {
			try {
				$teamCode = $this->teams->find($m->getTeamId())->getCode();
			} catch (DoesNotExistException) {
				$teamCode = null;
			}
		}
		$isUser = $m->getPrincipalType() === Member::PRINCIPAL_USER;
		$byAction = [];
		$reads = [];
		$entries = [];
		$first = null;
		$last = null;
		$total = 0;
		$truncated = false;
		if ($isUser) {
			$mine = $this->audit->findByActor($m->getProjectId(), $m->getPrincipalId(), self::SCAN);
			$truncated = count($mine) >= self::SCAN;
			$total = count($mine);
			foreach ($mine as $e) {
				$byAction[$e->getAction()] = ($byAction[$e->getAction()] ?? 0) + 1;
				$last = $last === null ? $e->getCreatedAt() : max($last, $e->getCreatedAt());
				$first = $first === null ? $e->getCreatedAt() : min($first, $e->getCreatedAt());
				if ($e->getAction() === 'file.read') {
					$id = (string)$e->getObjectId();
					$data = $e->getData() ?? [];
					$reads[$id] ??= ['fileId' => (int)$id, 'name' => (string)($data['name'] ?? ''), 'count' => 0, 'lastAt' => 0];
					$reads[$id]['count']++;
					$reads[$id]['lastAt'] = max($reads[$id]['lastAt'], $e->getCreatedAt());
				}
				if (count($entries) < self::ENTRIES) {
					$entries[] = $this->entry($e);
				}
			}
			ksort($byAction);
		}
		$received = array_map(fn (AuditEntry $e): array => $this->entry($e) + ['data' => $e->getData()], $this->audit->findByObject($m->getProjectId(), 'member', (string)$m->getId()));
		$reads = array_values($reads);
		usort($reads, static fn (array $a, array $b): int => $b['lastAt'] <=> $a['lastAt']);
		return [
			'member' => [
				'id' => $m->getId(), 'principalType' => $m->getPrincipalType(), 'principalId' => $m->getPrincipalId(), 'role' => $m->getRole(),
				'team' => $teamCode, 'addedAt' => $this->iso($m->getAddedAt()), 'addedBy' => $m->getAddedBy(),
				'endedAt' => $m->getEndedAt() === null ? null : $this->iso($m->getEndedAt()), 'endedBy' => $m->getEndedBy(), 'endReason' => $m->getEndReason(),
			],
			'generatedAt' => $this->iso($now),
			'activityAvailable' => $isUser,
			'activity' => [
				'total' => $total, 'truncated' => $truncated, 'firstAt' => $first === null ? null : $this->iso($first),
				'lastAt' => $last === null ? null : $this->iso($last), 'byAction' => $byAction,
			],
			'reads' => array_map(fn (array $r): array => ['fileId' => $r['fileId'], 'name' => $r['name'], 'count' => $r['count'], 'lastAt' => $this->iso($r['lastAt'])], array_slice($reads, 0, 200)),
			'readsRecorded' => isset($byAction['file.read']),
			'received' => $received,
			'entries' => $entries,
		];
	}

	/**
	 * O relatório em CSV (uma linha por registro do autor e por registro da participação), com o selo de cada um.
	 *
	 * @param array<string, mixed> $report
	 */
	public function csv(array $report): string {
		$rows = [['time', 'kind', 'action', 'object_type', 'object_id', 'seq', 'hash']];
		foreach ((array)($report['received'] ?? []) as $e) {
			$rows[] = [(string)$e['time'], 'received', (string)$e['action'], (string)$e['objectType'], (string)$e['objectId'], (string)$e['seq'], (string)$e['hash']];
		}
		foreach ((array)($report['entries'] ?? []) as $e) {
			$rows[] = [(string)$e['time'], 'activity', (string)$e['action'], (string)$e['objectType'], (string)$e['objectId'], (string)$e['seq'], (string)$e['hash']];
		}
		return Csv::write($rows);
	}

	/** @return array{seq: ?int, hash: ?string, time: string, action: string, objectType: ?string, objectId: ?string} */
	private function entry(AuditEntry $e): array {
		return ['seq' => $e->getSeq(), 'hash' => $e->getEntryHash(), 'time' => $this->iso($e->getCreatedAt()), 'action' => $e->getAction(), 'objectType' => $e->getObjectType(), 'objectId' => $e->getObjectId()];
	}

	private function iso(int $ts): string {
		return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}
}
