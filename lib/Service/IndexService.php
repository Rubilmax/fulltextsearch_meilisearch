<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Meilisearch\Service;

use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use OCA\FullTextSearch_Meilisearch\Exceptions\AccessIsEmptyException;
use OCA\FullTextSearch_Meilisearch\Exceptions\ClientException;
use OCA\FullTextSearch_Meilisearch\Exceptions\ConfigurationException;
use OCA\FullTextSearch_Meilisearch\Exceptions\TaskFailedException;
use OCA\FullTextSearch_Meilisearch\Tools\Traits\TArrayTools;
use OCP\FullTextSearch\Model\IIndex;
use OCP\FullTextSearch\Model\IIndexDocument;
use Psr\Log\LoggerInterface;

class IndexService {
	private const TASK_TIMEOUT_MS = 300000;
	private const TASK_POLL_INTERVAL_MS = 100;

	use TArrayTools;

	public function __construct(
		private IndexMappingService $indexMappingService,
		private LoggerInterface $logger
	) {
	}


	/**
	 * @param Client $client
	 *
	 * @return bool
	 * @throws ConfigurationException
	 */
	public function testIndex(Client $client): bool {
		return IndexMappingService::indexExists($client, $this->indexMappingService->getIndexName());
	}


	/**
	 * @param Client $client
	 *
	 * @throws ConfigurationException
	 */
	public function initializeIndex(Client $client): void {
		$indexName = $this->indexMappingService->getIndexName();
		$creationTask = [];

		try {
			$client->getIndex($indexName);
		} catch (ApiException $e) {
			if ((int)$e->getCode() !== 404) {
				throw $e;
			}

			$creationTask = $client->createIndex($indexName, ['primaryKey' => 'id']);
		}
		$this->waitForTaskCompletion($client, $creationTask);

		$this->indexMappingService->configureIndexSettings($client);
	}


	/**
	 * @param Client $client
	 * @param string $providerId
	 *
	 * @throws ConfigurationException
	 */
	public function resetIndex(Client $client, string $providerId): void {
		try {
			if (!$this->testIndex($client)) {
				return;
			}
			$index = $client->index($this->indexMappingService->getIndexName());
			$task = $index->deleteDocuments(['filter' => "provider = '" . $this->escapeFilterValue($providerId) . "'"]);
			$this->waitForTaskCompletion($client, $task);
		} catch (ApiException|TaskFailedException $e) {
			$this->logger->error('reset index', ['exception' => $e]);
			if ($e->errorCode !== 'index_not_found') {
				throw $e;
			}
		}
	}


	/**
	 * @param Client $client
	 *
	 * @throws ConfigurationException
	 */
	public function resetIndexAll(Client $client): void {
		try {
			$task = $client->deleteIndex($this->indexMappingService->getIndexName());
			$this->waitForTaskCompletion($client, $task);
		} catch (ApiException|TaskFailedException $e) {
			$this->logger->warning($e->getMessage(), ['exception' => $e]);
			if ($e->errorCode !== 'index_not_found') {
				throw $e;
			}
		}
	}


	/**
	 * @param Client $client
	 * @param IIndex $index
	 *
	 * @throws ConfigurationException
	 */
	public function deleteIndex(Client $client, IIndex $index): void {
		$this->indexMappingService->indexDocumentRemove(
			$client,
			$index->getProviderId(),
			$index->getDocumentId()
		);
	}


	/**
	 * @param Client $client
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws ConfigurationException
	 * @throws AccessIsEmptyException
	 */
	public function indexDocument(Client $client, IIndexDocument $document): array {
		$result = [];
		$index = $document->getIndex();
		if ($index->isStatus(IIndex::INDEX_REMOVE)) {
			$this->indexMappingService->indexDocumentRemove(
				$client, $document->getProviderId(), $document->getId()
			);
		} else if ($index->isStatus(IIndex::INDEX_OK) && !$index->isStatus(IIndex::INDEX_CONTENT)
				   && !$index->isStatus(IIndex::INDEX_META)) {
			$result = $this->indexMappingService->indexDocumentUpdate($client, $document);
		} else {
			$result = $this->indexMappingService->indexDocumentNew($client, $document);
		}

		return $result;
	}


	/**
	 * @param IIndex $index
	 * @param array $result
	 *
	 * @return IIndex
	 */
	public function parseIndexResult(IIndex $index, array $result): IIndex {
		$index->setLastIndex();

		if (array_key_exists('exception', $result)) {
			$exceptionMessage = (string)($result['exception'] ?? 'indexing exception');
			$index->setStatus(IIndex::INDEX_FAILED);
			$index->addError(
				$this->get('message', $result, $exceptionMessage),
				'',
				IIndex::ERROR_SEV_3
			);

			return $index;
		}

		if ($index->getErrorCount() === 0) {
			$index->setStatus(IIndex::INDEX_DONE);
		}

		return $index;
	}

	private function escapeFilterValue(string $value): string {
		return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
	}

	/**
	 * @param array<string, mixed> $task
	 * @return array<string, mixed>
	 * @throws ClientException
	 */
	private function waitForTaskCompletion(Client $client, array $task): array {
		if ($task === []) {
			return [];
		}

		$taskUid = $task['taskUid'] ?? $task['uid'] ?? null;
		if (!is_scalar($taskUid) || !is_numeric((string)$taskUid)) {
			throw new ClientException('Meilisearch returned a task without a valid uid');
		}

		$completed = $client->waitForTask(
			(int)$taskUid,
			self::TASK_TIMEOUT_MS,
			self::TASK_POLL_INTERVAL_MS
		);
		if (($completed['status'] ?? null) !== 'succeeded') {
			$error = $completed['error'] ?? null;
			$message = is_array($error) ? (string)($error['message'] ?? '') : '';
			throw new TaskFailedException(
				'Meilisearch task ' . $taskUid . ' did not succeed'
				. (($message === '') ? '' : ': ' . $message),
				is_array($error) ? (string)($error['code'] ?? '') : '',
			);
		}

		return $completed;
	}
}
