<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Typesense\ApiCall;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;
use Typesense\FilterBy;

class TypesenseClient
{
    /** Typesense rejects longer GET query strings, measured once URL-encoded. */
    private const MAX_QUERY_STRING = 4000;

    /** Typesense only accepts these in the query string of a multi-search, with the question ("q"). */
    private const CONVERSATION_PARAMS = ['conversation', 'conversation_model_id', 'conversation_id'];

    private readonly Client $client;
    /** Same nodes, but with the LLM timeout and no retry: an LLM call is slow and billed. */
    private readonly Client $llmClient;
    private readonly bool $clusterEnabled;

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param float $timeout    Seconds without any response before a request is given up.
     * @param float $llmTimeout Same limit for requests where Typesense calls an LLM.
     */
    public function __construct(
        string $apiKey,
        array $nodes,
        string $readPreference = 'leader_only',
        int $consistencyLevel = 1,
        bool $clusterEnabled = false,
        float $timeout = 60.0,
        int $numRetries = 3,
        float $retryInterval = 1.0,
        float $llmTimeout = 60.0,
    ) {
        $config = [
            'api_key' => $apiKey,
            'nodes' => array_map(static fn(array $node) => [
                'host' => $node['host'],
                'port' => (int) $node['port'],
                'protocol' => $node['protocol'],
                'role' => $node['role'],
            ], $nodes),
            'read_preference' => $readPreference,
            'consistency_level' => $consistencyLevel,
            'retry_interval_seconds' => $retryInterval,
        ];
        // typesense-php ignores connection_timeout_seconds: the timeout must be set on the HTTP client.
        $this->client = new Client($config + [
            'num_retries' => $numRetries,
            'client' => new Psr18Client(HttpClient::create(['timeout' => $timeout])),
        ]);
        $this->llmClient = new Client($config + [
            'num_retries' => 0,
            'client' => new Psr18Client(HttpClient::create(['timeout' => $llmTimeout])),
        ]);
        $this->clusterEnabled = $clusterEnabled;
    }

    // Collections

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function createCollection(array $schema): array
    {
        return $this->withRetry(fn() => $this->client->collections->create($schema));
    }

