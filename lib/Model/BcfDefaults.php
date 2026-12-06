<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Listas padrão dos apontamentos (etapa 3.1). São **códigos neutros de idioma**: o banco guarda só
 * o código e a interface traduz o rótulo na exibição. Cada obra pode trocar as listas em
 * `bimcde_proj_extensions`; sem registro próprio valem estas.
 */
final class BcfDefaults {
	public const STATUS_OPEN = 'open';
	public const STATUS_IN_PROGRESS = 'in_progress';
	public const STATUS_RESOLVED = 'resolved';
	public const STATUS_CLOSED = 'closed';

	public const KIND_3D = '3d';
	public const KIND_PDF = 'pdf';

	/** @var list<string> */
	public const STATUSES = [self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_RESOLVED, self::STATUS_CLOSED];
	/** @var list<string> */
	public const TYPES = ['clash', 'question', 'request', 'comment', 'rfi'];
	/** @var list<string> */
	public const PRIORITIES = ['low', 'normal', 'high', 'critical'];
	/** @var list<string> */
	public const KINDS = [self::KIND_3D, self::KIND_PDF];

	/** Tipos de evento do histórico (`bimcde_topic_events.type`). */
	public const EVENT_CREATED = 'created';
	public const EVENT_UPDATED = 'updated';
	public const EVENT_STATUS = 'status_updated';
	public const EVENT_ASSIGNED = 'assigned_to_updated';
	public const EVENT_COMMENT = 'comment_added';
	public const EVENT_COMMENT_EDITED = 'comment_updated';
	public const EVENT_COMMENT_DELETED = 'comment_deleted';
	public const EVENT_VIEWPOINT_DELETED = 'viewpoint_deleted';
	public const EVENT_VIEWPOINT = 'viewpoint_added';
	public const EVENT_FILE = 'file_updated';
	public const EVENT_RELATED = 'related_updated';
	public const EVENT_IMPORTED = 'imported';

	/** @return array{topic_type: list<string>, topic_status: list<string>, priority: list<string>, topic_label: list<string>, stage: list<string>} */
	public static function extensions(): array {
		return [
			'topic_type' => self::TYPES,
			'topic_status' => self::STATUSES,
			'priority' => self::PRIORITIES,
			'topic_label' => [],
			'stage' => [],
		];
	}

	/** UUID v4 em minúsculas (36 caracteres), o formato do GUID da BCF. */
	public static function guid(): string {
		$b = random_bytes(16);
		$b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
		$b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
	}

	public static function isGuid(string $value): bool {
		return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1;
	}
}
