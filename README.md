# micka-17/typesense-bundle

Symfony bundle for [Typesense](https://typesense.org) — full-text search, vector search, and AI-powered search for your Doctrine entities.

[![PHP](https://img.shields.io/badge/PHP-8.5%2B-blue)](https://php.net)
[![Symfony](https://img.shields.io/badge/Symfony-7.4%20%7C%208.x-black)](https://symfony.com)
[![Typesense](https://img.shields.io/badge/Typesense-30%2B-orange)](https://typesense.org)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

## Compatibility

| Bundle | PHP  | Symfony       | Typesense Server | typesense-php |
|--------|------|---------------|------------------|---------------|
| 2.x    | ≥8.5 | ^7.4 \| ^8.0 | ≥30 (tested on 30.2) | ^6.1.1    |
| 1.x    | ≥8.1 | ^6.4 \| ^7.0 | 26–29            | ^5.0          |

---

## Installation

```bash
composer require micka-17/typesense-bundle
```

Register the bundle (if not using Symfony Flex):

```php
// config/bundles.php
return [
    Micka17\TypesenseBundle\TypesenseBundle::class => ['all' => true],
];
```

---

## Quick Start

### 1. Configure the bundle

```yaml
# config/packages/typesense.yaml
typesense:
    api_key: '%env(TYPESENSE_API_KEY)%'
    cluster:
        nodes:
            - { host: '%env(TYPESENSE_HOST)%', port: 8108, protocol: http }

    indexable_entities:
        - App\Entity\Product
        - App\Entity\Category

    auto_update: true   # or: {enabled: true, mode: sync|async}
```

```dotenv
# .env
TYPESENSE_API_KEY=xyz
TYPESENSE_HOST=localhost
```

### 2. Annotate your entities

```php
use Micka17\TypesenseBundle\Attribute\TypesenseIndexable;
use Micka17\TypesenseBundle\Attribute\TypesenseField;

#[TypesenseIndexable(collection: 'products')]
class Product
{
    #[TypesenseField(type: 'string', sort: true)]
    private string $name;

    #[TypesenseField(type: 'float', facet: true)]
    private float $price;

    #[TypesenseField(type: 'string[]', facet: true)]
    private array $tags = [];

    #[TypesenseField(type: 'int32')]
    private int $stock;
}
```

### 3. Create collections and index data

```bash
php bin/console micka17:typesense:sync
```

### 4. Search

```php
use Micka17\TypesenseBundle\Service\FinderService;

class ProductController
{
    public function __construct(private readonly FinderService $finder) {}

    public function search(string $q): array
    {
        $result = $this->finder->search('products', [
            'q'        => $q,
            'query_by' => 'name',
            'filter_by' => 'stock:>0',
        ]);

        return $result->hits; // array of documents
    }
}
```

---

## Configuration Reference

```yaml
typesense:
    api_key: '%env(TYPESENSE_API_KEY)%'

    # --- Cluster ---
    cluster:
        enabled: false                  # true for multi-node HA setup
        nodes:
            - { host: localhost, port: 8108, protocol: http }
        read_preference: leader_only    # leader_only | follower_only | nearest
        consistency_level: 1

    # --- HTTP client ---
    http:
        timeout: 60          # seconds without any response
        num_retries: 3
        retry_interval: 1
        llm_timeout: 60      # requests that call an LLM; never retried

    # --- Entities to index ---
    indexable_entities:
        - App\Entity\Product
        - App\Entity\Category

    # --- Auto-index on Doctrine events ---
    auto_update: true

    # --- Error tracking ---
    error_tracking:
        enabled: true        # default; searches never throw, so this log is the only trace of a failure
        log_level: error
        track_node_errors: false
        node_error_fields: [host, port, error_message]

    # ── V2 Resources (Typesense 30+) ──────────────────────────────────────

    synonym_sets:
        main:
            items:
                electronics:
                    synonyms: [phone, mobile, smartphone]
                size:
                    root: large
                    synonyms: [big, huge, xl, xxl]

    curation_sets:
        featured:
            items:
                promote-iphone:
                    rule: { query: iphone }
                    includes:
                        - { id: 'product-42', position: 1 }

    presets:
        product_default:
            value:
                query_by: name,description
                per_page: 20
                sort_by: _text_match:desc

    stemming_dictionaries:
        french:
            words:
                - { word: chaussures, root: chaussure }
                - { word: couraient, root: courir }

    analytics_rules:
        popular_products:
            type: popular_queries
            collection: products
            event_type: search
            params:
                destination_collection: popular_queries   # must exist, with fields q (string) and count (int32)
                limit: 1000

    nl_search_models:
        products-nl:
            model_name: openai/gpt-4o-mini
            api_key: '%env(OPENAI_API_KEY)%'
            max_bytes: 16000                      # default
            # system_prompt: appended to the prompt Typesense generates from your schema

    conversation_models:
        support-bot:
            model_name: openai/gpt-4o-mini
            api_key: '%env(OPENAI_API_KEY)%'
            system_prompt: 'You are a helpful product assistant.'
            history_collection: conversation_store   # default; created when missing
            max_bytes: 16384                         # default

    # --- Legacy (V1 only, migrate to synonym_sets) ---
    # synonyms: []
```

---

## Attributes

### `#[TypesenseIndexable]`

Applied on the entity class. Defines the Typesense collection.

| Parameter          | Type     | Default | Description                                        |
|--------------------|----------|---------|----------------------------------------------------|
| `collection`       | string   | —       | Collection name in Typesense                       |
| `defaultSortingField` | string | —      | Field used for default sort (must be numeric; `sort` is turned on for it) |
| `normalizerMethod` | string   | —       | Custom method on the entity to build the document  |
| `indexIf`          | string   | —       | Method deciding whether the entity is indexed, see below |
| `metadata`         | array    | []      | Arbitrary metadata attached to the collection      |
| `options`          | array    | []      | Extra collection-level options (voice_query_model…)|

#### Index only some entities: `indexIf`

Name a public method without argument that returns a `bool`:

```php
#[TypesenseIndexable(collection: 'products', indexIf: 'isPubliclyVisible')]
class Product
{
    public function isPubliclyVisible(): bool
    {
        return $this->status === Status::Published && $this->deletedAt === null;
    }
}
```

When it returns `false`, the document is not indexed; if it already was, it is removed. This holds for auto-update (sync and async), `#[TypesenseTouch]` and `typesense:reindex`. After adding `indexIf` to an existing project, run `typesense:reindex` once to remove the documents that should no longer be there.

**Do not rely on it alone to protect private data.** The index follows the database, with limits:

- In sync mode, a removal that fails because Typesense is down is only logged: the document stays searchable until the next change or reindex. Async mode retries. Keep a `filter_by` for sensitive content.
- A condition that depends on the time (`publishAt <= now`) changes without any Doctrine event: schedule a `typesense:reindex`.
- A condition that depends on another entity needs `#[TypesenseTouch]` on that entity.
- `typesense:reindex` does not see the entities hidden by a Doctrine SQL filter (soft delete…), so it cannot remove their documents. Auto-update does remove them when they get hidden; for older ones, recreate the collection.

### `#[TypesenseField]`

Applied on entity properties, or on public methods for computed values. Maps them to a Typesense field.

| Parameter          | Type     | Default | Description                                        |
|--------------------|----------|---------|----------------------------------------------------|
| `type`             | string   | auto    | Typesense field type (`string`, `int32`, `float`, `bool`, `string[]`, `float[]`, …). `auto` reads the PHP type; dates become `int64`, backed enums their value |
| `name`             | string   | —       | Override the field name in the index               |
| `facet`            | bool     | false   | Enable faceting                                    |
| `sort`             | bool     | false   | Enable sorting                                     |
| `optional`         | bool     | false   | Allow null values                                  |
| `index`            | bool     | true    | Include field in the index                         |
| `getter`           | string   | —       | Method name to call instead of reading the property|
| `reference`        | string   | —       | JOIN reference, format `collection.field`          |
| `asyncReference`   | bool     | false   | Async JOIN reference                               |
| `cascadeDelete`    | bool     | false   | Delete related document on parent delete           |
| `embed`            | array    | —       | Auto-embedding config (requires `type: auto`)      |
| `numDim`           | int      | —       | Vector dimension (required for `float[]` fields)   |
| `vecDist`          | string   | —       | Vector distance metric: `cosine`, `ip`, `l2sq`     |
| `hnswParams`       | array    | —       | HNSW index parameters                              |
| `truncate`         | int      | 100     | Max characters indexed for each word: only the start of a longer word can be found (string fields only) |
| `tokenSeparators`  | string[] | []      | Custom token separators                            |
| `symbolsToIndex`   | string[] | []      | Symbols to include in the index                    |

**Examples:**

```php
// Vector field with auto-embedding
#[TypesenseField(
    type: 'float[]',
    embed: ['from' => ['name', 'description'], 'model_config' => ['model_name' => 'ts/e5-small']],
    numDim: 384,
    vecDist: 'cosine',
)]
private array $embedding;

// JOIN reference
#[TypesenseField(type: 'string', reference: 'brands.id')]
private string $brandId;

// Custom getter
#[TypesenseField(type: 'string[]', getter: 'getTagNames')]
private Collection $tags;
```

#### Computed values

On a public method without argument, the type comes from the return type, and the name from the method: `getPrice()`, `isVisible()` and `hasStock()` give `price`, `visible` and `stock`. Use `name` for another one.

```php
#[TypesenseField(sort: true, optional: true)]
public function getAverageRating(): ?float
{
    // ...
}
```

- Two fields with the same name throw an exception when the schema is generated.
- `getter` is different: it stays on a property, and only changes how its value is read.
- With `normalizerMethod`, the document comes from that method alone: the attribute only adds the field to the schema, so return its value there too.
- A value computed from a related entity needs `#[TypesenseTouch]` on that entity.

### `#[TypesenseTouch]`

Doctrine only reports the entity that changed. When a document embeds data from other entities, put this attribute on **those** entities so that their changes reindex the document:

```php
#[TypesenseTouch('product')]          // Review::$product
class Review { /* … */ }

#[TypesenseTouch('lines.product')]    // Supplier::$lines, then SupplierLine::$product
class Supplier { /* … */ }
```

The path follows Doctrine associations and loads every entity on the way: avoid it where one change would reach thousands of documents.

---

## FinderService

Inject `Micka17\TypesenseBundle\Service\FinderService` and use these methods:

### `search(string $collection, array $params): Result`

```php
$result = $finder->search('products', ['q' => 'laptop', 'query_by' => 'name']);
$result->found      // int: total matches
$result->hits       // array of documents
$result->tookMs     // int: query time
$result->facetCounts // array of facet buckets
```

Typesense refuses GET query strings over 4000 characters. Longer searches, such as a filter on many ids, are sent with a POST automatically, with the same result and the same errors.

### `searchAndPaginate(string $collection, array $params, int $page, int $perPage): Paginator`

```php
$paginator = $finder->searchAndPaginate('products', ['q' => 'laptop'], page: 2, perPage: 15);
$paginator->items        // array of documents
$paginator->total        // int
$paginator->currentPage  // int
$paginator->lastPage     // int (virtual, via property hook)
$paginator->hasNextPage  // bool
$paginator->nextPage     // ?int
```

### `multiSearch(array $searchRequests): Result[]`

```php
$results = $finder->multiSearch([
    'searches' => [
        ['collection' => 'products', 'q' => 'laptop', 'query_by' => 'name'],
        ['collection' => 'categories', 'q' => 'laptop', 'query_by' => 'name'],
    ],
]);
```

### `searchWithPreset(string $presetName, array $extra = [], ?string $collection = null): Result`

```php
// The preset stores search parameters (query_by, per_page…): give the collection.
$result = $finder->searchWithPreset('product_default', ['q' => 'laptop'], 'products');

// The preset stores a full multi-search ("searches" key).
$result = $finder->searchWithPreset('homepage');
```

### `unionSearch(array $searches, array $commonParams = []): Result` *(v30+)*

Searches multiple collections and merges results into a single ranked list. Each hit includes its `collection`.

```php
$result = $finder->unionSearch([
    ['collection' => 'books',   'q' => 'harry potter', 'query_by' => 'title'],
    ['collection' => 'movies',  'q' => 'harry potter', 'query_by' => 'title'],
], ['per_page' => 10]);
```

### `searchWithDiversification(string $collection, array $params, float $mmrLambda = 0.5, ?string $curationTags = null): Result` *(v30+)*

MMR (Maximal Marginal Relevance) diversification — reduces duplicate results. `mmrLambda = 1.0` → max relevance, `0.0` → max diversity.

```php
$result = $finder->searchWithDiversification(
    'products',
    ['q' => 'laptop', 'query_by' => 'name'],
    mmrLambda: 0.7,
    curationTags: 'diverse',
);
```

The similarity metric is defined in a curation set, in an item with a `diversity` key:

```yaml
typesense:
    curation_sets:
        diversity:
            items:
                diverse-products:
                    rule: { tags: [diverse] }
                    diversity:
                        similarity_metric:
                            - { field: tags, method: jaccard, weight: 0.7 }
                            - { field: brandId, method: equality, weight: 0.3 }
```

Attach it to the collection with `#[TypesenseIndexable(options: ['curation_sets' => ['diversity']])]`. Array fields used by the metric need `facet: true`, the others `sort: true`.

### `conversationalSearch(string $collection, array $params, string $modelId, ?string $conversationId = null): Result` *(v30+)*

RAG-style search. The model answers the query and the answer is in `$result->conversationAnswer`.

```php
$result = $finder->conversationalSearch('products', ['q' => 'best laptop for gaming', 'query_by' => 'embedding', 'exclude_fields' => 'embedding'], 'support-bot');
echo $result->conversationAnswer;   // "Based on our catalog, the ASUS ROG..."
echo $result->conversationId;       // "conv-abc123" — pass on follow-ups

// Follow-up:
$result2 = $finder->conversationalSearch('products', ['q' => 'what about battery life?', 'query_by' => 'embedding', 'exclude_fields' => 'embedding'], 'support-bot', $result->conversationId);
```

### `naturalLanguageSearch(string $collection, string $query, string $modelId, array $extra = []): Result` *(v30+)*

Translates a free-text question into structured search parameters server-side.

```php
$result = $finder->naturalLanguageSearch(
    'products',
    'laptops under 1000 euros with good battery',
    'products-nl',
    ['query_by' => 'name,description', 'per_page' => 5],
);
$result->parsedNlQuery['generated_params'];   // e.g. ['filter_by' => 'price:<1000', 'q' => '*']
$result->llmError;                            // null, or why the LLM failed
```

If the LLM answers with an error, Typesense falls back to a keyword search on the question. If it does not answer within `http.llm_timeout`, the result is empty. `llmError` is set in both cases.

---

## Commands

### Sync & maintenance

```bash
# Create the missing collections + apply all V2 resources in one shot
php bin/console micka17:typesense:sync

# Diagnose configuration vs Typesense state
php bin/console micka17:typesense:doctor

# Re-index a specific entity (paginated batches, OOM-safe)
php bin/console typesense:reindex "App\Entity\Product"
php bin/console typesense:reindex "App\Entity\Product" --batch-size=500

# Export documents as JSONL
php bin/console micka17:typesense:documents:export products
php bin/console micka17:typesense:documents:export products --output=/tmp/export.jsonl --filter-by="stock:>0"

# Update Typesense server config dynamically
php bin/console micka17:typesense:config:update cache-num-entries=1000

# Migrate V1 config → V2 YAML (dry-run, generates output)
php bin/console micka17:typesense:migrate-config
php bin/console micka17:typesense:migrate-config --output=config/packages/typesense_v2.yaml
```

### Schema diff / ALTER

Compare the live Typesense collection schema against the PHP attribute schema without recreating the collection.

```bash
# Show what would change
php bin/console micka17:typesense:schema:diff "App\Entity\Product"

# Apply the changes that keep the documents (add, drop or rebuild fields) via PATCH
php bin/console micka17:typesense:schema:diff "App\Entity\Product" --apply

# Force full recreation when field types changed (all documents will be lost)
php bin/console micka17:typesense:schema:diff "App\Entity\Product" --force-recreate
```

The command exits with code `1` (and explains why) when the diff contains changes that require `--force-recreate`: field type conflicts, collection-level metadata, or an option of the default sorting field or of an unstored field.

Every option of the fields is compared (`facet`, `optional`, `sort`, `index`, `locale`…), and the live and generated values are shown. To change an option, `--apply` drops the field and adds it back in the same request: Typesense indexes it again from the stored documents, and computes the embeddings again, at a cost with a remote model. Nested fields go in a second request, after their parent. Secrets inside `embed` are masked by Typesense, so changing only a key is not detected.

### API Keys

```bash
# List all keys (values are never shown after creation)
php bin/console micka17:typesense:keys:list

# Create a key — the value is shown ONCE, copy it immediately
php bin/console micka17:typesense:keys:create \
  --description="Search only" \
  --actions=documents:search \
  --collections=products

# Retrieve metadata for a key by ID
php bin/console micka17:typesense:keys:retrieve 42

# Delete a key (immediately revokes access)
php bin/console micka17:typesense:keys:delete 42 --yes
```

**PHP:**

```php
use Micka17\TypesenseBundle\Service\KeysManager;

// Create — returns ['id' => ..., 'value' => 'secret...'] (value only at creation)
$key = $keysManager->createKey([
    'description' => 'Search only',
    'actions'     => ['documents:search'],
    'collections' => ['products'],
]);

$keysManager->listKeys();        // ['keys' => [...]]
$keysManager->retrieveKey(42);   // ['id' => 42, 'description' => ...]
$keysManager->deleteKey(42);
```

### Aliases (zero-downtime reindex)

```bash
# Create or update an alias
php bin/console micka17:typesense:aliases:upsert products products_v2

# List all aliases
php bin/console micka17:typesense:aliases:list

# Delete an alias
php bin/console micka17:typesense:aliases:delete products
```

**PHP — atomic swap:**

```php
use Micka17\TypesenseBundle\Service\AliasManager;

$previous = $aliasManager->swapAlias('products', 'products_v2');
// $previous = 'products_v1' — the old collection, safe to delete
```

> See [docs/guides/01-zero-downtime-reindex.md](docs/guides/01-zero-downtime-reindex.md) for the full workflow.

### Resources

```bash
php bin/console micka17:typesense:synonym-sets:apply
php bin/console micka17:typesense:presets:apply
php bin/console micka17:typesense:stemming:apply
php bin/console micka17:typesense:analytics:rules:apply
php bin/console micka17:typesense:nl-search-models:apply
php bin/console micka17:typesense:conversation-models:apply
php bin/console micka17:typesense:curation-sets:apply

# List resources
php bin/console micka17:typesense:presets:list
php bin/console micka17:typesense:analytics:rules:list
# … (one :list command per resource type)

# Delete a resource
php bin/console micka17:typesense:presets:delete my-preset
php bin/console micka17:typesense:stemming:delete fr
# … (one :delete command per resource type)

# Import a stemming dictionary from file (.json or .csv)
php bin/console micka17:typesense:stemming:import fr-verbs /path/to/dict.csv
```

---

## Admin Dashboard

The bundle ships with a Bootstrap 5 admin dashboard (no Webpack required) accessible at `/admin/typesense/`.

It covers all resource types: Collections, Presets, Synonym Sets, Curation Sets, Stemming Dictionaries, Analytics Rules, NL Search Models, Conversation Models.

To enable it, ensure the bundle routes are imported:

```yaml
# config/routes.yaml
typesense_admin:
    resource: '@TypesenseBundle/config/routes.yaml'
```

Protect the prefix in your firewall as needed:

```yaml
# config/packages/security.yaml
access_control:
    - { path: ^/admin/typesense, roles: ROLE_ADMIN }
```

---

## Async Indexing (Symfony Messenger)

By default, Doctrine events (persist/update/remove) index documents **synchronously** in the same request. For large documents or high-traffic apps, switch to async mode using [Symfony Messenger](https://symfony.com/doc/current/messenger.html).

### 1. Enable async mode

```yaml
# config/packages/typesense.yaml
typesense:
    auto_update:
        enabled: true
        mode: async   # dispatches IndexDocumentMessage / DeleteDocumentMessage
```

### 2. Route the messages to a transport

```yaml
# config/packages/messenger.yaml
framework:
    messenger:
        transports:
            async: '%env(MESSENGER_TRANSPORT_DSN)%'
        routing:
            Micka17\TypesenseBundle\Messenger\IndexDocumentMessage: async
            Micka17\TypesenseBundle\Messenger\DeleteDocumentMessage: async
```

### 3. Run the worker

```bash
php bin/console messenger:consume async --time-limit=3600
```

### How it works

Changes are collected during the flush and sent once it has succeeded, in both modes:

| Change | Message dispatched (async) |
|---|---|
| Entity created or updated, association changed, `#[TypesenseTouch]` | `IndexDocumentMessage(entityClass, entityId)` |
| Entity removed | `DeleteDocumentMessage(collectionName, documentId)` |

- A flush that fails sends nothing. Inside an explicit `beginTransaction()`, documents are sent at the flush, before your `commit()`.
- A Typesense failure never breaks the flush: it is logged, and the document stays stale until the next change or `typesense:reindex`. In async mode Messenger retries instead.
- Sync mode indexes the objects in memory: keep both sides of your associations up to date (`$product->addReview($review)`).
- DQL/SQL bulk updates do not trigger Doctrine events: run `typesense:reindex` after them.

The handler re-fetches the entity from the database before normalizing, so you always index the freshest data. If the entity was deleted between dispatch and handling, the handler silently skips it.

> **Note:** `auto_update: true` (the default) is equivalent to `{enabled: true, mode: sync}` — no migration needed.

---

## V1 → V2 Migration Guide

> Run `php bin/console micka17:typesense:migrate-config` to detect issues automatically.

### Breaking changes

| Area | V1 | V2 |
|------|----|----|
| PHP | ≥8.1 | **≥8.5** |
| Typesense Server | 26–29 | **≥30** |
| typesense-php | ^5.0 | **^6.0** |
| Global synonyms | `typesense.synonyms` | `typesense.synonym_sets` |
| Client property | `$client->synonyms` | `$client->synonymSets` |
| `Result` | getters (`getFound()`, `getHits()`) | **public readonly properties** (`$result->found`, `$result->hits`) |
| `Paginator` | getters (`getLastPage()`) | **virtual property hooks** (`$paginator->lastPage`) |

### Step 1 — Upgrade PHP and dependencies

```bash
# Requires PHP 8.5+
composer require micka-17/typesense-bundle:^2.0
```

### Step 2 — Migrate global synonyms

**Before (V1):**
```yaml
typesense:
    synonyms:
        - { id: size-synonyms, synonyms: [large, big, huge] }
```

**After (V2):**
```yaml
typesense:
    synonym_sets:
        my-global-set:
            items:
                size-synonyms:
                    synonyms: [large, big, huge]
```

### Step 3 — Update API key scopes

If your Typesense API keys include `synonyms:*`, replace with `synonym_sets:*`.

### Step 4 — Update Result / Paginator usage

```php
// V1
$result->getFound();
$result->getHits();
$paginator->getLastPage();
$paginator->getItems();

// V2
$result->found;
$result->hits;
$paginator->lastPage;
$paginator->items;
```

### Step 5 — Migrate collection overrides to curation_sets

Collection-level overrides (`/collections/{name}/overrides`) still work in Typesense 30 but the new recommended approach uses global `curation_sets`. Migrate progressively:

```yaml
typesense:
    curation_sets:
        my-set:
            items:
                promote-best:
                    rule: { query: laptop }
                    includes:
                        - { id: 'product-1', position: 1 }
```

### Step 6 — Re-sync

```bash
php bin/console micka17:typesense:sync
php bin/console micka17:typesense:doctor
```

---

## Advanced Guides

| Guide | Description |
|---|---|
| [Zero-downtime reindex](docs/guides/01-zero-downtime-reindex.md) | Alias workflow — swap collections without search interruption |
| [Vector search & auto-embedding](docs/guides/02-vector-search-auto-embedding.md) | Built-in models, OpenAI, hybrid search, MMR diversification |
| [Conversational RAG search](docs/guides/03-conversational-rag-search.md) | Multi-turn chat with LLM-generated answers from your data |
| [Analytics pipeline](docs/guides/04-analytics-pipeline.md) | Track queries, clicks, and build a popular-searches feed |
| [Search-as-you-type](docs/guides/05-search-as-you-type.md) | Autocomplete UI with a Symfony JSON endpoint (~20 lines JS) |
| [Search parameters reference](docs/reference/search-parameters.md) | All Typesense search parameters including V30+ additions |

---

## Upgrading to 2.2

Nothing changes in the API. Two fixes can show up in `micka17:typesense:schema:diff`, so run it after upgrading:

- It now compares every option of the fields and may report old differences.
- `truncate` now takes effect: before, Typesense ignored it.

Then `--apply`, or recreate the collection if the command asks for it.

## Upgrading to 2.1

- `searchWithDiversification()`: the `mmrEmbeddingField` argument, which Typesense never supported, is replaced by `curationTags`.
- `error_tracking.enabled` is now `true` by default.
- The API key now comes from `typesense.api_key`. The `TYPESENSE_API_KEY` variable is no longer read on its own.
- `AutoUpdateListener` listens to `onFlush`/`postFlush` instead of `preRemove`, and needs a logger as 4th argument if you build it yourself.

---

## Contributing

Pull requests are welcome. Please run the test suite and PHPStan before submitting:

```bash
composer test      # vendor/bin/phpunit
composer phpstan   # vendor/bin/phpstan analyse --memory-limit=512M
```

Some tests need a real server, and are skipped without it:

```bash
docker run --rm -p 8108:8108 typesense/typesense:30.2 --data-dir /tmp --api-key=xyz
TYPESENSE_TEST_HOST=localhost composer test
```

All tests must pass and PHPStan level 6 must report 0 errors.

## License

MIT — see [LICENSE](LICENSE).
