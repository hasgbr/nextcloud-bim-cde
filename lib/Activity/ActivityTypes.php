<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/**
 * Tipos do Activity do app. O tipo do evento é o identificador da configuração que o usuário escolhe
 * (stream e e-mail por tipo), então cada assunto de `Delivery` aponta para um tipo.
 */
final class ActivityTypes {
	public const ASSIGNED = 'bimcde_assigned';
	public const STATUS = 'bimcde_status';
	public const COMMENT = 'bimcde_comment';
	public const MENTION = 'bimcde_mention';
	public const CREATED = 'bimcde_created';
	public const MEMBER = 'bimcde_member';
	public const DUE = 'bimcde_due';

	/** @var array<string, string> assunto → tipo; assuntos sem tipo (contêiner, pacote: fase 5) não vão ao Activity ainda */
	private const BY_SUBJECT = [
		'topic_assigned' => self::ASSIGNED,
		'topic_status_changed' => self::STATUS,
		'comment_added' => self::COMMENT,
		'user_mentioned' => self::MENTION,
		'topic_created' => self::CREATED,
		'topic_due_soon' => self::DUE,
		'topic_due_today' => self::DUE,
		'topic_overdue' => self::DUE,
		'member_added' => self::MEMBER,
		'member_ended' => self::MEMBER,
	];

	public static function forSubject(string $subject): ?string {
		return self::BY_SUBJECT[$subject] ?? null;
	}

	/** @return list<string> */
	public static function all(): array {
		return array_values(array_unique(self::BY_SUBJECT));
	}
}
