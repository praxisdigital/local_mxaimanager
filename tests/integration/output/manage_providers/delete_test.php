<?php

namespace local_mxaimanager\integration\output\manage_providers;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\factory as base_factory;
use local_mxaimanager\output\manage_providers\delete;

class delete_test extends \advanced_testcase
{
    public function test_confirmation_form_posts_with_session_token(): void
    {
        global $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_context(\core\context\system::instance());
        $PAGE->set_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'delete']);
        $factory = new base_factory();
        $provider = $factory->ai()->provider()->entity()
            ->set_name('Provider <name>')
            ->set_classname(nebius::class)
            ->set_timecreated(time())
            ->set_timemodified(time());
        $id = $factory->ai()->provider()->repository()->insert($provider);
        $output = new delete($factory, $id);
        $renderer = $PAGE->get_renderer('core');
        $data = $output->export_for_template($renderer);

        $this->assertSame($id, $data['id']);
        $this->assertSame(sesskey(), $data['sesskey']);
        $this->assertSame('Provider <name>', $data['name']);
        $this->assertTrue($data['providers']);
        $this->assertSame('local_mxaimanager/manage_providers/delete', $output->get_template_name($renderer));

        $document = new \DOMDocument();
        @$document->loadHTML($renderer->render($output));
        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame($data['delete_url'], $form->getAttribute('action'));
        foreach (['id' => (string) $id, 'confirmed' => '1', 'sesskey' => sesskey()] as $name => $value) {
            $inputs = $xpath->query('.//input[@type="hidden"][@name="' . $name . '"]', $form);
            $this->assertCount(1, $inputs);
            $this->assertSame($value, $inputs->item(0)->getAttribute('value'));
        }
        $this->assertCount(1, $xpath->query('.//button[@type="submit"]', $form));
        $this->assertCount(0, $xpath->query('//a[contains(@href,"confirmed=1")]'));
        $this->assertCount(1, $xpath->query('//a[@href="' . $data['cancel_url'] . '"]'));
        $this->assertStringContainsString('Provider &lt;name&gt;', $renderer->render($output));
    }

    public function test_assigned_provider_shows_reassignment_links_without_confirm_button(): void
    {
        global $PAGE;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $PAGE->set_context(\core\context\system::instance());
        $PAGE->set_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'delete']);
        $factory = new base_factory();
        $ai = $factory->ai();
        $provider = $ai->provider()->entity()->set_name('Assigned provider')->set_classname(nebius::class)
            ->set_timecreated(time())->set_timemodified(time());
        $id = $ai->provider()->repository()->insert($provider);
        $ai->default_provider()->repository()->insert($ai->default_provider()->entity()
            ->set_action_interface(chat_completion::class)->set_provider_id($id));
        $featureid = $ai->feature()->repository()->insert($ai->feature()->entity()
            ->set_component('local_mxaimanager')->set_name_identifier('pluginname'));
        $ai->feature()->action()->repository()->insert($ai->feature()->action()->entity()->set_feature_id($featureid)
            ->set_action_interface(chat_completion::class)->set_provider_id($id));

        $renderer = $PAGE->get_renderer('core');
        $output = new delete($factory, $id);
        $data = $output->export_for_template($renderer);
        $this->assertTrue($data['in_use']);
        $this->assertSame(['Chat'], $data['default_actions']);
        $this->assertSame(get_string('pluginname', 'local_mxaimanager'), $data['feature_actions'][0]['name']);
        $document = new \DOMDocument();
        $document->loadHTML($renderer->render($output), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertCount(0, $xpath->query('//button[@type="submit"]'));
        $this->assertCount(1, $xpath->query('//li/a[@href="' . $data['feature_actions'][0]['url'] . '"]'));
        $this->assertCount(1, $xpath->query('//li/a[@href="' . $data['cancel_url'] . '"]'));
    }

    public function test_legacy_orphan_does_not_block_provider_deletion(): void
    {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $PAGE->set_context(\core\context\system::instance());
        $PAGE->set_url('/local/mxaimanager/view.php', ['view' => 'manage_providers', 'action' => 'delete']);
        $factory = new base_factory();
        $ai = $factory->ai();
        $providers = $ai->provider()->repository();
        $providerid = $providers->insert($ai->provider()->entity()->set_name('Provider with orphan')
            ->set_classname(nebius::class)->set_timecreated(time())->set_timemodified(time()));
        $features = $ai->feature()->repository();
        $featureid = $features->insert($ai->feature()->entity()
            ->set_component('local_mxaimanager')->set_name_identifier('pluginname'));
        $actions = $ai->feature()->action();
        $actions->repository()->insert($actions->entity()->set_feature_id($featureid)
            ->set_action_interface(chat_completion::class)->set_provider_id($providerid));
        // Simulate older versions that deleted only the feature record.
        $DB->delete_records($features->get_table(), ['id' => $featureid]);

        $renderer = $PAGE->get_renderer('core');
        $output = new delete($factory, $providerid);
        $data = $output->export_for_template($renderer);
        $this->assertFalse($data['in_use']);
        $this->assertSame([], $data['feature_actions']);
        $document = new \DOMDocument();
        $document->loadHTML($renderer->render($output), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertCount(1, (new \DOMXPath($document))->query('//button[@type="submit"]'));

        $this->assertTrue($providers->delete($providerid));
        $this->assertFalse($DB->record_exists($providers->get_table(), ['id' => $providerid]));
    }
}
