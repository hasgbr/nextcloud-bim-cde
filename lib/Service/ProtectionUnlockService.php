<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Security\ISecureRandom;

/**
 * Destrava deliberada, em duas etapas, da exclusão de uma conta protegida (etapa 1.10).
 *
 * 1. `request()` (`occ bimcde:protection:unlock <conta> --reason …`): grava um pedido e devolve um
 *    código de uso único (só o hash fica guardado), válido por 10 minutos;
 * 2. `confirm()` (`occ bimcde:protection:confirm <código>`): libera **uma** exclusão da conta nos
 *    10 minutos seguintes;
 * 3. `consume()`: usado pelo listener da exclusão; gasta a liberação. Uma segunda exclusão exige
 *    um novo ciclo.
 *
 * Só existe pelo terminal do servidor (comandos `occ`), nunca pela interface web. A liberação é
 * assinada (HMAC-SHA256 com o `secret` do `config.php`): um administrador web que gravasse a
 * chave pela API de configuração de apps não consegue forjá-la (revisão de segurança da 1.10, M1).
 * Tudo é auditado. Há um único pedido e uma única liberação pendentes por vez.
 */
class ProtectionUnlockService {
	public const TTL = 600;
	private const KEY_PENDING = 'unlock_pending';
	private const KEY_GRANT = 'unlock_grant';

	public function __construct(
		private readonly IAppConfig $config,
		private readonly IConfig $systemConfig,
		private readonly ITimeFactory $time,
		private readonly ISecureRandom $random,
		private readonly ProtectedAccounts $protected,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @return string o código de confirmação (mostrado uma única vez)
	 * @throws ProjectException se a conta não for protegida ou faltar o motivo
	 */
	public function request(string $uid, string $reason, string $actor): string {
		if (!$this->protected->isDeletionProtected($uid)) {
			throw new ProjectException($this->l->t('The account "%s" is not protected against deletion.', [$uid]), ProjectException::INVALID);
		}
		$reason = trim($reason);
		if ($reason === '') {
			throw new ProjectException($this->l->t('Inform the reason with --reason.'), ProjectException::INVALID);
		}
		$code = $this->random->generate(12, ISecureRandom::CHAR_UPPER . ISecureRandom::CHAR_DIGITS);
		$this->config->setValueString(Application::APP_ID, self::KEY_PENDING, json_encode([
			'uid' => strtolower($uid),
			'hash' => hash('sha256', $code),
			'at' => $this->time->getTime(),
		], JSON_THROW_ON_ERROR), lazy: true);
		$this->audit->log(null, $actor, 'account.unlock_requested', 'user', $uid, ['reason' => mb_substr($reason, 0, 500)]);
		return $code;
	}

	/**
	 * @return array{uid: string, until: int}
	 * @throws ProjectException código inválido, expirado ou sem pedido
	 */
	public function confirm(string $code, string $actor): array {
		$pending = $this->read(self::KEY_PENDING);
		$now = $this->time->getTime();
		if ($pending === null || !is_string($pending['hash'] ?? null) || ($pending['at'] ?? 0) + self::TTL < $now
			|| !hash_equals($pending['hash'], hash('sha256', strtoupper(trim($code))))) {
			throw new ProjectException($this->l->t('Invalid or expired code. Start again with bimcde:protection:unlock.'), ProjectException::INVALID);
		}
		$this->config->deleteKey(Application::APP_ID, self::KEY_PENDING);
		$until = $now + self::TTL;
		$this->config->setValueString(Application::APP_ID, self::KEY_GRANT, $this->grantPayload((string)$pending['uid'], $until), lazy: true);
		$this->audit->log(null, $actor, 'account.unlock_confirmed', 'user', (string)$pending['uid'], ['until' => $until]);
		return ['uid' => (string)$pending['uid'], 'until' => $until];
	}

	/** Gasta a liberação da conta, se houver e estiver no prazo. */
	public function consume(string $uid): bool {
		$grant = $this->read(self::KEY_GRANT);
		if ($grant === null) {
			return false;
		}
		// a liberação some de qualquer jeito: vale para uma tentativa só
		$this->config->deleteKey(Application::APP_ID, self::KEY_GRANT);
		$grantUid = $grant['uid'] ?? null;
		$until = $grant['until'] ?? null;
		return is_string($grantUid) && is_int($until) && is_string($grant['sig'] ?? null)
			&& hash_equals($this->signature($grantUid, $until), $grant['sig'])
			&& $grantUid === strtolower($uid) && $until >= $this->time->getTime();
	}

	/**
	 * Conteúdo gravado da liberação (com a assinatura). Público para os testes.
	 *
	 * @return string JSON
	 */
	public function grantPayload(string $uid, int $until): string {
		return json_encode(['uid' => $uid, 'until' => $until, 'sig' => $this->signature($uid, $until)], JSON_THROW_ON_ERROR);
	}

	private function signature(string $uid, int $until): string {
		return hash_hmac('sha256', 'bimcde-unlock|' . $uid . '|' . $until, $this->systemConfig->getSystemValueString('secret'));
	}

	/** @return array<string, mixed>|null */
	private function read(string $key): ?array {
		$raw = $this->config->getValueString(Application::APP_ID, $key, '', lazy: true);
		if ($raw === '') {
			return null;
		}
		$data = json_decode($raw, true);
		return is_array($data) ? $data : null;
	}
}
