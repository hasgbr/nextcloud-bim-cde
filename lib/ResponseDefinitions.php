<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde;

/**
 * Formatos das respostas da API interna (OCS), lidos pelo openapi-extractor.
 *
 * A API serve só à interface do próprio app (D5): não é um contrato público.
 *
 * @psalm-type BimCdeError = array{
 *     message: string,
 * }
 *
 * @psalm-type BimCdeFileContext = array{
 *     inProject: bool,
 *     project: ?array{id: int, code: string, name: string, mode: string},
 *     area: ?string,
 *     team: ?array{code: string, name: string},
 *     roles: list<string>,
 *     permissions: int,
 *     canWrite: bool,
 *     isDir: bool,
 *     name: string,
 * }
 *
 * @psalm-type BimCdeModelFile = array{
 *     fileId: int,
 *     name: string,
 *     path: string,
 *     area: ?string,
 *     team: ?array{code: string, name: string},
 *     size: int,
 *     mtime: int,
 * }
 *
 * @psalm-type BimCdeTeam = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     organization: ?string,
 * }
 *
 * @psalm-type BimCdeProject = array{
 *     id: int,
 *     code: string,
 *     name: string,
 *     description: ?string,
 *     status: string,
 *     mode: string,
 *     createdAt: int,
 *     createdBy: string,
 *     mask: bool,
 *     roles: list<string>,
 *     teams: list<BimCdeTeam>,
 * }
 *
 * @psalm-type BimCdeMember = array{
 *     id: int,
 *     principalType: string,
 *     principalId: string,
 *     displayName: string,
 *     role: string,
 *     teamId: ?int,
 *     addedAt: int,
 *     addedBy: string,
 *     endedAt: ?int,
 *     endedBy: ?string,
 *     endReason: ?string,
 * }
 *
 * @psalm-type BimCdeAccessShare = array{
 *     kind: string,
 *     team: ?string,
 *     group: string,
 *     source: string,
 *     permissions: int,
 *     member: bool,
 * }
 *
 * @psalm-type BimCdeAccess = array{
 *     path: string,
 *     exists: bool,
 *     isDir: bool,
 *     memberships: list<string>,
 *     groups: list<string>,
 *     shares: list<BimCdeAccessShare>,
 *     effective: ?int,
 *     userPath: ?string,
 *     layer2: int,
 *     layer2Active: bool,
 *     structural: bool,
 * }
 *
 * @psalm-type BimCdeAuditEntry = array{
 *     id: int,
 *     actor: ?string,
 *     action: string,
 *     objectType: ?string,
 *     objectId: ?string,
 *     data: array<string, mixed>,
 *     createdAt: int,
 * }
 *
 * @psalm-type BimCdeTrashItem = array{
 *     trashName: string,
 *     fileId: int,
 *     name: string,
 *     path: string,
 *     team: ?string,
 *     isDir: bool,
 *     size: int,
 *     mime: string,
 *     deletedAt: int,
 *     deletedBy: ?array{uid: string, name: string},
 * }
 *
 * @psalm-type BimCdeTrashPage = array{
 *     available: bool,
 *     total: int,
 *     items: list<BimCdeTrashItem>,
 * }
 *
 * @psalm-type BimCdeAuditPage = array{
 *     total: int,
 *     entries: list<BimCdeAuditEntry>,
 * }
 *
 * @psalm-type BimCdeMatrixColumn = array{
 *     key: string,
 *     path: string,
 * }
 *
 * @psalm-type BimCdeMatrixRow = array{
 *     role: string,
 *     cells: list<?int>,
 *     levels: list<?string>,
 *     options: list<list<string>>,
 * }
 *
 * @psalm-type BimCdeRule = array{
 *     subject: string,
 *     path: string,
 *     permissions: string,
 * }
 *
 * @psalm-type BimCdePermissions = array{
 *     mode: string,
 *     mask: bool,
 *     columns: list<BimCdeMatrixColumn>,
 *     rows: list<BimCdeMatrixRow>,
 *     rules: list<BimCdeRule>,
 *     structural: list<string>,
 *     sensitive: list<string>,
 * }
 */
class ResponseDefinitions {
}
