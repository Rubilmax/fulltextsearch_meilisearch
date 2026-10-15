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
use OCP\FullTextSearch\Model\IIndexDocument;


class IndexMappingService {
	private const LEGACY_ID_SEPARATOR = '_-_';
	private const ESCAPED_ID_PREFIX = 'h_';
	private const TASK_TIMEOUT_MS = 300000;
	private const TASK_POLL_INTERVAL_MS = 100;
	private const REQUIRED_SETTINGS = [
		'filterableAttributes' => [
			'owner', 'users', 'groups', 'circles', 'links',
			'provider', 'metatags', 'subtags', 'tags', 'source',
			'lastModified',
		],
		'searchableAttributes' => [
			'title', 'content', 'parts',
		],
		'sortableAttributes' => [
			'lastModified',
		],
		'displayedAttributes' => ['*'],
	];

	public function __construct(
		private ConfigService $configService,
	) {
	}


	/**
	 * Encode a providerId:documentId pair into a Meilisearch-safe document ID.
	 * Meilisearch requires alphanumeric IDs (plus - and _).
	 */
	public static function encodeDocumentId(string $providerId, string $documentId): string {
		if (self::requiresEscapedId($providerId, $documentId)) {
			return self::encodeEscapedDocumentId($providerId, $documentId);
		}

		return self::encodeLegacyDocumentId($providerId, $documentId);
	}

	/**
	 * Candidate IDs used for backwards-compatible lookups/deletes.
	 *
	 * @return string[]
	 */
	public static function getDocumentIdCandidates(string $providerId, string $documentId): array {
		return array_values(
			array_unique(
				[
					self::encodeDocumentId($providerId, $documentId),
					self::encodeLegacyDocumentId($providerId, $documentId),
				]
			)
		);
	}


	/**
	 * Decode a Meilisearch document ID back to [providerId, documentId].
	 */
	public static function decodeDocumentId(string $encodedId): array {
		$decodedEscaped = self::decodeEscapedDocumentId($encodedId);
		if ($decodedEscaped !== null) {
			return $decodedEscaped;
		}

		$decoded = str_replace(self::LEGACY_ID_SEPARATOR, ':', $encodedId);
		$parts = explode(':', $decoded, 2);
		if (count($parts) < 2) {
			return [$parts[0] ?? '', ''];
		}

		return [$parts[0], $parts[1]];
	}

	/**
	 * Legacy encoding used before collision-safe IDs were introduced.
	 */
	private static function encodeLegacyDocumentId(string $providerId, string $documentId): string {
		return str_replace(':', self::LEGACY_ID_SEPARATOR, $providerId . ':' . $documentId);
	}

	/**
	 * Collision-safe encoding for IDs that cannot be represented safely with legacy encoding.
	 */
	private static function encodeEscapedDocumentId(string $providerId, string $documentId): string {
		return self::ESCAPED_ID_PREFIX . bin2hex($providerId) . '_' . bin2hex($documentId);
	}

	private static function requiresEscapedId(string $providerId, string $documentId): bool {
		if (str_contains($providerId, self::LEGACY_ID_SEPARATOR) || str_contains($documentId, self::LEGACY_ID_SEPARATOR)) {
			return true;
		}

		return (
			preg_match('/^[A-Za-z0-9_:-]+$/', $providerId) !== 1
			|| preg_match('/^[A-Za-z0-9_:-]+$/', $documentId) !== 1
		);
	}

	/**
	 * Decode collision-safe IDs. Returns null when the format is not matched.
	 */
	private static function decodeEscapedDocumentId(string $encodedId): ?array {
		if (!str_starts_with($encodedId, self::ESCAPED_ID_PREFIX)) {
			return null;
		}

		$payload = substr($encodedId, strlen(self::ESCAPED_ID_PREFIX));
		$separatorPos = strpos($payload, '_');
		if ($separatorPos === false) {
			return null;
		}

		$providerHex = substr($payload, 0, $separatorPos);
		$documentHex = substr($payload, $separatorPos + 1);
		if (!self::isHexData($providerHex) || !self::isHexData($documentHex)) {
			return null;
		}

		$providerId = ($providerHex === '') ? '' : hex2bin($providerHex);
		$documentId = ($documentHex === '') ? '' : hex2bin($documentHex);
		if ($providerId === false || $documentId === false) {
			return null;
		}

		return [$providerId, $documentId];
	}

	private static function isHexData(string $value): bool {
		if ($value === '') {
			return true;
		}

		if (strlen($value) % 2 !== 0) {
			return false;
		}

		return preg_match('/^[a-f0-9]+$/', $value) === 1;
	}


	/**
	 * @return string
	 * @throws ConfigurationException
	 */
	public function getIndexName(): string {
		return $this->configService->getMeilisearchIndex();
	}

	public static function indexExists(Client $client, string $name): bool {
		try {
			$client->getIndex($name);
			return true;
		} catch (ApiException $e) {
			if ($e->errorCode === 'index_not_found') {
				return false;
			}
			throw $e;
		}
	}


