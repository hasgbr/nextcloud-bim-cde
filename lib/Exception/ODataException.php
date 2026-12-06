<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Exception;

use InvalidArgumentException;

/** Consulta OData malformada ou fora do subconjunto aceito (vira HTTP 400). A mensagem é técnica, em inglês. */
class ODataException extends InvalidArgumentException {
}
