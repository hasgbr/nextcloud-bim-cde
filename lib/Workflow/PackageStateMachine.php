<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

/**
 * A máquina de estados do pacote de entrega (decisão B, ISO 19650-2 §5.7), declarativa e sem dependência
 * do Nextcloud. O pacote é decidido **inteiro**: não existe aceitação parcial.
 *
 * ```
 *   draft ──submit──→ submitted ──authorize──→ authorized ──accept──→ accepting ──→ accepted
 *     │                  │                         │
 *     └─ (excluir)       └──reject──→ rejected ←───┘ reject
 * ```
 *
 * `draft`: a equipe monta o pacote. `submitted`: itens congelados, aguardando a parte fornecedora líder.
 * `authorized`: aguardando a parte requerente. `accepting`: copiando os itens para Publicado (item a item,
 * retomável); bloqueia decisões concorrentes.
 */
final class PackageStateMachine {
	public const DRAFT = 'draft';
	public const SUBMITTED = 'submitted';
	public const AUTHORIZED = 'authorized';
	public const ACCEPTING = 'accepting';
	public const ACCEPTED = 'accepted';
	public const REJECTED = 'rejected';

	public const ACTION_SUBMIT = 'submit';
	public const ACTION_AUTHORIZE = 'authorize';
	public const ACTION_ACCEPT = 'accept';
	public const ACTION_REJECT = 'reject';

	/** @var array<string, array<string, string>> estado → ação → estado seguinte */
	private const TRANSITIONS = [
		self::DRAFT => [self::ACTION_SUBMIT => self::SUBMITTED],
		self::SUBMITTED => [self::ACTION_AUTHORIZE => self::AUTHORIZED, self::ACTION_REJECT => self::REJECTED],
		self::AUTHORIZED => [self::ACTION_ACCEPT => self::ACCEPTING, self::ACTION_REJECT => self::REJECTED],
	];

	/** Estados em que os itens ocupam os contêineres (um pacote em andamento por contêiner). */
	private const OPEN = [self::SUBMITTED, self::AUTHORIZED, self::ACCEPTING];

	/** @return ?string o estado seguinte, ou null se a ação não é permitida neste estado */
	public static function next(string $status, string $action): ?string {
		return self::TRANSITIONS[$status][$action] ?? null;
	}

	/** Os itens do pacote estão congelados e reservados? */
	public static function isOpen(string $status): bool {
		return in_array($status, self::OPEN, true);
	}

	/** @return list<string> */
	public static function openStatuses(): array {
		return self::OPEN;
	}
}
