<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Romain Milon
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Meilisearch\Client;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;
use GuzzleHttp\Psr7\Response;
use OCA\FullTextSearch_Meilisearch\Exceptions\ClientException;
use OCA\FullTextSearch_Meilisearch\Exceptions\SearchQueryGenerationException;
use OCA\FullTextSearch_Meilisearch\Exceptions\TaskFailedException;
use OCA\FullTextSearch_Meilisearch\Service\ConfigService;
use OCA\FullTextSearch_Meilisearch\Service\IndexMappingService;
use OCA\FullTextSearch_Meilisearch\Service\SearchMappingService;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function assertSameValue(mixed $expected, mixed $actual, string $description): void {
	if ($expected === $actual) {
		return;
	}

	throw new RuntimeException(
		$description . PHP_EOL
		. 'Expected: ' . var_export($expected, true) . PHP_EOL
		. 'Actual:   ' . var_export($actual, true)
	);
}

final class FakeTaskClient extends Client {
	/** @var array<string, mixed> */
	private array $completed;
	/** @var array<int, int> */
	public array $waitedFor = [];

	/** @param array<string, mixed> $completed */
	public function __construct(array $completed) {
		$this->completed = $completed;
	}

	public function waitForTask($uid, int $timeoutInMs = 5000, int $intervalInMs = 50): array {
		$this->waitedFor[] = (int)$uid;
		assertSameValue(300000, $timeoutInMs, 'Task timeout should allow long indexing operations');
		assertSameValue(100, $intervalInMs, 'Task polling interval should remain responsive');

		return $this->completed;
	}
}

final class FakeMissingIndexClient extends Client {
	public function __construct() {
	}

	public function getIndex(string $uid): Indexes {
		throw new ApiException(new Response(404), ['code' => 'index_not_found', 'message' => 'Index not found']);
	}
}

final class FakeIndexConfig extends ConfigService {
	public function __construct() {
	}

	public function getMeilisearchIndex(): string {
		return 'nextcloud';
	}
}

final class FakeDeleteIndex extends Indexes {
	/** @var string[] */
	public array $deleted = [];

	public function __construct(private ?ApiException $failure = null) {
	}

	public function deleteDocument($documentId): array {
		$this->deleted[] = (string)$documentId;
		if ($this->failure !== null) {
			throw $this->failure;
		}

		return ['taskUid' => 7];
	}
}

final class FakeDeleteClient extends Client {
	public function __construct(public FakeDeleteIndex $documentIndex) {
	}

