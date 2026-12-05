<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCP\Authentication\Token\IProvider;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Throwable;

/**
 * Proteção (a) da conta de serviço (ADR-001): a conta continua **ativa** (desativar esconderia
 * as obras), mas fica sem credencial utilizável:
 *
 * 1. senha aleatória de 64 caracteres, gerada e **descartada** (nunca impressa nem gravada);
 * 2. sem e-mail (a troca de senha não envia aviso a ninguém);
 * 3. todos os tokens (app passwords e sessões) invalidados;
 * 4. entra em `protected_accounts` (bloqueia o login pelo listener e protege contra exclusão) e no
 *    grupo `bimcde-protegidos`, que o admin deve excluir de apps que apagam contas inativas;
 * 5. grava a impressão digital do hash da senha e a linha de base do último login, para o
 *    setup check detectar uma redefinição de senha ou um login posterior.
 *
 * Nunca desativa nem exclui a conta.
 */
class ServiceAccountHardening {
	/** Grupo que o admin deve excluir de apps de limpeza de contas inativas (ex.: User retention). */
	public const PROTECTED_GROUP = 'bimcde-protegidos';
	public const KEY_FINGERPRINT = 'protected_pw_fp';
	public const KEY_LAST_LOGIN = 'protected_last_login';

	public function __construct(
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly ServiceAccount $account,
		private readonly ProtectedAccounts $protected,
		private readonly IProvider $tokens,
		private readonly ISecureRandom $random,
		private readonly IAppConfig $config,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @param string|null $uid conta a proteger; padrão: a conta de serviço
	 * @throws ProjectException se a conta não existir, não for local ou a senha for recusada
	 */
	public function harden(?string $uid, string $actor): IUser {
		$uid ??= $this->account->uid();
		$user = $this->users->get($uid);
		if ($user === null) {
			throw new ProjectException($this->l->t('The account "%s" does not exist.', [$uid]), ProjectException::NOT_FOUND);
		}
		if ($user->getBackendClassName() !== 'Database') {
			throw new ProjectException($this->l->t('The account "%s" must be a local account (backend "Database"), not %s.', [$uid, $user->getBackendClassName()]), ProjectException::INVALID);
		}

		$uid = $user->getUID(); // uid canônico (o banco compara o uid dos tokens sem tolerar maiúsculas)

		// e-mail primeiro: a troca de senha avisaria o endereço, se houvesse login anterior
		if ($user->getSystemEMailAddress() !== null && $user->getSystemEMailAddress() !== '') {
			$user->setSystemEMailAddress('');
		}
		if ($user->getPrimaryEMailAddress() !== null && $user->getPrimaryEMailAddress() !== '') {
			$user->setPrimaryEMailAddress('');
		}

		$password = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC . ISecureRandom::CHAR_SYMBOLS);
		try {
			if (!$user->setPassword($password)) {
				throw new ProjectException($this->l->t('The password of "%s" could not be replaced.', [$uid]), ProjectException::FAILED);
			}
		} catch (ProjectException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new ProjectException($this->l->t('The password of "%s" could not be replaced: %s', [$uid, $e->getMessage()]), ProjectException::FAILED, $e);
		} finally {
			// a senha só existe nesta variável: nunca é impressa, gravada nem registrada
			unset($password);
		}

		$this->tokens->invalidateTokensOfUser($uid, null);
		$this->protected->add($uid);
		$group = $this->groups->get(self::PROTECTED_GROUP) ?? $this->groups->createGroup(self::PROTECTED_GROUP);
		if ($group !== null) {
			$group->setDisplayName('CDE BIM – protected accounts');
			$group->addUser($user);
		}

		$key = strtolower($uid);
		$this->config->setValueString(Application::APP_ID, self::KEY_FINGERPRINT . ':' . $key, hash('sha256', (string)$user->getPasswordHash()), lazy: true);
		$this->config->setValueInt(Application::APP_ID, self::KEY_LAST_LOGIN . ':' . $key, $user->getLastLogin(), lazy: true);
		$this->audit->log(null, $actor, 'account.hardened', 'user', $uid);
		return $user;
	}

	/** Só invalida os tokens (usado pelo job periódico). */
	public function revokeTokens(string $uid): void {
		$this->tokens->invalidateTokensOfUser($uid, null);
	}

	/**
	 * Estado da proteção, para o setup check: `ok`, `not_protected`, `password_changed`,
	 * `login_after`, `no_baseline` (protegida por outro meio, sem linha de base).
	 */
	public function status(IUser $user): string {
		$uid = $user->getUID();
		if (!$this->protected->isProtectedUid($uid)) {
			return 'not_protected';
		}
		$key = strtolower($uid);
		$fp = $this->config->getValueString(Application::APP_ID, self::KEY_FINGERPRINT . ':' . $key, '', lazy: true);
		if ($fp === '') {
			return 'no_baseline';
		}
		if (!hash_equals($fp, hash('sha256', (string)$user->getPasswordHash()))) {
			return 'password_changed';
		}
		if ($user->getLastLogin() > $this->config->getValueInt(Application::APP_ID, self::KEY_LAST_LOGIN . ':' . $key, 0, lazy: true)) {
			return 'login_after';
		}
		return 'ok';
	}
}
