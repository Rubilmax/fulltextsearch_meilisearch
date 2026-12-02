<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Romain Milon
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Meilisearch\Tests;

use Exception;
use GuzzleHttp\Psr7\Response;
use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\CommunicationException;
use Meilisearch\Exceptions\TimeOutException;
use OC\FullTextSearch\Model\DocumentAccess;
use OC\FullTextSearch\Model\IndexDocument;
use OCA\FullTextSearch\Exceptions\PlatformTemporaryException;
use OCA\FullTextSearch\Model\Index;
use OCA\FullTextSearch_Meilisearch\Exceptions\TaskFailedException;
use OCA\FullTextSearch_Meilisearch\Platform\MeilisearchPlatform;
use OCA\FullTextSearch_Meilisearch\Service\IndexMappingService;
use OCA\FullTextSearch_Meilisearch\Service\IndexService;
use OCP\FullTextSearch\Model\IIndex;
use OCP\FullTextSearch\Model\IIndexDocument;
use Psr\Log\NullLogger;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

require_once $nextcloudRoot . '/3rdparty/autoload.php';
require_once dirname(__DIR__, 3) . '/fulltextsearch/vendor/autoload.php';

final class FailingIndexService extends IndexService {
	public int $indexAttempts = 0;
	public int $deleteAttempts = 0;

	public function __construct(private Exception $failure) {
	}

	public function indexDocument(Client $client, IIndexDocument $document): array {
		$this->indexAttempts++;
		throw $this->failure;
	}

	public function deleteIndex(Client $client, IIndex $index): void {
		$this->deleteAttempts++;
		throw $this->failure;
	}
}

final class FailingResetIndex extends Indexes {
	public int $resetAttempts = 0;

	public function __construct(private ApiException $failure) {
	}

	public function deleteDocuments(array $options): array {
		$this->resetAttempts++;
		throw $this->failure;
	}
}

final class FailingResetClient extends Client {
	public FailingResetIndex $documentIndex;
	public int $resetAllAttempts = 0;

	public function __construct(private ApiException $failure) {
		$this->documentIndex = new FailingResetIndex($failure);
	}

