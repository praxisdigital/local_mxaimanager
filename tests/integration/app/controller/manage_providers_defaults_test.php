<?php

namespace local_mxaimanager\integration\app\controller;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\azure_voice_live;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_audio;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_embedding;
use local_mxaimanager\app\ai\provider\providers\interfaces\create_image;
use local_mxaimanager\app\ai\provider\providers\interfaces\live_conversation;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\openai;
use local_mxaimanager\app\controller\manage_providers;
use local_mxaimanager\app\factory;
use local_mxaimanager\output\manage\index;
use local_mxaimanager\output\manage_providers\browse;
use local_mxaimanager\output\manage_providers\default_provider_form;
use PHPUnit\Framework\Attributes\DataProvider;

class manage_providers_defaults_test extends \advanced_testcase
{
    protected function setUp(): void
    {
        global $CFG;

        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $CFG->local_mxaimanager_preconfigured_providers = [[
            'name' => 'Preconfigured Nebius',
            'classname' => nebius::class,
            'default_unless_explicitly_set' => true,
        ]];
    }

    public function test_saving_live_default_clears_unset_actions_without_pinning_fallback(): void
    {
        global $DB;

        $this->setAdminUser();
        $factory = $this->getMockBuilder(factory::class)->onlyMethods(['output'])->getMock();
        $output = $this->createMock(\core_renderer::class);
        $output->method('render')->willReturnCallback(static function ($renderable): string {
            global $PAGE;
            if (!$renderable instanceof browse) {
                return '';
            }
            $renderer = $PAGE->get_renderer('core');
            $buffer_level = ob_get_level();
            try {
                return $renderer->render_from_template(
                    $renderable->get_template_name($renderer),
                    $renderable->export_for_template($renderer),
                );
            } finally {
                // The shared table renderer leaves its output buffer open.
                while (ob_get_level() > $buffer_level) {
                    ob_end_clean();
                }
            }
        });
        $factory->method('output')->willReturn($output);
        $ai = $factory->ai();
        $provider = $ai->provider()->entity()
            ->set_name('Azure Voice Live')
            ->set_classname(azure_voice_live::class)
            ->set_timecreated(time())
            ->set_timemodified(time());
        $provider_id = $ai->provider()->repository()->insert($provider);

        $defaults = $ai->default_provider()->repository();
        $defaults->insert($ai->default_provider()->entity()
            ->set_action_interface(chat_completion::class)
            ->set_provider_id(-1));
        $openai_id = $ai->provider()->repository()->insert($ai->provider()->entity()
            ->set_name('OpenAI')
            ->set_classname(openai::class)
            ->set_timecreated(time())
            ->set_timemodified(time()));
        foreach ([create_image::class, create_audio::class] as $interface) {
            $defaults->insert($ai->default_provider()->entity()
                ->set_action_interface($interface)
                ->set_provider_id($openai_id));
        }

        default_provider_form::mock_submit([
            live_conversation::class => (string) $provider_id,
            chat_completion::class => '0',
            create_embedding::class => '0',
            create_image::class => '0',
        ]);
        $browse_html = (new manage_providers($factory))->action('browse');

        $this->assertSame($provider_id, $defaults->get_by_action_interface(live_conversation::class)->get_provider_id());
        $this->assertSame($openai_id, $defaults->get_by_action_interface(create_audio::class)->get_provider_id());
        foreach ([chat_completion::class, create_embedding::class, create_image::class] as $interface) {
            $this->assertFalse($DB->record_exists($defaults->get_table(), ['action_interface' => $interface]));
        }
        $feature = $ai->feature()->entity()->set_id(7654321);
        [$fallback_id] = $ai->feature()->provider_resolver($factory, $feature)->get_provider_and_config(chat_completion::class);
        $this->assertSame(-1, $fallback_id);

        [$context, $html] = $this->render_dashboard();
        $actions = $ai->provider()->get_actions();
        $this->assertStringContainsString('alert alert-danger', $browse_html);
        $this->assertStringContainsString('<li>' . $actions[create_image::class] . '</li>', $browse_html);
        $this->assertStringNotContainsString('<li>' . $actions[chat_completion::class] . '</li>', $browse_html);
        $this->assertContains($actions[create_image::class], $context['missing_default_actions']);
        $this->assertNotContains($actions[chat_completion::class], $context['missing_default_actions']);
        $this->assertNotContains($actions[live_conversation::class], $context['missing_default_actions']);
        $this->assertStringContainsString('alert alert-danger', $html);
        $this->assertStringContainsString('<li>' . $actions[create_image::class] . '</li>', $html);
        $this->assertStringNotContainsString('alert alert-success', $html);
    }

