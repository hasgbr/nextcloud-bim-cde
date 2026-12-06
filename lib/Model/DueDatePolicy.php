<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Regra de prazo dos apontamentos (PHP puro, sem Nextcloud). A comparação é por **dia no UTC**, o mesmo
 * em que a API guarda `due_date`: o apontamento com prazo "amanhã" tem 1 dia, o de hoje tem 0 e o de
 * ontem tem -1.
 *
 * Avisos (uma vez cada, por prazo): `soon` = faltam de 1 a 3 dias (o "D-3", que não se perde se o
 * job atrasar um dia), `today` = vence hoje (D-0) e `late` = venceu (o primeiro job depois do prazo).
 */
final class DueDatePolicy {
	public const SOON = 'soon';
	public const TODAY = 'today';
	public const LATE = 'late';

	/** Quantos dias antes do prazo o primeiro aviso vale. */
	public const WINDOW_DAYS = 3;

	/** Dias de calendário (UTC) entre `$now` e o prazo: positivo = faltam, 0 = hoje, negativo = venceu. */
	public static function daysLeft(int $dueTimestamp, int $nowTimestamp): int {
		return intdiv($dueTimestamp, 86400) - intdiv($nowTimestamp, 86400);
	}

	/**
	 * @return ?array{kind: string, days: int} o aviso que cabe agora; nulo se ainda é cedo
	 */
	public static function classify(int $dueTimestamp, int $nowTimestamp): ?array {
		$days = self::daysLeft($dueTimestamp, $nowTimestamp);
		if ($days < 0) {
			return ['kind' => self::LATE, 'days' => $days];
		}
		if ($days === 0) {
			return ['kind' => self::TODAY, 'days' => 0];
		}
		if ($days <= self::WINDOW_DAYS) {
			return ['kind' => self::SOON, 'days' => $days];
		}
		return null;
	}

	/** Apontamento que ainda pede ação (resolvido e fechado não geram aviso nem aparecem como pendência). */
	public static function isOpen(string $status): bool {
		return $status !== BcfDefaults::STATUS_RESOLVED && $status !== BcfDefaults::STATUS_CLOSED;
	}

	/** Último instante (exclusivo) em que o prazo ainda pede aviso: o início do dia depois de hoje+3. */
	public static function horizon(int $nowTimestamp): int {
		return (intdiv($nowTimestamp, 86400) + self::WINDOW_DAYS + 1) * 86400;
	}
}
