<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Monta o texto de um aviso (assunto + parâmetros neutros → frase no idioma de quem lê). É a única
 * fonte dos textos de apontamentos, participações, contêineres e pacotes: o sino (`Notifier`) e o
 * Activity (`Provider`, que também alimenta o e-mail) usam as mesmas frases.
 *
 * O banco guarda códigos, uids, GUIDs e o título do apontamento / motivo (texto do usuário); rótulos de situação e de papel e os nomes das pessoas são
 * resolvidos aqui, a cada leitura. Os textos de `l->t()` precisam ser literais (extração de l10n).
 */
class MessageBuilder {
	/** Tamanho máximo do título do apontamento dentro da frase. */
	private const TITLE_MAX = 80;

	public function __construct(
		private readonly IURLGenerator $urls,
		private readonly IUserManager $users,
	) {
	}

	/** O assunto mostra o título de um apontamento (e por isso exige que quem lê ainda o veja). */
	public static function isIssueSubject(string $subject): bool {
		return in_array($subject, ['topic_assigned', 'topic_created', 'topic_status_changed', 'topic_due_soon', 'topic_due_today', 'topic_overdue', 'comment_added', 'user_mentioned'], true);
	}

	/**
	 * @param array<string, mixed> $p parâmetros guardados no aviso
	 * @return ?Message nulo se o assunto não é de apontamento/participação/contêiner/pacote
	 */
	public function build(string $subject, array $p, IL10N $l): ?Message {
		return match ($subject) {
			'topic_assigned' => $this->issue($p, $l, $l->t('{actor} assigned the issue {issue} to you')),
			'topic_created' => $this->issue($p, $l, $l->t('{actor} created the issue {issue}')),
			'topic_status_changed' => $this->issue($p, $l, $l->t('{actor} changed the status of {issue} to {status}'), [
				'status' => $this->highlight((string)($p['to'] ?? ''), $this->statusLabel($l, (string)($p['to'] ?? ''))),
			]),
			'topic_due_soon' => $this->issue($p, $l, $l->n('{issue} is due in %n day', '{issue} is due in %n days', max(1, (int)($p['days'] ?? 1)))),
			'topic_due_today' => $this->issue($p, $l, $l->t('{issue} is due today')),
			'topic_overdue' => $this->issue($p, $l, $l->t('{issue} was due on %s', [$this->date($l, (string)($p['due'] ?? ''))])),
			'comment_added' => $this->issue($p, $l, $l->t('{actor} commented on {issue}')),
			'user_mentioned' => $this->issue($p, $l, $l->t('{actor} mentioned you in {issue}')),
			'member_added' => $this->member($p, $l, $l->t('{actor} added you to the project {project} as {role}'), true),
			'member_ended' => $this->member($p, $l, $l->t('{actor} ended your participation in the project {project}'), false),
			'container_submitted' => $this->container($p, $l, $l->t('{actor} submitted {container} for review in {project}')),
			'container_approved' => $this->container($p, $l, $l->t('{actor} approved {container} for sharing in {project}')),
			'container_rejected' => $this->container($p, $l, $l->t('{actor} rejected {container} in {project}'), true),
			'package_authorized' => $this->package($p, $l, $l->t('{actor} authorized the package {package} in {project}; it awaits your acceptance')),
			'package_accepted' => $this->package($p, $l, $l->t('{actor} accepted the package {package} in {project}')),
			'package_rejected' => $this->package($p, $l, $l->t('{actor} rejected the package {package} in {project}'), true),
			default => null,
		};
	}

