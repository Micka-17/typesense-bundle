<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Typesense\Exceptions\ObjectAlreadyExists;

class ConversationManager
{
    /** Required by Typesense at model creation. */
    private const DEFAULT_MAX_BYTES = 16384;
    private const DEFAULT_HISTORY_COLLECTION = 'conversation_store';

    public function __construct(private readonly TypesenseClient $client) {}

    /**
     * Creates the configured models, or updates those that already exist.
     * The collection holding the conversation history is created when missing.
     *
     * @param array<string, array<string, mixed>> $models
     * @return array<string, mixed>
     */
    public function applyConfiguredModels(array $models): array
    {
        $results = [];
        foreach ($models as $id => $config) {
            $config['id'] ??= (string) $id;
            $config['max_bytes'] ??= self::DEFAULT_MAX_BYTES;
            $config['history_collection'] ??= self::DEFAULT_HISTORY_COLLECTION;
            $this->ensureHistoryCollection($config['history_collection']);

            try {
                $results[$id] = $this->client->createConversationModel($config);
            } catch (ObjectAlreadyExists) {
                $results[$id] = $this->client->updateConversationModel($config['id'], array_diff_key($config, ['id' => true]));
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function listModels(): array
    {
        return $this->client->listConversationModels();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveModel(string $id): array
    {
        return $this->client->retrieveConversationModel($id);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateModel(string $id, array $config): array
    {
        return $this->client->updateConversationModel($id, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteModel(string $id): array
    {
        return $this->client->deleteConversationModel($id);
    }

    /** Typesense fills this collection itself, but requires it to exist with this exact schema. */
    private function ensureHistoryCollection(string $name): void
    {
        if ($this->client->collectionExists($name)) {
            return;
        }

        $this->client->createCollection([
            'name' => $name,
            'fields' => [
                ['name' => 'conversation_id', 'type' => 'string'],
                ['name' => 'model_id', 'type' => 'string'],
                ['name' => 'timestamp', 'type' => 'int32'],
                ['name' => 'role', 'type' => 'string', 'index' => false],
                ['name' => 'message', 'type' => 'string', 'index' => false],
            ],
        ]);
    }
}
