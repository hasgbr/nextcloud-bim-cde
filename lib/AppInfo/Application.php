<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\AppInfo;

use OCA\BimCde\Dashboard\IssuesWidget;
use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\ContainerApproved;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\ContainerSubmitted;
use OCA\BimCde\Event\DueDateApproaching;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Event\PackageAccepted;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Event\PackageRejected;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Listener\ActivityListener;
use OCA\BimCde\Listener\AppDisabledListener;
use OCA\BimCde\Listener\DueNoticeResetListener;
use OCA\BimCde\Listener\FileSystemSetupListener;
use OCA\BimCde\Listener\GroupMembershipListener;
use OCA\BimCde\Listener\LoadSidebarListener;
use OCA\BimCde\Listener\MountPointListener;
use OCA\BimCde\Listener\NotificationListener;
use OCA\BimCde\Listener\ProjectLifecycleListener;
use OCA\BimCde\Listener\ProtectedAccountDeletionListener;
use OCA\BimCde\Listener\ProtectedAccountLoginListener;
use OCA\BimCde\Listener\ReadAuditListener;
use OCA\BimCde\Listener\SensitiveDirectDownloadListener;
use OCA\BimCde\Listener\SensitiveShareListener;
use OCA\BimCde\Notification\Notifier;
use OCA\BimCde\SetupCheck\BackupCheck;
use OCA\BimCde\SetupCheck\ReconciliationCheck;
use OCA\BimCde\SetupCheck\ServiceAccountCheck;
use OCA\Files\Event\LoadSidebar;
use OCP\App\Events\AppDisableEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Events\BeforeDirectFileDownloadEvent;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\Interaction\RestrictInteractionEvent;
use OCP\Share\Events\VerifyMountPointEvent;
use OCP\User\Events\BeforeUserDeletedEvent;
use OCP\User\Events\BeforeUserLoggedInEvent;
use OCP\User\Events\BeforeUserLoggedInWithCookieEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Events\UserLoggedInEvent;
use OCP\User\Events\UserLoggedInWithCookieEvent;

/**
 * Ponto de entrada do app no Nextcloud.
 *
 * `register()` só declara serviços, listeners e integrações (roda cedo, sem usuário/sessão);
 * `boot()` roda depois que todos os apps foram registrados. Nas etapas seguintes os listeners
 * (storage wrapper, shares, exclusão de usuário etc.) são registrados aqui; ver docs/research/.
 */
class Application extends App implements IBootstrap {
	/** ID do app: igual ao nome da pasta e a `<id>` em appinfo/info.xml. Imutável após publicação. */
	public const APP_ID = 'bimcde';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	/**
	 * Registra serviços e listeners do app.
	 *
	 * @param IRegistrationContext $context contexto de registro do Nextcloud
	 */
	public function register(IRegistrationContext $context): void {
		// montagens das obras em /CDE na home dos membros (R-07)
		$context->registerEventListener(VerifyMountPointEvent::class, MountPointListener::class);
		// grupos gerenciados alterados por fora e grupos-principais de participações
		$context->registerEventListener(UserAddedEvent::class, GroupMembershipListener::class);
		$context->registerEventListener(UserRemovedEvent::class, GroupMembershipListener::class);
		// conta ou grupo gerenciado excluído fora do app (1.9)
		$context->registerEventListener(UserDeletedEvent::class, ProjectLifecycleListener::class);
		// prioridade negativa: o core apaga os shares do grupo no próprio GroupDeletedEvent; o reparo
		// precisa rodar depois disso para recriá-los
		$context->registerEventListener(GroupDeletedEvent::class, ProjectLifecycleListener::class, -100);
		$context->registerEventListener(RestrictInteractionEvent::class, SensitiveShareListener::class);
		$context->registerEventListener(BeforeDirectFileDownloadEvent::class, SensitiveDirectDownloadListener::class);
		$context->registerEventListener(BeforeNodeReadEvent::class, ReadAuditListener::class);

		// prioridade negativa: o admin_audit registra a tentativa antes de o bloqueio abortar o login
		$context->registerEventListener(BeforeUserLoggedInEvent::class, ProtectedAccountLoginListener::class, -100);
		$context->registerEventListener(BeforeUserLoggedInWithCookieEvent::class, ProtectedAccountLoginListener::class, -100);
		$context->registerEventListener(UserLoggedInEvent::class, ProtectedAccountLoginListener::class);
		$context->registerEventListener(UserLoggedInWithCookieEvent::class, ProtectedAccountLoginListener::class);

		// trava da conta dona: prioridade máxima, antes da lixeira e da limpeza da home do core
		$context->registerEventListener(BeforeUserDeletedEvent::class, ProtectedAccountDeletionListener::class, 1000);
		// com o app desativado a trava acima some: deixa rastro na auditoria e alerta crítico no log
		$context->registerEventListener(AppDisableEvent::class, AppDisabledListener::class);
		$context->registerNotifierService(Notifier::class);
		// notificações do sino a partir dos eventos de domínio (4.2)
		$context->registerEventListener(TopicCreated::class, NotificationListener::class);
		$context->registerEventListener(TopicAssigned::class, NotificationListener::class);
		$context->registerEventListener(TopicStatusChanged::class, NotificationListener::class);
		$context->registerEventListener(CommentAdded::class, NotificationListener::class);
		$context->registerEventListener(UserMentioned::class, NotificationListener::class);
		$context->registerEventListener(MemberAdded::class, NotificationListener::class);
		$context->registerEventListener(MemberEnded::class, NotificationListener::class);
		$context->registerEventListener(DueDateApproaching::class, NotificationListener::class);
		$context->registerEventListener(TopicAssigned::class, DueNoticeResetListener::class);
		$context->registerEventListener(ContainerSubmitted::class, NotificationListener::class);
		$context->registerEventListener(ContainerApproved::class, NotificationListener::class);
		$context->registerEventListener(ContainerRejected::class, NotificationListener::class);
		$context->registerEventListener(PackageAuthorized::class, NotificationListener::class);
		$context->registerEventListener(PackageAccepted::class, NotificationListener::class);
		$context->registerEventListener(PackageRejected::class, NotificationListener::class);
		// fluxo de atividades e e-mail do app Activity (4.3); contêiner e pacote entram na fase 5
		foreach ([TopicCreated::class, TopicAssigned::class, TopicStatusChanged::class, CommentAdded::class, UserMentioned::class, MemberAdded::class, MemberEnded::class, DueDateApproaching::class] as $event) {
			$context->registerEventListener($event, ActivityListener::class);
		}

		$context->registerDashboardWidget(IssuesWidget::class);

		$context->registerSetupCheck(ServiceAccountCheck::class);
		$context->registerSetupCheck(BackupCheck::class);
		$context->registerSetupCheck(ReconciliationCheck::class);
		// aba "CDE" na barra lateral do Files (1.8)
		$context->registerEventListener(LoadSidebar::class, LoadSidebarListener::class);
		// máscara de storage das obras legadas (camada 2, ADR-001)
		$context->registerEventListener(BeforeFileSystemSetupEvent::class, FileSystemSetupListener::class);
	}

	/**
	 * Inicialização após o registro de todos os apps.
	 *
	 * @param IBootContext $context contexto de boot do Nextcloud
	 */
	public function boot(IBootContext $context): void {
	}
}
