<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\BackgroundJob\ReviewJob;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\PackageItemMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\Review;
use OCA\BimCde\Db\ReviewMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Event\ContainerApproved;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\ContainerSubmitted;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Naming\NamingValidator;
use OCA\BimCde\Workflow\ContainerStateMachine as Machine;
use OCA\BimCde\Workflow\FileCopier;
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
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Decisão A (ISO 19650-2 §5.6): enviar para revisão, aprovar para compartilhamento, rejeitar (etapa 5.3).
 *
 * Princípios (docs/workflow.md):
 * - **A revisão vê o conteúdo congelado.** O envio copia o arquivo do WIP para `_STAGING/<pedido>/` (área
 *   que ninguém acessa por share) e grava o SHA-256; editar o WIP depois não muda o que está em revisão.
 * - **Nada se apaga sem cópia verificada.** A revisão compartilhada anterior é copiada para
 *   `03_ARQUIVADO/<equipe>/<ID>/<revisão>/` e conferida antes de ser substituída.
 * - **Concorrência decidida no banco.** `ReviewMapper::claim` troca o estado de forma atômica: de duas
 *   decisões simultâneas, uma vence e a outra recebe 409. Há no máximo um pedido aberto por contêiner
 *   (chave única), e o estado `approving` bloqueia ações concorrentes.
 * - **Idempotência.** `process()` pode rodar de novo depois de uma queda: confere o que já foi feito
 *   (staging, destino, SHA-256) antes de copiar.
 * - Os arquivos são manipulados pela conta de serviço; o usuário é autorizado aqui, pelo papel e pela
 *   equipe, e o conteúdo em staging só é entregue por `content()`.
 *
 * Arquivos acima de `review_async_bytes` (padrão 50 MB) são tratados por um job em segundo plano.
 */
class ReviewService {
	public const ASYNC_BYTES_DEFAULT = 52428800;
	public const MAX_COMMENT = 5000;
	public const MAX_CHANGES = 20;
	public const MAX_CHANGE_LENGTH = 500;

	public function __construct(
		private readonly ReviewMapper $reviews,
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly ProjectAccessService $access,
		private readonly FileContextService $context,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
		private readonly NamingService $naming,
		private readonly SuitabilityService $suitability,
		private readonly ClassificationService $classification,
		private readonly RevisionCalculator $calculator,
		private readonly StateFormatter $formatter,
		private readonly FileCopier $copier,
		private readonly AuditService $audit,
		private readonly EventBus $bus,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly IAppConfig $config,
		private readonly IJobList $jobs,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		private readonly ContainerTagger $tagger,
		private readonly PackageItemMapper $packageItems,
		private readonly ReviewChecklistService $checklist,
	) {
	}

	// ---------------------------------------------------------------------------------------------
	// Enviar para revisão
	// ---------------------------------------------------------------------------------------------

	/**
	 * Envia um arquivo do WIP da equipe para revisão: confere nome e metadados, cria o contêiner na
	 * primeira vez e congela o conteúdo em `_STAGING`.
	 *
	 * @param array<mixed> $in `suitability_code` (obrigatório), `title`, `classification_code`, `description`
	 * @throws AccessDeniedException se o usuário não é da equipe dona do arquivo
	 * @throws ProjectException INVALID (nome, metadados, local), NOT_FOUND, CONFLICT (já em revisão), FAILED
	 */
	public function submit(Project $project, string $uid, int $fileId, array $in): Review {
		$this->assertWorkflow($project);
		$ctx = $this->context->resolve($uid, $fileId);
		if ($ctx === null || !$ctx['inProject'] || ($ctx['project']['id'] ?? 0) !== $project->getId()) {
			throw new ProjectException($this->l->t('File not found.'), ProjectException::NOT_FOUND);
		}
		if ($ctx['isDir'] || $ctx['area'] !== 'wip' || $ctx['team'] === null) {
			throw new ProjectException($this->l->t('Only files in the work in progress folder of a team can be sent for review.'), ProjectException::INVALID);
		}
		try {
			$team = $this->teams->findByProjectAndCode($project->getId(), $ctx['team']['code']);
		} catch (DoesNotExistException) {
			throw new ProjectException($this->l->t('Only files in the work in progress folder of a team can be sent for review.'), ProjectException::INVALID);
		}
		if (!in_array($team->getId(), $this->access->teamsOf($uid, $project->getId()), true)) {
			throw new AccessDeniedException('Not a member of the owning team');
		}

		$source = $this->builder->projectRoot($project)->getFirstNodeById($fileId);
		if (!$source instanceof File) {
			throw new ProjectException($this->l->t('File not found.'), ProjectException::NOT_FOUND);
		}
		$name = $source->getName();
		$base = NamingValidator::withoutExtension($name);
		$ext = strlen($name) > strlen($base) ? substr($name, strlen($base) + 1) : '';

		$check = $this->naming->validate($project, $name, $this->l10nFactory->findLanguage(Application::APP_ID));
		if (!$check['valid']) {
			$messages = implode(' ', array_map(static fn (array $e) => $e['message'], $check['errors']));
			throw new ProjectException($this->l->t('The file name does not follow the naming convention of the project. %s', [$messages]), ProjectException::INVALID);
		}
		$meta = $this->metadata($project, $in);

		$container = $this->findOrCreateContainer($project, $team, $base, $fileId, $uid);
		if ($container->getTeamId() !== $team->getId()) {
			throw new ProjectException($this->l->t('A container with this ID already belongs to another team.'), ProjectException::CONFLICT);
		}
		if ($container->getState() === ContainerState::Archived->value) {
			throw new ProjectException($this->l->t('This container is archived and cannot be changed.'), ProjectException::CONFLICT);
		}

		$this->assertSameFileType($project, $container, $ext);

		$now = $this->time->getTime();
		$review = new Review();
		$review->setProjectId($project->getId());
		$review->setContainerId($container->getId());
		$review->setTeamId($team->getId());
		$review->setStatus(Machine::FREEZING);
		$review->setOpenSlot(1);
		$review->setExt($ext);
		$review->setSourceFileid($fileId);
		$review->setTargetRev($container->getSharedRev() + 1);
		$review->setSubmittedBy($uid);
		$review->setSubmittedAt($now);
		$review->setTouchedAt(ReviewMapper::now());
		// os metadados só passam para o contêiner quando a aprovação é gravada: um pedido rejeitado,
		// cancelado ou que falhou não altera o que as outras equipes veem do que já está compartilhado
		$review->setProposed($meta);
		try {
			$review = $this->reviews->insert($review);
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ProjectException($this->l->t('This container is already in review.'), ProjectException::CONFLICT, $e);
			}
			throw $e;
		}

