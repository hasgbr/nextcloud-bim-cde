/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Formatos aceitos pelo servidor, repetidos aqui só para avisar o usuário antes de enviar
 * (o servidor valida de novo).
 */

/** Código da obra (ProjectService). */
export const PROJECT_CODE = /^[A-Z0-9-]{2,16}$/

/** Código da equipe (ProjectTemplate::TEAM_CODE_PATTERN). */
export const TEAM_CODE = /^[A-Z0-9][A-Z0-9_-]{0,15}$/
