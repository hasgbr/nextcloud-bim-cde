<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\AppInfo\Application;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texto das notificações do app, no idioma de quem as recebe: alertas de conta protegida e da lixeira
 * (fase 1) e as notificações de apontamentos, participações, contêineres e pacotes (fase 4). O banco
 * guarda só códigos, uids e GUIDs; os textos, os rótulos de situação e de papel e os nomes das pessoas
 * são montados aqui, a cada leitura, no idioma do destinatário. A matriz evento × destinatário está em
 * `docs/notifications.md`.
 */
class Notifier implements INotifier {
	/** Tamanho máximo do título do apontamento dentro da frase da notificação. */
	private const TITLE_MAX = 80;

	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urls,
		private readonly IUserManager $users,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('CDE BIM');
	}

	/** @throws UnknownNotificationException */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		switch ($notification->getSubject()) {
			case 'account_deletion_blocked':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('Deletion of the protected account "%s" was blocked', [(string)($p['account'] ?? '')]));
				$notification->setParsedMessage($l->t('Attempt by "%s". The account holds the files of the CDE projects and must never be deleted or transferred.', [(string)($p['actor'] ?? '')]));
				return $notification;
			case 'trash_restored':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" was restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				return $notification;
			case 'trash_restore_failed':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" could not be restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				$notification->setParsedMessage($l->t('The item may have expired from the trash or the destination is unavailable. See the project audit.'));
				return $notification;
			case 'topic_assigned':
				return $this->issue($notification, $l, $l->t('{actor} assigned the issue {issue} to you'));
			case 'topic_created':
				return $this->issue($notification, $l, $l->t('{actor} created the issue {issue}'));
			case 'topic_status_changed':
				$p = $notification->getSubjectParameters();
				return $this->issue($notification, $l, $l->t('{actor} changed the status of {issue} to {status}'), [
					'status' => $this->highlight((string)($p['to'] ?? ''), $this->statusLabel($l, (string)($p['to'] ?? ''))),
				]);
			case 'comment_added':
				return $this->issue($notification, $l, $l->t('{actor} commented on {issue}'));
			case 'user_mentioned':
				return $this->issue($notification, $l, $l->t('{actor} mentioned you in {issue}'));
			case 'member_added':
				return $this->project($notification, $l, $l->t('{actor} added you to the project {project} as {role}'), true);
			case 'member_ended':
				return $this->project($notification, $l, $l->t('{actor} ended your participation in the project {project}'), false);
			case 'container_submitted':
				return $this->container($notification, $l, $l->t('{actor} submitted {container} for review in {project}'));
			case 'container_approved':
				return $this->container($notification, $l, $l->t('{actor} approved {container} for sharing in {project}'));
			case 'container_rejected':
				return $this->container($notification, $l, $l->t('{actor} rejected {container} in {project}'), true);
			case 'package_authorized':
				return $this->package($notification, $l, $l->t('{actor} authorized the package {package} in {project}; it awaits your acceptance'));
			case 'package_accepted':
				return $this->package($notification, $l, $l->t('{actor} accepted the package {package} in {project}'));
			case 'package_rejected':
				return $this->package($notification, $l, $l->t('{actor} rejected the package {package} in {project}'), true);
		}
		throw new UnknownNotificationException();
	}

	/**
	 * Apontamento: `{actor}`, `{issue}` e o que mais a frase pedir.
	 *
	 * @param array<string, array<string, string>> $more parâmetros ricos extras
	 */
	private function issue(INotification $n, IL10N $l, string $format, array $more = []): INotification {
		$p = $n->getSubjectParameters();
		$title = mb_strimwidth((string)($p['title'] ?? ''), 0, self::TITLE_MAX, '…');
		$link = $this->projectLink((int)($p['project_id'] ?? 0)) . '/issues/' . rawurlencode((string)($p['guid'] ?? ''));
		$n->setLink($link);
		return $this->fill($n, $l, $format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'issue' => $this->highlight((string)($p['guid'] ?? ''), trim((string)($p['ref'] ?? '') . ' ' . $title), $link),
		] + $more);
	}

	/** Participação: `{actor}`, `{project}` e, se pedido, `{role}`. */
	private function project(INotification $n, IL10N $l, string $format, bool $withRole): INotification {
		$p = $n->getSubjectParameters();
		$link = $this->projectLink((int)($p['project_id'] ?? 0));
		if ($withRole) {
			$n->setLink($link);
		}
		$rich = ['actor' => $this->actor($l, $p['actor'] ?? null), 'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $withRole ? $link : null)];
		if ($withRole) {
			$rich['role'] = $this->highlight((string)($p['role'] ?? ''), $this->roleLabel($l, (string)($p['role'] ?? '')));
		} elseif (is_string($p['reason'] ?? null) && $p['reason'] !== '') {
			$n->setParsedMessage($l->t('Reason: %s', [$p['reason']]));
		}
		return $this->fill($n, $l, $format, $rich);
	}

	/** Contêiner (fase 5): `{actor}`, `{container}`, `{project}`; a rejeição leva o motivo na mensagem. */
	private function container(INotification $n, IL10N $l, string $format, bool $withReason = false): INotification {
		$p = $n->getSubjectParameters();
		$link = $this->projectLink((int)($p['project_id'] ?? 0));
		$n->setLink($link);
		if ($withReason && is_string($p['reason'] ?? null) && $p['reason'] !== '') {
			$n->setParsedMessage($l->t('Reason: %s', [$p['reason']]));
		}
		return $this->fill($n, $l, $format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'container' => $this->highlight((string)($p['container'] ?? ''), (string)($p['container'] ?? '')),
			'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $link),
		]);
	}

	/** Pacote (fase 5): `{actor}`, `{package}`, `{project}`. */
	private function package(INotification $n, IL10N $l, string $format, bool $withReason = false): INotification {
		$p = $n->getSubjectParameters();
		$link = $this->projectLink((int)($p['project_id'] ?? 0));
		$n->setLink($link);
		if ($withReason && is_string($p['reason'] ?? null) && $p['reason'] !== '') {
			$n->setParsedMessage($l->t('Reason: %s', [$p['reason']]));
		}
		return $this->fill($n, $l, $format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'package' => $this->highlight((string)($p['title'] ?? ''), (string)($p['title'] ?? '')),
			'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $link),
		]);
	}

	/**
	 * Define o assunto rico (com os objetos) e o texto simples (com os nomes no lugar dos `{x}`).
	 *
	 * @param array<string, array<string, string>> $rich
	 */
	private function fill(INotification $n, IL10N $l, string $format, array $rich): INotification {
		$plain = [];
		foreach ($rich as $key => $object) {
			$plain['{' . $key . '}'] = $object['name'];
		}
		$n->setParsedSubject(strtr($format, $plain));
		$n->setRichSubject($format, $rich);
		return $n;
	}

	/** @return array<string, string> */
	private function actor(IL10N $l, mixed $uid): array {
		if (!is_string($uid) || $uid === '') {
			return $this->highlight('system', $l->t('CDE BIM'));
		}
		return ['type' => 'user', 'id' => $uid, 'name' => $this->users->getDisplayName($uid) ?? $uid];
	}

	/** @return array<string, string> */
	private function highlight(string $id, string $name, ?string $link = null): array {
		$o = ['type' => 'highlight', 'id' => $id === '' ? '-' : $id, 'name' => $name === '' ? '-' : $name];
		if ($link !== null) {
			$o['link'] = $link;
		}
		return $o;
	}

	private function projectLink(int $projectId): string {
		return $this->urls->linkToRouteAbsolute('bimcde.page.index') . '#/projects/' . $projectId;
	}

	private function statusLabel(IL10N $l, string $code): string {
		return match ($code) {
			'open' => $l->t('Open'),
			'in_progress' => $l->t('In progress'),
			'resolved' => $l->t('Resolved'),
			'closed' => $l->t('Closed'),
			default => $code,
		};
	}

	private function roleLabel(IL10N $l, string $code): string {
		return match ($code) {
			'admin' => $l->t('CDE administrator'),
			'appointing' => $l->t('Appointing party'),
			'lead' => $l->t('Lead appointed party'),
			'team_lead' => $l->t('Task team leader'),
			'team_member' => $l->t('Task team member'),
			'reader' => $l->t('Reader'),
			default => $code,
		};
	}
}
