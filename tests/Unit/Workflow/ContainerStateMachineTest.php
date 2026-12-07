<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Workflow;

use OCA\BimCde\Workflow\ContainerStateMachine as M;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Etapa 5.3: a tabela de transições do pedido de revisão (decisão A). */
class ContainerStateMachineTest extends TestCase {
	/** @return array<string, array{string, string, ?string}> */
	public static function transitions(): array {
		return [
			'aprovar o pendente' => [M::PENDING, M::ACTION_APPROVE, M::APPROVING],
			'rejeitar o pendente' => [M::PENDING, M::ACTION_REJECT, M::REJECTED],
			'cancelar o pendente' => [M::PENDING, M::ACTION_CANCEL, M::CANCELLED],
			'não aprova enquanto congela' => [M::FREEZING, M::ACTION_APPROVE, null],
			'não rejeita enquanto congela' => [M::FREEZING, M::ACTION_REJECT, null],
			'não decide em duplicidade durante a cópia' => [M::APPROVING, M::ACTION_APPROVE, null],
			'não rejeita durante a cópia' => [M::APPROVING, M::ACTION_REJECT, null],
			'não cancela durante a cópia' => [M::APPROVING, M::ACTION_CANCEL, null],
			'aprovado é final' => [M::APPROVED, M::ACTION_REJECT, null],
			'rejeitado é final' => [M::REJECTED, M::ACTION_APPROVE, null],
			'cancelado é final' => [M::CANCELLED, M::ACTION_APPROVE, null],
			'falho é final' => [M::FAILED, M::ACTION_APPROVE, null],
			'ação desconhecida' => [M::PENDING, 'publish', null],
			'estado desconhecido' => ['x', M::ACTION_APPROVE, null],
		];
	}

	#[DataProvider('transitions')]
	public function testTransitions(string $from, string $action, ?string $to): void {
		$this->assertSame($to, M::next($from, $action));
	}

	public function testOnlyInProgressRequestsHoldTheContainer(): void {
		foreach ([M::FREEZING, M::PENDING, M::APPROVING] as $s) {
			$this->assertTrue(M::isOpen($s), $s);
		}
		foreach ([M::APPROVED, M::REJECTED, M::CANCELLED, M::FAILED, 'x'] as $s) {
			$this->assertFalse(M::isOpen($s), $s);
		}
		$this->assertSame([M::FREEZING, M::PENDING, M::APPROVING], M::openStatuses());
	}

	public function testTheFrozenContentExistsOnlyWhilePendingOrApproving(): void {
		$this->assertTrue(M::hasStagedContent(M::PENDING));
		$this->assertTrue(M::hasStagedContent(M::APPROVING));
		foreach ([M::FREEZING, M::APPROVED, M::REJECTED, M::CANCELLED, M::FAILED] as $s) {
			$this->assertFalse(M::hasStagedContent($s), $s);
		}
	}
}
