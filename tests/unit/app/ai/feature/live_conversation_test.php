<?php

namespace local_mxaimanager\unit\app\ai\feature;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\feature\action\entity as action_entity;
use local_mxaimanager\app\ai\feature\action\factory as action_factory;
use local_mxaimanager\app\ai\feature\action\repository as action_repository;
use local_mxaimanager\app\ai\feature\entity;
use local_mxaimanager\app\ai\feature\provider_resolver;
use local_mxaimanager\app\ai\provider\entity as provider_entity;
use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation;
use local_mxaimanager\app\exceptions\invalid_provider_instance_configuration;
use local_mxaimanager\app\exceptions\no_provider_instance_configured;
use local_mxaimanager\app\factory;

class live_conversation_test extends \base_testcase
{
    private function resolver_with_action(string $settings, string $provider_class = azure_voice_live::class): provider_resolver
    {
        $base = $this->createMock(factory::class);
        $ai = $this->createMock(\local_mxaimanager\app\ai\factory::class);
        $featurefactory = $this->createMock(\local_mxaimanager\app\ai\feature\factory::class);
        $actionfactory = $this->createMock(action_factory::class);
        $actions = $this->createMock(action_repository::class);
        $providerfactory = $this->createMock(\local_mxaimanager\app\ai\provider\factory::class);
        $providers = $this->createMock(\local_mxaimanager\app\ai\provider\repository::class);
        $base->method('ai')->willReturn($ai);
        $ai->method('feature')->willReturn($featurefactory);
        $ai->method('provider')->willReturn($providerfactory);
        $featurefactory->method('action')->willReturn($actionfactory);
        $actionfactory->method('repository')->willReturn($actions);
        $providerfactory->method('repository')->willReturn($providers);
        $actions->method('get_by_feature_id_and_action_interface')->willReturn(
            (new action_entity())->set_provider_id(-1)->set_settings_json($settings)
        );
        $provider = $this->createMock(provider_entity::class);
        $provider->method('get_classname')->willReturn($provider_class);
        $provider->method('get_config_json')->willReturn('{"endpoint":"https://resource.services.ai.azure.com","model":"base","voice":"da-DK-ChristelNeural","silence_ms":800}');
        $providers->method('get_by_id')->with(-1)->willReturn($provider);
        return new provider_resolver($base, $this->createMock(entity::class));
    }

    public function test_overrides_inherit_blanks_and_cannot_change_endpoint(): void
    {
        [$id, $config] = $this->resolver_with_action('{"model":"","voice":"da-DK-JeppeNeural","silence_ms":"","endpoint":"https://evil.test"}')
            ->get_provider_and_config(live_conversation::class);
        $this->assertSame(-1, $id);
        $this->assertSame('base', $config['model']);
        $this->assertSame('da-DK-JeppeNeural', $config['voice']);
        $this->assertSame(800, $config['silence_ms']);
        $this->assertSame('https://resource.services.ai.azure.com', $config['endpoint']);
    }

    public function test_invalid_action_json_throws(): void
    {
        $this->expectException(invalid_provider_instance_configuration::class);
        $this->resolver_with_action('{')->get_provider_and_config(live_conversation::class);
    }

    public function test_custom_live_provider_keeps_its_action_overrides(): void
    {
        $provider_class = get_class($this->createMock(live_conversation::class));
        [$id, $config] = $this->resolver_with_action(
            '{"custom_setting":"override","model":null,"silence_ms":0}',
            $provider_class,
        )->get_provider_and_config(live_conversation::class);

        $this->assertSame(-1, $id);
        $this->assertSame('override', $config['custom_setting']);
        $this->assertSame('base', $config['model']);
        $this->assertSame(0, $config['silence_ms']);
    }

    public function test_incompatible_provider_throws(): void
    {
        $actionhandler = $this->getMockBuilder(\local_mxaimanager\app\ai\feature\action_handler::class)
            ->setConstructorArgs([$this->createMock(factory::class)])
            ->onlyMethods(['get_provider_handler_provider_and_settings_json'])->getMock();
        $actionhandler->method('get_provider_handler_provider_and_settings_json')->willReturn(new \stdClass());
        $this->expectException(invalid_provider_instance_configuration::class);
        $actionhandler->resolve_live_conversation(5, []);
    }

    public function test_handler_returns_null_only_for_missing_provider(): void
    {
        $resolver = $this->createMock(provider_resolver::class);
        $resolver->method('get_provider_and_config')->with(live_conversation::class)
            ->willThrowException(new no_provider_instance_configured());
        $actionhandler = $this->createMock(\local_mxaimanager\app\ai\feature\action_handler::class);
        $actionhandler->expects($this->never())->method('resolve_live_conversation');
        $this->assertNull($this->make_handler($resolver, $actionhandler)->resolve_live_conversation());
    }

    public function test_handler_passes_provider_and_propagates_invalid_configuration(): void
    {
        $resolver = $this->createMock(provider_resolver::class);
        $resolver->method('get_provider_and_config')->with(live_conversation::class)->willReturn([2, ['voice' => 'bad']]);
        $actionhandler = $this->createMock(\local_mxaimanager\app\ai\feature\action_handler::class);
        $actionhandler->expects($this->once())->method('resolve_live_conversation')->with(2, ['voice' => 'bad'])
            ->willThrowException(new invalid_provider_instance_configuration());
        $this->expectException(invalid_provider_instance_configuration::class);
        $this->make_handler($resolver, $actionhandler)->resolve_live_conversation();
    }

    private function make_handler(provider_resolver $resolver, \local_mxaimanager\app\ai\feature\action_handler $actionhandler): \local_mxaimanager\app\ai\feature\handler
    {
        $base = $this->createMock(factory::class);
        $ai = $this->createMock(\local_mxaimanager\app\ai\factory::class);
        $featurefactory = $this->createMock(\local_mxaimanager\app\ai\feature\factory::class);
        $base->method('ai')->willReturn($ai);
        $ai->method('feature')->willReturn($featurefactory);
        $featurefactory->method('provider_resolver')->willReturn($resolver);
        $featurefactory->method('action_handler')->willReturn($actionhandler);
        return new \local_mxaimanager\app\ai\feature\handler($base, $this->createMock(entity::class));
    }
}
