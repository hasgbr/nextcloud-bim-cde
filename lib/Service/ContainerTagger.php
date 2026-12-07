<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Model\ContainerState;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\L10N\IFactory;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use OCP\SystemTag\TagNotFoundException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Espelha o estado do contêiner em tags de sistema do Nextcloud ("CDE: Compartilhado" etc.), para a
 * busca e o filtro nativos do app Files. As tags são visíveis a todos e **não atribuíveis por usuários**
 * (`userVisible=true`, `userAssignable=false`): só o app as aplica, na hora das transições.
 *
 * Uma tag de sistema tem um único nome no servidor inteiro, então o nome é criado uma vez no idioma
 * padrão da instância; o id de cada tag fica em `IAppConfig` (`tag_<estado>`) e renomear a tag depois não
 * quebra nada. Aplicar tag é um recurso de conveniência: uma falha é registrada no log e nunca desfaz
 * nem impede a transição.
 */
class ContainerTagger {
	public function __construct(
		private readonly ISystemTagManager $tags,
		private readonly ISystemTagObjectMapper $mapper,
		private readonly IAppConfig $config,
		private readonly IConfig $systemConfig,
		private readonly IFactory $l10nFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Marca o arquivo com a tag do estado (e tira as outras tags de estado do app).
	 */
	public function tag(int $fileId, ContainerState $state): void {
		try {
			$ids = $this->ensureTags();
			$wanted = (string)$ids[$state->value];
			$others = array_values(array_diff(array_map('strval', array_values($ids)), [$wanted]));
			$this->mapper->unassignTags((string)$fileId, 'files', $others);
			$this->mapper->assignTags((string)$fileId, 'files', [$wanted]);
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not tag file ' . $fileId, ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * Ids das tags de estado, criando as que faltam.
	 *
	 * @return array<string, int> estado → id da tag
	 */
	public function ensureTags(): array {
		$lang = $this->systemConfig->getSystemValueString('default_language', 'en');
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		$names = [
			ContainerState::Wip->value => $l->t('CDE: Work in progress'),
			ContainerState::Shared->value => $l->t('CDE: Shared'),
			ContainerState::Published->value => $l->t('CDE: Published'),
			ContainerState::Archived->value => $l->t('CDE: Archived'),
		];
		$out = [];
		foreach ($names as $state => $name) {
			$out[$state] = $this->tagId($state, $name);
		}
		return $out;
	}

	private function tagId(string $state, string $name): int {
		$key = 'tag_' . $state;
		$stored = $this->config->getValueInt(Application::APP_ID, $key, 0);
		if ($stored > 0) {
			try {
				$this->tags->getTagsByIds([(string)$stored]);
				return $stored;
			} catch (TagNotFoundException) {
				// apagada por um administrador: recria
			}
		}
		try {
			$tag = $this->tags->createTag($name, true, false);
		} catch (TagAlreadyExistsException) {
			$tag = $this->tags->getTag($name, true, false);
		}
		$id = (int)$tag->getId();
		$this->config->setValueInt(Application::APP_ID, $key, $id);
		return $id;
	}
}
