# Changelog

## 2.2.0

### Added

- `#[TypesenseIndexable(indexIf: 'method')]`: index only the entities for which the method returns `true`, and remove the others from the index (auto-update, Messenger, `#[TypesenseTouch]`, reindex).
- `TypesenseClient::deleteDocuments()`: delete several documents by id.

### Fixed

- Searches over 4000 characters failed and gave an empty result: they are now sent with a POST.
- `FinderService::multiSearch()`, `unionSearch()` and `searchWithPreset()` ignored the errors Typesense returns inside a 200 answer: they are now sent to the error tracker.

## 2.1.0

- LLM search works: correct parameters, model defaults, models updated when applied again, `Result::$llmError`, dedicated timeout.
- Auto-update sends the changes after a successful flush, and a Typesense failure no longer breaks the flush. New `#[TypesenseTouch]`.
- `typesense:reindex`, `schema:diff`, multi/union/preset search, MMR, analytics rules and the admin lists are fixed.
- See "Upgrading to 2.1" in the README for the behaviour changes.
