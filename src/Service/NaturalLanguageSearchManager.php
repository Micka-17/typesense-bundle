<?php

declare(strict_types=1);

namespace Micka17\TypesenseBundle\Service;

use Typesense\Exceptions\ObjectAlreadyExists;

class NaturalLanguageSearchManager
{
    /** Required by Typesense at model creation. */
    private const DEFAULT_MAX_BYTES = 16000;

    public function __construct(private readonly TypesenseClient $client) {}

    /**
     * Creates the configured models, or updates those that already exist.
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

            try {
                $results[$id] = $this->client->createNlSearchModel($config);
            } catch (ObjectAlreadyExists) {
                $results[$id] = $this->client->updateNlSearchModel($config['id'], array_diff_key($config, ['id' => true]));
            }
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    public function listModels(): array
    {
        return $this->client->listNlSearchModels();
    }

    /**
     * @return array<string, mixed>
     */
    public function retrieveModel(string $id): array
    {
        return $this->client->retrieveNlSearchModel($id);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function updateModel(string $id, array $config): array
    {
        return $this->client->updateNlSearchModel($id, $config);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteModel(string $id): array
    {
        return $this->client->deleteNlSearchModel($id);
    }
}
