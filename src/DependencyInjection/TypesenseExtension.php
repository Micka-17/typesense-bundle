<?php

namespace Micka17\TypesenseBundle\DependencyInjection;

use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

class TypesenseExtension extends Extension implements PrependExtensionInterface
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.yaml');

        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('typesense.api_key', $config['api_key']);
        
        $container->setParameter('typesense.cluster.enabled', $config['cluster']['enabled']);
        $container->setParameter('typesense.cluster.read_preference', $config['cluster']['read_preference']);
        $container->setParameter('typesense.cluster.consistency_level', $config['cluster']['consistency_level']);
        $container->setParameter('typesense.cluster.nodes', $config['cluster']['nodes']);
        
        if (!$config['cluster']['enabled']) {
            $container->setParameter('typesense.nodes', [
                [
                    'host' => $config['cluster']['nodes'][0]['host'],
                    'port' => $config['cluster']['nodes'][0]['port'],
                    'protocol' => $config['cluster']['nodes'][0]['protocol'],
                    'role' => $config['cluster']['nodes'][0]['role']
                ]
            ]);
        }

        $container->setParameter('typesense.http.timeout', $config['http']['timeout']);
        $container->setParameter('typesense.http.num_retries', $config['http']['num_retries']);
        $container->setParameter('typesense.http.retry_interval', $config['http']['retry_interval']);
        $container->setParameter('typesense.http.llm_timeout', $config['http']['llm_timeout']);

        $container->setParameter('typesense.auto_update.enabled', $config['auto_update']['enabled']);
        $container->setParameter('typesense.auto_update.async', $config['auto_update']['mode'] === 'async');
        $container->setParameter('typesense.indexable_entities', $config['indexable_entities']);
        
        $container->setParameter('typesense.error_tracking.enabled', $config['error_tracking']['enabled']);
        $container->setParameter('typesense.error_tracking.log_level', $config['error_tracking']['log_level']);
        $container->setParameter('typesense.error_tracking.track_node_errors', $config['error_tracking']['track_node_errors']);
        $container->setParameter('typesense.error_tracking.node_error_fields', $config['error_tracking']['node_error_fields']);

        $container->setParameter('typesense.synonyms', $config['synonyms']);
        $container->setParameter('typesense.synonym_sets', $config['synonym_sets']);
        $container->setParameter('typesense.curation_sets', $config['curation_sets']);
        $container->setParameter('typesense.presets', $config['presets']);
        $container->setParameter('typesense.stemming_dictionaries', $config['stemming_dictionaries']);
        $container->setParameter('typesense.analytics_rules', $config['analytics_rules']);
        $container->setParameter('typesense.nl_search_models', $config['nl_search_models']);
        $container->setParameter('typesense.conversation_models', $config['conversation_models']);
    }

    public function prepend(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('twig')) {
            return;
        }

        $container->prependExtensionConfig('twig', [
            'paths' => [
                __DIR__.'/../../templates' => 'Micka17Typesense',
            ],
        ]);
    }
}
