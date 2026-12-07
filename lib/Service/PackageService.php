<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\BackgroundJob\PackageJob;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Package;
use OCA\BimCde\Db\PackageItem;
use OCA\BimCde\Db\PackageItemMapper;
use OCA\BimCde\Db\PackageMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ReviewMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Event\PackageAccepted;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Event\PackageRejected;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Pdf\SimplePdf;
use OCA\BimCde\Workflow\FileCopier;
use OCA\BimCde\Workflow\LeaseLostException;
use OCA\BimCde\Workflow\PackageStateMachine as Machine;
use OCA\BimCde\Workflow\RevisionCalculator;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception as DbException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Decisão B (ISO 19650-1 §12.5, 19650-2 §5.7): pacotes de entrega, autorização e aceitação (etapa 5.5).
 *
 * Princípios (docs/packages.md):
 * - **O pacote é decidido inteiro.** Não há aceitação parcial: a API só tem decisões sobre o pacote.
 * - **O envio congela.** `submit` grava, por item, a revisão compartilhada, o SHA-256 e o tamanho que
 *   serão decididos, depois de conferir o arquivo contra o registro da aprovação. Enquanto o pacote está
 *   em andamento, o contêiner não pode ser aprovado de novo nem devolvido ao WIP (`itemLock`).
 * - **Quem decide.** Autorizar ou rejeitar o pacote enviado: `lead`. Aceitar ou rejeitar o autorizado:
 *   `appointing`. Montar e enviar: `lead`/`admin`, ou o `team_lead` que criou o pacote (só com
 *   contêineres das equipes que lidera).
 * - **A aceitação publica sem perder nada.** Cada item é copiado de `01_COMPARTILHADO` para
 *   `02_PUBLICADO/<equipe>/` com a revisão publicada seguinte; o publicado anterior vai antes para
 *   `03_ARQUIVADO/<equipe>/<ID>/<P..>/` e é conferido por SHA-256. O arquivo antigo só é apagado depois
 *   de a cópia nova ser conferida. A cópia é item a item e retomável (o item guarda o que já foi
 *   publicado), e o pacote fica em `accepting` até o último item (bloqueia decisões concorrentes).
 * - **Concorrência decidida no banco**: `PackageMapper::claim` troca o estado de forma atômica; a chave
 *   única de `bimcde_pkg_items` garante um pacote em andamento por contêiner.
 *
 * Os arquivos são manipulados pela conta de serviço; o usuário é autorizado aqui, pelo papel.
 */
class PackageService {
	public const MAX_ITEMS = 200;
	public const MAX_TITLE = 255;
	public const MAX_MILESTONE = 120;
	public const MAX_COMMENT = 5000;
	/** Acima de tantos itens ou desta soma de bytes a aceitação roda em segundo plano. */
	public const ASYNC_ITEMS = 5;

