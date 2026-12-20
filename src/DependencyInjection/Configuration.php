<?php

namespace Micka17\TypesenseBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('typesense');

        $rootNode = $treeBuilder->getRootNode();

        $rootNode
            ->children()
                ->scalarNode('api_key')->isRequired()->end()
                ->arrayNode('auto_update')
                    ->beforeNormalization()
                        ->always(static function (mixed $v): array {
                            if (is_bool($v)) {
                                return ['enabled' => $v, 'mode' => 'sync'];
                            }
                            return is_array($v) ? $v : ['enabled' => true, 'mode' => 'sync'];
                        })
                    ->end()
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('mode')
                            ->defaultValue('sync')
                            ->validate()
                                ->ifNotInArray(['sync', 'async'])
                                ->thenInvalid('auto_update.mode must be "sync" or "async"')
                            ->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('http')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->floatNode('timeout')
                            ->info('Seconds without any response before a request is given up.')
                            ->defaultValue(60.0)->min(0.1)
                        ->end()
                        ->integerNode('num_retries')->defaultValue(3)->min(0)->end()
                        ->floatNode('retry_interval')->defaultValue(1.0)->min(0)->end()
                        ->floatNode('llm_timeout')
                            ->info('Same as timeout, for requests that call an LLM. They are never retried.')
                            ->defaultValue(60.0)->min(0.1)
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('error_tracking')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultTrue()->end()
                        ->scalarNode('log_level')
                            ->defaultValue('error')
                            ->validate()
                                ->ifNotInArray(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
                                ->thenInvalid('Le niveau de log doit être un niveau valide')
                            ->end()
                        ->end()
                        ->booleanNode('track_node_errors')->defaultTrue()->end()
                        ->arrayNode('node_error_fields')
                            ->scalarPrototype()
                                ->validate()
                                    ->ifNotInArray(['host', 'port', 'protocol', 'role', 'error_message', 'error_code', 'timestamp'])
                                    ->thenInvalid('Champ de suivi invalide')
                                ->end()
                            ->end()
                            ->defaultValue(['host', 'port', 'error_message', 'error_code', 'timestamp'])
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('indexable_entities')
                    ->beforeNormalization()
                        ->always(static function (mixed $v): array {
                            if (!is_array($v)) {
                                return [];
                            }
                            // Support both list format (- App\Entity\Foo) and hash format (App\Entity\Foo: ~)
                            $result = [];
                            foreach ($v as $k => $val) {
                                $result[] = ltrim(is_int($k) ? (string) $val : (string) $k, '\\');
                            }
                            return $result;
                        })
                    ->end()
                    ->scalarPrototype()->end()
                ->end()

                ->arrayNode('cluster')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('enabled')->defaultFalse()->end()
                        ->scalarNode('read_preference')
                            ->defaultValue('leader_only')
                            ->validate()
                                ->ifNotInArray(['leader_only', 'follower_only', 'nearest'])
                                ->thenInvalid('La préférence de lecture doit être leader_only, follower_only ou nearest')
                            ->end()
                        ->end()
                        ->integerNode('consistency_level')
                            ->defaultValue(1)
                            ->min(1)
                        ->end()
                        ->arrayNode('nodes')
                            ->requiresAtLeastOneElement()
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('host')->isRequired()->end()
                                    ->integerNode('port')->defaultValue(8108)->end()
                                    ->scalarNode('protocol')->defaultValue('http')->end()
                                    ->scalarNode('role')
                                        ->defaultValue('leader')
                                        ->validate()
                                            ->ifNotInArray(['leader', 'follower'])
                                            ->thenInvalid('Le rôle du nœud doit être leader ou follower')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('synonyms')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('id')->isRequired()->end()
                            ->scalarNode('root')->end()
                            ->arrayNode('synonyms')
                                ->isRequired()
                                ->requiresAtLeastOneElement()
                                ->scalarPrototype()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('synonym_sets')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->arrayNode('items')
                                ->normalizeKeys(false)
                                ->useAttributeAsKey('id')
                                ->arrayPrototype()
                                    ->children()
                                        ->scalarNode('root')->defaultNull()->end()
                                        ->arrayNode('synonyms')
                                            ->isRequired()
                                            ->requiresAtLeastOneElement()
                                            ->scalarPrototype()->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('curation_sets')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->arrayNode('items')
                                ->normalizeKeys(false)
                                ->useAttributeAsKey('id')
                                ->variablePrototype()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('presets')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                ->end()

                ->arrayNode('stemming_dictionaries')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->variableNode('words')->defaultValue([])->end()
                        ->end()
                    ->end()
                ->end()

                ->arrayNode('analytics_rules')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                ->end()

                ->arrayNode('nl_search_models')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('id')
                    ->variablePrototype()->end()
                ->end()

                ->arrayNode('conversation_models')
                    ->normalizeKeys(false)
                    ->useAttributeAsKey('id')
                    ->variablePrototype()->end()
                ->end()

            ->end();

        return $treeBuilder;
    }
}
