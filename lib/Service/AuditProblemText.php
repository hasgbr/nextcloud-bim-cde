<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Audit\AuditChainVerifier;
use OCP\IL10N;

/**
 * Textos (traduzidos) dos códigos de problema da verificação da auditoria, para o occ e para a interface.
 */
class AuditProblemText {
	public function __construct(
		private readonly IL10N $l,
	) {
	}

	/** Problema de uma cadeia no banco. */
	public function problem(string $code, ?int $seq): string {
		$at = $seq === null ? '' : ' ' . $this->l->t('(record %d)', [$seq]);
		return match ($code) {
			AuditChainVerifier::GAP => $this->l->t('A record is missing before this one; the sequence has a gap.') . $at,
			AuditChainVerifier::PREV_MISMATCH => $this->l->t('The record does not continue the previous one (moved or inserted).') . $at,
			AuditChainVerifier::HASH_MISMATCH => $this->l->t('The record was changed after it was written (its seal does not match).') . $at,
			AuditChainVerifier::WRONG_CHAIN => $this->l->t('The record belongs to another project than its chain.') . $at,
			AuditChainVerifier::EMPTY => $this->l->t('The audit trail of this project has no records (they were deleted).'),
			AuditChainVerifier::HEAD_MISMATCH => $this->l->t('The end of the chain does not match the last record (records were deleted from the end).') . $at,
			default => $this->l->t('Unknown problem.') . $at,
		};
	}

	/** Problema de um arquivo de exportação (`codigo` ou `codigo@seq`). */
	public function documentProblem(string $problem): string {
		[$code, $seq] = array_pad(explode('@', $problem, 2), 2, null);
		$at = $seq === null ? '' : ' ' . $this->l->t('(record %s)', [$seq]);
		return match ($code) {
			'format', 'entry_format' => $this->l->t('The file is not a valid audit export.'),
			'gap' => $this->l->t('A record is missing before this one; the sequence has a gap.') . $at,
			'prev_mismatch' => $this->l->t('The record does not continue the previous one (moved or inserted).') . $at,
			'hash_mismatch' => $this->l->t('The record was changed after it was written (its seal does not match).') . $at,
			'head' => $this->l->t('The head of the chain written in the file does not match its records.'),
			'seal' => $this->l->t('The seal of the file does not match: it was edited, or it was made on another instance.'),
			'database_shorter' => $this->l->t('The database has fewer records than the file (records were deleted from the end).') . $at,
			'database_chain' => $this->l->t('The audit trail in the database itself fails the integrity check.'),
			'database_differs' => $this->l->t('The database has a different record from the file.') . $at,
			default => $this->l->t('Unknown problem.'),
		};
	}
}
