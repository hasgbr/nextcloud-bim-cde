<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Exception;

use OCP\HintException;

/**
 * Login recusado: a conta é protegida (a conta de serviço das obras não tem login interativo).
 * Estende `HintException` (API pública) para a mensagem traduzida chegar ao navegador. O
 * código HTTP varia por canal (WebDAV sempre 503; ver `docs/research/nc35-security-1.9.md` §1.3).
 */
class ProtectedAccountLoginException extends HintException {
}