		$container->setFileidWip($fileId);
		$container->setUpdatedAt($now);
		$container->setUpdatedBy($uid);
		$this->containers->update($container);

		if ($source->getSize() > $this->asyncBytes()) {
			$this->jobs->add(ReviewJob::class, ['review' => $review->getId()]);
			return $review;
		}
		$this->process($review->getId());
		return $this->reviews->find($review->getId());
	}

	// ---------------------------------------------------------------------------------------------
	// Decisões
	// ---------------------------------------------------------------------------------------------

	/**
	 * Aprova para compartilhamento (líder da equipe). A cópia para Compartilhado roda na hora ou, acima do
	 * limite de tamanho, no job em segundo plano (o pedido fica em `approving`).
	 *
	 * @param list<mixed> $checked chaves dos critérios do checklist que o líder confirmou (os obrigatórios precisam estar)
	 * @throws AccessDeniedException se não é líder da equipe do pedido
	 * @throws ProjectException FORBIDDEN (autoaprovação), CONFLICT (outro já decidiu), INVALID (verificação automática
	 *                          que bloqueia ou critério obrigatório sem confirmação), FAILED
	 */
	public function approve(Project $project, string $uid, int $reviewId, string $comment = '', array $checked = []): Review {
		$this->assertWorkflow($project);
		$review = $this->review($project, $reviewId);
		$this->assertLead($project, $uid, $review);
		$comment = $this->text($comment);
		$selfApproved = $review->getSubmittedBy() === $uid;
		if ($selfApproved && !$this->allowSelfApproval($project)) {
			throw new ProjectException($this->l->t('The author of the submission cannot approve it in this project.'), ProjectException::FORBIDDEN);
		}
		if ($this->packageItems->findOpenByContainer($review->getContainerId()) !== null) {
			// a revisão compartilhada que um pacote está decidindo não pode mudar por baixo dele
			throw new ProjectException($this->l->t('This container is in a delivery package that has not been decided yet. Wait for the decision or reject the package first.'), ProjectException::CONFLICT);
		}
		if (Machine::next($review->getStatus(), Machine::ACTION_APPROVE) === null) {
			throw new ProjectException($this->l->t('This request is no longer waiting for a decision.'), ProjectException::CONFLICT);
		}
		// checklist (5.7): antes de reservar o pedido, para uma recusa não deixá-lo em `approving`
		$blockers = $this->checklist->blockers($project, $review->getChecklistResult());
		if ($blockers !== []) {
			throw new ProjectException($this->l->t('The request cannot be approved yet: %s', [implode(' ', $blockers)]), ProjectException::INVALID);
		}
		$manual = $this->checklist->manual($project, $checked);
		if (!$this->reviews->claim($review->getId(), [Machine::PENDING], Machine::APPROVING)) {
			throw new ProjectException($this->l->t('This request is no longer waiting for a decision.'), ProjectException::CONFLICT);
		}
		$review = $this->reviews->find($reviewId);
		$review->setDecidedBy($uid);
		$review->setComment($comment === '' ? null : $comment);
		$review->setChecklistResult(array_merge($review->getChecklistResult() ?? [], ['manual' => $manual]));
		$review = $this->reviews->update($review);
		if ($selfApproved) {
			$this->audit->log($project->getId(), $uid, 'review.self_approved', 'review', (string)$reviewId, ['container' => $review->getContainerId()]);
		}
		if (($review->getSize() ?? 0) > $this->asyncBytes()) {
			$this->jobs->add(ReviewJob::class, ['review' => $reviewId]);
			return $review;
		}
		$this->process($reviewId);
		return $this->reviews->find($reviewId);
	}

	/**
	 * Rejeita: volta para o WIP, com o motivo e, se quiser, as alterações requeridas (o autor é avisado).
	 *
	 * @param list<string> $changes alterações requeridas
	 * @throws AccessDeniedException|ProjectException
	 */
	public function reject(Project $project, string $uid, int $reviewId, string $reason, array $changes = []): Review {
		$this->assertWorkflow($project);
		$review = $this->review($project, $reviewId);
		$this->assertLead($project, $uid, $review);
		$reason = $this->text($reason);
		if ($reason === '') {
			throw new ProjectException($this->l->t('The reason for the rejection is required.'), ProjectException::INVALID);
		}
		$changes = $this->changes($changes);
		return $this->close($project, $review, $uid, Machine::ACTION_REJECT, Machine::REJECTED, 'rejected', $reason, $changes);
	}

	/**
	 * Cancela o pedido: quem enviou ou o líder da equipe. O contêiner fica livre para um novo envio.
	 *
	 * @throws AccessDeniedException|ProjectException
	 */
	public function cancel(Project $project, string $uid, int $reviewId): Review {
		$this->assertWorkflow($project);
		$review = $this->review($project, $reviewId);
		if ($review->getSubmittedBy() !== $uid) {
			$this->assertLead($project, $uid, $review);
		} else {
			$this->assertTeamMember($project, $uid, $review);
		}
		return $this->close($project, $review, $uid, Machine::ACTION_CANCEL, Machine::CANCELLED, 'cancelled', '', []);
	}

	/**
	 * Devolve ao WIP um contêiner compartilhado: o trabalho recomeça, e a revisão compartilhada continua
	 * visível como histórico (nada é apagado).
	 *
	 * @throws AccessDeniedException|ProjectException
	 */
	public function withdraw(Project $project, string $uid, int $containerId): Container {
		$this->assertWorkflow($project);
		$container = $this->container($project, $containerId);
		if (!in_array($container->getTeamId(), $this->access->teamsOf($uid, $project->getId(), Role::TeamLead), true)) {
			throw new AccessDeniedException('Not a team lead of the owning team');
		}
		if ($container->getState() !== ContainerState::Shared->value || $this->reviews->findOpenByContainer($container->getId()) !== null) {
			throw new ProjectException($this->l->t('Only a shared container without a request in progress can be taken back to work in progress.'), ProjectException::CONFLICT);
		}
		if ($this->packageItems->findOpenByContainer($container->getId()) !== null) {
			throw new ProjectException($this->l->t('This container is in a delivery package that has not been decided yet. Wait for the decision or reject the package first.'), ProjectException::CONFLICT);
		}
		$next = $this->calculator->newWipVersion($this->stateOf($container));
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			// duas retiradas ao mesmo tempo: só a primeira muda o estado
			if (!$this->containers->claimState($container->getId(), ContainerState::Shared->value, $next->state->value)) {
				$this->db->rollBack();
				throw new ProjectException($this->l->t('Only a shared container without a request in progress can be taken back to work in progress.'), ProjectException::CONFLICT);
			}
			// a troca de estado acima tomou o bloqueio da linha: um envio de pacote que já gravou o lugar do
			// contêiner aparece aqui, e um que ainda vai gravar encontra o contêiner fora de Compartilhado
			if ($this->packageItems->findOpenByContainer($container->getId()) !== null) {
				$this->db->rollBack();
				throw new ProjectException($this->l->t('This container is in a delivery package that has not been decided yet. Wait for the decision or reject the package first.'), ProjectException::CONFLICT);
			}
			$container->setState($next->state->value);
			$container->setWipVersion($next->wipVersion);
			$container->setUpdatedAt($now);
			$container->setUpdatedBy($uid);
			$this->containers->update($container);
			$this->revision($container, 'wip', $next->sharedRev + 1, $next->wipVersion, null, null, null, $uid, 'withdrawn', null, null);
			$this->audit->log($project->getId(), $uid, 'container.withdrawn', 'container', (string)$container->getId(), ['container' => $container->getContainerId()]);
			$this->db->commit();
		} catch (ProjectException $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $container;
	}

	// ---------------------------------------------------------------------------------------------
	// Execução (síncrona ou pelo job)
	// ---------------------------------------------------------------------------------------------

	/**
	 * Executa a etapa pendente do pedido: congelar (`freezing`) ou copiar para Compartilhado
	 * (`approving`). Idempotente; chamado pelo serviço e pelo `ReviewJob`.
	 *
	 * @throws ProjectException FAILED se a etapa falhou (o estado foi revertido e o erro registrado)
	 */
	public function process(int $reviewId): void {
		try {
			$review = $this->reviews->find($reviewId);
		} catch (DoesNotExistException) {
			return;
		}
		if (!in_array($review->getStatus(), [Machine::FREEZING, Machine::APPROVING], true)
			|| !$this->reviews->lease($review->getId(), $review->getStatus(), $review->getTouchedAt())) {
			return; // nada a fazer, ou outra execução já ficou com o pedido
		}
		$review = $this->reviews->find($reviewId);
		match ($review->getStatus()) {
			Machine::FREEZING => $this->freeze($review),
			Machine::APPROVING => $this->performApprove($review),
			default => null,
		};
	}

	/**
	 * Retoma pedidos presos em `freezing`/`approving` (o job em fila some da fila antes de rodar: se o
	 * processo morre no meio, nada o reexecutaria). Só toca em pedidos parados há mais de
	 * `review_stuck_minutes` (padrão 30). Chamado pelo `ReviewRecoveryJob`.
	 *
	 * @return int pedidos reexecutados
	 */
	public function recoverStuck(): int {
		$minutes = max(5, $this->config->getValueInt(Application::APP_ID, 'review_stuck_minutes', 30));
		$before = ReviewMapper::now() - $minutes * 60 * 1_000_000;
		$n = 0;
		foreach ($this->reviews->findStuck([Machine::FREEZING, Machine::APPROVING], $before) as $r) {
			try {
				$this->process($r->getId());
			} catch (Throwable) {
				// a falha já foi registrada no pedido e na auditoria
			}
			$n++;
		}
		return $n;
	}

	/** Copia o arquivo do WIP para `_STAGING/<pedido>/` e grava o SHA-256. */
	private function freeze(Review $review): void {
		$project = $this->projects->find($review->getProjectId());
		$container = $this->containers->find($review->getContainerId());
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		$stagingDir = null;
		try {
			$this->assertWorkflow($project); // obra encerrada entre o envio e o job: o pedido falha e libera a vaga
			$source = $root->getFirstNodeById((int)$review->getSourceFileid());
			if (!$source instanceof File) {
				throw new \RuntimeException('The source file no longer exists');
			}
			$staging = $this->builder->ensureFolder($root, $template->staging);
			$dirName = (string)$review->getId();
			if ($staging->nodeExists($dirName)) {
				$staging->get($dirName)->delete(); // sobra de uma tentativa interrompida
			}
			$stagingDir = $staging->newFolder($dirName);
			$mtime = $source->getMTime();
			$size = $source->getSize();
			$etag = $source->getEtag();
			$copy = $this->copier->copy($source, $stagingDir, $container->getContainerId() . ($review->getExt() === '' ? '' : '.' . $review->getExt()));
			$after = $root->getFirstNodeById((int)$review->getSourceFileid());
			if (!$after instanceof File || $after->getMTime() !== $mtime || $after->getSize() !== $size || $after->getEtag() !== $etag) {
				throw new \RuntimeException('The file changed while it was being frozen');
			}

			$review->setSha256($copy['sha256']);
			$review->setSize($copy['size']);
			$review->setChecklistResult(['automatic' => $this->checklist->automatic($project, $copy['file'], (string)$review->getExt(), $copy['sha256'], $copy['size'])]);
			$this->db->beginTransaction();
			try {
				if (!$this->reviews->claim($review->getId(), [Machine::FREEZING], Machine::PENDING)) {
					throw new \RuntimeException('The request is no longer being frozen');
				}
				$this->reviews->update($review);
				$this->revision($container, ContainerState::Wip->value, $review->getTargetRev(), $container->getWipVersion(), $review->getSourceFileid(), $copy['sha256'], $copy['size'], $review->getSubmittedBy(), 'submitted', null, $review->getChecklistResult());
				$this->audit->log($project->getId(), $review->getSubmittedBy(), 'review.submitted', 'review', (string)$review->getId(), ['container' => $container->getContainerId(), 'sha256' => $copy['sha256'], 'size' => $copy['size']]);
				$this->db->commit();
			} catch (Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		} catch (Throwable $e) {
			$this->discard($stagingDir);
			$this->fail($project, $review, $e, Machine::FAILED, true);
		}
		$this->tagger->tag((int)$review->getSourceFileid(), ContainerState::Wip);
		$this->bus->publish(new ContainerSubmitted($project->getId(), $project->getCode(), $review->getSubmittedBy(), $container->getId(), $container->getContainerId(), $review->getTeamId(), $review->getTargetRev(), $review->getSubmittedBy()));
	}

	/**
	 * Copia o conteúdo congelado para `01_COMPARTILHADO/<equipe>/`, arquivando antes a revisão anterior, e
	 * registra a decisão. Se algo falha, o pedido volta a `pending` com o erro e nenhuma revisão é gravada.
	 */
	private function performApprove(Review $review): void {
		$project = $this->projects->find($review->getProjectId());
		$container = $this->containers->find($review->getContainerId());
		$team = $this->teams->find($review->getTeamId());
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		$approver = (string)$review->getDecidedBy();
		// A partir de `$destructive` o arquivo compartilhado antigo já foi apagado: uma falha depois disso
		// não pode devolver o pedido a `pending` (o líder poderia rejeitar e deixar a pasta sem a
		// revisão vigente). Ele fica em `approving`, com o erro, e o job de recuperação o retoma.
		$destructive = false;
		try {
			$destDir = $this->teamFolder($root, $template, 'shared', $team);
			$name = $container->getContainerId() . ($review->getExt() === '' ? '' : '.' . $review->getExt());
			$tmpName = '.' . $name . '.review' . $review->getId(); // não usar .part: o Nextcloud ignora esse sufixo
			$sha = (string)$review->getSha256();

			// Uma execução anterior pode ter caído depois de trocar o arquivo compartilhado. Daí em diante a
			// decisão já produziu efeito no disco: o que falta é gravar o registro, e uma condição que mudou
			// entretanto (o líder saiu da equipe, por exemplo) não pode devolver o pedido a `pending`, onde
			// uma rejeição deixaria em C um conteúdo que ninguém decidiu manter.
			$destructive = $this->swapStarted($destDir, $name, $tmpName, $sha, $container);
			if (!$destructive) {
				// quem roda no job pode agir muito depois da decisão: reconferir o que a decisão pressupõe
				$this->assertWorkflow($project);
				if (!in_array($review->getTeamId(), $this->access->teamsOf($approver, $project->getId(), Role::TeamLead), true)) {
					throw new \RuntimeException('The approver is no longer a team lead of the owning team');
				}
				if ($container->getState() === ContainerState::Archived->value) {
					throw new \RuntimeException('The container was archived');
				}
				if ($this->packageItems->findOpenByContainer($container->getId()) !== null) {
					throw new \RuntimeException('The container is in a delivery package that has not been decided yet');
				}
			}

			$stagingDir = $this->stagingDir($root, $template, $review);
			$staged = $stagingDir?->nodeExists($name) === true ? $stagingDir->get($name) : null;
			$existing = $destDir->nodeExists($name) ? $destDir->get($name) : null;

			if ($staged instanceof File) {
				if ($this->copier->hash($staged)['sha256'] !== $sha) {
					throw new \RuntimeException('The frozen content does not match its checksum');
				}
				$previous = $this->archivePrevious($project, $container, $root, $template, $team);
				if ($existing instanceof File && $this->copier->hash($existing)['sha256'] === $sha) {
					$placed = $existing; // o job caiu depois da troca e antes de gravar
				} else {
					// só o arquivo da revisão anterior (já arquivado e conferido) pode ser substituído
					if ($existing instanceof File && ($previous === null || $previous->getId() !== $existing->getId())) {
						throw new \RuntimeException('A different file with this name is already in the shared folder');
					}
					// 1) o conteúdo novo é copiado e conferido sob um nome provisório (nada muda ainda)
					$tmp = $destDir->nodeExists($tmpName) ? $destDir->get($tmpName) : null;
					if (!$tmp instanceof File || $this->copier->hash($tmp)['sha256'] !== $sha) {
						$tmp?->delete();
						$copy = $this->copier->copy($staged, $destDir, $tmpName);
						$tmp = $copy['file'];
						if ($copy['sha256'] !== $sha) {
							$tmp->delete();
							throw new \RuntimeException('The shared copy does not match its checksum');
						}
					}
					// 2) a troca: apagar o antigo e dar o nome definitivo (duas operações de metadados)
					$destructive = true;
					if ($existing instanceof File) {
						$existing->delete();
					}
					$placed = $tmp->move($destDir->getPath() . '/' . $name);
					if (!$placed instanceof File) {
						throw new \RuntimeException('The shared copy could not be put in place');
					}
				}
				if ($previous !== null && $previous->getName() !== $name) {
					try {
						$previous->delete();
					} catch (Throwable) {
						// a revisão anterior já está arquivada; sobrar um arquivo antigo não corrompe nada
					}
				}
			} elseif ($existing instanceof File && $this->copier->hash($existing)['sha256'] === $sha) {
				$placed = $existing; // o job caiu depois da troca e antes de gravar: só falta o registro
			} else {
				throw new \RuntimeException('The frozen content is missing');
			}
			$destructive = true; // a partir daqui só o registro falta; repetir é seguro

			$this->commitApproval($project, $container, $review, $placed, $approver);
			$this->tagger->tag($placed->getId(), ContainerState::Shared);
		} catch (Throwable $e) {
			$this->fail($project, $review, $e, $destructive ? Machine::APPROVING : Machine::PENDING, false);
		}
		$this->discard($this->stagingDir($root, $template, $review));
		$this->bus->publish(new ContainerApproved($project->getId(), $project->getCode(), $approver, $container->getId(), $container->getContainerId(), $review->getTeamId(), $this->containers->find($container->getId())->getSharedRev(), $review->getSubmittedBy()));
	}

	/**
	 * Já houve troca do arquivo compartilhado por uma execução anterior? Sim quando o arquivo com o nome
	 * definitivo já tem o conteúdo aprovado, ou quando só resta a cópia provisória conferida e havia uma
	 * revisão compartilhada antes (o antigo foi apagado).
	 */
	private function swapStarted(Folder $destDir, string $name, string $tmpName, string $sha, Container $container): bool {
		if ($destDir->nodeExists($name)) {
			$existing = $destDir->get($name);
			return $existing instanceof File && $this->copier->hash($existing)['sha256'] === $sha;
		}
		if ($container->getSharedRev() > 0 && $destDir->nodeExists($tmpName)) {
			$tmp = $destDir->get($tmpName);
			return $tmp instanceof File && $this->copier->hash($tmp)['sha256'] === $sha;
		}
		return false;
	}

	/** A decisão: revisão imutável + contêiner + pedido, numa transação. */
	private function commitApproval(Project $project, Container $container, Review $review, File $placed, string $approver): void {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$next = $this->calculator->share($this->stateOf($container));
			$sha = (string)$review->getSha256();
			$this->revision($container, ContainerState::Shared->value, $next->sharedRev, 0, $placed->getId(), $sha, $review->getSize(), $approver, 'approved', $review->getComment(), $review->getChecklistResult());
			$container->setState($next->state->value);
			$container->setSharedRev($next->sharedRev);
			$container->setWipVersion(0);
			$container->setFileidShared($placed->getId());
			$proposed = $review->getProposed() ?? [];
			if (isset($proposed['suitability']) && is_string($proposed['suitability'])) {
				$container->setSuitabilityCode($proposed['suitability']);
				$container->setClassificationCode(is_string($proposed['classification'] ?? null) ? $proposed['classification'] : null);
				$container->setTitle(is_string($proposed['title'] ?? null) ? $proposed['title'] : null);
				$container->setDescription(is_string($proposed['description'] ?? null) ? $proposed['description'] : null);
			}
			$container->setUpdatedAt($now);
			$container->setUpdatedBy($approver);
			$this->containers->update($container);
			// troca de estado condicional: se outra execução já gravou a decisão, esta não a repete
			if (!$this->reviews->claim($review->getId(), [Machine::APPROVING], Machine::APPROVED, true)) {
				throw new \RuntimeException('The approval was already recorded');
			}
			$review->setStatus(Machine::APPROVED);
			$review->setOpenSlot(null);
			$review->setDecidedAt($now);
			$review->setError(null);
			$this->reviews->update($review);
			$this->audit->log($project->getId(), $approver, 'review.approved', 'review', (string)$review->getId(), ['container' => $container->getContainerId(), 'revision' => $next->sharedRev, 'sha256' => $sha]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Copia a revisão compartilhada atual para `03_ARQUIVADO/<equipe>/<ID>/<revisão>/`, conferindo o
	 * SHA-256 contra o registrado na aprovação. Devolve o arquivo anterior (ou null se não há).
	 *
	 * @throws \RuntimeException se o arquivo anterior não confere com o registro (integridade)
	 */
	private function archivePrevious(Project $project, Container $container, Folder $root, ProjectTemplate $template, Team $team): ?File {
		if ($container->getFileidShared() === null) {
			return null;
		}
		$previous = $root->getFirstNodeById($container->getFileidShared());
		if (!$previous instanceof File) {
			$this->audit->log($project->getId(), null, 'review.previous_missing', 'container', (string)$container->getId(), ['fileid' => $container->getFileidShared()]);
			return null;
		}
		$last = $this->lastApproved($container);
		$actual = $this->copier->hash($previous)['sha256'];
		if ($last !== null && $last->getSha256() !== $actual) {
			$this->audit->log($project->getId(), null, 'review.integrity_mismatch', 'container', (string)$container->getId(), ['revision' => $last->getRevNumber(), 'expected' => $last->getSha256(), 'found' => $actual]);
			throw new \RuntimeException('The current shared revision does not match its recorded checksum');
		}
		$rev = $last?->getRevNumber() ?? $container->getSharedRev();
		$dir = $this->builder->ensureFolder($this->builder->ensureFolder($this->teamFolder($root, $template, 'archived', $team), $container->getContainerId()), $this->revisionFolder($project, $template, $rev));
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
		$this->audit->log($project->getId(), null, 'review.revision_archived', 'container', (string)$container->getId(), ['revision' => $rev, 'sha256' => $actual]);
		return $previous;
	}

	/** Rejeição ou cancelamento: decisão final que libera o contêiner e descarta o conteúdo congelado. */
	private function close(Project $project, Review $review, string $uid, string $action, string $to, string $decision, string $comment, array $changes): Review {
		if (Machine::next($review->getStatus(), $action) !== $to) {
			throw new ProjectException($this->l->t('This request is no longer waiting for a decision.'), ProjectException::CONFLICT);
		}
		$now = $this->time->getTime();
		// a troca de estado, o histórico e a auditoria valem juntos ou não valem
		$this->db->beginTransaction();
		try {
			if (!$this->reviews->claim($review->getId(), [Machine::PENDING], $to, true)) {
				$this->db->rollBack();
				throw new ProjectException($this->l->t('This request is no longer waiting for a decision.'), ProjectException::CONFLICT);
			}
			$review = $this->reviews->find($review->getId());
			$review->setDecidedBy($uid);
			$review->setDecidedAt($now);
			$review->setComment($comment === '' ? null : $comment);
			$review->setChecklistResult($changes === [] ? $review->getChecklistResult() : (($review->getChecklistResult() ?? []) + ['changes' => $changes]));
			$review = $this->reviews->update($review);
			$container = $this->containers->find($review->getContainerId());
			$this->revision($container, ContainerState::Wip->value, $review->getTargetRev(), $container->getWipVersion(), $review->getSourceFileid(), $review->getSha256(), $review->getSize(), $uid, $decision, $comment === '' ? null : $comment, $changes === [] ? null : ['changes' => $changes]);
			$this->audit->log($project->getId(), $uid, 'review.' . $decision, 'review', (string)$review->getId(), ['container' => $container->getContainerId()]);
			$this->db->commit();
		} catch (ProjectException $e) {
			throw $e;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		try {
			$this->discard($this->stagingDir($this->builder->projectRoot($project), $this->projectService->templateOf($project), $review));
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not remove the staging folder of review ' . $review->getId(), ['app' => Application::APP_ID, 'exception' => $e]);
		}
		if ($decision === 'rejected') {
			$this->bus->publish(new ContainerRejected($project->getId(), $project->getCode(), $uid, $container->getId(), $container->getContainerId(), $review->getTeamId(), $review->getTargetRev(), $review->getSubmittedBy(), $comment));
		}
		return $review;
	}

	// ---------------------------------------------------------------------------------------------
	// Consulta
	// ---------------------------------------------------------------------------------------------

	/**
	 * Pedidos visíveis ao usuário: os das equipes de que ele participa; o administrador da obra vê os
	 * metadados de todos (o conteúdo, só a equipe).
	 *
	 * @param list<string>|null $statuses
	 * @return list<Review>
	 */
	public function list(Project $project, string $uid, ?array $statuses = null): array {
		$roles = array_map(static fn (Role $r) => $r->value, $this->access->getRoles($uid, $project->getId()));
		$teams = in_array(Role::Admin->value, $roles, true) ? null : $this->access->teamsOf($uid, $project->getId());
		return $this->reviews->findByProject($project->getId(), $statuses, $teams);
	}

	/** Um pedido, se o usuário pode vê-lo. @throws ProjectException NOT_FOUND */
	public function get(Project $project, string $uid, int $reviewId): Review {
		$review = $this->review($project, $reviewId);
		$roles = array_map(static fn (Role $r) => $r->value, $this->access->getRoles($uid, $project->getId()));
		if (!in_array(Role::Admin->value, $roles, true) && !in_array($review->getTeamId(), $this->access->teamsOf($uid, $project->getId()), true)) {
			throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND);
		}
		return $review;
	}

	/**
	 * O arquivo congelado, só para quem é da equipe dona. Quem decide vê o conteúdo por aqui, nunca por share.
	 *
	 * @throws ProjectException NOT_FOUND
	 */
	public function content(Project $project, string $uid, int $reviewId): File {
		$review = $this->review($project, $reviewId);
		if (!in_array($review->getTeamId(), $this->access->teamsOf($uid, $project->getId()), true) || !Machine::hasStagedContent($review->getStatus())) {
			throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND);
		}
		$container = $this->containers->find($review->getContainerId());
		$root = $this->builder->projectRoot($project);
		$dir = $this->stagingDir($root, $this->projectService->templateOf($project), $review);
		$name = $container->getContainerId() . ($review->getExt() === '' ? '' : '.' . $review->getExt());
		$file = $dir?->nodeExists($name) === true ? $dir->get($name) : null;
		if (!$file instanceof File) {
			throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND);
		}
		return $file;
	}

	/**
	 * Contêineres da obra com o código de revisão no idioma de quem lê.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function containersOf(Project $project, string $uid): array {
		$out = [];
		foreach ($this->containers->findByProject($project->getId()) as $c) {
			if ($this->canSeeContainer($project, $uid, $c)) {
				$out[] = $this->presentContainer($c);
			}
		}
		return $out;
	}

	/**
	 * O usuário pode ver este contêiner? Administração, coordenação e parte requerente veem todos; os
	 * demais veem os da própria equipe e os que já foram compartilhados (o WIP é da equipe); o leitor, só os publicados.
	 */
	public function canSeeContainer(Project $project, string $uid, Container $c): bool {
		$roles = array_map(static fn (Role $r) => $r->value, $this->access->getRoles($uid, $project->getId()));
		if (array_intersect($roles, [Role::Admin->value, Role::Lead->value, Role::Appointing->value]) !== []) {
			return true;
		}
		if (array_diff($roles, [Role::Reader->value]) === []) {
			return $c->getPublishedRev() > 0; // o leitor só lê o Publicado
		}
		if (in_array($c->getTeamId(), $this->access->teamsOf($uid, $project->getId()), true)) {
			return true;
		}
		return $c->getSharedRev() > 0 || $c->getPublishedRev() > 0;
	}

	/**
	 * A cópia arquivada de uma revisão compartilhada (`03_ARQUIVADO/<equipe>/<ID>/<revisão>/`), se existe.
	 */
	public function archivedFile(Project $project, Container $container, int $rev): ?File {
		try {
			$template = $this->projectService->templateOf($project);
			$root = $this->builder->projectRoot($project);
			$team = $this->teams->find($container->getTeamId());
			$path = $template->root . '/' . $template->areas['archived'] . '/' . $team->getCode() . '/' . $container->getContainerId() . '/' . $this->revisionFolder($project, $template, $rev);
			if (!$root->nodeExists($path)) {
				return null;
			}
			$dir = $root->get($path);
			if (!$dir instanceof Folder) {
				return null;
			}
			foreach ($dir->getDirectoryListing() as $n) {
				if ($n instanceof File) {
					return $n;
				}
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not look up the archived copy', ['app' => Application::APP_ID, 'exception' => $e]);
		}
		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function presentContainer(Container $c): array {
		$state = $this->stateOf($c);
		// os ids de arquivo internos não saem: quem pode abrir um arquivo recebe o id já conferido (ContainerHistoryService)
		$base = $c->jsonSerialize();
		unset($base['fileidWip'], $base['fileidShared'], $base['fileidPublished']);
		return $base + [
			'code' => $this->formatter->code($state, $this->l),
			'label' => $this->formatter->label($state, $this->l),
		];
	}

	/**
	 * Um pedido para a interface: o ID, a equipe, o código de revisão de destino e o que o usuário pode fazer.
	 *
	 * @return array<string, mixed>
	 */
	public function present(Project $project, Review $r, string $uid): array {
		$container = $this->containers->find($r->getContainerId());
		$team = $this->teams->find($r->getTeamId());
		$leads = in_array($r->getTeamId(), $this->access->teamsOf($uid, $project->getId(), Role::TeamLead), true);
		$mine = in_array($r->getTeamId(), $this->access->teamsOf($uid, $project->getId()), true);
		$pending = $r->getStatus() === Machine::PENDING;
		$self = $r->getSubmittedBy() === $uid;
		return $r->jsonSerialize() + [
			'containerCode' => $container->getContainerId(),
			'title' => $this->proposed($r, 'title') ?? $container->getTitle(),
			'suitabilityCode' => $this->proposed($r, 'suitability') ?? $container->getSuitabilityCode(),
			'classificationCode' => $this->proposed($r, 'classification') ?? $container->getClassificationCode(),
			'teamCode' => $team->getCode(),
			'teamName' => $team->getName(),
			'targetCode' => $this->formatter->code(new RevisionState(ContainerState::Shared, $r->getTargetRev()), $this->l),
			'processing' => in_array($r->getStatus(), [Machine::FREEZING, Machine::APPROVING], true),
			'canApprove' => $pending && $leads && (!$self || $this->allowSelfApproval($project)),
			'canReject' => $pending && $leads,
			'canCancel' => $pending && ($leads || ($self && $mine)),
			'canView' => $mine && Machine::hasStagedContent($r->getStatus()),
			// o que impede a aprovação agora (esquema IFC fora do aceito pela obra), no idioma de quem lê
			'blockers' => $pending && $leads ? $this->checklist->blockers($project, $r->getChecklistResult()) : [],
		];
	}

	/** Metadado proposto no envio (ainda não aplicado ao contêiner). */
	private function proposed(Review $r, string $key): ?string {
		$v = ($r->getProposed() ?? [])[$key] ?? null;
		return is_string($v) ? $v : null;
	}

	/** @return bool a obra permite que quem enviou também aprove? (padrão: não) */
	public function allowSelfApproval(Project $project): bool {
		$s = $project->getSettings();
		return is_array($s) && is_array($s['workflow'] ?? null) && ($s['workflow']['allow_self_approval'] ?? false) === true;
	}

	/** Liga ou desliga a autoaprovação (administrador da obra); fica na auditoria. */
	public function setSelfApproval(Project $project, bool $allow, string $actor): void {
		$settings = $project->getSettings() ?? [];
		$workflow = is_array($settings['workflow'] ?? null) ? $settings['workflow'] : [];
		$workflow['allow_self_approval'] = $allow;
		$settings['workflow'] = $workflow;
		$project->setSettings($settings);
		$this->projects->update($project);
		$this->audit->log($project->getId(), $actor, 'workflow.settings_changed', 'project', (string)$project->getId(), ['allow_self_approval' => $allow]);
	}

	// ---------------------------------------------------------------------------------------------
	// Auxiliares
	// ---------------------------------------------------------------------------------------------

	private function asyncBytes(): int {
		return $this->config->getValueInt(Application::APP_ID, 'review_async_bytes', self::ASYNC_BYTES_DEFAULT);
	}

	/**
	 * Um contêiner mantém o tipo de arquivo entre as revisões (o nome sem extensão é o ID: `X.ifc` e
	 * `X.rvt` seriam o mesmo contêiner, e a revisão nova apagaria o formato antigo do Compartilhado).
	 *
	 * @throws ProjectException INVALID
	 */
	private function assertSameFileType(Project $project, Container $container, string $ext): void {
		if ($container->getFileidShared() === null) {
			return;
		}
		$previous = $this->builder->projectRoot($project)->getFirstNodeById($container->getFileidShared());
		if ($previous instanceof File && strtolower(pathinfo($previous->getName(), PATHINFO_EXTENSION)) !== strtolower($ext)) {
			throw new ProjectException($this->l->t('The file type must be the same as in the previous revision of this container.'), ProjectException::INVALID);
		}
	}

	/** @throws ProjectException */
	private function assertWorkflow(Project $project): void {
		if ($project->getMode() === Project::MODE_LEGACY) {
			throw new ProjectException($this->l->t('The review workflow is not available in legacy projects. Migrate the project to the ISO structure first.'), ProjectException::INVALID);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project is closed.'), ProjectException::CONFLICT);
		}
	}

	/** @throws AccessDeniedException */
	private function assertLead(Project $project, string $uid, Review $review): void {
		if (!in_array($review->getTeamId(), $this->access->teamsOf($uid, $project->getId(), Role::TeamLead), true)) {
			throw new AccessDeniedException('Not a team lead of the owning team');
		}
	}

	/** @throws AccessDeniedException */
	private function assertTeamMember(Project $project, string $uid, Review $review): void {
		if (!in_array($review->getTeamId(), $this->access->teamsOf($uid, $project->getId()), true)) {
			throw new AccessDeniedException('Not a member of the owning team');
		}
	}

	/**
	 * Um pedido da obra; quem não pertence à equipe nem é administrador recebe a mesma resposta de um
	 * pedido que não existe.
	 *
	 * @throws ProjectException NOT_FOUND
	 */
	private function review(Project $project, int $id): Review {
		try {
			$r = $this->reviews->find($id);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($r->getProjectId() !== $project->getId()) {
			throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND);
		}
		return $r;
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

	private function stateOf(Container $c): RevisionState {
		return new RevisionState(ContainerState::from($c->getState()), $c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev());
	}

	/**
	 * @param array<mixed> $in
	 * @return array{suitability: string, classification: ?string, title: ?string, description: ?string}
	 * @throws ProjectException INVALID
	 */
	private function metadata(Project $project, array $in): array {
		$code = is_string($in['suitability_code'] ?? null) ? $in['suitability_code'] : '';
		if ($code === '' || !$this->suitability->isValid($project->getId(), $code, ContainerState::Shared)) {
			throw new ProjectException($this->l->t('Choose a suitability code that applies to the shared state.'), ProjectException::INVALID);
		}
		$title = $this->optional($in['title'] ?? null, 255);
		$description = $this->optional($in['description'] ?? null, self::MAX_COMMENT);
		$classification = $this->optional($in['classification_code'] ?? null, ClassificationService::MAX_CODE);
		if ($classification !== null && $this->classification->count($project->getId()) > 0 && !$this->classification->has($project->getId(), $classification)) {
			throw new ProjectException($this->l->t('The classification code is not in the classification table of the project.'), ProjectException::INVALID);
		}
		return ['suitability' => $code, 'classification' => $classification, 'title' => $title, 'description' => $description];
	}

	/** @throws ProjectException INVALID se passa do limite */
	private function optional(mixed $v, int $max): ?string {
		if ($v === null || $v === '') {
			return null;
		}
		if (!is_string($v) || mb_strlen(trim($v)) > $max) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		$v = trim($v);
		return $v === '' ? null : $v;
	}

	/** @throws ProjectException INVALID */
	private function text(string $s): string {
		$s = trim($s);
		if (mb_strlen($s) > self::MAX_COMMENT) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		return $s;
	}

	/**
	 * @param array<mixed> $changes
	 * @return list<string>
	 * @throws ProjectException INVALID
	 */
	private function changes(array $changes): array {
		$out = [];
		foreach ($changes as $c) {
			if (!is_string($c) || trim($c) === '') {
				continue;
			}
			if (mb_strlen(trim($c)) > self::MAX_CHANGE_LENGTH || count($out) >= self::MAX_CHANGES) {
				throw new ProjectException($this->l->t('Too many or too long requested changes.'), ProjectException::INVALID);
			}
			$out[] = trim($c);
		}
		return $out;
	}

	private function findOrCreateContainer(Project $project, Team $team, string $containerId, int $fileId, string $uid): Container {
		try {
			return $this->containers->findByContainerId($project->getId(), $containerId);
		} catch (DoesNotExistException) {
		}
		$now = $this->time->getTime();
		$c = new Container();
		$c->setProjectId($project->getId());
		$c->setTeamId($team->getId());
		$c->setContainerId($containerId);
		$c->setFileidWip($fileId);
		$c->setCreatedAt($now);
		$c->setCreatedBy($uid);
		$c->setUpdatedAt($now);
		$c->setUpdatedBy($uid);
		try {
			return $this->containers->insert($c);
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return $this->containers->findByContainerId($project->getId(), $containerId); // outro envio criou antes
			}
			throw $e;
		}
	}

	/** Última aprovação (a revisão compartilhada em vigor), com o hash gravado. */
	private function lastApproved(Container $c): ?ContainerRevision {
		foreach ($this->revisions->findByContainer($c->getId()) as $r) {
			if ($r->getDecision() === 'approved' && $r->getState() === ContainerState::Shared->value) {
				return $r;
			}
		}
		return null;
	}

	/** Linha imutável do histórico. */
	private function revision(Container $c, string $state, int $rev, int $version, ?int $fileid, ?string $sha, ?int $size, string $actor, string $decision, ?string $comment, ?array $checklist): void {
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
		$r->setChecklistResult($checklist);
		$this->revisions->insert($r);
	}

	/** Pasta de uma área na equipe: `Obra/<área>/<EQUIPE>`. @throws \RuntimeException se não existe */
	private function teamFolder(Folder $root, ProjectTemplate $template, string $area, Team $team): Folder {
		$node = $root->nodeExists($template->root . '/' . $template->areas[$area] . '/' . $team->getCode()) ? $root->get($template->root . '/' . $template->areas[$area] . '/' . $team->getCode()) : null;
		if (!$node instanceof Folder) {
			throw new \RuntimeException('The team folder of the ' . $area . ' area is missing');
		}
		return $node;
	}

	private function stagingDir(Folder $root, ProjectTemplate $template, Review $review): ?Folder {
		$path = $template->staging . '/' . $review->getId();
		$node = $root->nodeExists($path) ? $root->get($path) : null;
		return $node instanceof Folder ? $node : null;
	}

	/** Nome da pasta de arquivamento da revisão: a letra e o número no idioma dos documentos da obra. */
	private function revisionFolder(Project $project, ProjectTemplate $template, int $rev): string {
		$settings = $project->getSettings();
		$lang = is_array($settings) && is_string($settings['document_language'] ?? null) ? $settings['document_language'] : $template->language;
		return $this->formatter->code(new RevisionState(ContainerState::Shared, $rev), $this->l10nFactory->get(Application::APP_ID, $lang));
	}

	private function discard(?Folder $dir): void {
		try {
			$dir?->delete();
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: could not remove a staging folder', ['app' => Application::APP_ID, 'exception' => $e]);
		}
	}

	/**
	 * Registra a falha, devolve o pedido ao estado seguro e relança uma exceção traduzida.
	 *
	 * @param string $to estado a que o pedido volta (`failed` encerra; `pending` permite tentar de novo)
	 */
	private function fail(Project $project, Review $review, Throwable $e, string $to, bool $release): never {
		$this->logger->error('bimcde: review ' . $review->getId() . ' failed', ['app' => Application::APP_ID, 'exception' => $e]);
		// só mensagens do próprio fluxo vão para o pedido (a tela mostra o erro); o resto fica no log do servidor
		$safe = $e instanceof ProjectException || get_class($e) === \RuntimeException::class
			? mb_substr($e->getMessage(), 0, 300)
			: 'Unexpected error; see the server log';
		try {
			$from = $to === Machine::FAILED ? [Machine::FREEZING] : [Machine::APPROVING];
			// condicional: se outra execução já decidiu o pedido, a falha desta não o desfaz
			if ($this->reviews->markFailed($review->getId(), $from, $to, $safe, $release, $this->time->getTime())) {
				$this->audit->log($project->getId(), $review->getDecidedBy() ?? $review->getSubmittedBy(), 'review.failed', 'review', (string)$review->getId(), ['to' => $to, 'error' => $safe]);
			}
		} catch (Throwable $inner) {
			$this->logger->error('bimcde: could not record the failure of review ' . $review->getId(), ['app' => Application::APP_ID, 'exception' => $inner]);
		}
		throw new ProjectException(match ($to) {
			Machine::FAILED => $this->l->t('The file could not be frozen for review. Nothing was changed; try again.'),
			Machine::APPROVING => $this->l->t('The approval could not be completed yet. The system will try again; see the audit if it persists.'),
			default => $this->l->t('The approval could not be completed. Nothing was changed; try again or see the audit.'),
		}, ProjectException::FAILED, $e);
	}
}
