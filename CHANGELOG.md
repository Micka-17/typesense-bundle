# Changelog

## 2.2.0

### Added

- `#[TypesenseIndexable(indexIf: 'method')]`: index only the entities for which the method returns `true`, and remove the others from the index (auto-update, Messenger, `#[TypesenseTouch]`, reindex).
- `TypesenseClient::deleteDocuments()`: delete several documents by id.

## 2.1.0

- LLM search works: correct parameters, model defaults, models updated when applied again, `Result::$llmError`, dedicated timeout.
- Auto-update sends the changes after a successful flush, and a Typesense failure no longer breaks the flush. New `#[TypesenseTouch]`.
- `typesense:reindex`, `schema:diff`, multi/union/preset search, MMR, analytics rules and the admin lists are fixed.
- See "Upgrading to 2.1" in the README for the behaviour changes.
