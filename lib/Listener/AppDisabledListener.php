<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ReconciliationService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\App\Events\AppDisableEvent;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Registra a desativação do próprio app (risco P2b do roteiro de QA).
 *
 * Com o app desativado, a trava contra a exclusão da conta de serviço (`ProtectedAccountDeletionListener`)
 * deixa de existir: ela é um listener do app, e o Nextcloud não oferece nenhum meio de um app
 * proteger uma conta quando não está carregado. Nada impede um administrador de excluir a conta e,
 * com ela, os arquivos de todas as obras. O que dá para fazer é deixar rastro e alertar:
 *
 * - entrada `app.disabled` na auditoria (cadeia global), com quem desativou e as contas que ficam
 *   sem proteção, e `disabled_at` na configuração: o início da janela sem o app, que a reconciliação
 *   ao reabilitar usa (P.1);
 * - mensagem **crítica** no log do Nextcloud, que aparece em Administração › Registro, dizendo
 *   para não excluir as contas e reativar o app.
 *
 * Notificação no sino não serve aqui: o `Notifier` do app some com ele e a notificação não seria
 * exibida. O evento só chega se o app estava carregado na requisição que o desativou (interface,
 * `occ app:disable`); a desativação automática numa atualização do Nextcloud pode não passar por
 * aqui. Nunca interrompe a desativação.
 *
 * @template-implements IEventListener<Event>
 */
class AppDisabledListener implements IEventListener {
	public function __construct(
		private readonly ProtectedAccounts $protected,
		private readonly ServiceAccount $serviceAccount,
		private readonly AuditService $audit,
		private readonly IUserSession $session,
		private readonly IAppConfig $config,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof AppDisableEvent || $event->getAppId() !== Application::APP_ID) {
			return;
		}
		try {
			$accounts = array_values(array_unique([strtolower($this->serviceAccount->uid()), ...$this->protected->uids()]));
			$actor = $this->session->getUser()?->getUID() ?? 'occ';
			$this->logger->critical(
				'bimcde: o app CDE BIM foi desativado. As contas {accounts} (e as donas de obras legadas) guardam os '
				. 'arquivos das obras e NÃO estão mais protegidas contra exclusão: excluí-las apaga esses arquivos. '
				. 'Não as exclua e reative o app assim que possível (occ app:enable bimcde).',
				['app' => Application::APP_ID, 'accounts' => implode(', ', $accounts)],
			);
			// início da janela sem o app, lido pela reconciliação ao reabilitar (P.1)
			$this->config->setValueInt(Application::APP_ID, ReconciliationService::KEY_DISABLED_AT, $this->time->getTime(), lazy: true);
			$this->audit->log(null, $actor, 'app.disabled', 'app', Application::APP_ID, ['unprotected_accounts' => $accounts]);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao registrar a desativação do app', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}
}
