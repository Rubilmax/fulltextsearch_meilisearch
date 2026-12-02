<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Meilisearch\Tests\Unit\Service;

use OCA\FullTextSearch_Meilisearch\AuditLog\AuditLogger;
use OCA\FullTextSearch_Meilisearch\AuditLog\Operation;
use OCA\FullTextSearch_Meilisearch\Service\ConfigService;
use OCP\AppFramework\Services\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class ConfigServiceTest extends TestCase {
	private AuditLogger&MockObject $auditLogger;
	private ConfigService $service;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->auditLogger = $this->createMock(AuditLogger::class);
		$this->service = new ConfigService(
			$this->createMock(IAppConfig::class),
			$this->auditLogger,
		);
	}

	public function testSetConfigLogsSavedKeys(): void {
		$this->auditLogger->expects($this->once())
			->method('log')
			->with(Operation::SettingsUpdated, 'Meilisearch platform settings were changed: %s', ['keys' => 'meilisearch_host, meilisearch_index, meilisearch_api_key']);

		$this->service->setConfig([
			'meilisearch_host' => 'https://localhost:7700',
			'unknown' => 'x',
			'meilisearch_index' => 'catalog',
			'meilisearch_api_key' => 'test-only fixture',
		]);
	}

	public function testSetConfigWithoutKnownKeysLogsNothing(): void {
		$this->auditLogger->expects($this->never())->method('log');

		$this->service->setConfig(['unknown' => 'x', 'meilisearch_host' => []]);
	}
}
