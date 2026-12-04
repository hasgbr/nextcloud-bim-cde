<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Testes unitários rodam SEM o servidor Nextcloud: só o autoload do composer
// (inclui as interfaces públicas OCP do pacote nextcloud/ocp, para mocks).
require_once __DIR__ . '/../vendor/autoload.php';
