<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\AppSetup;
use OCA\BimCde\Service\ProjectCreators;
use OCA\BimCde\Service\TemplateService;
use OCA\BimCde\Settings\AdminSection;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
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
		private readonly IURLGenerator $urls,
		private readonly AppSetup $setup,
		private readonly IGroupManager $groups,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Página principal do app: a SPA de obras, equipes, participações, permissões e auditoria.
	 * A navegação interna usa o fragmento da URL (`#/obras/…`), então basta esta rota.
	 *
	 * Estado inicial `config`: `canCreate` (se o usuário pode criar obras), `setupPending` e `setupUrl`
	 * (administradores: a configuração inicial está incompleta e onde fazê-la) e `templates` (id e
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
		// Só administradores do Nextcloud veem o aviso de configuração inicial (e a ligação para a tela)
		$isAdmin = $uid !== '' && $this->groups->isAdmin($uid);
		$this->initialState->provideInitialState('config', [
			'canCreate' => $uid !== '' && $this->creators->canCreate($uid),
			'setupPending' => $isAdmin && !$this->setup->status()['ready'],
			'setupUrl' => $isAdmin ? $this->urls->linkToRoute('settings.AdminSettings.index', ['section' => AdminSection::ID]) : '',
			'templates' => array_map(fn (string $id): array => [
				'id' => $id,
				'teams' => $this->templates->get($id)->teams,
			], $this->templates->ids()),
		]);
		return new TemplateResponse(Application::APP_ID, 'main');
	}

	/**
	 * Página do visualizador (IFC e PDF) em tela cheia, fora do modal do app Viewer (decisão D6).
	 *
	 * A política de segurança de conteúdo (CSP) é ajustada **só nesta resposta**: `wasm-unsafe-eval`
	 * para o WASM do web-ifc e `worker-src 'self' blob:` para os workers de fragments e do pdf.js.
	 * O worker e o WASM são servidos da mesma origem (`js/vendor/`), nunca de CDN. As demais páginas
	 * do app e do Nextcloud não são afetadas.
	 *
	 * Parâmetros opcionais (usados a partir da 2.2): `project` (código da obra) e `files` (lista
	 * de IDs de arquivo separados por vírgula). Só são repassados ao front como estado inicial depois
	 * de saneados (código `[A-Z0-9-]{1,32}`, IDs inteiros positivos, no máximo 20). A autorização
	 * de cada arquivo é verificada pelas rotas de conteúdo, não por esta página.
	 *
	 * @param string $project código da obra (opcional)
	 * @param string $files IDs de arquivo separados por vírgula (opcional)
	 * @param string $issue GUID de um apontamento a abrir (opcional)
	 * @param string $viewpoint GUID do ponto de vista dele a reproduzir (opcional)
	 * @return TemplateResponse página com o script e o estilo `bimcde-viewer` e a CSP ajustada
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/viewer')]
	public function viewer(string $project = '', string $files = '', string $issue = '', string $viewpoint = ''): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-viewer');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-viewer');
		$ids = [];
		foreach (explode(',', $files) as $raw) {
			if (preg_match('/^[1-9][0-9]{0,15}$/', trim($raw)) === 1) {
				$ids[] = (int)trim($raw);
			}
		}
		$this->initialState->provideInitialState('viewer', [
			'project' => preg_match('/^[A-Za-z0-9-]{1,32}$/', $project) === 1 ? strtoupper($project) : '',
			'files' => array_slice(array_values(array_unique($ids)), 0, 20),
			'issue' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $issue) === 1 ? strtolower($issue) : '',
			'viewpoint' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $viewpoint) === 1 ? strtolower($viewpoint) : '',
			'assetBase' => $this->urls->linkTo(Application::APP_ID, 'js/vendor'),
		]);
		$response = new TemplateResponse(Application::APP_ID, 'viewer');
		$csp = new ContentSecurityPolicy();
		$csp->allowEvalWasm()
			->addAllowedWorkerSrcDomain("'self'")
			->addAllowedWorkerSrcDomain('blob:');
		$response->setContentSecurityPolicy($csp);
		return $response;
	}
}
