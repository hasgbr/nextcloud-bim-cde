<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\ProjectCreators;
use OCA\BimCde\Service\TemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Util;

/**
 * Páginas HTML do app (a SPA Vue é montada em `#bimcde-app`).
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IInitialState $initialState,
		private readonly IUserSession $session,
		private readonly ProjectCreators $creators,
		private readonly TemplateService $templates,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Página principal do app: a SPA de obras, equipes, participações, permissões e auditoria.
	 * A navegação interna usa o fragmento da URL (`#/obras/…`), então basta esta rota.
	 *
	 * Estado inicial `config`: `canCreate` (se o usuário pode criar obras) e `templates` (id e
	 * equipes padrão de cada template, para o assistente de nova obra).
	 *
	 * Exige login (sem `#[PublicPage]`). `#[NoCSRFRequired]` é o padrão para páginas acessadas por
	 * navegação direta (GET sem efeitos colaterais); as rotas de API continuarão exigindo CSRF.
	 *
	 * @return TemplateResponse página com o script e o estilo `bimcde-main`
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		// O build emite o CSS em css/bimcde-main.css (que importa os chunks); o JS não o carrega sozinho.
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');
		$uid = $this->session->getUser()?->getUID() ?? '';
		$this->initialState->provideInitialState('config', [
			'canCreate' => $uid !== '' && $this->creators->canCreate($uid),
			'templates' => array_map(fn (string $id): array => [
				'id' => $id,
				'teams' => $this->templates->get($id)->teams,
			], $this->templates->ids()),
		]);
		return new TemplateResponse(Application::APP_ID, 'main');
	}
}