	public function getIndex(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function index(string $uid): Indexes {
		return $this->documentIndex;
	}

	public function waitForTask($uid, int $timeoutInMs = 5000, int $intervalInMs = 50): array {
		return ['uid' => $uid, 'status' => 'succeeded'];
	}
}

assertSameValue(false, IndexMappingService::indexExists(new FakeMissingIndexClient(), 'nextcloud'), 'Missing index must not block first reset');

$deleteMapping = new IndexMappingService(new FakeIndexConfig());
foreach ([['document_not_found', 404], ['index_not_found', 404]] as [$errorCode, $statusCode]) {
	$client = new FakeDeleteClient(new FakeDeleteIndex(new ApiException(new Response($statusCode), ['code' => $errorCode])));
	$deleteMapping->indexDocumentRemove($client, 'files', '1');
	assertSameValue(['files_-_1'], $client->documentIndex->deleted, 'Deleting an absent document must remain idempotent');
}
foreach ([['invalid_api_key', 403], ['internal', 500], ['route_not_found', 404]] as [$errorCode, $statusCode]) {
	$failure = new ApiException(new Response($statusCode), ['code' => $errorCode]);
	$client = new FakeDeleteClient(new FakeDeleteIndex($failure));
	try {
		$deleteMapping->indexDocumentRemove($client, 'files', '1');
		throw new RuntimeException('Backend deletion failures must propagate');
	} catch (ApiException $exception) {
		assertSameValue($failure, $exception, 'Backend deletion failures must preserve the original exception');
	}
}
$client = new FakeDeleteClient(new FakeDeleteIndex());
$deleteMapping->indexDocumentRemove($client, 'files', 'invoice/2026');
assertSameValue(
	[IndexMappingService::encodeDocumentId('files', 'invoice/2026')],
	$client->documentIndex->deleted,
	'Invalid legacy IDs must not prevent deleting their escaped replacements'
);
$client = new FakeDeleteClient(new FakeDeleteIndex());
$deleteMapping->indexDocumentRemove($client, 'files', 'notes_-_draft');
assertSameValue(
	IndexMappingService::getDocumentIdCandidates('files', 'notes_-_draft'),
	$client->documentIndex->deleted,
	'Valid legacy IDs must still be removed with their escaped replacements'
);

$translate = new ReflectionMethod(SearchMappingService::class, 'translateRequiredTerms');
$requiredTermCases = [
	'test' => 'test',
	'document is a simple +test' => 'document is a simple "test"',
	'document is a simple +test +testing' => 'document is a simple "test" "testing"',
	'+document is a simple -test -testing' => '"document" is a simple -test -testing',
	'+"exact phrase" optional' => '"exact phrase" optional',
	'C++ reference' => 'C++ reference',
];
foreach ($requiredTermCases as $input => $expected) {
	assertSameValue($expected, $translate->invoke(null, $input), 'Required-term translation failed');
}

$changedSettings = new ReflectionMethod(IndexMappingService::class, 'getChangedSettings');
$requiredSettings = [
	'filterableAttributes' => [
		'owner', 'users', 'groups', 'circles', 'links',
		'provider', 'metatags', 'subtags', 'tags', 'source',
		'lastModified',
	],
	'searchableAttributes' => ['title', 'content', 'parts'],
	'sortableAttributes' => ['lastModified'],
	'displayedAttributes' => ['*'],
];
assertSameValue([], $changedSettings->invoke(null, $requiredSettings), 'Unchanged settings must not enqueue a task');
assertSameValue(
	['searchableAttributes' => ['title', 'content', 'parts']],
	$changedSettings->invoke(null, array_replace($requiredSettings, ['searchableAttributes' => ['*']])),
	'Only changed settings should be submitted'
);

$mappingService = (new ReflectionClass(IndexMappingService::class))->newInstanceWithoutConstructor();
$waitForTask = new ReflectionMethod(IndexMappingService::class, 'waitForTaskCompletion');
$successfulClient = new FakeTaskClient(['uid' => 42, 'status' => 'succeeded']);
assertSameValue(
	['uid' => 42, 'status' => 'succeeded'],
	$waitForTask->invoke($mappingService, $successfulClient, ['taskUid' => 42]),
	'Successful task result should be returned'
);
assertSameValue([42], $successfulClient->waitedFor, 'Document writes must wait for their task');

try {
	$failedClient = new FakeTaskClient([
		'uid' => 43,
		'status' => 'failed',
		'error' => ['code' => 'invalid_document_id', 'message' => 'invalid document'],
	]);
	$waitForTask->invoke($mappingService, $failedClient, ['taskUid' => 43]);
	throw new RuntimeException('Failed tasks must raise an exception');
} catch (TaskFailedException $exception) {
	assertSameValue('invalid_document_id', $exception->errorCode, 'Failed tasks must preserve their structured error code');
	assertSameValue(
		'Meilisearch task 43 did not succeed: invalid document',
		$exception->getMessage(),
		'Task failure should preserve the Meilisearch error'
	);
}

$nextcloudRoot = getenv('NEXTCLOUD_SERVER_ROOT') ?: dirname(__DIR__, 4);
if (is_file($nextcloudRoot . '/lib/private/FullTextSearch/Model/IndexDocument.php')) {
	$prefixes = [
		'OCP\\' => $nextcloudRoot . '/lib/public/',
		'OC\\' => $nextcloudRoot . '/lib/private/',
		'OCA\\FullTextSearch\\' => dirname(__DIR__, 3) . '/fulltextsearch/lib/',
	];
	spl_autoload_register(static function (string $class) use ($prefixes): void {
		foreach ($prefixes as $prefix => $directory) {
			if (str_starts_with($class, $prefix)) {
				$path = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
				if (is_file($path)) {
					require_once $path;
				}
			}
		}
	});

	$searchMapping = (new ReflectionClass(SearchMappingService::class))->newInstanceWithoutConstructor();
	$request = new OCA\FullTextSearch\Model\SearchRequest();
	$request->setSearch('needle');
	$access = new OC\FullTextSearch\Model\DocumentAccess('alice');
	$access->setViewerId('alice');
	$access->setGroups(['team']);
	$params = $searchMapping->generateSearchQuery($request, $access, 'files')['params'];
	assertSameValue(['content', 'title'], $params['attributesToSearchOn'], 'Default searches must use content and title only');
	assertSameValue(['id', 'hash', 'lastModified', 'source', 'title'], $params['attributesToRetrieve'], 'Search hits must not return raw content or unrequested parts');
	assertSameValue(['title', 'content'], $params['attributesToCrop'], 'Every returned excerpt field must be cropped');
	assertSameValue(50, $params['cropLength'], 'Excerpts must have a bounded word count');
	$accessFilter = $params['filter'];

	$request->setParts(['comments', 'metadata.notes', 'comments', '*', 'comments:1000000', []]);
	$params = $searchMapping->generateSearchQuery($request, $access, 'files')['params'];
	assertSameValue(
		false,
		array_key_exists('attributesToSearchOn', $params),
		'Part searches must use index defaults to match nested OCR fields and tolerate absent parts'
	);
	assertSameValue(
		['content', 'title', 'parts.comments', 'parts.metadata.notes'],
		$params['attributesToHighlight'],
		'Only valid requested parts may expand excerpt fields'
	);
	assertSameValue(
		['title', 'content', 'parts.comments', 'parts.metadata.notes'],
		$params['attributesToCrop'],
		'Requested parts must share the excerpt word limit'
	);

	$titleRequest = clone $request;
	$titleRequest->addLimitField('title');
	$params = $searchMapping->generateSearchQuery($titleRequest, $access, 'files')['params'];
	assertSameValue(['title'], $params['attributesToSearchOn'], 'Filename searches must exclude content and comments');
	assertSameValue(['title'], $params['attributesToHighlight'], 'Filename excerpts must stay within the selected field');
	assertSameValue(['title'], $params['attributesToCrop'], 'Filename excerpts must still be cropped');
	assertSameValue($accessFilter, $params['filter'], 'Field limits must not alter access control');

	$contentRequest = clone $request;
	$contentRequest->addLimitField('content');
	$params = $searchMapping->generateSearchQuery($contentRequest, $access, 'files')['params'];
	assertSameValue(['content'], $params['attributesToSearchOn'], 'Content-only searches must exclude title and comments');

	$partRequest = clone $request;
	$partRequest->addLimitField('parts.comments');
	$params = $searchMapping->generateSearchQuery($partRequest, $access, 'files')['params'];
	assertSameValue(['parts.comments'], $params['attributesToSearchOn'], 'Part-only searches must use the requested nested field');
	assertSameValue(['parts.comments'], $params['attributesToHighlight'], 'Part-only excerpts must retain the requested child field');
	$invalidRequest = clone $request;
	$invalidRequest->addLimitField('owner');
	try {
		$searchMapping->generateSearchQuery($invalidRequest, $access, 'files');
		throw new RuntimeException('Unsupported field limits must not expand into unrestricted searches');
	} catch (SearchQueryGenerationException) {
	}

	$document = new OC\FullTextSearch\Model\IndexDocument('files', '1');
	$document->setAccess(new OC\FullTextSearch\Model\DocumentAccess('alice'));
	$document->setSubTags(['source_with_underscores' => ['tag_with_underscores', 'blue']]);
	$body = $mappingService->generateIndexBody($document);
	assertSameValue(
		['source_with_underscores_tag_with_underscores', 'source_with_underscores_blue'],
		$body['subtags'],
		'Existing flattened subtags must remain available to filters'
	);
	$restored = new OC\FullTextSearch\Model\IndexDocument('files', '1');
	$restored->setSubTags($body['subtagsRaw']);
	assertSameValue($document->getSubTags(false), $restored->getSubTags(false), 'Structured subtags must preserve ambiguous underscores');
	assertSameValue($body['subtags'], $restored->getSubTags(true), 'Restored subtags must remain filterable without warnings');

	$text = 'Searchable PDF text';
	$stream = 'BT /F1 12 Tf 72 720 Td <' . bin2hex($text) . '> Tj ET';
	$objects = [
		'<< /Type /Catalog /Pages 2 0 R >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
		'<< /Length ' . strlen($stream) . ">>\nstream\n" . $stream . "\nendstream",
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	];
	$pdf = "%PDF-1.4\n";
	$offsets = [];
	foreach ($objects as $position => $object) {
		$offsets[] = strlen($pdf);
		$pdf .= ($position + 1) . " 0 obj\n" . $object . "\nendobj\n";
	}
	$xref = strlen($pdf);
	$pdf .= "xref\n0 6\n0000000000 65535 f \n";
	foreach ($offsets as $offset) {
		$pdf .= sprintf("%010d 00000 n \n", $offset);
	}
	$pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	assertSameValue(true, mb_check_encoding($pdf, 'UTF-8'), 'PDF fixture must reproduce the UTF-8 detection conflict');
	$document->setContent(base64_encode($pdf), OCP\FullTextSearch\Model\IIndexDocument::ENCODED_BASE64);
	$body = $mappingService->generateIndexBody($document);
	assertSameValue(false, str_starts_with($body['content'], '%PDF'), 'ASCII PDFs must never be indexed as raw PDF syntax');
	$toolStatus = 1;
	if (function_exists('exec')) {
		$versionOutput = [];
		exec('pdftotext -v 2>&1', $versionOutput, $toolStatus);
	}
	if ($toolStatus === 0) {
		assertSameValue($text, trim($body['content']), 'PDF text extraction must decode text represented as hexadecimal');
	} else {
		assertSameValue('', $body['content'], 'Without pdftotext, PDF content must remain empty');
	}
	$document->setContent(base64_encode('Plain UTF-8 text'), OCP\FullTextSearch\Model\IIndexDocument::ENCODED_BASE64);
	assertSameValue('Plain UTF-8 text', $mappingService->generateIndexBody($document)['content'], 'Encoded plain text must still be decoded');

	require __DIR__ . '/platform.php';
} elseif (getenv('NEXTCLOUD_SERVER_ROOT')) {
	throw new RuntimeException('NEXTCLOUD_SERVER_ROOT must point to a Nextcloud server source tree');
} else {
	fwrite(STDOUT, "Nextcloud model tests skipped; set NEXTCLOUD_SERVER_ROOT to enable them\n");
}

fwrite(STDOUT, "fulltextsearch_meilisearch unit tests passed\n");
