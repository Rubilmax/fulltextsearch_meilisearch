<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Meilisearch\Exceptions;

class TaskFailedException extends ClientException {
	public function __construct(string $message, public readonly string $errorCode) {
		parent::__construct($message);
	}
}
