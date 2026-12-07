<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Audit;

use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;

/**
 * Confere a cadeia de selos da trilha de auditoria (etapa 5.10, `occ bimcde:audit:verify`, API de verificação).
 *
 * Por cadeia (uma por obra, mais a dos registros sem obra) confere, em ordem de `seq`:
 * - sem buraco: o `seq` começa em 1 e sobe de um em um (registro apagado no meio);
 * - `prev_hash` igual ao `entry_hash` do registro anterior (registro trocado de lugar ou inserido);
 * - `entry_hash` igual ao HMAC recalculado do conteúdo (registro alterado);
 * - `chain_id` igual à obra do registro;
 * - a ponta guardada (`bimcde_audit_head`) igual ao último registro (registros do fim apagados);
 * e, no banco todo, os registros sem selo (inseridos fora do serviço).
 *
 * O resultado usa **códigos** de problema neutros de idioma; quem exibe traduz. Lê em lotes: não carrega a
 * trilha inteira na memória.
 */
class AuditChainVerifier {
	public const BATCH = 1000;
	/** Quantos problemas listar por cadeia (depois disso só se conta). */
	public const MAX_PROBLEMS = 20;

	public const GAP = 'gap';
	public const PREV_MISMATCH = 'prev_mismatch';
	public const HASH_MISMATCH = 'hash_mismatch';
	public const WRONG_CHAIN = 'wrong_chain';
	public const HEAD_MISMATCH = 'head_mismatch';
	/** Obra sem nenhum registro na trilha (toda obra tem ao menos a criação): a cadeia e a ponta foram apagadas. */
	public const EMPTY = 'empty';

	public function __construct(
		private readonly AuditEntryMapper $mapper,
		private readonly AuditHasher $hasher,
	) {
	}

	/**
	 * @param int|null $projectId só a cadeia desta obra; null = todas
	 * @return array{ok: bool, unsealed: int, strays: int, chains: list<array{chain: int, entries: int, ok: bool, head: array{seq: int, hash: ?string}|null, problems: list<array{seq: ?int, code: string}>, problemCount: int}>}
	 */
	public function verify(?int $projectId = null): array {
		$chains = [];
		$ok = true;
		foreach ($this->mapper->chainIds($projectId) as $chain) {
			$r = $this->verifyChain($chain, $projectId !== null && $projectId > 0);
			$ok = $ok && $r['ok'];
			$chains[] = $r;
		}
		$unsealed = $this->mapper->countUnsealed($projectId);
		$strays = $this->mapper->countStrays($projectId);
		return ['ok' => $ok && $unsealed === 0 && $strays === 0, 'unsealed' => $unsealed, 'strays' => $strays, 'chains' => $chains];
	}

	/**
	 * @return array{chain: int, entries: int, ok: bool, head: array{seq: int, hash: ?string}|null, problems: list<array{seq: ?int, code: string}>, problemCount: int}
	 */
	private function verifyChain(int $chain, bool $mustHaveRecords = false): array {
		$problems = [];
		$count = 0;
		$bad = 0;
		$note = static function (?int $seq, string $code) use (&$problems, &$bad): void {
			$bad++;
			if (count($problems) < self::MAX_PROBLEMS) {
				$problems[] = ['seq' => $seq, 'code' => $code];
			}
		};
		$prev = null;
		$expected = 1;
		$after = 0;
		$last = null;
		while (true) {
			$batch = $this->mapper->chainBatch($chain, $after, self::BATCH);
			if ($batch === []) {
				break;
			}
			foreach ($batch as $e) {
				$seq = (int)$e->getSeq();
				$after = $seq;
				$count++;
				if ($seq !== $expected) {
					$note($seq, self::GAP);
				}
				$expected = $seq + 1;
				if ($e->getPrevHash() !== $prev) {
					$note($seq, self::PREV_MISMATCH);
				}
				if (($e->getProjectId() ?? 0) !== $chain) {
					$note($seq, self::WRONG_CHAIN);
				}
				if (!$this->hasher->equals($this->recompute($e, $chain), $e->getEntryHash())) {
					$note($seq, self::HASH_MISMATCH);
				}
				$prev = $e->getEntryHash();
				$last = ['seq' => $seq, 'hash' => $e->getEntryHash()];
			}
		}
		if ($count === 0 && $mustHaveRecords) {
			$note(null, self::EMPTY);
		}
		$head = $this->mapper->head($chain);
		if (($head['seq'] ?? 0) !== ($last['seq'] ?? 0) || ($head['hash'] ?? null) !== ($last['hash'] ?? null)) {
			$note($head['seq'] ?? null, self::HEAD_MISMATCH);
		}
		return ['chain' => $chain, 'entries' => $count, 'ok' => $bad === 0, 'head' => $last, 'problems' => $problems, 'problemCount' => $bad];
	}

	private function recompute(AuditEntry $e, int $chain): string {
		return $this->hasher->seal($e->getPrevHash(), $chain, (int)$e->getSeq(), $e->getProjectId(), $e->getActorUid(), $e->getAction(), $e->getObjectType(), $e->getObjectId(), $e->getData(), $e->getCreatedAt());
	}
}
