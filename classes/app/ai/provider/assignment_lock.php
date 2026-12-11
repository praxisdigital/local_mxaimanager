<?php

namespace local_mxaimanager\app\ai\provider;

defined('MOODLE_INTERNAL') || die();

use core\lock\lock_config;
use local_mxaimanager\app\factory as base_factory;

/** Serialize provider deletion and assignment writes for a stored provider. */
class assignment_lock
{
    private const LOCK_TYPE = 'local_mxaimanager_provider_assignment';

    public function __construct(private base_factory $base_factory)
    {
    }

    /**
     * Verify the provider still exists and write the assignment before releasing its lock.
     *
     * @template T
     * @param int|null $provider_id
     * @param callable(): T $write
     * @return T
     */
    public function for_assignment(?int $provider_id, callable $write): mixed
    {
        if ($provider_id === null || $provider_id <= 0) {
            return $write(); // Unset and preconfigured providers cannot race with deletion.
        }

        return $this->for_assignments([$provider_id], $write);
    }

    /**
     * Lock and recheck all stored providers before writing an entire assignment batch.
     * Unset and preconfigured providers do not need locks, but the batch still needs a transaction.
     *
     * @template T
     * @param int[] $provider_ids
     * @param callable(): T $write
     * @return T
     */
    public function for_assignments(array $provider_ids, callable $write): mixed
    {
        $stored_ids = array_unique(array_filter($provider_ids, static fn(int $id): bool => $id > 0));
        sort($stored_ids, SORT_NUMERIC);

        return $this->synchronized_many($stored_ids, function () use ($stored_ids, $write) {
            if ($stored_ids !== []) {
                $db = $this->base_factory->db();
                $table = $this->base_factory->ai()->provider()->repository()->get_table();
                [$in_sql, $params] = $db->get_in_or_equal($stored_ids);
                if ($db->count_records_select($table, "id $in_sql", $params) !== count($stored_ids)) {
                    throw new \moodle_exception('select_replacement_provider', 'local_mxaimanager');
                }
            }
            return $write();
        });
    }

    /**
     * Run a provider mutation in a transaction committed before the lock is released.
     *
     * @template T
     * @param int $provider_id
     * @param callable(): T $write
     * @return T
     */
    public function synchronized(int $provider_id, callable $write): mixed
    {
        return $this->synchronized_many([$provider_id], $write);
    }

    /**
     * Hold all requested locks until the transaction finishes, acquiring them in the given order.
     *
     * @template T
     * @param int[] $provider_ids Distinct IDs, sorted if there is more than one.
     * @param callable(): T $write
     * @return T
     */
    private function synchronized_many(array $provider_ids, callable $write): mixed
    {
        $db = $this->base_factory->db();
        // A nested transaction could remain uncommitted after we release the lock.
        $db->transactions_forbidden();

        $locks = [];
        try {
            if ($provider_ids !== []) {
                $lock_factory = lock_config::get_lock_factory(self::LOCK_TYPE);
                foreach ($provider_ids as $provider_id) {
                    $lock = $lock_factory->get_lock((string) $provider_id, 10);
                    if (!$lock) {
                        throw new \moodle_exception('locktimeout');
                    }
                    $locks[] = $lock;
                }
            }

            $transaction = $db->start_delegated_transaction();
            try {
                $result = $write();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
            $transaction->allow_commit();
            return $result;
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }
}
