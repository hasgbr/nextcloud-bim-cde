<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Notification\MessageBuilder;
use OCA\BimCde\Notification\Recipients;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/**
 * Texto das atividades do app (fluxo do app Activity e e-mail), no idioma de quem lê. As frases são as
 * mesmas do sino (`MessageBuilder`); o banco guarda o assunto e os parâmetros (códigos, uids, GUIDs e o título do apontamento); quem perdeu o acesso à obra não vê o texto.
 */
class Provider implements IProvider {
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly MessageBuilder $messages,
		private readonly Recipients $recipients,
		private readonly IURLGenerator $urls,
	) {
	}

	/**
	 * @param string $language
	 * @throws UnknownActivityException a atividade não é deste app
	 */
	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $language);
		if (!$this->recipients->mayRead($event->getAffectedUser(), $event->getSubject(), $event->getSubjectParameters())) {
			throw new UnknownActivityException();
		}
		$message = $this->messages->build($event->getSubject(), $event->getSubjectParameters(), $l);
		if ($message === null) {
			throw new UnknownActivityException();
		}
		$event->setParsedSubject($message->subject);
		$event->setRichSubject($message->format, $message->rich);
		if ($message->link !== null) {
			$event->setLink($message->link);
		}
		if ($message->message !== null) {
			$event->setParsedMessage($message->message);
		}
		$event->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $event;
	}
}
