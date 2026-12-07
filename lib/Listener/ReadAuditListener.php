<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\SensitiveProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\BeforeNodeReadEvent;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Auditoria opcional de leituras em obra sensível (etapa 5.10, ISO-16).
 *
 * Reage a `BeforeNodeReadEvent`, que o Nextcloud dispara em **toda** leitura de arquivo (download pela web,
 * WebDAV e sincronização, visualizador, pré-visualização). Por isso o caminho comum precisa ser barato: sem nenhuma
 * obra com a auditoria ligada (`audit_reads_projects` vazio, lido da memória) o ouvinte sai na primeira linha.
 * Com alguma obra ligada, cada leitura de arquivo no servidor custa a busca do arquivo dentro das pastas dessas
 * obras. Para o volume ficar útil, registra no máximo **uma leitura por usuário e arquivo a cada 10 minutos**.
 *
 * Nunca atrapalha a leitura: qualquer erro vai para o log e a leitura segue. Leituras sem usuário (cron, occ,
 * link público) e as feitas pela própria conta de serviço (o fluxo do app) não são registradas.
 *
 * @template-implements IEventListener<Event>
 */
class ReadAuditListener implements IEventListener {
	/** Janela, em segundos, em que a mesma leitura (usuário + arquivo) não é registrada de novo. */
	public const WINDOW = 600;
	/** Quanto tempo lembrar que um arquivo **não** é de obra auditada (para não repetir a busca em cada leitura). */
	public const NEGATIVE_WINDOW = 60;

	/** @var array<string, true> leituras já vistas nesta requisição */
	private static array $seen = [];
	private ?ICache $cache = null;

	public function __construct(
		private readonly SensitiveProjectService $sensitive,
		private readonly IAppConfig $appConfig,
		private readonly ICacheFactory $cacheFactory,
		private readonly IUserSession $session,
		private readonly ServiceAccount $serviceAccount,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeNodeReadEvent) {
			return;
		}
		if ($this->appConfig->getValueArray(Application::APP_ID, SensitiveProjectService::AUDITED_KEY, []) === []) {
			return;
		}
		try {
			$node = $event->getNode();
			$uid = $this->session->getUser()?->getUID();
			if (!$node instanceof File || $uid === null || $uid === $this->serviceAccount->uid()) {
				return;
			}
			$key = $uid . ':' . $node->getId();
			if (isset(self::$seen[$key]) || $this->cache()->get($key) !== null) {
				return;
			}
			$project = $this->sensitive->auditedProjectOf($node->getId());
			self::$seen[$key] = true;
			if ($project === null) {
				$this->cache()->set($key, 0, self::NEGATIVE_WINDOW);
				return;
			}
			$this->sensitive->recordRead($project, $uid, $node);
			// só lembra depois de gravar: se a gravação falhar, a próxima leitura tenta de novo
			$this->cache()->set($key, 1, self::WINDOW);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao registrar a leitura na auditoria', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	private function cache(): ICache {
		return $this->cache ??= $this->cacheFactory->createDistributed('bimcde-reads');
	}
}
