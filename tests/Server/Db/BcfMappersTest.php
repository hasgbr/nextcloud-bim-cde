<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Db;

use LogicException;
use OCA\BimCde\Db\Comment;
use OCA\BimCde\Db\CommentMapper;
use OCA\BimCde\Db\DocRef;
use OCA\BimCde\Db\DocRefMapper;
use OCA\BimCde\Db\ProjectExtension;
use OCA\BimCde\Db\ProjectExtensionMapper;
use OCA\BimCde\Db\RelatedTopic;
use OCA\BimCde\Db\RelatedTopicMapper;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicEvent;
use OCA\BimCde\Db\TopicEventMapper;
use OCA\BimCde\Db\TopicFile;
use OCA\BimCde\Db\TopicFileMapper;
use OCA\BimCde\Db\TopicMapper;
use OCA\BimCde\Db\Viewpoint;
use OCA\BimCde\Db\ViewpointMapper;
use OCA\BimCde\Model\BcfDefaults;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 3.1: tabelas e mappers dos apontamentos contra o banco real.
 * Usa um `project_id` fictício muito alto (não há chaves estrangeiras) e limpa tudo no fim.
 */
class BcfMappersTest extends TestCase {
	private const TABLES = ['bimcde_topics', 'bimcde_topic_files', 'bimcde_comments', 'bimcde_viewpoints', 'bimcde_doc_refs', 'bimcde_related_topics', 'bimcde_proj_extensions', 'bimcde_topic_events'];
	private const PROJECT = 987654321;

