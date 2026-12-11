<?php

namespace local_mxaimanager\integration\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\ai\provider\providers\interfaces\chat_completion;
use local_mxaimanager\app\ai\provider\providers\nebius;
use local_mxaimanager\app\factory;
use PHPUnit\Framework\Attributes\DataProvider;

class assignment_lock_test extends \advanced_testcase
{
    private factory $factory;
    private int $provider_id;
    private int $feature_id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->factory = factory::make();
        $ai = $this->factory->ai();
        $this->provider_id = $ai->provider()->repository()->insert($ai->provider()->entity()
            ->set_name('Lock test provider')->set_classname(nebius::class)
            ->set_timecreated(time())->set_timemodified(time()));
        $this->feature_id = $ai->feature()->repository()->insert($ai->feature()->entity()
            ->set_component('local_mxaimanager')->set_name_identifier('pluginname'));
    }

    public static function assignment_writes(): array
    {
        return [
            'default insert' => [true, 'insert', false],
            'default update' => [true, 'update', true],
            'default upsert inserts' => [true, 'insert_or_update', false],
            'default upsert updates' => [true, 'insert_or_update', true],
            'feature insert' => [false, 'insert', false],
            'feature update' => [false, 'update', true],
        ];
    }

    /** @return array{0: \local_mxaimanager\app\repository, 1: \local_mxaimanager\app\entity} */
    private function prepare_assignment(bool $default, bool $existing): array
    {
        $ai = $this->factory->ai();
        if ($default) {
            $repository = $ai->default_provider()->repository();
            $assignment = $ai->default_provider()->entity()->set_action_interface(chat_completion::class);
        } else {
            $actions = $ai->feature()->action();
            $repository = $actions->repository();
            $assignment = $actions->entity()->set_action_interface(chat_completion::class)->set_feature_id($this->feature_id);
        }
        if ($existing) {
            $assignment->set_id($repository->insert($assignment));
        }
        return [$repository, $assignment->set_provider_id($this->provider_id)];
    }

    #[DataProvider('assignment_writes')]
    public function test_assignment_committed_first_blocks_deletion(bool $default, string $method, bool $existing): void
    {
        [$repository, $assignment] = $this->prepare_assignment($default, $existing);
        $repository->$method($assignment);

        $providers = $this->factory->ai()->provider()->repository();
        try {
            $providers->delete($this->provider_id);
            $this->fail('A committed assignment must block provider deletion.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('provider_in_use', $exception->errorcode);
        }
        $this->assertSame($this->provider_id, $providers->get_by_id($this->provider_id)->get_id());
    }

    #[DataProvider('assignment_writes')]
    public function test_deletion_committed_first_rejects_assignment(bool $default, string $method, bool $existing): void
    {
        global $DB;
        [$repository, $assignment] = $this->prepare_assignment($default, $existing);
        $this->assertTrue($this->factory->ai()->provider()->repository()->delete($this->provider_id));

        try {
            $repository->$method($assignment);
            $this->fail('An assignment to a deleted provider must be rejected.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('select_replacement_provider', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists($repository->get_table(), ['provider_id' => $this->provider_id]));
        if ($existing) {
            $this->assertSame($default ? 0 : null, $repository->get_by_id($assignment->get_id())->get_provider_id());
        }
    }

    public function test_provider_lock_is_held_during_the_transaction_and_released_afterward(): void
    {
        global $CFG, $DB;
        $probe = new \core\lock\file_lock_factory('local_mxaimanager_provider_assignment');
        if (!$probe->is_available() || !$probe->supports_timeout()) {
            $this->markTestSkipped('This check needs a file lock with non-blocking acquisition.');
        }
        $CFG->lock_factory = \core\lock\file_lock_factory::class;
        $key = (string) $this->provider_id;

        $this->factory->ai()->provider()->assignment_lock()->synchronized($this->provider_id, function () use ($probe, $key, $DB) {
            $this->assertTrue($DB->is_transaction_started());
            $contender = $probe->get_lock($key, 0);
            try {
                $this->assertFalse($contender, 'Another lock holder must not be able to acquire this provider lock during the write.');
            } finally {
                if ($contender) {
                    $contender->release();
                }
            }
        });

        $this->assertFalse($DB->is_transaction_started());
        $contender = $probe->get_lock($key, 0);
        $this->assertInstanceOf(\core\lock\lock::class, $contender);
        $contender->release();
    }
}