	public function __construct(
		private readonly PackageMapper $packages,
		private readonly PackageItemMapper $items,
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly ProjectAccessService $access,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
		private readonly RevisionCalculator $calculator,
		private readonly StateFormatter $formatter,
		private readonly FileCopier $copier,
		private readonly ContainerTagger $tagger,
		private readonly ReviewService $reviews,
		private readonly ReviewMapper $reviewRows,
		private readonly AuditService $audit,
		private readonly EventBus $bus,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly IAppConfig $config,
		private readonly IJobList $jobs,
		private readonly IFactory $l10nFactory,
		private readonly IUserManager $users,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	// ---------------------------------------------------------------------------------------------
	// Consulta
	// ---------------------------------------------------------------------------------------------

	/**
	 * Pacotes que o usuário pode ver. A coordenação e a administração veem todos; a parte requerente, os
	 * que chegaram à sua decisão; as equipes, os que têm itens seus (e os próprios rascunhos).
	 *
	 * @return list<Package>
	 */
	public function list(Project $project, string $uid): array {
		$all = $this->packages->findByProject($project->getId());
		$roles = $this->roles($project, $uid);
		$mine = $this->access->teamsOf($uid, $project->getId());
		$items = $this->items->findByPackages(array_map(static fn (Package $p) => $p->getId(), $all));
		return array_values(array_filter(
			$all,
			fn (Package $p) => $this->canSee($project, $uid, $p, $roles, $mine, $items[$p->getId()] ?? []),
		));
	}

	/** @throws ProjectException NOT_FOUND se não existe ou o usuário não pode ver */
	public function get(Project $project, string $uid, int $id): Package {
		$p = $this->find($project, $id);
		if (!$this->canSee($project, $uid, $p)) {
			throw new ProjectException($this->l->t('Delivery package not found.'), ProjectException::NOT_FOUND);
		}
		return $p;
	}

	/**
	 * O pacote com os itens e as ações que o usuário pode fazer, no idioma de quem lê.
	 *
	 * @return array<string, mixed>
	 */
	public function present(Project $project, Package $p, string $uid): array {
		return $this->presentMany($project, [$p], $uid)[0];
	}

	/**
	 * Vários pacotes de uma vez: itens, contêineres, equipes e papéis são lidos uma única vez, de modo
	 * que o número de consultas não cresce com o de pacotes nem com o de itens.
	 *
	 * @param list<Package> $packages
	 * @return list<array<string, mixed>>
	 */
	public function presentMany(Project $project, array $packages, string $uid): array {
		$items = $this->items->findByPackages(array_map(static fn (Package $p) => $p->getId(), $packages));
		$roles = $this->roles($project, $uid);
		$l = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->findLanguage(Application::APP_ID));
		$containers = [];
		foreach ($this->containers->findByProject($project->getId()) as $c) {
			$containers[$c->getId()] = $c;
		}
		$teams = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teams[$t->getId()] = $t;
		}
		$out = [];
		foreach ($packages as $p) {
			$rows = [];
			foreach ($items[$p->getId()] ?? [] as $i) {
				$c = $containers[$i->getContainerId()] ?? null;
				$team = $teams[$i->getTeamId()] ?? null;
				$rows[] = [
					'id' => $i->getId(),
					'containerId' => $i->getContainerId(),
					'containerName' => $c?->getContainerId(),
					'title' => $c?->getTitle(),
					'teamCode' => $team?->getCode(),
					'revNumber' => $i->getRevNumber(),
					'revCode' => $i->getRevNumber() === null ? null : $this->formatter->code(new RevisionState(ContainerState::Shared, $i->getRevNumber()), $l),
					'sha256' => $i->getSha256(),
					'size' => $i->getSize(),
					'publishedRev' => $i->getPublishedRev(),
					'publishedCode' => $i->getPublishedRev() === null ? null : $this->formatter->code(new RevisionState(ContainerState::Published, $i->getRevNumber() ?? 0, $i->getPublishedRev()), $l),
				];
			}
			$out[] = [
				'id' => $p->getId(),
				'title' => $p->getTitle(),
				'milestone' => $p->getMilestone(),
				'status' => $p->getStatus(),
				'createdBy' => $p->getCreatedBy(),
				'createdByName' => $this->displayName($p->getCreatedBy(), $l),
				'createdAt' => $p->getCreatedAt(),
				'submittedAt' => $p->getSubmittedAt(),
				'authorizedBy' => $p->getAuthorizedBy(),
				'authorizedByName' => $p->getAuthorizedBy() === null ? null : $this->displayName($p->getAuthorizedBy(), $l),
				'authorizedAt' => $p->getAuthorizedAt(),
				'authorizeComment' => $p->getAuthorizeComment(),
				'decidedBy' => $p->getDecidedBy(),
				'decidedByName' => $p->getDecidedBy() === null ? null : $this->displayName($p->getDecidedBy(), $l),
				'decidedAt' => $p->getDecidedAt(),
				'decisionComment' => $p->getDecisionComment(),
				'rejectStage' => $p->getRejectStage(),
				'error' => $p->getError(),
				'items' => $rows,
				'actions' => $this->actions($project, $p, $uid, $roles),
			];
		}
		return $out;
	}

	/**
	 * Contêineres que o usuário pode pôr num pacote: compartilhados, sem outro pacote em andamento.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function candidates(Project $project, string $uid): array {
		$roles = $this->roles($project, $uid);
		$leadTeams = $this->access->teamsOf($uid, $project->getId(), Role::TeamLead);
		$eligible = [];
		foreach ($this->containers->findByProject($project->getId()) as $c) {
			if ($c->getState() === ContainerState::Shared->value && $c->getSharedRev() >= 1 && $this->mayPackage($roles, $leadTeams, $c)) {
				$eligible[$c->getId()] = $c;
			}
		}
		$busy = $this->items->openContainerIds(array_keys($eligible));
		$out = [];
		foreach ($eligible as $id => $c) {
			if (!isset($busy[$id])) {
				$out[] = $this->reviews->presentContainer($c);
			}
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------------
	// Rascunho
	// ---------------------------------------------------------------------------------------------

	/**
	 * Cria um pacote em rascunho.
	 *
	 * @param list<int> $containerIds
	 * @throws AccessDeniedException se o usuário não pode montar pacotes
	 * @throws ProjectException INVALID (título, itens)
	 */
	public function create(Project $project, string $uid, string $title, ?string $milestone, array $containerIds): Package {
		$this->assertWorkflow($project);
		$this->assertCanDraft($project, $uid);
		$title = $this->line($title, self::MAX_TITLE);
		if ($title === '') {
			throw new ProjectException($this->l->t('The package needs a title.'), ProjectException::INVALID);
		}
		$containerIds = $this->cleanIds($containerIds);
		$picked = $this->pickContainers($project, $uid, $containerIds);
		$p = new Package();
		$p->setProjectId($project->getId());
		$p->setTitle($title);
		$p->setMilestone($this->optionalLine($milestone, self::MAX_MILESTONE));
		$p->setStatus(Machine::DRAFT);
		$p->setCreatedBy($uid);
		$p->setCreatedAt($this->time->getTime());
		$this->db->beginTransaction();
		try {
			$p = $this->packages->insert($p);
			foreach ($picked as $c) {
				$this->addItem($p, $c);
			}
			$this->audit->log($project->getId(), $uid, 'package.created', 'package', (string)$p->getId(), ['title' => $title, 'items' => count($picked)]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $p;
	}

	/**
	 * Troca o título, o marco e a lista de contêineres de um rascunho.
	 *
	 * @param list<int> $containerIds
	 * @throws ProjectException CONFLICT se o pacote já foi enviado
	 */
	public function update(Project $project, string $uid, int $id, string $title, ?string $milestone, array $containerIds): Package {
		$this->assertWorkflow($project);
		$p = $this->mine($project, $uid, $id);
		$this->assertDraft($p);
		$title = $this->line($title, self::MAX_TITLE);
		if ($title === '') {
			throw new ProjectException($this->l->t('The package needs a title.'), ProjectException::INVALID);
		}
		$picked = $this->pickContainers($project, $uid, $this->cleanIds($containerIds));
		$this->db->beginTransaction();
		try {
			// a troca de estado condicional impede mexer num pacote que acabou de ser enviado
			if (!$this->packages->claim($p->getId(), [Machine::DRAFT], Machine::DRAFT)) {
				throw new ProjectException($this->l->t('This package was already submitted.'), ProjectException::CONFLICT);
			}
			$this->items->deleteByPackage($p->getId());
			foreach ($picked as $c) {
				$this->addItem($p, $c);
			}
			$p = $this->packages->find($id);
			$p->setTitle($title);
			$p->setMilestone($this->optionalLine($milestone, self::MAX_MILESTONE));
			$p = $this->packages->update($p);
			$this->audit->log($project->getId(), $uid, 'package.updated', 'package', (string)$p->getId(), ['title' => $title, 'items' => count($picked)]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $p;
	}

	/** Exclui um rascunho. @throws ProjectException CONFLICT se já foi enviado */
	public function delete(Project $project, string $uid, int $id): void {
		$this->assertWorkflow($project);
		$p = $this->mine($project, $uid, $id);
		$this->assertDraft($p);
		$this->db->beginTransaction();
		try {
			if (!$this->packages->claim($p->getId(), [Machine::DRAFT], Machine::DRAFT)) {
				throw new ProjectException($this->l->t('This package was already submitted.'), ProjectException::CONFLICT);
			}
			$this->items->deleteByPackage($p->getId());
			$this->packages->delete($p);
			$this->audit->log($project->getId(), $uid, 'package.deleted', 'package', (string)$id, ['title' => $p->getTitle()]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// ---------------------------------------------------------------------------------------------
	// Decisões
	// ---------------------------------------------------------------------------------------------

	/**
	 * Envia o pacote: confere cada arquivo contra o registro da aprovação e congela a revisão, o hash e
	 * o tamanho; reserva os contêineres.
	 *
	 * @throws ProjectException INVALID (vazio, item que mudou), CONFLICT (contêiner em outro pacote),
	 *                          FAILED (arquivo ausente ou adulterado)
	 */
	public function submit(Project $project, string $uid, int $id): Package {
		$this->assertWorkflow($project);
		$p = $this->mine($project, $uid, $id);
		$this->assertDraft($p);
		$items = $this->items->findByPackage($p->getId());
		if ($items === []) {
			throw new ProjectException($this->l->t('Add at least one container to the package.'), ProjectException::INVALID);
		}
		$roles = $this->roles($project, $uid);
		$leadTeams = $this->access->teamsOf($uid, $project->getId(), Role::TeamLead);
		$root = $this->builder->projectRoot($project);
		// a leitura e a conferência dos arquivos ficam fora da transação
		$frozen = [];
		foreach ($items as $i) {
			$c = $this->container($project, $i->getContainerId());
			if ($c->getState() !== ContainerState::Shared->value || $c->getSharedRev() < 1 || $c->getFileidShared() === null) {
				throw new ProjectException($this->l->t('The container %s is no longer shared, so it cannot be delivered.', [$c->getContainerId()]), ProjectException::INVALID);
			}
			if (!$this->mayPackage($roles, $leadTeams, $c)) {
				throw new AccessDeniedException('Not allowed to package this container');
			}
			if ($this->reviewRows->findOpenByContainer($c->getId())?->getStatus() === 'approving') {
				throw new ProjectException($this->l->t('The container %s is being approved right now. Try again in a moment.', [$c->getContainerId()]), ProjectException::CONFLICT);
			}
			$last = $this->lastApproved($c);
			$file = $root->getFirstNodeById($c->getFileidShared());
			if (!$file instanceof File || $last === null || $last->getRevNumber() !== $c->getSharedRev()) {
				throw new ProjectException($this->l->t('The shared file of the container %s could not be found.', [$c->getContainerId()]), ProjectException::FAILED);
			}
			$hash = $this->copier->hash($file);
			if ($hash['sha256'] !== $last->getSha256()) {
				$this->audit->log($project->getId(), null, 'package.integrity_mismatch', 'container', (string)$c->getId(), ['revision' => $last->getRevNumber(), 'expected' => $last->getSha256(), 'found' => $hash['sha256']]);
				throw new ProjectException($this->l->t('The shared file of the container %s does not match its recorded checksum. Nothing was sent.', [$c->getContainerId()]), ProjectException::CONFLICT);
			}
			$frozen[$i->getId()] = [$c, $file, $hash];
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			if (!$this->packages->claim($p->getId(), [Machine::DRAFT], Machine::SUBMITTED)) {
				throw new ProjectException($this->l->t('This package was already submitted.'), ProjectException::CONFLICT);
			}
			foreach ($items as $i) {
				[$c, $file, $hash] = $frozen[$i->getId()];
				// trava a linha do contêiner enquanto ele ainda é a revisão conferida: uma aprovação ou uma
				// devolução ao WIP que chegue agora espera o fim desta transação (e o inverso também)
				if (!$this->containers->lockShared($c->getId(), (int)$c->getSharedRev(), (int)$file->getId(), $uid)) {
					throw new ProjectException($this->l->t('The container %s changed while the package was being sent. Try again.', [$c->getContainerId()]), ProjectException::CONFLICT);
				}
				// segunda metade do aperto de mão com a aprovação: ela grava `approving` antes de trocar o
				// arquivo; quem chega depois do bloqueio vê o estado e recusa
				if ($this->reviewRows->findOpenByContainer($c->getId())?->getStatus() === 'approving') {
					throw new ProjectException($this->l->t('The container %s is being approved right now. Try again in a moment.', [$c->getContainerId()]), ProjectException::CONFLICT);
				}
				$i->setRevNumber($c->getSharedRev());
				$i->setFileid($file->getId());
				$i->setSha256($hash['sha256']);
				$i->setSize($hash['size']);
				$i->setExt(pathinfo($file->getName(), PATHINFO_EXTENSION));
				$i->setOpenContainer($c->getId());
				try {
					$this->items->update($i);
				} catch (DbException $e) {
					if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
						throw new ProjectException($this->l->t('The container %s is already in another delivery package that has not been decided yet.', [$c->getContainerId()]), ProjectException::CONFLICT, $e);
					}
					throw $e;
				}
			}
			$p = $this->packages->find($id);
			$p->setSubmittedBy($uid);
			$p->setSubmittedAt($now);
			$p = $this->packages->update($p);
			$this->audit->log($project->getId(), $uid, 'package.submitted', 'package', (string)$id, ['title' => $p->getTitle(), 'items' => count($items)]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $p;
	}

	/**
	 * Autoriza o pacote inteiro (parte fornecedora líder). Cada item ganha uma linha imutável de
	 * `authorized` no histórico do contêiner.
	 *
	 * @throws AccessDeniedException se não é `lead`
	 * @throws ProjectException CONFLICT se o pacote não está aguardando esta decisão
	 */
	public function authorize(Project $project, string $uid, int $id, string $comment = ''): Package {
		$this->assertWorkflow($project);
		$this->access->assertRole($uid, $project->getId(), Role::Lead);
		$p = $this->find($project, $id);
		$comment = $this->text($comment);
		$items = $this->items->findByPackage($p->getId());
		$this->db->beginTransaction();
		try {
			if (Machine::next($p->getStatus(), Machine::ACTION_AUTHORIZE) === null || !$this->packages->claim($p->getId(), [Machine::SUBMITTED], Machine::AUTHORIZED)) {
				throw new ProjectException($this->l->t('This package is no longer waiting for authorization.'), ProjectException::CONFLICT);
			}
			foreach ($items as $i) {
				$c = $this->container($project, $i->getContainerId());
				$this->revision($c, ContainerState::Shared->value, (int)$i->getRevNumber(), 0, $i->getFileid(), $i->getSha256(), $i->getSize(), $uid, 'authorized', $comment === '' ? null : $comment);
			}
			$p = $this->packages->find($id);
			$p->setAuthorizedBy($uid);
			$p->setAuthorizedAt($this->time->getTime());
			$p->setAuthorizeComment($comment === '' ? null : $comment);
			$p = $this->packages->update($p);
			$this->audit->log($project->getId(), $uid, 'package.authorized', 'package', (string)$id, ['title' => $p->getTitle(), 'items' => count($items)]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		if ($p->getSubmittedBy() === $uid || $p->getCreatedBy() === $uid) {
			$this->audit->log($project->getId(), $uid, 'package.self_authorized', 'package', (string)$id, ['title' => $p->getTitle()]);
		}
		$this->bus->publish(new PackageAuthorized($project->getId(), $project->getCode(), $uid, $p->getId(), $p->getTitle()));
		return $p;
	}

	/**
	 * Rejeita o pacote inteiro: a parte líder rejeita o enviado; a parte requerente, o autorizado. O
	 * motivo é obrigatório. Os contêineres ficam livres e as revisões compartilhadas continuam como
	 * estão; cada item recebe uma linha de `rejected` no histórico.
	 *
	 * @throws AccessDeniedException se o papel não é o da fase em que o pacote está
	 * @throws ProjectException INVALID (sem motivo), CONFLICT (já decidido)
	 */
	public function reject(Project $project, string $uid, int $id, string $reason): Package {
		$this->assertWorkflow($project);
		$p = $this->find($project, $id);
		$stage = $p->getStatus();
		if ($stage === Machine::SUBMITTED) {
			$this->access->assertRole($uid, $project->getId(), Role::Lead);
		} elseif ($stage === Machine::AUTHORIZED) {
			$this->access->assertRole($uid, $project->getId(), Role::Appointing);
		} else {
			throw new ProjectException($this->l->t('This package is no longer waiting for a decision.'), ProjectException::CONFLICT);
		}
		$reason = $this->text($reason);
		if ($reason === '') {
			throw new ProjectException($this->l->t('The reason for the rejection is required.'), ProjectException::INVALID);
		}
		$items = $this->items->findByPackage($p->getId());
		$this->db->beginTransaction();
		try {
			if (!$this->packages->claim($p->getId(), [$stage], Machine::REJECTED)) {
				throw new ProjectException($this->l->t('This package is no longer waiting for a decision.'), ProjectException::CONFLICT);
			}
			foreach ($items as $i) {
				$c = $this->container($project, $i->getContainerId());
				$this->revision($c, ContainerState::Shared->value, (int)$i->getRevNumber(), 0, $i->getFileid(), $i->getSha256(), $i->getSize(), $uid, 'rejected', $reason);
			}
			$this->items->releaseSlots($p->getId());
			$p = $this->packages->find($id);
			$p->setDecidedBy($uid);
			$p->setDecidedAt($this->time->getTime());
			$p->setDecisionComment($reason);
			$p->setRejectStage($stage);
			$p = $this->packages->update($p);
			$this->audit->log($project->getId(), $uid, 'package.rejected', 'package', (string)$id, ['title' => $p->getTitle(), 'stage' => $stage]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->bus->publish(new PackageRejected($project->getId(), $project->getCode(), $uid, $p->getId(), $p->getTitle(), $reason));
		return $p;
	}

	/**
	 * Aceita o pacote inteiro (parte requerente): a publicação roda na hora ou, com muitos itens ou
	 * arquivos grandes, no job em segundo plano (o pacote fica em `accepting`).
	 *
	 * @throws AccessDeniedException se não é `appointing`
	 * @throws ProjectException CONFLICT se o pacote não está aguardando a aceitação ou se a verificação
	 *                          prévia recusou a publicação (o pacote volta a `authorized`, nada foi
	 *                          publicado); FAILED se a publicação foi interrompida (continua `accepting`
	 *                          e é retomada)
	 */
	public function accept(Project $project, string $uid, int $id, string $comment = ''): Package {
		$this->assertWorkflow($project);
		$this->access->assertRole($uid, $project->getId(), Role::Appointing);
		$p = $this->find($project, $id);
		$comment = $this->text($comment);
		// quem aceitou e o comentário entram na mesma instrução que troca o estado: um pacote em `accepting`
		// nunca fica sem o aceitante registrado
		if (Machine::next($p->getStatus(), Machine::ACTION_ACCEPT) === null
			|| !$this->packages->claimDecision($p->getId(), [Machine::AUTHORIZED], Machine::ACCEPTING, $uid, $comment === '' ? null : $comment)) {
			throw new ProjectException($this->l->t('This package is no longer waiting for acceptance.'), ProjectException::CONFLICT);
		}
		if ($p->getAuthorizedBy() === $uid) {
			$this->audit->log($project->getId(), $uid, 'package.self_accepted', 'package', (string)$id, ['title' => $p->getTitle()]);
		}
		$p = $this->packages->find($id);
		$items = $this->items->findByPackage($p->getId());
		$bytes = array_sum(array_map(static fn (PackageItem $i) => $i->getSize() ?? 0, $items));
		if (count($items) > self::ASYNC_ITEMS || $bytes > $this->asyncBytes()) {
			$this->jobs->add(PackageJob::class, ['package' => $id]);
			return $p;
		}
		$this->process($id);
		return $this->packages->find($id);
	}

	// ---------------------------------------------------------------------------------------------
	// Execução da aceitação (síncrona ou pelo job)
	// ---------------------------------------------------------------------------------------------

	/**
	 * Publica o pacote em quatro passos, para que ele seja decidido **inteiro**:
	 * 1. verificação prévia de todos os itens, sem alterar nada (se falhar, o pacote volta a `authorized`
	 *    com o erro anotado e a parte requerente decide de novo; numa retomada depois de a troca ter
	 *    começado, a falha deixa o pacote em `accepting`);
	 * 2. cópia de cada arquivo para uma pasta de preparação, fora de `02_PUBLICADO`, conferindo o SHA-256;
	 * 3. troca item a item (arquiva o publicado anterior e põe o novo no lugar, por renomeação);
	 * 4. um único commit no banco com todas as revisões, os contêineres, os itens e o pacote.
	 *
	 * Idempotente e retomável: os passos 2 e 3 reconhecem o que já foi feito pelo SHA-256, e o passo 4 só
	 * grava uma vez (compare-and-set sobre o pacote e cada item). A reserva (`lease`) é renovada a cada
	 * item: quem a perde para sem gravar.
	 *
	 * @throws ProjectException CONFLICT se a verificação prévia recusou; FAILED se a publicação foi
	 *                          interrompida depois de começar (o pacote continua `accepting`)
	 */
	public function process(int $packageId): void {
		try {
			$p = $this->packages->find($packageId);
		} catch (DoesNotExistException) {
			return;
		}
		if ($p->getStatus() !== Machine::ACCEPTING) {
			return;
		}
		$token = $this->packages->lease($p->getId(), Machine::ACCEPTING, $p->getTouchedAt());
		if ($token === null) {
			return; // outra execução ficou com o pacote
		}
		$p = $this->packages->find($packageId);
		$project = $this->projects->find($p->getProjectId());
		$actor = (string)$p->getDecidedBy();
		// Retomada depois de a troca ter começado: a decisão já produziu efeito no disco (o publicado anterior
		// foi arquivado ou trocado). Voltar a `authorized` deixaria em `02_PUBLICADO` conteúdo que ninguém
		// aceitou; então a retomada não reavalia o papel de quem aceitou e, se algo mais falhar, o pacote
		// continua `accepting` com o erro, à espera de nova tentativa.
		$resumed = false;
		try {
			$resumed = $this->publicationStarted($project, $p);
			$plan = $this->preflight($project, $p, $actor, $resumed);
		} catch (Throwable $e) {
			if ($resumed) {
				$this->fail($project, $p, $e);
			}
			$this->revert($project, $p, $e);
		}
		try {
			$placed = $this->place($project, $p, $plan, $token);
			$this->commit($project, $p, $plan, $placed, $actor);
		} catch (LeaseLostException) {
			return;
		} catch (Throwable $e) {
			$this->fail($project, $p, $e);
		}
	}

	/**
	 * Retoma aceitações paradas há mais de `review_stuck_minutes` (o job em fila sai da fila antes de
	 * rodar; se o processo morre no meio, nada o reexecutaria). Chamado pelo `ReviewRecoveryJob`.
	 *
	 * @return int pacotes reexecutados
	 */
	public function recoverStuck(): int {
		$minutes = max(5, $this->config->getValueInt(Application::APP_ID, 'review_stuck_minutes', 30));
		$before = PackageMapper::now() - $minutes * 60 * 1_000_000;
		$n = 0;
		foreach ($this->packages->findStuck(Machine::ACCEPTING, $before) as $p) {
			try {
				$this->process($p->getId());
			} catch (Throwable) {
				// a falha já foi registrada no pacote e na auditoria
			}
			$n++;
		}
		return $n;
	}

	/**
	 * Alguma execução anterior já mexeu em `02_PUBLICADO` para este pacote? Sim quando algum item já tem o
	 * arquivo autorizado no lugar (com outro id que o publicado vigente) ou quando o publicado vigente de
	 * um item já não existe (foi arquivado e a troca não terminou).
	 */
	private function publicationStarted(Project $project, Package $p): bool {
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		foreach ($this->items->findByPackage($p->getId()) as $item) {
			$c = $this->container($project, $item->getContainerId());
			$previousId = $c->getFileidPublished();
			if ($previousId !== null && $root->getFirstNodeById($previousId) === null) {
				return true;
			}
			$team = $this->teams->find($item->getTeamId());
			$dest = $this->teamFolder($root, $template, 'published', $team);
			$name = $c->getContainerId() . ($item->getExt() === '' ? '' : '.' . $item->getExt());
			$existing = $dest->nodeExists($name) ? $dest->get($name) : null;
			if ($existing instanceof File && $existing->getId() !== $previousId && $this->copier->hash($existing)['sha256'] === (string)$item->getSha256()) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Passo 1: confere **todos** os itens antes de tocar em qualquer arquivo.
	 *
	 * @return array<int, array{item: PackageItem, container: Container, team: Team, name: string, dest: Folder, source: ?File, existing: ?File, placed: ?File}>
	 * @throws ProjectException o motivo da recusa, já traduzido
	 */
	private function preflight(Project $project, Package $p, string $actor, bool $resumed = false): array {
		$this->assertWorkflow($project);
		if (!$resumed && !in_array(Role::Appointing, $this->access->getRoles($actor, $project->getId()), true)) {
			throw new ProjectException($this->l->t('The person who accepted this package is no longer the appointing party. Accept it again.'), ProjectException::CONFLICT);
		}
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		$plan = [];
		foreach ($this->items->findByPackage($p->getId()) as $item) {
			$c = $this->container($project, $item->getContainerId());
			$label = $c->getContainerId();
			if ($c->getState() !== ContainerState::Shared->value || $c->getSharedRev() !== $item->getRevNumber()) {
				throw new ProjectException($this->l->t('The container %s changed after the package was authorized, so it cannot be published. Reject the package and build a new one.', [$label]), ProjectException::CONFLICT);
			}
			$team = $this->teams->find($item->getTeamId());
			$this->teamFolder($root, $template, 'archived', $team); // a área existe antes de qualquer troca
			$dest = $this->teamFolder($root, $template, 'published', $team);
			$name = $label . ($item->getExt() === '' ? '' : '.' . $item->getExt());
			$sha = (string)$item->getSha256();
			$existing = $dest->nodeExists($name) ? $dest->get($name) : null;
			if ($existing !== null && !$existing instanceof File) {
				throw new ProjectException($this->l->t('The published folder already holds a different file named like the container %s. Nothing was published.', [$label]), ProjectException::CONFLICT);
			}
			$previousId = $c->getFileidPublished();
			$entry = ['item' => $item, 'container' => $c, 'team' => $team, 'name' => $name, 'dest' => $dest, 'source' => null, 'existing' => $existing, 'placed' => null];
			// já colocado por uma execução anterior que caiu antes do commit: é outro arquivo que não o publicado
			// vigente e tem o conteúdo autorizado
			if ($existing instanceof File && $existing->getId() !== $previousId && $this->copier->hash($existing)['sha256'] === $sha) {
				$entry['placed'] = $existing;
				$plan[] = $entry;
				continue;
			}
			if ($existing instanceof File && $existing->getId() !== $previousId) {
				throw new ProjectException($this->l->t('The published folder already holds a different file named like the container %s. Nothing was published.', [$label]), ProjectException::CONFLICT);
			}
			$source = $item->getFileid() === null ? null : $root->getFirstNodeById($item->getFileid());
			if (!$source instanceof File || $this->copier->hash($source)['sha256'] !== $sha) {
				$this->audit->log($project->getId(), null, 'package.integrity_mismatch', 'container', (string)$c->getId(), ['revision' => $item->getRevNumber(), 'expected' => $sha]);
				throw new ProjectException($this->l->t('The file of the container %s no longer matches what was authorized. Nothing was published.', [$label]), ProjectException::CONFLICT);
			}
			$entry['source'] = $source;
			if ($previousId !== null) {
				$previous = $root->getFirstNodeById($previousId);
				$last = $this->lastPublished($c);
				if ($previous instanceof File && $last !== null && $this->copier->hash($previous)['sha256'] !== $last->getSha256()) {
					$this->audit->log($project->getId(), null, 'package.integrity_mismatch', 'container', (string)$c->getId(), ['revision' => $last->getRevNumber(), 'expected' => $last->getSha256()]);
					throw new ProjectException($this->l->t('The current published file of the container %s does not match its recorded checksum. Nothing was published.', [$label]), ProjectException::CONFLICT);
				}
			}
			$plan[] = $entry;
		}
		return $plan;
	}

	/**
	 * Passos 2 e 3: prepara as cópias fora da área Publicado e as coloca no lugar.
	 *
	 * @param array<int, array<string, mixed>> $plan
	 * @return array<int, File> o arquivo publicado de cada item do plano
	 * @throws LeaseLostException se outra execução ficou com o pacote
	 */
	private function place(Project $project, Package $p, array $plan, int $token): array {
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		$renew = function () use (&$token, $p): void {
			$next = $this->packages->lease($p->getId(), Machine::ACCEPTING, $token);
			if ($next === null) {
				throw new LeaseLostException('Another run took over package ' . $p->getId());
			}
			$token = $next;
		};
		$stage = null;
		$staged = [];
		foreach ($plan as $key => $e) {
			if ($e['placed'] !== null) {
				continue;
			}
			/** @var PackageItem $item */
			$item = $e['item'];
			$sha = (string)$item->getSha256();
			$stage ??= $this->builder->ensureFolder($this->builder->ensureFolder($root, $template->staging), 'pkg' . $p->getId());
			$tmpName = $item->getId() . ($item->getExt() === '' ? '' : '.' . $item->getExt());
			$tmp = $stage->nodeExists($tmpName) ? $stage->get($tmpName) : null;
			if (!$tmp instanceof File || $this->copier->hash($tmp)['sha256'] !== $sha) {
				$tmp?->delete();
				$copy = $this->copier->copy($e['source'], $stage, $tmpName);
				$tmp = $copy['file'];
				if ($copy['sha256'] !== $sha) {
					$tmp->delete();
					throw new \RuntimeException('The prepared copy does not match its checksum');
				}
			}
			$staged[$key] = $tmp;
			$renew();
		}
		$placed = [];
		foreach ($plan as $key => $e) {
			if ($e['placed'] !== null) {
				$placed[$key] = $e['placed'];
				continue;
			}
			$previous = $this->archivePreviousPublished($project, $e['container'], $root, $template, $e['team']);
			if ($e['existing'] instanceof File && $root->getFirstNodeById($e['existing']->getId()) !== null) {
				$e['existing']->delete(); // o publicado anterior, já arquivado e conferido
			}
			if ($previous !== null && $previous->getName() !== $e['name']) {
				$previous->delete(); // outro nome (por exemplo, outra extensão): não deixa o antigo ao lado do novo
			}
			$node = $staged[$key]->move($e['dest']->getPath() . '/' . $e['name']);
			if (!$node instanceof File) {
				throw new \RuntimeException('The published copy could not be put in place');
			}
			$placed[$key] = $node;
			$renew();
		}
		return $placed;
	}

	/**
	 * Passo 4: grava tudo numa transação. O pacote só passa de `accepting` a `accepted` uma vez e cada item
	 * só é marcado como publicado uma vez; uma execução que chega depois da outra não grava de novo.
	 *
	 * @param array<int, array<string, mixed>> $plan
	 * @param array<int, File> $placed
	 * @throws LeaseLostException se outra execução já registrou a aceitação
	 */
	private function commit(Project $project, Package $p, array $plan, array $placed, string $actor): void {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			if (!$this->packages->claim($p->getId(), [Machine::ACCEPTING], Machine::ACCEPTED)) {
				if ($this->packages->find($p->getId())->getStatus() === Machine::ACCEPTED) {
					throw new LeaseLostException('The acceptance was already recorded');
				}
				throw new \RuntimeException('The acceptance could not be recorded');
			}
			foreach ($plan as $key => $e) {
				/** @var PackageItem $item */
				$item = $e['item'];
				$node = $placed[$key];
				$fresh = $this->containers->find($item->getContainerId());
				if ($fresh->getState() !== ContainerState::Shared->value || $fresh->getSharedRev() !== $item->getRevNumber()) {
					throw new \RuntimeException('The container changed after the package was authorized');
				}
				$next = $this->calculator->publish($this->stateOf($fresh));
				$this->revision($fresh, ContainerState::Published->value, $next->publishedRev, 0, $node->getId(), $item->getSha256(), $item->getSize(), $actor, 'accepted', $p->getDecisionComment());
				$fresh->setState($next->state->value);
				$fresh->setPublishedRev($next->publishedRev);
				$fresh->setFileidPublished($node->getId());
				$fresh->setUpdatedAt($now);
				$fresh->setUpdatedBy($actor);
				$this->containers->update($fresh);
				if (!$this->items->markPublished($item->getId(), $next->publishedRev, $node->getId())) {
					throw new \RuntimeException('The item was already published');
				}
				$this->audit->log($project->getId(), $actor, 'package.item_published', 'container', (string)$fresh->getId(), ['package' => $p->getId(), 'container' => $fresh->getContainerId(), 'revision' => $next->publishedRev, 'sha256' => $item->getSha256()]);
			}
			$this->items->releaseSlots($p->getId());
			$done = $this->packages->find($p->getId());
			$done->setDecidedAt($now);
			$done->setError(null);
			$this->packages->update($done);
			$this->audit->log($project->getId(), $actor, 'package.accepted', 'package', (string)$p->getId(), ['title' => $p->getTitle(), 'items' => count($plan)]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		// depois do commit, o que é conveniência não desfaz a aceitação: falha só vai para o log
		foreach ($placed as $node) {
			try {
				$this->tagger->tag($node->getId(), ContainerState::Published);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: could not tag the published file', ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
		try {
			$root = $this->builder->projectRoot($project);
			$template = $this->projectService->templateOf($project);
			$dir = $root->nodeExists($template->staging . '/pkg' . $p->getId()) ? $root->get($template->staging . '/pkg' . $p->getId()) : null;
			$dir?->delete();
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not clean up the package staging folder', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		$this->bus->publish(new PackageAccepted($project->getId(), $project->getCode(), $actor, $p->getId(), $p->getTitle()));
	}

	/**
	 * A verificação prévia recusou a publicação (nada foi alterado): o pacote volta a `authorized` com o
	 * motivo anotado, e a parte requerente aceita de novo ou rejeita. Assim os contêineres nunca ficam
	 * presos por uma causa que não some sozinha.
	 */
	private function revert(Project $project, Package $p, Throwable $e): never {
		$this->logger->warning('bimcde: package ' . $p->getId() . ' cannot be published', ['app' => Application::APP_ID, 'exception' => $e]);
		$msg = $e instanceof ProjectException
			? mb_substr($e->getMessage(), 0, 300)
			: $this->l->t('The package could not be checked for publication. See the server log; nothing was published.');
		try {
			$this->packages->revertToAuthorized($p->getId(), $msg);
			$this->audit->log($project->getId(), $p->getDecidedBy(), 'package.accept_blocked', 'package', (string)$p->getId(), ['error' => $msg]);
		} catch (Throwable $inner) {
			$this->logger->error('bimcde: could not record the refusal of package ' . $p->getId(), ['app' => Application::APP_ID, 'exception' => $inner]);
		}
		throw new ProjectException($msg, ProjectException::CONFLICT, $e);
	}

	/**
	 * Registra a falha de uma publicação que já começou: o que foi feito é reconhecido na retomada
	 * (SHA-256), e o pacote continua em `accepting` com o erro anotado.
	 */
	private function fail(Project $project, Package $p, Throwable $e): never {
		$this->logger->error('bimcde: package ' . $p->getId() . ' acceptance failed', ['app' => Application::APP_ID, 'exception' => $e]);
		$safe = $e instanceof ProjectException || get_class($e) === \RuntimeException::class
			? mb_substr($e->getMessage(), 0, 300)
			: 'Unexpected error; see the server log';
		try {
			$this->packages->noteError($p->getId(), Machine::ACCEPTING, $safe);
			$this->audit->log($project->getId(), $p->getDecidedBy(), 'package.failed', 'package', (string)$p->getId(), ['error' => $safe]);
		} catch (Throwable $inner) {
			$this->logger->error('bimcde: could not record the failure of package ' . $p->getId(), ['app' => Application::APP_ID, 'exception' => $inner]);
		}
		throw new ProjectException($this->l->t('The publication could not be completed yet. The system will try again; see the audit if it persists.'), ProjectException::FAILED, $e);
	}

	/**
	 * Copia o publicado atual para `03_ARQUIVADO/<equipe>/<ID>/<P..>/`, conferindo o SHA-256 contra o
	 * registrado na aceitação. Devolve o arquivo anterior (ou null se não há).
	 *
	 * @throws \RuntimeException se o publicado atual não confere com o registro (integridade)
	 */
	private function archivePreviousPublished(Project $project, Container $container, Folder $root, ProjectTemplate $template, Team $team): ?File {
		if ($container->getFileidPublished() === null) {
			return null;
		}
		$previous = $root->getFirstNodeById($container->getFileidPublished());
		if (!$previous instanceof File) {
			$this->audit->log($project->getId(), null, 'package.previous_missing', 'container', (string)$container->getId(), ['fileid' => $container->getFileidPublished()]);
			return null;
		}
		$last = $this->lastPublished($container);
		$actual = $this->copier->hash($previous)['sha256'];
		if ($last !== null && $last->getSha256() !== $actual) {
			$this->audit->log($project->getId(), null, 'package.integrity_mismatch', 'container', (string)$container->getId(), ['revision' => $last->getRevNumber(), 'expected' => $last->getSha256(), 'found' => $actual]);
			throw new \RuntimeException('The current published revision does not match its recorded checksum');
		}
		$rev = $last?->getRevNumber() ?? $container->getPublishedRev();
		$dir = $this->builder->ensureFolder($this->builder->ensureFolder($this->teamFolder($root, $template, 'archived', $team), $container->getContainerId()), $this->archiveFolderName($project, $template, $rev));
		if ($dir->nodeExists($previous->getName())) {
			$archived = $dir->get($previous->getName());
			if (!$archived instanceof File || $this->copier->hash($archived)['sha256'] !== $actual) {
				throw new \RuntimeException('The archive already holds a different file for this revision');
			}
		} else {
			$copy = $this->copier->copy($previous, $dir, $previous->getName());
			if ($copy['sha256'] !== $actual) {
				// o arquivo mudou entre a conferência e a cópia: o arquivo não guarda o que foi registrado
				$copy['file']->delete();
				throw new \RuntimeException('The archived copy does not match the checksum that was verified');
			}
			$archived = $copy['file'];
		}
		$this->tagger->tag($archived->getId(), ContainerState::Archived);
		$this->audit->log($project->getId(), null, 'package.revision_archived', 'container', (string)$container->getId(), ['revision' => $rev, 'sha256' => $actual]);
		return $previous;
	}

	/**
	 * A cópia arquivada de uma revisão publicada (`03_ARQUIVADO/<equipe>/<ID>/<P..>/`), se existe.
	 * O chamador confere se o usuário enxerga o arquivo.
	 */
	public function archivedPublishedFile(Project $project, Container $container, int $rev): ?File {
		try {
			$template = $this->projectService->templateOf($project);
			$root = $this->builder->projectRoot($project);
			$team = $this->teams->find($container->getTeamId());
			$path = $template->root . '/' . $template->areas['archived'] . '/' . $team->getCode() . '/' . $container->getContainerId() . '/' . $this->archiveFolderName($project, $template, $rev);
			if (!$root->nodeExists($path)) {
				return null;
			}
			$dir = $root->get($path);
			if ($dir instanceof Folder) {
				foreach ($dir->getDirectoryListing() as $n) {
					if ($n instanceof File) {
						return $n;
					}
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not look up the archived published copy', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return null;
	}

	// ---------------------------------------------------------------------------------------------
	// Transmittal (relatório do pacote)
	// ---------------------------------------------------------------------------------------------

	/**
	 * O relatório do pacote em PDF (GRD/transmittal): itens, revisões, checksums e as decisões com
	 * usuário e data. Usa o **idioma dos documentos da obra** (`settings.document_language`), para que o
	 * mesmo documento não saia com códigos diferentes conforme quem o gerou.
	 *
	 * @return array{name: string, content: string}
	 * @throws ProjectException NOT_FOUND, INVALID (rascunho não tem relatório)
	 */
	public function transmittal(Project $project, string $uid, int $id): array {
		$p = $this->get($project, $uid, $id);
		if ($p->getStatus() === Machine::DRAFT) {
			throw new ProjectException($this->l->t('A draft package has no report yet.'), ProjectException::INVALID);
		}
		$template = $this->projectService->templateOf($project);
		$lang = $this->documentLanguage($project, $template);
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		$title = $l->t('Delivery package') . ' - ' . $project->getCode() . ' - ' . $p->getTitle();
		$pdf = new SimplePdf($title, $project->getCode() . ' - ' . $p->getTitle());
		$pdf->heading($l->t('Delivery package'), 15.0);
		$pdf->text($l->t('Project') . ': ' . $project->getCode() . ' - ' . $project->getName(), 10.0);
		$pdf->text($l->t('Package') . ': #' . $p->getId() . ' - ' . $p->getTitle(), 10.0);
		if ($p->getMilestone() !== null) {
			$pdf->text($l->t('Milestone') . ': ' . $p->getMilestone(), 10.0);
		}
		$pdf->text($l->t('Status') . ': ' . $this->statusLabel($p->getStatus(), $l), 10.0);
		$pdf->text($l->t('Codes and dates in the language of the project documents') . ': ' . $lang, 8.0);

		$pdf->heading($l->t('Items'));
		$w = [34, 6, 6, 64];
		$pdf->row([$l->t('Container ID'), $l->t('Shared'), $l->t('Pub.'), 'SHA-256'], $w, 7.0, true);
		$pdf->rule();
		foreach ($this->items->findByPackage($p->getId()) as $i) {
			$c = $this->containerOrNull($i->getContainerId());
			$shared = $i->getRevNumber() === null ? '-' : $this->formatter->code(new RevisionState(ContainerState::Shared, $i->getRevNumber()), $l);
			$published = $i->getPublishedRev() === null ? '-' : $this->formatter->code(new RevisionState(ContainerState::Published, $i->getRevNumber() ?? 0, $i->getPublishedRev()), $l);
			$pdf->row([($c?->getContainerId() ?? '?') . ($i->getExt() === '' ? '' : '.' . $i->getExt()), $shared, $published, $i->getSha256() ?? '-'], $w, 7.0);
			$meta = array_filter([$c?->getTitle(), $i->getSize() === null ? null : $this->sizeText($i->getSize())]);
			if ($meta !== []) {
				$pdf->row(['  ' . implode(' - ', $meta)], [$pdf->columns(7.0)], 7.0);
			}
		}

		$pdf->heading($l->t('Decisions'));
		$dw = [22, 22, 20, 42];
		$pdf->row([$l->t('Step'), $l->t('Who'), $l->t('When'), $l->t('Comment')], $dw, 7.0, true);
		$pdf->rule();
		$pdf->row([$l->t('Created'), $this->displayName($p->getCreatedBy(), $l), $this->date($p->getCreatedAt()), ''], $dw, 7.0);
		if ($p->getSubmittedAt() !== null) {
			$pdf->row([$l->t('Submitted'), $this->displayName((string)$p->getSubmittedBy(), $l), $this->date($p->getSubmittedAt()), ''], $dw, 7.0);
		}
		if ($p->getAuthorizedAt() !== null) {
			$pdf->row([$l->t('Authorized'), $this->displayName((string)$p->getAuthorizedBy(), $l), $this->date($p->getAuthorizedAt()), (string)$p->getAuthorizeComment()], $dw, 7.0);
		}
		if ($p->getDecidedAt() !== null) {
			$step = $p->getStatus() === Machine::REJECTED ? $l->t('Rejected') : $l->t('Accepted');
			$pdf->row([$step, $this->displayName((string)$p->getDecidedBy(), $l), $this->date($p->getDecidedAt()), (string)$p->getDecisionComment()], $dw, 7.0);
		}
		$pdf->gap(10.0);
		if ($pdf->hadReplacements()) {
			$pdf->text($l->t('Some characters of this report are outside the alphabet of the PDF and were replaced by "?". The records in the CDE keep the original text.'), 7.0, true);
		}
		$pdf->text($l->t('Generated from the CDE records; the checksums identify the exact files that were decided.'), 7.0);
		return ['name' => $project->getCode() . '-package-' . $p->getId() . '.pdf', 'content' => $pdf->output()];
	}

	// ---------------------------------------------------------------------------------------------
	// Regras de acesso
	// ---------------------------------------------------------------------------------------------

	/** Um contêiner em pacote em andamento não pode ser aprovado de novo nem devolvido ao WIP. */
	public function itemLock(int $containerId): bool {
		return $this->items->findOpenByContainer($containerId) !== null;
	}

	/** @param list<Role> $roles */
	/**
	 * @param list<Role>|null $roles já lidos (lista), para não repetir a consulta por pacote
	 * @param list<int>|null $mine equipes do usuário, idem
	 * @param list<PackageItem>|null $items itens do pacote, idem
	 */
	private function canSee(Project $project, string $uid, Package $p, ?array $roles = null, ?array $mine = null, ?array $items = null): bool {
		$roles ??= $this->roles($project, $uid);
		if (in_array(Role::Admin, $roles, true) || in_array(Role::Lead, $roles, true)) {
			return true;
		}
		if ($p->getCreatedBy() === $uid) {
			return true;
		}
		if (in_array(Role::Appointing, $roles, true)) {
			return in_array($p->getStatus(), [Machine::AUTHORIZED, Machine::ACCEPTING, Machine::ACCEPTED], true)
				|| ($p->getStatus() === Machine::REJECTED && $p->getRejectStage() === Machine::AUTHORIZED);
		}
		if ($p->getStatus() === Machine::DRAFT) {
			return false;
		}
		$mine ??= $this->access->teamsOf($uid, $project->getId());
		foreach ($items ?? $this->items->findByPackage($p->getId()) as $i) {
			if (in_array($i->getTeamId(), $mine, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param list<Role> $roles
	 * @return array{edit: bool, submit: bool, delete: bool, authorize: bool, accept: bool, reject: bool, report: bool}
	 */
	private function actions(Project $project, Package $p, string $uid, array $roles): array {
		$active = $project->getStatus() === Project::STATUS_ACTIVE && $project->getMode() !== Project::MODE_LEGACY;
		$manager = $active && $this->canManage($roles, $p, $uid);
		$draft = $p->getStatus() === Machine::DRAFT;
		return [
			'edit' => $manager && $draft,
			'submit' => $manager && $draft,
			'delete' => $manager && $draft,
			'authorize' => $active && $p->getStatus() === Machine::SUBMITTED && in_array(Role::Lead, $roles, true),
			'accept' => $active && $p->getStatus() === Machine::AUTHORIZED && in_array(Role::Appointing, $roles, true),
			'reject' => $active && (
				($p->getStatus() === Machine::SUBMITTED && in_array(Role::Lead, $roles, true))
				|| ($p->getStatus() === Machine::AUTHORIZED && in_array(Role::Appointing, $roles, true))
			),
			'report' => $p->getStatus() !== Machine::DRAFT,
		];
	}

	/** @param list<Role> $roles */
	private function canManage(array $roles, Package $p, string $uid): bool {
		return in_array(Role::Admin, $roles, true) || in_array(Role::Lead, $roles, true)
			|| (in_array(Role::TeamLead, $roles, true) && $p->getCreatedBy() === $uid);
	}

	/** O pacote é do usuário para editar: administração, coordenação ou o líder de equipe que o criou. */
	private function mine(Project $project, string $uid, int $id): Package {
		$p = $this->find($project, $id);
		if (!$this->canSee($project, $uid, $p)) {
			throw new ProjectException($this->l->t('Delivery package not found.'), ProjectException::NOT_FOUND);
		}
		if (!$this->canManage($this->roles($project, $uid), $p, $uid)) {
			throw new AccessDeniedException('Not allowed to change this package');
		}
		return $p;
	}

	/** @throws AccessDeniedException */
	private function assertCanDraft(Project $project, string $uid): void {
		$roles = $this->roles($project, $uid);
		if (!in_array(Role::Admin, $roles, true) && !in_array(Role::Lead, $roles, true) && !in_array(Role::TeamLead, $roles, true)) {
			throw new AccessDeniedException('Not allowed to build delivery packages');
		}
	}

	/**
	 * Pode pôr o contêiner no pacote? Coordenação e administração, qualquer um; o líder de equipe, só os
	 * da equipe que lidera.
	 *
	 * @param list<Role> $roles
	 * @param list<int> $leadTeams
	 */
	private function mayPackage(array $roles, array $leadTeams, Container $c): bool {
		if (in_array(Role::Admin, $roles, true) || in_array(Role::Lead, $roles, true)) {
			return true;
		}
		return in_array($c->getTeamId(), $leadTeams, true);
	}

	/**
	 * @param list<int> $ids
	 * @return list<Container>
	 * @throws ProjectException INVALID
	 * @throws AccessDeniedException
	 */
	private function pickContainers(Project $project, string $uid, array $ids): array {
		$roles = $this->roles($project, $uid);
		$leadTeams = $this->access->teamsOf($uid, $project->getId(), Role::TeamLead);
		$out = [];
		foreach ($ids as $id) {
			$c = $this->container($project, $id);
			if (!$this->mayPackage($roles, $leadTeams, $c)) {
				throw new AccessDeniedException('Not allowed to package this container');
			}
			if ($c->getState() !== ContainerState::Shared->value || $c->getSharedRev() < 1) {
				throw new ProjectException($this->l->t('The container %s is not shared, so it cannot be delivered.', [$c->getContainerId()]), ProjectException::INVALID);
			}
			$out[] = $c;
		}
		return $out;
	}

	private function addItem(Package $p, Container $c): void {
		$i = new PackageItem();
		$i->setPackageId($p->getId());
		$i->setContainerId($c->getId());
		$i->setTeamId($c->getTeamId());
		$i->setExt('');
		$this->items->insert($i);
	}

	// ---------------------------------------------------------------------------------------------
	// Apoio
	// ---------------------------------------------------------------------------------------------

	/** @return list<Role> */
	private function roles(Project $project, string $uid): array {
		return $this->access->getRoles($uid, $project->getId());
	}

	/** @throws ProjectException */
	private function assertWorkflow(Project $project): void {
		if ($project->getMode() === Project::MODE_LEGACY) {
			throw new ProjectException($this->l->t('The delivery workflow is not available in legacy projects. Migrate the project to the ISO structure first.'), ProjectException::INVALID);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project is closed.'), ProjectException::CONFLICT);
		}
	}

	/** @throws ProjectException CONFLICT */
	private function assertDraft(Package $p): void {
		if ($p->getStatus() !== Machine::DRAFT) {
			throw new ProjectException($this->l->t('This package was already submitted.'), ProjectException::CONFLICT);
		}
	}

	/** @throws ProjectException NOT_FOUND */
	private function find(Project $project, int $id): Package {
		try {
			$p = $this->packages->find($id);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Delivery package not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($p->getProjectId() !== $project->getId()) {
			throw new ProjectException($this->l->t('Delivery package not found.'), ProjectException::NOT_FOUND);
		}
		return $p;
	}

	/** @throws ProjectException NOT_FOUND */
	private function container(Project $project, int $id): Container {
		try {
			$c = $this->containers->find($id);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Container not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($c->getProjectId() !== $project->getId()) {
			throw new ProjectException($this->l->t('Container not found.'), ProjectException::NOT_FOUND);
		}
		return $c;
	}

	private function containerOrNull(int $id): ?Container {
		try {
			return $this->containers->find($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	private function teamOrNull(int $id): ?Team {
		try {
			return $this->teams->find($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	private function stateOf(Container $c): RevisionState {
		return new RevisionState(ContainerState::from($c->getState()), $c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev());
	}

	/** A revisão compartilhada em vigor (última aprovação). */
	private function lastApproved(Container $c): ?ContainerRevision {
		foreach ($this->revisions->findByContainer($c->getId()) as $r) {
			if ($r->getDecision() === 'approved' && $r->getState() === ContainerState::Shared->value) {
				return $r;
			}
		}
		return null;
	}

	/** A última publicação aceita. */
	private function lastPublished(Container $c): ?ContainerRevision {
		foreach ($this->revisions->findByContainer($c->getId()) as $r) {
			if ($r->getDecision() === 'accepted' && $r->getState() === ContainerState::Published->value) {
				return $r;
			}
		}
		return null;
	}

	/** Linha imutável do histórico do contêiner. */
	private function revision(Container $c, string $state, int $rev, int $version, ?int $fileid, ?string $sha, ?int $size, string $actor, string $decision, ?string $comment): void {
		$r = new ContainerRevision();
		$r->setContainerId($c->getId());
		$r->setState($state);
		$r->setRevNumber($rev);
		$r->setVersionNumber($version);
		$r->setFileid($fileid);
		$r->setSha256($sha);
		$r->setSize($size);
		$r->setActorUid($actor);
		$r->setDecidedAt($this->time->getTime());
		$r->setDecision($decision);
		$r->setComment($comment);
		$r->setChecklistResult(null);
		$this->revisions->insert($r);
	}

	/** Pasta de uma área na equipe: `Obra/<área>/<EQUIPE>`. @throws \RuntimeException se não existe */
	private function teamFolder(Folder $root, ProjectTemplate $template, string $area, Team $team): Folder {
		$path = $template->root . '/' . $template->areas[$area] . '/' . $team->getCode();
		$node = $root->nodeExists($path) ? $root->get($path) : null;
		if (!$node instanceof Folder) {
			throw new \RuntimeException('The team folder of the ' . $area . ' area is missing');
		}
		return $node;
	}

	/** Nome da pasta de arquivamento da revisão publicada (`P01`), no idioma dos documentos da obra. */
	private function archiveFolderName(Project $project, ProjectTemplate $template, int $rev): string {
		$l = $this->l10nFactory->get(Application::APP_ID, $this->documentLanguage($project, $template));
		return $this->formatter->code(new RevisionState(ContainerState::Published, $rev, $rev), $l);
	}

	private function documentLanguage(Project $project, ProjectTemplate $template): string {
		$settings = $project->getSettings();
		return is_array($settings) && is_string($settings['document_language'] ?? null) ? $settings['document_language'] : $template->language;
	}

	private function statusLabel(string $status, IL10N $l): string {
		return match ($status) {
			Machine::SUBMITTED => $l->t('Waiting for authorization'),
			Machine::AUTHORIZED => $l->t('Authorized, waiting for acceptance'),
			Machine::ACCEPTING => $l->t('Being published'),
			Machine::ACCEPTED => $l->t('Accepted and published'),
			Machine::REJECTED => $l->t('Rejected'),
			default => $l->t('Draft'),
		};
	}

	private function asyncBytes(): int {
		return $this->config->getValueInt(Application::APP_ID, 'review_async_bytes', ReviewService::ASYNC_BYTES_DEFAULT);
	}

	private function displayName(string $uid, ?IL10N $l = null): string {
		return $this->users->get($uid)?->getDisplayName() ?? ($l ?? $this->l)->t('Removed user');
	}

	private function date(int $ts): string {
		return gmdate('Y-m-d H:i', $ts) . ' UTC';
	}

	private function sizeText(int $bytes): string {
		return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MiB' : max(1, (int)round($bytes / 1024)) . ' KiB';
	}

	/** @throws ProjectException INVALID */
	private function text(string $s): string {
		$s = trim($s);
		if (mb_strlen($s) > self::MAX_COMMENT) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		return $s;
	}

	/** @throws ProjectException INVALID */
	private function line(string $s, int $max): string {
		$s = trim((string)preg_replace('/\s+/u', ' ', $s));
		if (mb_strlen($s) > $max) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		return $s;
	}

	private function optionalLine(?string $s, int $max): ?string {
		$v = $s === null ? '' : $this->line($s, $max);
		return $v === '' ? null : $v;
	}

	/**
	 * @param list<mixed> $ids
	 * @return list<int>
	 * @throws ProjectException INVALID
	 */
	private function cleanIds(array $ids): array {
		$out = [];
		foreach ($ids as $id) {
			if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
				throw new ProjectException($this->l->t('Invalid list of containers.'), ProjectException::INVALID);
			}
			$out[(int)$id] = (int)$id;
		}
		if (count($out) > self::MAX_ITEMS) {
			throw new ProjectException($this->l->t('A package can have at most %d containers.', [self::MAX_ITEMS]), ProjectException::INVALID);
		}
		return array_values($out);
	}
}