	private IDBConnection $db;
	/** @var list<string> */
	private array $guids = [];

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		foreach (self::TABLES as $table) {
			$qb = $this->db->getQueryBuilder();
			$col = in_array($table, ['bimcde_topics', 'bimcde_proj_extensions', 'bimcde_topic_events'], true) ? 'project_id' : null;
			if ($col !== null) {
				$qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter(self::PROJECT, IQueryBuilder::PARAM_INT)))->executeStatement();
			} else {
				$qb->delete($table)->where($qb->expr()->in('topic_guid', $qb->createNamedParameter($this->guids ?: ['-'], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
			}
		}
	}

	private function topic(int $seq = 1): Topic {
		$t = new Topic();
		$t->setGuid(BcfDefaults::guid());
		$t->setProjectId(self::PROJECT);
		$t->setSeq($seq);
		$t->setServerAssignedId('T-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT));
		$t->setTopicType('clash');
		$t->setTopicStatus(BcfDefaults::STATUS_OPEN);
		$t->setTitle('Colisão entre eletroduto e viga');
		$t->setLabels(['estrutura', 'urgente']);
		$t->setCreationDate(time());
		$t->setCreationAuthor('arq1');
		$t = Server::get(TopicMapper::class)->insert($t);
		$this->guids[] = $t->getGuid();
		return $t;
	}

	public function testAllTablesExistWithShortNames(): void {
		foreach (self::TABLES as $t) {
			self::assertTrue($this->db->tableExists($t), "tabela $t ausente");
			self::assertLessThanOrEqual(27, strlen($t), "nome de tabela longo demais: $t");
		}
	}

	public function testTopicRoundTripKeepsJsonAndDefaults(): void {
		$t = $this->topic();
		$found = Server::get(TopicMapper::class)->findByGuid($t->getGuid());
		self::assertSame(['estrutura', 'urgente'], $found->getLabels());
		self::assertNull($found->getAssignedTo());
		self::assertNull($found->getDueDate());
		self::assertSame('open', $found->getTopicStatus());
		self::assertSame(1, Server::get(TopicMapper::class)->maxSeq(self::PROJECT));
		self::assertSame(0, Server::get(TopicMapper::class)->maxSeq(self::PROJECT + 1));
	}

	public function testGuidAndSequenceAreUnique(): void {
		$t = $this->topic(1);
		$dup = new Topic();
		$dup->setGuid($t->getGuid());
		$dup->setProjectId(self::PROJECT);
		$dup->setSeq(2);
		$dup->setServerAssignedId('T-0002');
		$dup->setTopicType('clash');
		$dup->setTopicStatus('open');
		$dup->setTitle('x');
		$dup->setCreationDate(time());
		$dup->setCreationAuthor('arq1');
		try {
			Server::get(TopicMapper::class)->insert($dup);
			self::fail('GUID repetido deveria falhar');
		} catch (DbException $e) {
			self::assertSame(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
		$sameSeq = clone $dup;
		$sameSeq->setGuid(BcfDefaults::guid());
		$sameSeq->setSeq(1);
		try {
			Server::get(TopicMapper::class)->insert($sameSeq);
			self::fail('número sequencial repetido na obra deveria falhar');
		} catch (DbException $e) {
			self::assertSame(DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
	}

	public function testChildrenRoundTripAndCascadeByTopic(): void {
		$t = $this->topic();
		$g = $t->getGuid();

		$vp = new Viewpoint();
		$vp->setGuid(BcfDefaults::guid());
		$vp->setTopicGuid($g);
		$vp->setKind(BcfDefaults::KIND_3D);
		$vp->setCamera(['perspective_camera' => ['camera_view_point' => ['x' => 1.5, 'y' => 2.0, 'z' => 3.25]]]);
		$vp->setComponents(['selection' => [['ifc_guid' => '2O2Fr$t4X7Zf8NOew3FLOH']]]);
		$vp->setPdfMarkup(['fileId' => 12, 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.1]]);
		$vp->setCreatedAt(time());
		$vp->setCreatedBy('arq1');
		$vp = Server::get(ViewpointMapper::class)->insert($vp);

		$c = new Comment();
		$c->setGuid(BcfDefaults::guid());
		$c->setTopicGuid($g);
		$c->setDate(time());
		$c->setAuthor('ele1');
		$c->setComment("Ver ponto de vista\ncom acentuação: ação, é, ç");
		$c->setViewpointGuid($vp->getGuid());
		Server::get(CommentMapper::class)->insert($c);

		$f = new TopicFile();
		$f->setTopicGuid($g);
		$f->setFileId(42);
		$f->setFilename('modelo.ifc');
		Server::get(TopicFileMapper::class)->insert($f);

		$d = new DocRef();
		$d->setGuid(BcfDefaults::guid());
		$d->setTopicGuid($g);
		$d->setFileId(43);
		Server::get(DocRefMapper::class)->insert($d);

		$other = $this->topic(2);
		$r = new RelatedTopic();
		$r->setTopicGuid($g);
		$r->setRelatedGuid($other->getGuid());
		Server::get(RelatedTopicMapper::class)->insert($r);

		$vps = Server::get(ViewpointMapper::class)->findByTopic($g);
		self::assertCount(1, $vps);
		self::assertSame(1.5, $vps[0]->getCamera()['perspective_camera']['camera_view_point']['x']);
		self::assertSame(2, $vps[0]->getPdfMarkup()['page']);
		self::assertSame("Ver ponto de vista\ncom acentuação: ação, é, ç", Server::get(CommentMapper::class)->findByGuid($c->getGuid())->getComment());
		self::assertCount(1, Server::get(TopicFileMapper::class)->findByTopic($g));
		self::assertCount(1, Server::get(RelatedTopicMapper::class)->findAnyDirection($other->getGuid()), 'a ligação vale nos dois sentidos');

		foreach ([ViewpointMapper::class, CommentMapper::class, TopicFileMapper::class, DocRefMapper::class, RelatedTopicMapper::class] as $mapper) {
			Server::get($mapper)->deleteByTopic($g);
		}
		self::assertSame([], Server::get(ViewpointMapper::class)->findByTopic($g));
		self::assertSame([], Server::get(CommentMapper::class)->findByTopic($g));
		$this->expectException(DoesNotExistException::class);
		Server::get(CommentMapper::class)->findByGuid($c->getGuid());
	}

	public function testRelatedPairIsUnique(): void {
		$a = $this->topic(1);
		$b = $this->topic(2);
		$mk = static function () use ($a, $b): RelatedTopic {
			$r = new RelatedTopic();
			$r->setTopicGuid($a->getGuid());
			$r->setRelatedGuid($b->getGuid());
			return $r;
		};
		Server::get(RelatedTopicMapper::class)->insert($mk());
		$this->expectException(DbException::class);
		Server::get(RelatedTopicMapper::class)->insert($mk());
	}

	public function testProjectExtensionIsOnePerProject(): void {
		$e = new ProjectExtension();
		$e->setProjectId(self::PROJECT);
		$e->setData(['topic_status' => ['open', 'closed'], 'topic_label' => ['obra']]);
		Server::get(ProjectExtensionMapper::class)->insert($e);
		self::assertSame(['open', 'closed'], Server::get(ProjectExtensionMapper::class)->findByProject(self::PROJECT)->getData()['topic_status']);
		$dup = new ProjectExtension();
		$dup->setProjectId(self::PROJECT);
		$dup->setData([]);
		$this->expectException(DbException::class);
		Server::get(ProjectExtensionMapper::class)->insert($dup);
	}

	public function testEventsAreAppendOnly(): void {
		$t = $this->topic();
		$ev = new TopicEvent();
		$ev->setProjectId(self::PROJECT);
		$ev->setTopicGuid($t->getGuid());
		$ev->setDate(time());
		$ev->setAuthor('arq1');
		$ev->setType(BcfDefaults::EVENT_STATUS);
		$ev->setValue(['from' => 'open', 'to' => 'closed']);
		$mapper = Server::get(TopicEventMapper::class);
		$ev = $mapper->insert($ev);
		self::assertSame(['from' => 'open', 'to' => 'closed'], $mapper->findByTopic($t->getGuid())[0]->getValue());
		foreach (['update', 'delete', 'insertOrUpdate'] as $op) {
			try {
				$mapper->$op($ev);
				self::fail("$op deveria ser recusado");
			} catch (LogicException) {
				self::assertTrue(true);
			}
		}
	}
}
