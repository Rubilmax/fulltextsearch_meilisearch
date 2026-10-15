<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Romain Milon
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use Meilisearch\Client;

$root = dirname(__DIR__);
$classMap = require $root . '/vendor/composer/autoload_classmap.php';
foreach ($classMap as $class => $file) {
	if (!is_file($file)) {
		throw new RuntimeException('Missing bundled dependency: ' . $class . ' (' . $file . ')');
	}
}

require $root . '/vendor/autoload.php';
foreach (array_keys($classMap) as $class) {
	if (str_starts_with($class, 'Meilisearch\\')
		&& !class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
		throw new RuntimeException('Cannot autoload bundled SDK symbol: ' . $class);
	}
}

$url = getenv('MEILISEARCH_URL');
$client = new Client($url ?: 'http://127.0.0.1:7700', getenv('MEILISEARCH_API_KEY') ?: null);
$client->index('package-smoke');
fwrite(STDOUT, "Bundled class map, SDK symbols, and client initialization passed\n");

if (!$url) {
	return;
}

$version = $client->version()['pkgVersion'];
if (!str_starts_with($version, '1.55.')) {
	throw new RuntimeException('Expected Meilisearch 1.55, got ' . $version);
}

$wait = static function (array $task) use ($client): void {
	$result = $client->waitForTask($task['taskUid'], 30000, 50);
	if (($result['status'] ?? '') !== 'succeeded') {
		throw new RuntimeException('Meilisearch task failed: ' . json_encode($result));
	}
};
$name = 'package-smoke-' . bin2hex(random_bytes(8));
$wait($client->createIndex($name, ['primaryKey' => 'id']));
try {
	$index = $client->index($name);
	$wait($index->updateSettings([
		'searchableAttributes' => ['title', 'content'],
		'filterableAttributes' => ['owner'],
	]));
	$wait($index->addDocuments([
		['id' => 'visible', 'title' => 'Quartz', 'content' => 'Nebularaster', 'owner' => 'alice.user'],
		['id' => 'private', 'title' => 'Quartz', 'content' => 'Nebularaster', 'owner' => 'bob'],
	]));
	$hits = $index->search('Nebularaster', ['filter' => "owner = 'alice.user'"])->getHits();
	if (array_column($hits, 'id') !== ['visible']) {
		throw new RuntimeException('Index/search round trip or access filter failed');
	}
	$hits = $index->search('Nebularaster', ['attributesToSearchOn' => ['title']])->getHits();
	if ($hits !== []) {
		throw new RuntimeException('Title-only search matched document content');
	}
	$wait($index->updateDocuments([['id' => 'visible', 'title' => 'Renamed']]));
	if ($index->getDocument('visible')['content'] !== 'Nebularaster') {
		throw new RuntimeException('Partial update erased indexed content');
	}
	$wait($index->deleteDocument('visible'));
	if ($index->search('Renamed')->getHits() !== []) {
		throw new RuntimeException('Deleted document is still searchable');
	}
} finally {
	$wait($client->deleteIndex($name));
}

fwrite(STDOUT, "Meilisearch $version indexing, filtering, search, update, and deletion passed\n");
