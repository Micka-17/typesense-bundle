<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Micka17\TypesenseBundle\Dto\Paginator;
use Micka17\TypesenseBundle\Dto\Result;
use Exception;

class FinderService
{
    public function __construct(
        private readonly TypesenseClient $client,
        private readonly TypesenseErrorTracker $errorTracker,
    ) {}

    // --- Core search ---

    /**
     * @param array<string, mixed> $searchParameters
     */
    public function search(string $collectionName, array $searchParameters): Result
    {
        try {
            $result = Result::fromApiResponse(
                $this->client->search($collectionName, $searchParameters),
            );

            if ($result->llmError !== null) {
                $this->errorTracker->trackError('Typesense LLM call failed: ' . $result->llmError, ['collection' => $collectionName]);
            }

            return $result;
        } catch (Exception $e) {
            $this->errorTracker->trackError('Typesense search failed.', ['collection' => $collectionName], $e);

            // Let the caller tell a failed LLM search from a search without results.
            return Result::fromApiResponse(match (true) {
                ($searchParameters['nl_query'] ?? false) === true => ['parsed_nl_query' => ['error' => $e->getMessage()]],
                ($searchParameters['conversation'] ?? false) === true => ['conversation' => ['error' => $e->getMessage()]],
                default => [],
            });
        }
    }

    /**
     * @param array<string, mixed> $searchParameters
     */
    public function searchAndPaginate(string $collectionName, array $searchParameters, int $page = 1, int $perPage = 10): Paginator
    {
        $result = $this->search($collectionName, array_merge($searchParameters, [
            'page' => $page,
            'per_page' => $perPage,
        ]));

        return new Paginator(
            items: $result->hits,
            currentPage: $page,
            perPage: $perPage,
            total: $result->found,
        );
    }

    // --- Multi-search ---

    /**
     * "common_search_params" apply to every search (per_page, filter_by…).
     *
     * @param array{searches: array<array<string, mixed>>, common_search_params?: array<string, mixed>} $searchRequests
     * @return Result[]
     */
    public function multiSearch(array $searchRequests): array
    {
        try {
            // Typesense only reads common parameters from the query string.
            $commonParams = $searchRequests['common_search_params'] ?? [];
            unset($searchRequests['common_search_params']);

            $raw = $this->client->multiSearch($searchRequests, $commonParams);

            return array_map($this->multiSearchResult(...), $raw['results'] ?? []);
        } catch (Exception $e) {
            $this->errorTracker->trackError('Typesense multi-search failed.', [], $e);

            return [];
        }
    }

    /**
     * A multi-search answers 200 even when a search failed: the error is in its result.
     *
     * @param array<string, mixed> $result
     */
    private function multiSearchResult(array $result): Result
    {
        if (isset($result['error'])) {
            $this->errorTracker->trackError('Typesense multi-search failed: ' . $result['error'], ['code' => $result['code'] ?? null]);
        }

        return Result::fromApiResponse($result);
    }

    // --- Preset search ---

    /**
     * Pass $collectionName when the preset stores search parameters (query_by, per_page…).
     * Leave it out when the preset stores a full multi-search ("searches" key): the first result is returned.
     *
     * @param array<string, mixed> $extraParams
     */
    public function searchWithPreset(string $presetName, array $extraParams = [], ?string $collectionName = null): Result
    {
        if ($collectionName !== null) {
            return $this->search($collectionName, ['preset' => $presetName] + $extraParams);
        }

        try {
            $raw = $this->client->searchWithPreset($presetName, $extraParams);

            return $this->multiSearchResult($raw['results'][0] ?? $raw);
        } catch (Exception $e) {
            $this->errorTracker->trackError('Typesense preset search failed.', ['preset' => $presetName], $e);

            return Result::fromApiResponse([]);
        }
    }

    // --- Union search (v30+) ---

    /**
     * Search across multiple collections and merge results into a single Result.
     *
     * Each hit in the result includes a `collection` key identifying its source collection.
     *
     * @param array<array<string, mixed>> $searches  Per-collection search configs, each must include 'collection' and 'q'.
     * @param array<string, mixed>        $commonParams  Shared params applied to all searches (e.g. per_page, filter_by).
     */
    public function unionSearch(array $searches, array $commonParams = []): Result
    {
        try {
            // "union" is only read from the body, common parameters only from the query string.
            return $this->multiSearchResult(
                $this->client->multiSearch(['union' => true, 'searches' => $searches], $commonParams),
            );
        } catch (Exception $e) {
            $this->errorTracker->trackError('Typesense union search failed.', [], $e);

            return Result::fromApiResponse([]);
        }
    }

    // --- MMR diversification (v30+) ---

    /**
     * Search with MMR (Maximal Marginal Relevance) diversification.
     *
     * The similarity metric lives in a curation set attached to the collection, in an item with
     * a "diversity" key. Without a matching item, Typesense ignores the lambda.
     *
     * @param array<string, mixed> $searchParameters
     * @param float       $mmrLambda     Balance between relevance (1.0) and diversity (0.0).
     * @param string|null $curationTags  Tags of the curation item to trigger; null when it matches on the query or filter.
     */
    public function searchWithDiversification(
        string $collectionName,
        array $searchParameters,
        float $mmrLambda = 0.5,
        ?string $curationTags = null,
    ): Result {
        $searchParameters['diversity_lambda'] = $mmrLambda;

        if ($curationTags !== null) {
            $searchParameters['curation_tags'] = $curationTags;
        }

        return $this->search($collectionName, $searchParameters);
    }

    // --- Conversational / RAG search (v30+) ---

    /**
     * RAG-style search: Typesense answers the query using a conversation model.
     *
     * Returns a Result with $result->conversationAnswer and $result->conversationId
     * populated. Pass the returned conversationId as $conversationId on follow-up
     * queries to maintain context.
     *
     * $searchParameters must include 'q' and 'query_by', ideally an auto-embedding field
     * (then exclude it with 'exclude_fields', or its numbers fill the LLM context).
     *
     * @param array<string, mixed> $searchParameters
     * @param string      $conversationModelId  ID of the conversation model configured in Typesense.
     * @param string|null $conversationId       ID of an existing conversation to continue (optional).
     */
    public function conversationalSearch(
        string $collectionName,
        array $searchParameters,
        string $conversationModelId,
        ?string $conversationId = null,
    ): Result {
        $searchParameters['conversation'] = true;
        $searchParameters['conversation_model_id'] = $conversationModelId;

        if ($conversationId !== null) {
            $searchParameters['conversation_id'] = $conversationId;
        }

        return $this->search($collectionName, $searchParameters);
    }

    // --- Natural language search (v30+) ---

    /**
     * Search using a natural language query processed by an NL search model.
     *
     * Typesense translates $query into structured search parameters server-side, readable in
     * $result->parsedNlQuery. If the LLM fails, Typesense falls back to a keyword search on
     * $query and the reason is in $result->llmError.
     *
     * @param string               $nlSearchModelId  ID of the NL search model configured in Typesense.
     * @param array<string, mixed> $extraParams      Additional raw search parameters (filter_by, per_page, …). 'query_by' is required.
     */
    public function naturalLanguageSearch(
        string $collectionName,
        string $query,
        string $nlSearchModelId,
        array $extraParams = [],
    ): Result {
        $params = array_merge($extraParams, [
            'q' => $query,
            'nl_query' => true,
            'nl_model_id' => $nlSearchModelId,
        ]);

        return $this->search($collectionName, $params);
    }
}
