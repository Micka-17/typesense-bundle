<?php

namespace Micka17\TypesenseBundle\Tests\Service;

use Micka17\TypesenseBundle\Service\NaturalLanguageSearchManager;
use Micka17\TypesenseBundle\Service\TypesenseClient;
use PHPUnit\Framework\TestCase;
use Typesense\Exceptions\ObjectAlreadyExists;

class NaturalLanguageSearchManagerTest extends TestCase
{
    public function testApplyConfiguredModelsInjectsModelId(): void
    {
        $client = $this->createMock(TypesenseClient::class);
        $manager = new NaturalLanguageSearchManager($client);

        $client->expects($this->once())
            ->method('createNlSearchModel')
            ->with(['model_name' => 'openai/gpt-4o-mini', 'id' => 'products-nl', 'max_bytes' => 16000])
            ->willReturn(['id' => 'products-nl']);

        $this->assertSame(['products-nl' => ['id' => 'products-nl']], $manager->applyConfiguredModels([
            'products-nl' => ['model_name' => 'openai/gpt-4o-mini'],
        ]));
    }

    public function testApplyConfiguredModelsUpdatesExistingModel(): void
    {
        $client = $this->createMock(TypesenseClient::class);
        $client->expects($this->once())
            ->method('createNlSearchModel')
            ->willThrowException(new ObjectAlreadyExists());
        $client->expects($this->once())
            ->method('updateNlSearchModel')
            ->with('products-nl', ['model_name' => 'openai/gpt-4o-mini', 'max_bytes' => 8000])
            ->willReturn(['id' => 'products-nl']);

        new NaturalLanguageSearchManager($client)->applyConfiguredModels([
            'products-nl' => ['model_name' => 'openai/gpt-4o-mini', 'max_bytes' => 8000],
        ]);
    }
}