    public function test_legacy_zero_default_still_resolves_preconfigured_provider(): void
    {
        $factory = factory::make();
        $ai = $factory->ai();
        $ai->default_provider()->repository()->insert($ai->default_provider()->entity()
            ->set_action_interface(chat_completion::class)
            ->set_provider_id(0));

        $feature = $ai->feature()->entity()->set_id(7654321);
        [$provider_id] = $ai->feature()->provider_resolver($factory, $feature)->get_provider_and_config(chat_completion::class);
        $this->assertSame(-1, $provider_id);
    }

    public function test_dashboard_counts_preconfigured_fallbacks_as_defaults(): void
    {
        $this->configure_fallbacks_for_all_actions();

        [$context, $html] = $this->render_dashboard();

        $this->assertTrue(factory::make()->ai()->default_provider()->repository()->get_all()->empty());
        $this->assertSame([], $context['missing_default_actions']);
        $this->assertStringContainsString('alert alert-success', $html);
        $this->assertStringNotContainsString('alert alert-danger', $html);
    }

    public static function invalid_default_ids(): array
    {
        return [
            'missing provider' => [999999],
            'provider does not support live conversation' => [-1],
        ];
    }

    #[DataProvider('invalid_default_ids')]
    public function test_invalid_selection_rejects_the_entire_submission(int $provider_id): void
    {
        $this->setAdminUser();
        $factory = $this->getMockBuilder(factory::class)->onlyMethods(['output'])->getMock();
        $factory->method('output')->willReturn($this->createMock(\core_renderer::class));
        $ai = $factory->ai();
        $defaults = $ai->default_provider()->repository();
        $defaults->insert($ai->default_provider()->entity()
            ->set_action_interface(chat_completion::class)
            ->set_provider_id(-1));

        default_provider_form::mock_submit([
            chat_completion::class => '0',
            live_conversation::class => (string) $provider_id,
        ]);
        (new manage_providers($factory))->action('browse');

        $this->assertSame(-1, $defaults->get_by_action_interface(chat_completion::class)->get_provider_id());
        $this->assertCount(1, $defaults->get_all()->to_array());
    }

    #[DataProvider('invalid_default_ids')]
    public function test_dashboard_warns_when_an_explicit_default_is_invalid(int $provider_id): void
    {
        global $DB;
        $this->configure_fallbacks_for_all_actions();
        $ai = factory::make()->ai();
        // Simulate an invalid default saved before repository validation.
        $DB->insert_record($ai->default_provider()->repository()->get_table(), (object) [
            'action_interface' => live_conversation::class,
            'provider_id' => $provider_id,
        ]);

        [$context, $html] = $this->render_dashboard();

        $this->assertSame([$ai->provider()->get_actions()[live_conversation::class]], $context['missing_default_actions']);
        $this->assertStringContainsString('alert alert-danger', $html);
        $this->assertStringNotContainsString('alert alert-success', $html);
    }

    private function configure_fallbacks_for_all_actions(): void
    {
        global $CFG;

        $CFG->local_mxaimanager_preconfigured_providers = [
            ['name' => 'OpenAI fallback', 'classname' => openai::class, 'default_unless_explicitly_set' => true],
            ['name' => 'Azure fallback', 'classname' => azure_voice_live::class, 'default_unless_explicitly_set' => true],
        ];
    }

    private function render_dashboard(): array
    {
        global $PAGE;

        $this->setAdminUser();
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url(new \moodle_url('/local/mxaimanager/view.php', ['view' => 'manage', 'action' => 'index']));
        $renderer = $PAGE->get_renderer('core');
        $dashboard = new index(factory::make());
        $context = $dashboard->export_for_template($renderer);
        return [$context, $renderer->render_from_template($dashboard->get_template_name($renderer), $context)];
    }
}