	/**
	 * Apontamento: `{actor}`, `{issue}` e o que mais a frase pedir.
	 *
	 * @param array<string, mixed> $p
	 * @param array<string, array<string, string>> $more objetos ricos extras
	 */
	private function issue(array $p, IL10N $l, string $format, array $more = []): Message {
		$title = mb_strimwidth((string)($p['title'] ?? ''), 0, self::TITLE_MAX, '…');
		$link = $this->projectLink((int)($p['project_id'] ?? 0)) . '/issues/' . rawurlencode((string)($p['guid'] ?? ''));
		return $this->fill($format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'issue' => $this->highlight((string)($p['guid'] ?? ''), trim((string)($p['ref'] ?? '') . ' ' . $title), $link),
		] + $more, $link);
	}

	/**
	 * Participação: `{actor}`, `{project}` e, se pedido, `{role}`. Encerrada não leva link (a pessoa já não entra na obra).
	 *
	 * @param array<string, mixed> $p
	 */
	private function member(array $p, IL10N $l, string $format, bool $added): Message {
		$link = $added ? $this->projectLink((int)($p['project_id'] ?? 0)) : null;
		$rich = ['actor' => $this->actor($l, $p['actor'] ?? null), 'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $link)];
		if ($added) {
			$rich['role'] = $this->highlight((string)($p['role'] ?? ''), $this->roleLabel($l, (string)($p['role'] ?? '')));
		}
		return $this->fill($format, $rich, $link, $added ? null : $this->reason($p, $l));
	}

	/**
	 * Contêiner (fase 5): `{actor}`, `{container}`, `{project}`; a rejeição leva o motivo.
	 *
	 * @param array<string, mixed> $p
	 */
	private function container(array $p, IL10N $l, string $format, bool $withReason = false): Message {
		$link = $this->projectLink((int)($p['project_id'] ?? 0));
		return $this->fill($format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'container' => $this->highlight((string)($p['container'] ?? ''), (string)($p['container'] ?? '')),
			'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $link),
		], $link, $withReason ? $this->reason($p, $l) : null);
	}

	/**
	 * Pacote (fase 5): `{actor}`, `{package}`, `{project}`.
	 *
	 * @param array<string, mixed> $p
	 */
	private function package(array $p, IL10N $l, string $format, bool $withReason = false): Message {
		$link = $this->projectLink((int)($p['project_id'] ?? 0));
		return $this->fill($format, [
			'actor' => $this->actor($l, $p['actor'] ?? null),
			'package' => $this->highlight((string)($p['title'] ?? ''), (string)($p['title'] ?? '')),
			'project' => $this->highlight((string)($p['project'] ?? ''), (string)($p['project'] ?? ''), $link),
		], $link, $withReason ? $this->reason($p, $l) : null);
	}

	/** Data `AAAA-MM-DD` no formato do idioma de quem lê. */
	private function date(IL10N $l, string $day): string {
		$ts = strtotime($day . ' 12:00:00 UTC');
		return $ts === false ? $day : (string)$l->l('date', $ts, ['width' => 'long']);
	}

	/** @param array<string, mixed> $p */
	private function reason(array $p, IL10N $l): ?string {
		return is_string($p['reason'] ?? null) && $p['reason'] !== '' ? $l->t('Reason: %s', [$p['reason']]) : null;
	}

	/**
	 * Junta a frase com os objetos e gera também o texto simples (nomes no lugar dos `{x}`).
	 *
	 * @param array<string, array<string, string>> $rich
	 */
	private function fill(string $format, array $rich, ?string $link, ?string $message = null): Message {
		$plain = [];
		foreach ($rich as $key => $object) {
			$plain['{' . $key . '}'] = $object['name'];
		}
		return new Message($format, $rich, strtr($format, $plain), $link, $message);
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

	/** Link da interface para um apontamento (usado também pelo widget do painel). */
	public function topicLink(int $projectId, string $guid): string {
		return $this->projectLink($projectId) . '/issues/' . rawurlencode($guid);
	}

	private function projectLink(int $projectId): string {
		return $this->urls->linkToRouteAbsolute('bimcde.page.index') . '#/projects/' . $projectId;
	}

	public function statusLabel(IL10N $l, string $code): string {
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
