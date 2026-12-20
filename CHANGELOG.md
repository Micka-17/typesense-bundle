# Changelog

## 2.2.0 - 2026-12-20

### Added

- `#[TypesenseIndexable(indexIf: 'method')]`: index only the entities for which the method returns `true`, and remove the others from the index (auto-update, Messenger, `#[TypesenseTouch]`, reindex).
- `#[TypesenseField]` on a public method, for computed values. Two fields with the same name now throw a clear exception.
- `TypesenseClient::deleteDocuments()`: delete several documents by id.
- `schema:diff` compares every option of the fields, not only the type, and shows the live and generated values. `--apply` rebuilds the changed fields, then checks that Typesense applied the changes.

### Changed

- `schema:diff` may report differences that were there but not shown before. Run it after upgrading.

### Fixed

- `truncate` had no effect: Typesense expects `truncate_len`.
- A `geopoint` or `geopoint[]` field was rejected by Typesense unless it had `sort: true`.

- Searches over 4000 characters failed and gave an empty result: they are now sent with a POST.
- `FinderService::multiSearch()`, `unionSearch()` and `searchWithPreset()` ignored the errors Typesense returns inside a 200 answer: they are now sent to the error tracker.

## 2.1.0

- LLM search works: correct parameters, model defaults, models updated when applied again, `Result::$llmError`, dedicated timeout.
- Auto-update sends the changes after a successful flush, and a Typesense failure no longer breaks the flush. New `#[TypesenseTouch]`.
- `typesense:reindex`, `schema:diff`, multi/union/preset search, MMR, analytics rules and the admin lists are fixed.
- See "Upgrading to 2.1" in the README for the behaviour changes.