	public function getIndex(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function index(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function deleteIndex(string $uid): array {
		$this->resetAllAttempts++;
		throw $this->failure;
	}
}

final class AsyncFailureIndex extends Indexes {
	/** @var string[] */
	public array $writes = [];
	public int $deleteAttempts = 0;
	public int $resetAttempts = 0;

	public function __construct() {
	}

	public function addDocuments(array $documents, ?string $primaryKey = null) {
		$this->writes[] = $documents[0]['content'];
		return ['taskUid' => 7];
	}

	public function deleteDocument($documentId): array {
		$this->deleteAttempts++;
		return ['taskUid' => 7];
	}

	public function deleteDocuments(array $options): array {
		$this->resetAttempts++;
		return ['taskUid' => 7];
	}
}

final class AsyncFailureClient extends Client {
	public AsyncFailureIndex $documentIndex;
	public int $resetAllAttempts = 0;

	public function __construct(private string $errorCode) {
		$this->documentIndex = new AsyncFailureIndex();
	}

	public function getIndex(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function index(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function deleteIndex(string $uid): array {
		$this->resetAllAttempts++;
		return ['taskUid' => 7];
	}

	public function waitForTask($uid, int $timeoutInMs = 5000, int $intervalInMs = 50): array {
		return [
			'uid' => $uid,
			'status' => 'failed',
			'error' => ['code' => $this->errorCode, 'message' => 'Asynchronous task failed'],
		];
	}
}

function platformWithFailure(IndexService $indexService, ?Client $client = null): MeilisearchPlatform {
	$platform = (new ReflectionClass(MeilisearchPlatform::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty(MeilisearchPlatform::class, 'client'))->setValue($platform, $client ?? new \FakeTaskClient([]));
	(new ReflectionProperty(MeilisearchPlatform::class, 'indexService'))->setValue($platform, $indexService);

	return $platform;
}

foreach ([
	new TimeOutException('Task queue timed out'),
	new ApiException(new Response(403), ['code' => 'invalid_api_key', 'message' => 'Forbidden']),
	new CommunicationException('Meilisearch is unavailable'),
] as $failure) {
	$service = new FailingIndexService($failure);
	$platform = platformWithFailure($service);
	$index = new Index('files', '1');
	$index->setStatus(IIndex::INDEX_FULL, true);
	$document = new IndexDocument('files', '1');
	$document->setAccess(new DocumentAccess('alice'));
	$document->setIndex($index);
	$document->setContent('Original searchable content');

	try {
		$platform->indexDocument($document);
		throw new RuntimeException('Backend failures must remain retryable');
	} catch (PlatformTemporaryException $exception) {
		assertSameValue($failure, $exception->getPrevious(), 'Retryable failures must preserve their original exception');
		assertSameValue($failure->getMessage(), $exception->getMessage(), 'Retryable failures must preserve their error message');
	}
	assertSameValue(1, $service->indexAttempts, 'Backend failures must not trigger a second empty-content write');
	assertSameValue('Original searchable content', $document->getContent(), 'Backend failures must preserve document content');
	assertSameValue(0, $index->getErrorCount(), 'Temporary failures must not add permanent document errors');
	assertSameValue(IIndex::INDEX_FULL, $index->getStatus(), 'Temporary failures must leave the document queued');

	try {
		$platform->deleteIndexes([$index]);
		throw new RuntimeException('Deletion failures must propagate to retain the queue entry');
	} catch (Exception $exception) {
		assertSameValue($failure, $exception, 'Deletion failures must preserve the original exception');
	}
	assertSameValue(1, $service->deleteAttempts, 'Deletion failures must not be silently retried');
}

$resetService = new IndexService(new IndexMappingService(new \FakeIndexConfig()), new NullLogger());
foreach ([['invalid_api_key', 403], ['internal', 500], ['route_not_found', 404]] as [$errorCode, $statusCode]) {
	$failure = new ApiException(new Response($statusCode), ['code' => $errorCode]);
	foreach (['resetIndex', 'resetIndexAll'] as $method) {
		$client = new FailingResetClient($failure);
		try {
			if ($method === 'resetIndex') {
				$resetService->resetIndex($client, 'files');
			} else {
				$resetService->resetIndexAll($client);
			}
			throw new RuntimeException('Reset failures must propagate before SQL indexes are cleared');
		} catch (ApiException $exception) {
			assertSameValue($failure, $exception, 'Reset failures must preserve the original exception');
		}
	}
}
$missing = new ApiException(new Response(404), ['code' => 'index_not_found']);
$client = new FailingResetClient($missing);
$resetService->resetIndex($client, 'files');
assertSameValue(1, $client->documentIndex->resetAttempts, 'A disappearing index must not break provider resets');
$resetService->resetIndexAll($client);
assertSameValue(1, $client->resetAllAttempts, 'Resetting an absent index must remain idempotent');

$mappingService = new IndexMappingService(new \FakeIndexConfig());
foreach (['index_not_found', 'document_not_found'] as $errorCode) {
	$client = new AsyncFailureClient($errorCode);
	$mappingService->indexDocumentRemove($client, 'files', '1');
	assertSameValue(1, $client->documentIndex->deleteAttempts, 'Asynchronous missing-document deletions must remain idempotent');
}
$client = new AsyncFailureClient('index_not_found');
$resetService->resetIndex($client, 'files');
assertSameValue(1, $client->documentIndex->resetAttempts, 'Asynchronous missing-index provider resets must succeed');
$resetService->resetIndexAll($client);
assertSameValue(1, $client->resetAllAttempts, 'Asynchronous missing-index global resets must succeed');

foreach (['internal', 'invalid_api_key'] as $errorCode) {
	$client = new AsyncFailureClient($errorCode);
	$platform = platformWithFailure($resetService, $client);
	$index = new Index('files', '1');
	$index->setStatus(IIndex::INDEX_FULL, true);
	$document = new IndexDocument('files', '1');
	$document->setAccess(new DocumentAccess('alice'));
	$document->setIndex($index);
	$document->setContent('Original searchable content');
	try {
		$platform->indexDocument($document);
		throw new RuntimeException('Asynchronous backend failures must remain retryable');
	} catch (PlatformTemporaryException $exception) {
		assertSameValue(TaskFailedException::class, get_class($exception->getPrevious()), 'Asynchronous failures must retain their structured error');
		assertSameValue($errorCode, $exception->getPrevious()->errorCode, 'Asynchronous failures must preserve their error code');
	}
	assertSameValue(['Original searchable content'], $client->documentIndex->writes, 'Asynchronous failures must not enqueue empty content');
	assertSameValue('Original searchable content', $document->getContent(), 'Asynchronous failures must preserve document content');
	assertSameValue(0, $index->getErrorCount(), 'Asynchronous backend failures must not add permanent document errors');
	assertSameValue(IIndex::INDEX_FULL, $index->getStatus(), 'Asynchronous failures must leave the document queued');

	try {
		$platform->deleteIndexes([$index]);
		throw new RuntimeException('Asynchronous deletion failures must propagate');
	} catch (TaskFailedException $exception) {
		assertSameValue($errorCode, $exception->errorCode, 'Asynchronous deletion failures must preserve their error code');
	}
	foreach (['resetIndex', 'resetIndexAll'] as $method) {
		try {
			if ($method === 'resetIndex') {
				$resetService->resetIndex($client, 'files');
			} else {
				$resetService->resetIndexAll($client);
			}
			throw new RuntimeException('Asynchronous reset failures must propagate');
		} catch (TaskFailedException $exception) {
			assertSameValue($errorCode, $exception->errorCode, 'Asynchronous reset failures must preserve their error code');
		}
	}
}
