<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Exception\ProtectedAccountLoginException;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProtectedAccounts;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\User\Events\BeforeUserLoggedInEvent;
use OCP\User\Events\BeforeUserLoggedInWithCookieEvent;
use OCP\User\Events\UserLoggedInEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Bloqueia o login das contas protegidas (a conta de serviço das obras; proteção (a) do ADR-001).
 *
 * - **Camada 1**, antes de conferir a senha (`BeforeUserLoggedInEvent` e
 *   `BeforeUserLoggedInWithCookieEvent`): lança `ProtectedAccountLoginException`. Todo uso de
 *   app password, Bearer, login flow e cookie "lembrar-me" passa por esse ponto, e, como a
 *   resposta não depende da senha, não há oráculo de senha nem avanço de força bruta.
 * - **Camada 2**, depois do login (`UserLoggedInEvent`, `UserLoggedInWithCookieEvent`): encerra
 *   a sessão (caminho Apache/SSO, que entra sem o evento prévio).
 *
 * Não cobre ExApps do AppAPI, `occ`, acesso direto a disco ou banco e o app desativado.
 *
 * @template-implements IEventListener<Event>
 */
class ProtectedAccountLoginListener implements IEventListener {
	private ?ICache $throttle;

	public function __construct(
		private readonly ProtectedAccounts $protected,
		private readonly AuditService $audit,
		private readonly IUserSession $session,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->throttle = $cacheFactory->isLocalCacheAvailable() ? $cacheFactory->createLocal('bimcde-login-guard') : null;
	}

	public function handle(Event $event): void {
		if ($event instanceof BeforeUserLoggedInEvent || $event instanceof BeforeUserLoggedInWithCookieEvent) {
			if ($this->protected->isProtectedLogin($event->getUsername())) {
				$this->record(strtolower($event->getUsername()), 'before');
				throw new ProtectedAccountLoginException(
					'Login refused: protected account.',
					$this->l->t('This account cannot be used to sign in.'),
				);
			}
			return;
		}
		if ($event instanceof UserLoggedInEvent || $event instanceof UserLoggedInWithCookieEvent) {
			$uid = $event->getUser()->getUID();
			if ($this->protected->isProtectedUid($uid)) {
				$this->record(strtolower($uid), 'after');
				$this->session->logout();
			}
		}
	}

	/**
	 * Auditoria e log do bloqueio, no máximo um por minuto, etapa e nome de login (evita inundar a
	 * trilha com tentativas repetidas). Sem cache local não há como limitar:
	 * então só vai para o log, sem gravar no banco.
	 */
	private function record(string $login, string $stage): void {
		$login = strtolower(trim($login));
		if ($this->throttle !== null) {
			$key = $stage . ':' . $login;
			if ($this->throttle->hasKey($key)) {
				return;
			}
			$this->throttle->set($key, 1, 60);
			try {
				$this->audit->log(null, null, 'account.login_blocked', 'user', $login, ['stage' => $stage]);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: não foi possível auditar o login bloqueado', ['exception' => $e]);
			}
		}
		$this->logger->warning('bimcde: login recusado em conta protegida', ['stage' => $stage]);
	}
}