    /**
     * Update a collection schema via PATCH (add/drop fields).
     * Each entry is either a field definition or ['name' => '...', 'drop' => true].
     * @param array<int, array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public function updateCollection(string $collectionName, array $fields): array
    {
        return $this->client->collections[$collectionName]->update(['fields' => $fields]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteCollection(string $collectionName): array
    {
        return $this->withRetry(function () use ($collectionName) {
            try {
                return $this->client->collections[$collectionName]->delete();
            } catch (ObjectNotFound) {
                return ['success' => true];
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveCollection(string $collectionName): array
    {
        return $this->client->collections[$collectionName]->retrieve();
    }

    public function collectionExists(string $collectionName): bool
    {
        try {
            $this->retrieveCollection($collectionName);
            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }

    // Documents

    /**
     * @param array<int, array<string, mixed>> $documents
     * @param array<string, mixed>             $options
     * @return array<int, array<string, mixed>>
     */
    public function importDocuments(string $collectionName, array $documents, array $options = ['action' => 'upsert']): array
    {
        $results = [];
        foreach (array_chunk($documents, 100) as $batch) {
            $results = array_merge(
                $results,
                $this->client->collections[$collectionName]->documents->import($batch, $options),
            );
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function createOrUpdateDocument(string $collectionName, array $document): array
    {
        return $this->client->collections[$collectionName]->documents->upsert($document);
    }

    /**
     * Deleting a document that is already gone is not an error.
     *
     * @return array<string, mixed>
     */
    public function deleteDocument(string $collectionName, string $documentId): array
    {
        try {
            return $this->client->collections[$collectionName]->documents[$documentId]->delete();
        } catch (ObjectNotFound) {
            return ['id' => $documentId];
        }
    }

    /**
     * Deletes documents by id. Ids missing from the collection are ignored.
     *
     * @param list<string> $documentIds
     * @return int Number of documents actually deleted
     */
    public function deleteDocuments(string $collectionName, array $documentIds): int
    {
        $deleted = 0;
        // The filter travels in the query string, limited to 4000 characters.
        foreach (array_chunk($documentIds, 25) as $ids) {
            $filter = 'id:[' . implode(',', array_map(FilterBy::escape(...), $ids)) . ']';
            $response = $this->client->collections[$collectionName]->documents->delete(['filter_by' => $filter]);
            $deleted += $response['num_deleted'] ?? 0;
        }

        return $deleted;
    }

    /**
     * Export all documents as a JSONL string (one JSON object per line).
     * @param array<string, mixed> $queryParams  e.g. ['filter_by' => 'stock:>0', 'include_fields' => 'id,name']
     */
    public function exportDocuments(string $collectionName, array $queryParams = []): string
    {
        return $this->client->collections[$collectionName]->documents->export($queryParams);
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveDocument(string $collectionName, string $documentId): array
    {
        return $this->client->collections[$collectionName]->documents[$documentId]->retrieve();
    }

    public function documentExists(string $collectionName, string $documentId): bool
    {
        try {
            $this->retrieveDocument($collectionName, $documentId);
            return true;
        } catch (ObjectNotFound) {
            return false;
        }
    }

    // Search

    /**
     * Parameters too long for a GET request (a filter on many ids…) are sent with a POST instead.
     *
     * @param array<string, mixed> $searchParameters
     * @return array<string, mixed>
     */
    public function search(string $collectionName, array $searchParameters): array
    {
        $client = $this->usesLlm($searchParameters) ? $this->llmClient : $this->client;

        if (strlen(http_build_query($searchParameters)) >= self::MAX_QUERY_STRING) {
            return $this->searchByPost($client, $collectionName, $searchParameters);
        }

        return $client->collections[$collectionName]->documents->search($searchParameters);
    }

    /**
     * @param array<string, mixed> $searchRequests
     * @param array<string, mixed> $queryParameters
     * @return array<string, mixed>
     */
    public function multiSearch(array $searchRequests, array $queryParameters = []): array
    {
        $usesLlm = $this->usesLlm($queryParameters)
            || array_any($searchRequests['searches'] ?? [], fn(array $search) => $this->usesLlm($search));

        return ($usesLlm ? $this->llmClient : $this->client)->multiSearch->perform($searchRequests, $queryParameters);
    }

    // Synonym Sets

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function upsertSynonymSet(string $name, array $config): array
    {
        return $this->client->synonymSets->upsert($name, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function listSynonymSets(): array
    {
        return $this->client->synonymSets->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveSynonymSet(string $name): array
    {
        return $this->client->synonymSets[$name]->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSynonymSet(string $name): array
    {
        return $this->client->synonymSets[$name]->delete();
    }

    // Curation Sets

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function upsertCurationSet(string $name, array $config): array
    {
        return $this->client->curationSets->upsert($name, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function listCurationSets(): array
    {
        return $this->client->curationSets->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveCurationSet(string $name): array
    {
        return $this->client->curationSets[$name]->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteCurationSet(string $name): array
    {
        return $this->client->curationSets[$name]->delete();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function upsertCurationSetItem(string $setName, string $itemId, array $config): array
    {
        return $this->client->curationSets[$setName]->getItems()[$itemId]->upsert($config);
    }

    /**
     * @return array<string, mixed>
     */
    public function listCurationSetItems(string $setName): array
    {
        return $this->client->curationSets[$setName]->getItems()->retrieve();
    }

    // Presets

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function upsertPreset(string $name, array $config): array
    {
        return $this->client->presets->upsert($name, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function listPresets(): array
    {
        return $this->client->presets->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrievePreset(string $name): array
    {
        return $this->client->presets[$name]->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function deletePreset(string $name): array
    {
        return $this->client->presets[$name]->delete();
    }

    /**
     * Runs a preset that stores a full multi-search ("searches" key).
     * $extraParams are common parameters, applied to every search of the preset.
     *
     * @param array<string, mixed> $extraParams
     * @return array<string, mixed>
     */
    public function searchWithPreset(string $name, array $extraParams = []): array
    {
        return $this->multiSearch([], ['preset' => $name] + $extraParams);
    }

    // Stemming

    /**
     * @param array<mixed>|string $words
     * @return array<string, mixed>|string
     */
    public function upsertStemmingDictionary(string $name, array|string $words): array|string
    {
        return $this->client->stemming->dictionaries()->upsert($name, $words);
    }

    /**
     * @return array<string, mixed>
     */
    public function listStemmingDictionaries(): array
    {
        return $this->client->stemming->dictionaries()->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveStemmingDictionary(string $name): array
    {
        return $this->client->stemming->dictionaries()[$name]->retrieve();
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteStemmingDictionary(string $name): array
    {
        // typesense-php has no delete() on StemmingDictionary.
        return $this->apiCall()->delete('/stemming/dictionaries/' . rawurlencode($name));
    }

    // Analytics

    /**
     * @param array<mixed> $rules
     * @return array<string, mixed>
     */
    public function createAnalyticsRules(array $rules): array
    {
        return $this->client->analytics->rules()->create($rules);
    }

    /** @return array<string, mixed> */
    public function listAnalyticsRules(): array
    {
        return $this->client->analytics->rules()->retrieve();
    }

    /** @return array<string, mixed> */
    public function retrieveAnalyticsRule(string $name): array
    {
        return $this->client->analytics->rules()[$name]->retrieve();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateAnalyticsRule(string $name, array $config): array
    {
        return $this->client->analytics->rules()[$name]->update($config);
    }

    /** @return array<string, mixed> */
    public function deleteAnalyticsRule(string $name): array
    {
        return $this->client->analytics->rules()[$name]->delete();
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function createAnalyticsEvent(array $event): array
    {
        return $this->client->analytics->events()->create($event);
    }

    // Natural Language Search

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function createNlSearchModel(array $config): array
    {
        return $this->llmClient->nlSearchModels->create($config);
    }

    /** @return array<string, mixed> */
    public function listNlSearchModels(): array
    {
        return $this->client->nlSearchModels->retrieve();
    }

    /** @return array<string, mixed> */
    public function retrieveNlSearchModel(string $id): array
    {
        return $this->client->nlSearchModels[$id]->retrieve();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateNlSearchModel(string $id, array $config): array
    {
        return $this->llmClient->nlSearchModels[$id]->update($config);
    }

    /** @return array<string, mixed> */
    public function deleteNlSearchModel(string $id): array
    {
        return $this->client->nlSearchModels[$id]->delete();
    }

    // Conversations

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function createConversationModel(array $config): array
    {
        return $this->llmClient->conversations->getModels()->create($config);
    }

    /** @return array<string, mixed> */
    public function listConversationModels(): array
    {
        return $this->client->conversations->getModels()->retrieve();
    }

    /** @return array<string, mixed> */
    public function retrieveConversationModel(string $id): array
    {
        return $this->client->conversations->getModels()[$id]->retrieve();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateConversationModel(string $id, array $config): array
    {
        return $this->llmClient->conversations->getModels()[$id]->update($config);
    }

    /** @return array<string, mixed> */
    public function deleteConversationModel(string $id): array
    {
        return $this->client->conversations->getModels()[$id]->delete();
    }

    // API Keys

    /**
     * @param array<string, mixed> $config  e.g. ['description' => '...', 'actions' => [...], 'collections' => [...]]
     * @return array<string, mixed>  Contains 'value' key — only returned at creation time.
     */
    public function createKey(array $config): array
    {
        return $this->client->keys->create($config);
    }

    /** @return array<string, mixed> */
    public function listKeys(): array
    {
        return $this->client->keys->retrieve();
    }

    /** @return array<string, mixed> */
    public function retrieveKey(int $id): array
    {
        return $this->client->keys[(string) $id]->retrieve();
    }

    /** @return array<string, mixed> */
    public function deleteKey(int $id): array
    {
        return $this->client->keys[(string) $id]->delete();
    }

    // Aliases

    /** @return array<string, mixed> */
    public function upsertAlias(string $name, string $collectionName): array
    {
        return $this->client->aliases->upsert($name, ['collection_name' => $collectionName]);
    }

    /** @return array<string, mixed> */
    public function listAliases(): array
    {
        return $this->client->aliases->retrieve();
    }

    /** @return array<string, mixed> */
    public function retrieveAlias(string $name): array
    {
        return $this->client->aliases[$name]->retrieve();
    }

    /** @return array<string, mixed> */
    public function deleteAlias(string $name): array
    {
        return $this->client->aliases[$name]->delete();
    }

    // Infrastructure

    /**
     * Dynamically update Typesense server configuration (e.g. cache-num-entries).
     * @param array<string, int|string|bool> $params  e.g. ['cache-num-entries' => 1000]
     * @return array<string, mixed>
     */
    public function updateConfig(array $params): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->apiCall()->post('/config', $params);

        return $result;
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        return $this->client->health->retrieve();
    }

    /** @return array<string, mixed> */
    public function debug(): array
    {
        return $this->client->debug->retrieve();
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function isClusterEnabled(): bool
    {
        return $this->clusterEnabled;
    }

    /**
     * Same response and same exceptions as a GET search.
     *
     * @param array<string, mixed> $searchParameters
     * @return array<string, mixed>
     */
    private function searchByPost(Client $client, string $collectionName, array $searchParameters): array
    {
        $queryParameters = [];
        if (filter_var($searchParameters['conversation'] ?? false, FILTER_VALIDATE_BOOL)) {
            $queryParameters = array_intersect_key($searchParameters, array_flip(['q', ...self::CONVERSATION_PARAMS]));
            $searchParameters = array_diff_key($searchParameters, $queryParameters);
        }

        $response = $client->multiSearch->perform(
            ['searches' => [['collection' => $collectionName] + $searchParameters]],
            $queryParameters,
        );
        $result = $response['results'][0] ?? [];

        // A multi-search answers 200 and puts the error of each search in its result.
        if (isset($result['error'])) {
            throw $this->apiCall()->getException((int) ($result['code'] ?? 0))->setMessage($result['error']);
        }

        if (isset($response['conversation'])) {
            $result['conversation'] = $response['conversation'];
        }

        return $result;
    }

    /** Reaches the private ApiCall, for the endpoints that typesense-php does not cover. */
    private function apiCall(): ApiCall
    {
        /** @var ApiCall $apiCall */
        $apiCall = new \ReflectionProperty(Client::class, 'apiCall')->getValue($this->client);

        return $apiCall;
    }

    /** @param array<string, mixed> $params */
    private function usesLlm(array $params): bool
    {
        return filter_var($params['nl_query'] ?? false, FILTER_VALIDATE_BOOL)
            || filter_var($params['conversation'] ?? false, FILTER_VALIDATE_BOOL);
    }

    /** @return array<string, mixed> */
    private function withRetry(callable $fn): array
    {
        $delay = 1_000_000;
        for ($i = 0; $i < 3; $i++) {
            try {
                return $fn();
            } catch (\Exception $e) {
                // A 4xx answer will not change: the collection already exists, the schema is invalid…
                $isClientError = $e instanceof TypesenseClientError && $e->getCode() >= 400 && $e->getCode() < 500;
                if ($i === 2 || $isClientError) {
                    throw $e;
                }
                usleep($delay);
                $delay *= 2;
            }
        }

        throw new \RuntimeException('Unreachable');
    }
}
