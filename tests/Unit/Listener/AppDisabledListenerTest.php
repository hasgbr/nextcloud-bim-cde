<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Listener;

use OCA\BimCde\Listener\AppDisabledListener;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ServiceAccount;
use OCP\App\Events\AppDisableEvent;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

final class AppDisabledListenerTest extends TestCase {
	private AuditService&MockObject $audit;
	private LoggerInterface&MockObject $logger;
	private AppDisabledListener $listener;

	protected function setUp(): void {
		$protected = $this->createMock(ProtectedAccounts::class);
		$protected->method('uids')->willReturn(['cde', 'dono-legado']);
		$service = $this->createMock(ServiceAccount::class);
		$service->method('uid')->willReturn('CDE');
		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($admin);
		$this->audit = $this->createMock(AuditService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new AppDisabledListener($protected, $service, $this->audit, $session, $this->logger);
	}

	public function testOwnDisableIsAuditedAndLoggedAsCritical(): void {
		$this->audit->expects($this->once())->method('log')
			->with(null, 'admin', 'app.disabled', 'app', 'bimcde', ['unprotected_accounts' => ['cde', 'dono-legado']]);
		$this->logger->expects($this->once())->method('critical')
			->with($this->stringContains('NÃO'), $this->callback(static fn (array $c) => $c['accounts'] === 'cde, dono-legado'));
		$this->listener->handle(new AppDisableEvent('bimcde'));
	}

	public function testOtherAppsAreIgnored(): void {
		$this->audit->expects($this->never())->method('log');
		$this->logger->expects($this->never())->method('critical');
		$this->listener->handle(new AppDisableEvent('files_sharing'));
	}

	public function testFailureNeverStopsTheDisable(): void {
		$this->audit->method('log')->willThrowException(new RuntimeException('banco fora'));
		$this->logger->expects($this->once())->method('error');
		$this->listener->handle(new AppDisableEvent('bimcde'));
		$this->addToAssertionCount(1);
	}
}
