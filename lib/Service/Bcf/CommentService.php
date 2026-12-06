<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Db\Comment;
use OCA\BimCde\Db\CommentMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\ViewpointMapper;
use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;

/**
 * Comentários dos apontamentos (etapa 3.2). O texto é guardado como veio (a interface o escreve
 * como texto, nunca como HTML); menções `@uid` são tratadas na fase 4.
 */
class CommentService {
	public const MAX_LENGTH = 10000;
	public const MAX_PER_TOPIC = 500;

	public function __construct(
		private readonly CommentMapper $comments,
		private readonly ViewpointMapper $viewpoints,
		private readonly TopicService $topics,
		private readonly BcfAccess $access,
		private readonly AuditService $audit,
		private readonly EventBus $bus,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function list(Project $project, string $uid, string $topicGuid, bool $withAuthorization): array {
		$policy = $this->access->policy($project, $uid);
		$this->topics->find($project, $topicGuid);
		$out = [];
		foreach ($this->comments->findByTopic($topicGuid) as $c) {
			$item = BcfSerializer::comment($c);
			if ($withAuthorization) {
				$item['authorization'] = ['comment_actions' => $policy->commentActions($c->getAuthor())];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function create(Project $project, string $uid, string $topicGuid, array $in): array {
		$policy = $this->access->policy($project, $uid);
		$topic = $this->topics->find($project, $topicGuid);
		if (!$policy->canCreate()) {
			throw new AccessDeniedException('Cannot comment');
		}
		if (count($this->comments->findByTopic($topicGuid)) >= self::MAX_PER_TOPIC) {
			throw new ProjectException($this->l->t('This issue already has the maximum number of comments.'), ProjectException::CONFLICT);
		}
		$guid = BcfDefaults::guid();
		if (isset($in['guid'])) {
			if (!is_string($in['guid']) || !BcfDefaults::isGuid($in['guid'])) {
				throw new ProjectException($this->l->t('Invalid GUID.'), ProjectException::INVALID);
			}
			$guid = $in['guid'];
		}
		$c = new Comment();
		$c->setGuid($guid);
		$c->setTopicGuid($topicGuid);
		$c->setDate($this->access->now());
		$c->setAuthor($uid);
		$c->setComment($this->text($in));
		$c->setViewpointGuid($this->viewpoint($topicGuid, $in['viewpoint_guid'] ?? null));
		try {
			$c = $this->comments->insert($c);
		} catch (\OCP\DB\Exception $e) {
			throw new ProjectException($this->l->t('A comment with this GUID already exists.'), ProjectException::CONFLICT, $e);
		}
		$this->topics->event($project, $topicGuid, $uid, BcfDefaults::EVENT_COMMENT, $guid, null);
		$this->publish($project, $uid, $topic, $guid, $c->getComment(), '');
		return BcfSerializer::comment($c) + ['authorization' => ['comment_actions' => $policy->commentActions($uid)]];
	}

	/**
	 * Só o autor reescreve o texto.
	 *
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function update(Project $project, string $uid, string $topicGuid, string $commentGuid, array $in): array {
		$policy = $this->access->policy($project, $uid);
		$c = $this->find($project, $topicGuid, $commentGuid);
		$topic = $this->topics->find($project, $topicGuid);
		if (!$policy->canEditComment($c->getAuthor())) {
			throw new AccessDeniedException('Cannot edit this comment');
		}
		$previous = $c->getComment();
		$c->setComment($this->text($in));
		if (array_key_exists('viewpoint_guid', $in)) {
			$c->setViewpointGuid($this->viewpoint($topicGuid, $in['viewpoint_guid']));
		}
		$c->setModifiedDate($this->access->now());
		$c->setModifiedAuthor($uid);
		$c = $this->comments->update($c);
		$this->topics->event($project, $topicGuid, $uid, BcfDefaults::EVENT_COMMENT_EDITED, $commentGuid, ['previous' => mb_substr($previous, 0, 2000)]);
		// só quem é mencionado agora e não estava no texto anterior é avisado; editar não gera "comentário novo"
		$this->publish($project, $uid, $topic, $commentGuid, $c->getComment(), $previous, false);
		return BcfSerializer::comment($c) + ['authorization' => ['comment_actions' => $policy->commentActions($uid)]];
	}

	/**
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function delete(Project $project, string $uid, string $topicGuid, string $commentGuid): void {
		$policy = $this->access->policy($project, $uid);
		$c = $this->find($project, $topicGuid, $commentGuid);
		if (!$policy->canDeleteComment($c->getAuthor())) {
			throw new AccessDeniedException('Cannot delete this comment');
		}
		$this->comments->delete($c);
		// o `comment_added` fica no histórico: sem este evento ele apontaria para um comentário que não existe mais
		$this->topics->event($project, $topicGuid, $uid, BcfDefaults::EVENT_COMMENT_DELETED, $commentGuid, ['author' => $c->getAuthor(), 'text' => mb_substr($c->getComment(), 0, 2000)]);
		if ($c->getAuthor() !== $uid) {
			$this->audit->log($project->getId(), $uid, 'bcf.comment_deleted', 'comment', $commentGuid, ['topic' => $topicGuid, 'author' => $c->getAuthor()]);
		}
	}

	/**
	 * Avisa que há comentário novo (`$announce`) e quem foi mencionado: só contas que existem,
	 * participam da obra com papel que vê apontamentos e não são o próprio autor do comentário.
	 * O `CommentAdded` leva a lista de mencionados para que quem o consome não avise a mesma
	 * pessoa duas vezes (comentário e menção).
	 */
	private function publish(Project $project, string $uid, Topic $topic, string $commentGuid, string $text, string $previousText, bool $announce = true): void {
		$args = $this->topics->eventArgs($project, $uid, $topic);
		$already = MentionParser::uids($previousText);
		$mentioned = [];
		foreach (MentionParser::uids($text) as $candidate) {
			if ($candidate !== $uid && !in_array($candidate, $already, true) && $this->access->isAssignable($project, $candidate)) {
				$mentioned[] = $candidate;
			}
		}
		if ($announce) {
			$this->bus->publish(new CommentAdded(...$args, commentGuid: $commentGuid, mentioned: $mentioned));
		}
		foreach ($mentioned as $candidate) {
			$this->bus->publish(new UserMentioned(...$args, commentGuid: $commentGuid, mentioned: $candidate));
		}
	}

	/** @throws ProjectException NOT_FOUND */
	private function find(Project $project, string $topicGuid, string $commentGuid): Comment {
		$this->topics->find($project, $topicGuid);
		try {
			$c = BcfDefaults::isGuid($commentGuid) ? $this->comments->findByGuid($commentGuid) : null;
		} catch (DoesNotExistException) {
			$c = null;
		}
		if ($c === null || $c->getTopicGuid() !== $topicGuid) {
			throw new ProjectException($this->l->t('Comment not found.'), ProjectException::NOT_FOUND);
		}
		return $c;
	}

	/**
	 * @param array<mixed> $in
	 * @throws ProjectException
	 */
	private function text(array $in): string {
		$text = $in['comment'] ?? null;
		$text = is_string($text) ? BcfText::clean($text) : null;
		if ($text === null || $text === '' || mb_strlen($text) > self::MAX_LENGTH) {
			throw new ProjectException($this->l->t('The comment is required and has at most %d characters.', [self::MAX_LENGTH]), ProjectException::INVALID);
		}
		return $text;
	}

	/** @throws ProjectException */
	private function viewpoint(string $topicGuid, mixed $guid): ?string {
		if ($guid === null || $guid === '') {
			return null;
		}
		if (!is_string($guid) || !BcfDefaults::isGuid($guid)) {
			throw new ProjectException($this->l->t('Invalid GUID.'), ProjectException::INVALID);
		}
		try {
			$vp = $this->viewpoints->findByGuid($guid);
		} catch (DoesNotExistException) {
			$vp = null;
		}
		if ($vp === null || $vp->getTopicGuid() !== $topicGuid) {
			throw new ProjectException($this->l->t('Viewpoint not found.'), ProjectException::INVALID);
		}
		return $guid;
	}
}
