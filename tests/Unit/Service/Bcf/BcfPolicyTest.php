<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service\Bcf;

use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Bcf\BcfPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BcfPolicyTest extends TestCase {
	/** @return array<string, array{Role, bool, bool, bool}> role → ver, editar o de outro, excluir */
	public static function roles(): array {
		return [
			'admin' => [Role::Admin, true, true, true],
			'lead' => [Role::Lead, true, true, false],
			'appointing' => [Role::Appointing, true, false, false],
			'team_lead' => [Role::TeamLead, true, false, false],
			'team_member' => [Role::TeamMember, true, false, false],
			'reader' => [Role::Reader, false, false, false],
		];
	}

	#[DataProvider('roles')]
	public function testRoleMatrix(Role $role, bool $view, bool $editOthers, bool $delete): void {
		$p = new BcfPolicy('u1', [$role]);
		self::assertSame($view, $p->canView());
		self::assertSame($view, $p->canCreate());
		self::assertSame($editOthers, $p->canEditTopic('outro'));
		self::assertSame($delete, $p->canDeleteTopic());
		self::assertSame($view, $p->canEditTopic('u1'), 'o autor edita o próprio, salvo o leitor');
	}

	public function testAssigneeMayChangeOnlyStatus(): void {
		$p = new BcfPolicy('ele1', [Role::TeamMember]);
		self::assertFalse($p->canEditTopic('arq1'));
		self::assertTrue($p->canChangeStatus('arq1', 'ele1'));
		self::assertFalse($p->canChangeStatus('arq1', 'hid1'));
		self::assertFalse($p->canChangeStatus('arq1', null));
		self::assertSame(['update', 'createComment', 'createViewpoint'], $p->topicActions('arq1', 'ele1'));
	}

	public function testReaderGetsNoActionsEvenWhenAssigned(): void {
		$p = new BcfPolicy('leitor1', [Role::Reader]);
		self::assertFalse($p->canChangeStatus('arq1', 'leitor1'));
		self::assertSame([], $p->topicActions('leitor1', 'leitor1'));
		self::assertSame([], $p->commentActions('leitor1'));
	}

	public function testTwoRolesCombine(): void {
		$p = new BcfPolicy('x', [Role::TeamMember, Role::Lead]);
		self::assertTrue($p->canEditTopic('outro'));
		self::assertFalse($p->canDeleteTopic());
		$p = new BcfPolicy('x', [Role::Reader, Role::Admin]);
		self::assertTrue($p->canView());
		self::assertTrue($p->canDeleteTopic());
	}

	public function testComments(): void {
		$member = new BcfPolicy('ele1', [Role::TeamMember]);
		self::assertSame(['update', 'delete'], $member->commentActions('ele1'));
		self::assertSame([], $member->commentActions('arq1'));
		$lead = new BcfPolicy('coord1', [Role::Lead]);
		self::assertSame(['delete'], $lead->commentActions('arq1'), 'gestão exclui mas não reescreve o texto de outro');
		self::assertTrue($lead->canDeleteViewpoint('arq1'));
		self::assertFalse($member->canDeleteViewpoint('arq1'));
	}

	public function testFullActionListForAdmin(): void {
		$p = new BcfPolicy('gestor1', [Role::Admin]);
		self::assertSame(
			['update', 'updateRelatedTopics', 'updateDocumentReferences', 'updateFiles', 'createComment', 'createViewpoint', 'delete'],
			$p->topicActions('outro', null),
		);
	}

	public function testClosedProjectIsReadOnly(): void {
		$p = new BcfPolicy('gestor1', [Role::Admin], true);
		self::assertTrue($p->canView(), 'ler continua valendo');
		self::assertFalse($p->canCreate());
		self::assertFalse($p->canEditTopic('gestor1'));
		self::assertFalse($p->canChangeStatus('gestor1', 'gestor1'));
		self::assertFalse($p->canDeleteTopic());
		self::assertFalse($p->canEditComment('gestor1'));
		self::assertFalse($p->canDeleteComment('gestor1'));
		self::assertFalse($p->canDeleteViewpoint('gestor1'));
		self::assertSame([], $p->topicActions('gestor1', 'gestor1'));
		self::assertSame([], $p->commentActions('gestor1'));
	}
}
