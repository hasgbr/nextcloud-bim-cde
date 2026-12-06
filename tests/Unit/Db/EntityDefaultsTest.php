<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Db;

use OCA\BimCde\Db\AclRule;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\Comment;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\DocRef;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectExtension;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\RelatedTopic;
use OCA\BimCde\Db\SuitabilityCode;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicEvent;
use OCA\BimCde\Db\TopicFile;
use OCA\BimCde\Db\Viewpoint;
use OCP\AppFramework\Db\Entity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Campos NOT NULL com valor inicial precisam entrar no INSERT mesmo quando não são alterados
 * (LESSONS [1.1]); depois do fromRow(), nada fica marcado.
 */
class EntityDefaultsTest extends TestCase {
	/** @return array<string, array{class-string<Entity>, list<string>}> */
	public static function entities(): array {
		return [
			'Project' => [Project::class, ['code', 'name', 'status', 'mode', 'ownerUid', 'createdAt', 'createdBy']],
			'Team' => [Team::class, ['projectId', 'code', 'name']],
			'Member' => [Member::class, ['projectId', 'principalType', 'principalId', 'role', 'addedAt', 'addedBy']],
			'ProjectShare' => [ProjectShare::class, ['projectId', 'kind', 'permissions']],
			'AclRule' => [AclRule::class, ['projectId', 'permissions', 'createdAt', 'createdBy']],
			'AuditEntry' => [AuditEntry::class, ['action', 'createdAt']],
			'Topic' => [Topic::class, ['guid', 'projectId', 'seq', 'serverAssignedId', 'topicType', 'topicStatus', 'title', 'creationDate', 'creationAuthor']],
			'TopicFile' => [TopicFile::class, ['topicGuid']],
			'Comment' => [Comment::class, ['guid', 'topicGuid', 'date', 'author', 'comment']],
			'Viewpoint' => [Viewpoint::class, ['guid', 'topicGuid', 'kind', 'createdAt', 'createdBy']],
			'DocRef' => [DocRef::class, ['guid', 'topicGuid']],
			'RelatedTopic' => [RelatedTopic::class, ['topicGuid', 'relatedGuid']],
			'ProjectExtension' => [ProjectExtension::class, ['projectId', 'data']],
			'TopicEvent' => [TopicEvent::class, ['projectId', 'topicGuid', 'date', 'author', 'type']],
			'Container' => [Container::class, ['projectId', 'teamId', 'containerId', 'state', 'sharedRev', 'publishedRev', 'wipVersion', 'archivedRev', 'createdAt', 'createdBy', 'updatedAt', 'updatedBy']],
			'ContainerRevision' => [ContainerRevision::class, ['containerId', 'state', 'revNumber', 'versionNumber', 'actorUid', 'decidedAt', 'decision']],
			'SuitabilityCode' => [SuitabilityCode::class, ['projectId', 'code', 'state']],
		];
	}

	/**
	 * @param class-string<Entity> $class
	 * @param list<string> $notNull
	 */
	#[DataProvider('entities')]
	public function testNotNullFieldsAreAlwaysInserted(string $class, array $notNull): void {
		$updated = array_keys((new $class())->getUpdatedFields());
		foreach ($notNull as $field) {
			self::assertContains($field, $updated, "$class::$field ficaria fora do INSERT");
		}
	}

	public function testFromRowStartsClean(): void {
		$m = Member::fromRow(['id' => 3, 'project_id' => '7', 'principal_type' => 'group', 'principal_id' => 'g', 'role' => 'reader', 'added_at' => '10', 'added_by' => 'x']);
		self::assertSame([], $m->getUpdatedFields());
		self::assertSame(7, $m->getProjectId());
		self::assertSame('group', $m->getPrincipalType());
	}

	public function testJsonColumnsDecode(): void {
		$p = Project::fromRow(['id' => 1, 'template' => '{"root":"Obra"}', 'settings' => null]);
		self::assertSame(['root' => 'Obra'], $p->getTemplate());
		self::assertNull($p->getSettings());
	}
}
