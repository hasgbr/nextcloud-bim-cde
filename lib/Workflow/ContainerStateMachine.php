<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

/**
 * A máquina de estados do pedido de revisão (decisão A), declarativa e sem dependência do Nextcloud.
 * Códigos neutros de idioma; os textos e as letras são montados na exibição.
 *
 * ```
 *   (submit) → freezing → pending → approving → approved
 *                  │          │  ╲       │
 *                  ↓          │   ╲      ↓ (falha: volta a pending, com o erro)
 *                failed       ├→ rejected
 *                             └→ cancelled
 * ```
 *
 * `freezing`: copiando o arquivo do WIP para o staging (assíncrono acima do limite de tamanho).
 * `pending`: conteúdo congelado, aguardando a decisão do líder da equipe.
 * `approving`: a cópia para a área Compartilhado está em andamento; bloqueia decisões concorrentes.
 */
final class ContainerStateMachine {
	public const FREEZING = 'freezing';
	public const PENDING = 'pending';
	public const APPROVING = 'approving';
	public const APPROVED = 'approved';
	public const REJECTED = 'rejected';
	public const CANCELLED = 'cancelled';
	public const FAILED = 'failed';

	/** Ações do usuário sobre um pedido. */
	public const ACTION_APPROVE = 'approve_share';
	public const ACTION_REJECT = 'reject_share';
	public const ACTION_CANCEL = 'cancel_review';

	/** @var array<string, array<string, string>> estado → ação → estado seguinte */
	private const TRANSITIONS = [
		self::PENDING => [
			self::ACTION_APPROVE => self::APPROVING,
			self::ACTION_REJECT => self::REJECTED,
			self::ACTION_CANCEL => self::CANCELLED,
		],
	];

	/** Estados em que o pedido ainda ocupa o contêiner (um por contêiner). */
	private const OPEN = [self::FREEZING, self::PENDING, self::APPROVING];

	/** @return ?string o estado seguinte, ou null se a ação não é permitida neste estado */
	public static function next(string $status, string $action): ?string {
		return self::TRANSITIONS[$status][$action] ?? null;
	}

	/** O pedido ainda está em andamento? */
	public static function isOpen(string $status): bool {
		return in_array($status, self::OPEN, true);
	}

	/** @return list<string> os estados em andamento */
	public static function openStatuses(): array {
		return self::OPEN;
	}

	/** Estados em que o conteúdo congelado ainda existe em `_STAGING`. */
	public static function hasStagedContent(string $status): bool {
		return in_array($status, [self::PENDING, self::APPROVING], true);
	}
}
