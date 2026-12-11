<?php

namespace local_mxaimanager\integration\app\controller;

use local_mxaimanager\app\ai\feature\entity;
use local_mxaimanager\app\ai\provider\providers\elevenlabs;
use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\controller\manage_features;
use local_mxaimanager\app\factory;
use local_mxaimanager\output\manage_features\form;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

final class manage_features_provider_recovery_test extends \advanced_testcase
{
    private const FIELD = 'provider_id_' . chat_completion::class;

    private factory $factory;
    private entity $feature;
    private int $actionid;
    private int $assignedid;
    private int $replacementid;

    private function setup_assignment(bool $incompatible): void
    {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->factory = factory::make();
        $ai = $this->factory->ai();
        $this->feature = $ai->feature()->entity()->set_component('local_mxaimanager')->set_name_identifier('pluginname');
        $this->feature->set_id($ai->feature()->repository()->insert($this->feature));
        $providers = $ai->provider()->repository();
        $this->replacementid = $providers->insert($ai->provider()->entity()
            ->set_name('Replacement')->set_classname(nebius::class)->set_timecreated(time())->set_timemodified(time()));
        $this->assignedid = $incompatible ? $providers->insert($ai->provider()->entity()
            ->set_name('Incompatible')->set_classname(elevenlabs::class)->set_timecreated(time())->set_timemodified(time()))
            : $this->replacementid + 1;
        $action = $ai->feature()->action()->entity()
            ->set_feature_id($this->feature->get_id())->set_action_interface(chat_completion::class)
            ->set_provider_id($this->assignedid)->set_settings_json('{"chat_model":"Old override"}');
        $actions = $ai->feature()->action()->repository();
        $this->actionid = $incompatible
            ? $actions->insert($action)
            // Simulate a missing assignment saved before repository validation.
            : $DB->insert_record($actions->get_table(), (object) $action->to_array());
        $PAGE->set_context(\context_system::instance());
        $PAGE->set_url('/local/mxaimanager/view.php', [
            'view' => 'manage_features',
            'action' => 'edit',
            'id' => $this->feature->get_id(),
        ]);
    }

    public function test_unavailable_assignment_is_visible_and_cannot_be_kept(): void
    {
        global $PAGE;
        $this->setup_assignment(false);
        $form = new form($this->factory, $PAGE->url, $this->feature);
        $document = new \DOMDocument();
        $document->loadHTML($form->render(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $option = $xpath->query("//select[@name='" . self::FIELD . "']/option[@selected]")->item(0);
        $this->assertSame((string) $this->assignedid, $option->getAttribute('value'));
        $this->assertSame(get_string('assigned_provider_unavailable', 'local_mxaimanager'), $option->textContent);

        form::mock_submit([self::FIELD => (string) $this->assignedid]);
        $submitted = new form($this->factory, $PAGE->url, $this->feature);
        $this->assertFalse($submitted->is_validated());
    }

    public static function repairs(): array
    {
        return [
            'missing provider to replacement' => [false, false],
            'incompatible provider to default' => [true, true],
        ];
    }

    #[DataProvider('repairs')]
    public function test_saving_a_replacement_clears_the_old_override(bool $incompatible, bool $use_default): void
    {
        $this->setup_assignment($incompatible);
        form::mock_submit([
            'id' => $this->feature->get_id(),
            self::FIELD => (string) ($use_default ? 0 : $this->replacementid),
        ]);
        try {
            (new manage_features($this->factory))->action('edit');
            $this->fail('Saving the replacement must redirect to the feature list.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('redirecterrordetected', $exception->errorcode);
        }

        $stored = $this->factory->ai()->feature()->action()->repository()->get_by_id($this->actionid);
        $this->assertSame($use_default ? null : $this->replacementid, $stored->get_provider_id());
        $this->assertNull($stored->get_settings_json());
    }
}
