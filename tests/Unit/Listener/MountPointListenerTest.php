<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Listener;

use OCA\BimCde\Listener\MountPointListener;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Share\Events\VerifyMountPointEvent;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MountPointListenerTest extends TestCase {
	/** @return array<string, array{string, string, bool}> */
	public static function cases(): array {
		return [
			'share do app em /CDE' => ['cde', '/CDE', true],
			'membro moveu a montagem' => ['cde', '/Projetos', false],
			'share de outra pessoa' => ['ele1', '/CDE', false],
		];
	}

	#[DataProvider('cases')]
	public function testCreatesParentOnlyForAppShares(string $owner, string $parent, bool $expected): void {
		$account = $this->createMock(ServiceAccount::class);
		$account->method('uid')->willReturn('cde');
		$share = $this->createMock(IShare::class);
		$share->method('getShareOwner')->willReturn($owner);
		$event = $this->createMock(VerifyMountPointEvent::class);
		$event->method('getShare')->willReturn($share);
		$event->method('getParent')->willReturn($parent);
		$event->expects($expected ? $this->once() : $this->never())->method('setCreateParent')->with(true);
		(new MountPointListener($account))->handle($event);
	}
}
