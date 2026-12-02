<!--
SPDX-FileCopyrightText: 2026 Nextcloud contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Upstream review — 2026-12-02

Reviewed `nextcloud/fulltextsearch_elasticsearch` master through `82740c0`
and stable35 through `f7ae670`. Updated the locked Guzzle 7 stack and repackaged
the production vendor tree. The Meilisearch client and index schema are unchanged.
The removed Elasticsearch `combined` mapping and ingest pipeline updates have
no equivalent to carry over. The Vue, Sass, translations, and PHP-Scoper
changes concern code this fork does not ship.

# Upstream review — 2026-11-15

Reviewed `nextcloud/fulltextsearch_elasticsearch` through `169bb17bb43eee466e8e75ad31dca0a3a6d3a7ac`.
This fork uses Meilisearch and the fork's existing Nextcloud search interfaces.

- Keep the Meilisearch backend, autosaving settings, CA-bundle handling, PDF text
  extraction, deterministic document IDs, task synchronization, access filters,
  and empty-index handling. Elasticsearch clients, ingest pipelines, setup checks,
  certificate options, Elasticsearch-specific query syntax, and their integration
  tests do not apply to this backend.
- Upstream's array-query flattening fix is already implemented by
  `normalizeScalarValues()`, including empty and nested scalar lists. Existing
  unit tests cover the fork's query mapping. Regex and wildcard filters remain
  documented unsupported features; do not restore Elasticsearch to implement them.
- Apply upstream's packaging-hardening intent to this direct-submodule deployment:
  remove obsolete vendored PHP-Scoper development tools and their unused config,
  ignore development vendor directories, and package locked production dependencies
  without running `composer upgrade`. No build scripts remain exposed over HTTP.
- Keep bounded Nextcloud 34–35 compatibility. Upstream's Nextcloud 36 requirement
  targets an unreleased major. PHP 8.5 runtime tests exercise the actual Meilisearch
  code; upstream's PHP-Scoper PHP 8.5 update is unnecessary after removing that tool.
- Upstream's Vue frontend, translated Elasticsearch labels, scoped Elasticsearch
  vendor updates, and release automation are specific to its retained backend.
  Preserve this fork's native translated settings and Meilisearch dependencies.

Validate the unit suite and real Nextcloud 35.0.3/PHP 8.5.12 integration with
Meilisearch 1.55.0, PostgreSQL 17, Redis 8, file indexing, PDF extraction, OCR,
private search isolation, and shared watermarked PDF downloads before publishing.