	/**
	 * Configure Meilisearch index settings (filterable, searchable, sortable attributes).
	 *
	 * @param Client $client
	 * @throws ConfigurationException
	 */
	public function configureIndexSettings(Client $client): void {
		$index = $client->index($this->configService->getMeilisearchIndex());
		$settings = self::getChangedSettings($index->getSettings());
		if ($settings === []) {
			return;
		}

		$this->waitForTaskCompletion($client, $index->updateSettings($settings));
	}


	/**
	 * @param Client $client
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 * @throws ConfigurationException
	 */
	public function indexDocumentNew(Client $client, IIndexDocument $document): array {
		$index = $client->index($this->configService->getMeilisearchIndex());

		$body = $this->generateIndexBody($document);
		$body['id'] = self::encodeDocumentId($document->getProviderId(), $document->getId());

		$result = $this->waitForTaskCompletion($client, $index->addDocuments([$body]));

		return (array) $result;
	}


	/**
	 * @param Client $client
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 * @throws ConfigurationException
	 */
	public function indexDocumentUpdate(Client $client, IIndexDocument $document): array {
		$index = $client->index($this->configService->getMeilisearchIndex());

		$body = $this->generateIndexBody($document);
		$body['id'] = self::encodeDocumentId($document->getProviderId(), $document->getId());

		$result = $this->waitForTaskCompletion($client, $index->updateDocuments([$body]));

		return (array) $result;
	}


	/**
	 * @param Client $client
	 * @param string $providerId
	 * @param string $documentId
	 *
	 * @throws ConfigurationException
	 */
	public function indexDocumentRemove(Client $client, string $providerId, string $documentId): void {
		$name = $this->configService->getMeilisearchIndex();
		if (!self::indexExists($client, $name)) {
			return;
		}
		$index = $client->index($name);
		$docIds = self::getDocumentIdCandidates($providerId, $documentId);

		foreach ($docIds as $candidatePos => $docId) {
			if ($candidatePos > 0 && preg_match('/^[A-Za-z0-9_-]+$/', $docId) !== 1) {
				continue;
			}

			try {
				$this->waitForTaskCompletion($client, $index->deleteDocument($docId));
			} catch (ApiException|TaskFailedException $e) {
				if (!in_array($e->errorCode, ['document_not_found', 'index_not_found'], true)) {
					throw $e;
				}
			}
		}
	}


	/**
	 * Return only settings whose current values differ from the required mapping.
	 * Keeping initialization idempotent prevents a full reindex on every test or index run.
	 *
	 * @param array<string, mixed> $current
	 * @return array<string, array<int, string>>
	 */
	private static function getChangedSettings(array $current): array {
		$changed = [];
		foreach (self::REQUIRED_SETTINGS as $name => $required) {
			$value = $current[$name] ?? null;
			if (!is_array($value) || array_values($value) !== $required) {
				$changed[$name] = $required;
			}
		}

		return $changed;
	}


	/**
	 * @param array<string, mixed> $task
	 * @return array<string, mixed>
	 * @throws ClientException
	 */
	private function waitForTaskCompletion(Client $client, array $task): array {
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


	/**
	 * @param IIndexDocument $document
	 *
	 * @return array
	 * @throws AccessIsEmptyException
	 */
	public function generateIndexBody(IIndexDocument $document): array {
		$access = $document->getAccess();

		$body = [
			'owner' => $access->getOwnerId(),
			'users' => $access->getUsers(),
			'groups' => $access->getGroups(),
			'circles' => $access->getCircles(),
			'links' => $access->getLinks(),
			'metatags' => $document->getMetaTags(),
			'subtags' => $document->getSubTags(true),
			'subtagsRaw' => $document->getSubTags(false),
			'tags' => $document->getTags(),
			'hash' => $document->getHash(),
			'provider' => $document->getProviderId(),
			'lastModified' => $document->getModifiedTime(),
			'source' => $document->getSource(),
			'title' => $document->getTitle(),
			'parts' => $document->getParts(),
		];

		$content = $document->getContent();
		if ($content !== '' && $document->isContentEncoded() === IIndexDocument::ENCODED_BASE64) {
			$decoded = base64_decode($content, true);
			if ($decoded === false) {
				$decoded = base64_decode(strtr($content, '-_', '+/'), true);
			}
			if ($decoded !== false && str_starts_with($decoded, '%PDF')) {
				$content = $this->extractTextFromPdf($decoded);
			} elseif ($decoded !== false && mb_check_encoding($decoded, 'UTF-8')) {
				$content = $decoded;
			} else {
				$content = '';
			}
		}
		$body['content'] = $content;

		return array_merge($document->getInfoAll(), $body);
	}

	/**
	 * Extract plain text from a PDF binary using pdftotext (poppler-utils).
	 */
	private function extractTextFromPdf(string $pdfBinary): string {
		if (!function_exists('exec')) {
			return '';
		}

		$tmpFile = tempnam(sys_get_temp_dir(), 'fts_pdf_');
		if ($tmpFile === false) {
			return '';
		}

		try {
			if (file_put_contents($tmpFile, $pdfBinary) === false) {
				return '';
			}

			$output = [];
			$exitCode = 0;
			exec('pdftotext ' . escapeshellarg($tmpFile) . ' -', $output, $exitCode);

			return $exitCode === 0 ? implode("\n", $output) : '';
		} finally {
			@unlink($tmpFile);
		}
	}

}
