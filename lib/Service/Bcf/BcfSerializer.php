<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Db\Comment;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicEvent;
use OCA\BimCde\Db\Viewpoint;

/**
 * Converte as entidades no JSON da BCF-API 3.0 (nomes de campo e datas RFC 3339 em UTC).
 * Os autores saem como uid; a interface resolve o nome exibido (LGPD, R-19).
 */
final class BcfSerializer {
	public static function iso(?int $ts): ?string {
		return $ts === null ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
	}

	/** @return array<string, mixed> */
	public static function topic(Topic $t): array {
		$out = [
			'guid' => $t->getGuid(),
			'server_assigned_id' => $t->getServerAssignedId(),
			'topic_type' => $t->getTopicType(),
			'topic_status' => $t->getTopicStatus(),
			'title' => $t->getTitle(),
			'priority' => $t->getPriority(),
			'index' => $t->getIndexNo(),
			'labels' => $t->getLabels() ?? [],
			'creation_date' => self::iso($t->getCreationDate()),
			'creation_author' => $t->getCreationAuthor(),
			'modified_author' => $t->getModifiedAuthor(),
			'assigned_to' => $t->getAssignedTo(),
			'stage' => $t->getStage(),
			'description' => $t->getDescription(),
			'due_date' => self::iso($t->getDueDate()),
		];
		// no schema oficial `modified_date` é texto e não aceita null: sem edição, a chave some
		if ($t->getModifiedDate() !== null) {
			$out['modified_date'] = self::iso($t->getModifiedDate());
		}
		return $out;
	}

	/** @return array<string, mixed> */
	public static function comment(Comment $c): array {
		return [
			'guid' => $c->getGuid(),
			'date' => self::iso($c->getDate()),
			'author' => $c->getAuthor(),
			'comment' => $c->getComment(),
			'topic_guid' => $c->getTopicGuid(),
			'viewpoint_guid' => $c->getViewpointGuid(),
			'modified_date' => self::iso($c->getModifiedDate()),
			'modified_author' => $c->getModifiedAuthor(),
		];
	}

	/** @return array<string, mixed> */
	public static function viewpoint(Viewpoint $v): array {
		$out = [
			'guid' => $v->getGuid(),
			'index' => $v->getIndexNo(),
			'kind' => $v->getKind(),
			'author' => $v->getCreatedBy(),
			'creation_date' => self::iso($v->getCreatedAt()),
		];
		foreach ($v->getCamera() ?? [] as $key => $camera) {
			$out[$key] = $camera;
		}
		foreach (['lines' => $v->getLines(), 'clipping_planes' => $v->getClippingPlanes(), 'components' => $v->getComponents(), 'pdf_markup' => $v->getPdfMarkup()] as $key => $value) {
			if ($value !== null) {
				$out[$key] = $value;
			}
		}
		if ($v->getSnapshotPath() !== null) {
			$out['snapshot'] = ['snapshot_type' => str_ends_with($v->getSnapshotPath(), '.png') ? 'png' : 'jpg'];
		}
		return $out;
	}

	/** @return array<string, mixed> */
	public static function event(TopicEvent $e): array {
		$value = $e->getValue();
		// o formato oficial (`actions[].value`) é texto: usa o valor novo quando há "de/para"
		$text = is_array($value) ? ($value['to'] ?? null) : $value;
		return [
			'topic_guid' => $e->getTopicGuid(),
			'date' => self::iso($e->getDate()),
			'author' => $e->getAuthor(),
			'actions' => [['type' => $e->getType(), 'value' => is_scalar($text) ? (string)$text : null]],
			// extensão: o valor completo (de/para, campos alterados) e o comentário envolvido
			'type' => $e->getType(),
			'comment_guid' => $e->getCommentGuid(),
			'value' => $value,
		];
	}
}
