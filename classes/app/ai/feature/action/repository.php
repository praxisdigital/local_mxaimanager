<?php

namespace local_mxaimanager\app\ai\feature\action;


// @codeCoverageIgnoreStart
defined('MOODLE_INTERNAL') || die();
// @codeCoverageIgnoreEnd

use local_mxaimanager\app\entity as base_entity;

/**
 * @extends \local_mxaimanager\app\repository<entity>
 */
class repository extends \local_mxaimanager\app\repository
{
    public function get_table(): string
    {
        return 'local_mxaimanager_feature_actions';
    }

    public function insert(base_entity $entity): int
    {
        return $this->base_factory->ai()->provider()->assignment_lock()
            ->for_assignment($entity->get_provider_id(), fn() => parent::insert($entity));
    }

    public function update(base_entity $entity): bool
    {
        return $this->base_factory->ai()->provider()->assignment_lock()
            ->for_assignment($entity->get_provider_id(), fn() => parent::update($entity));
    }

    public function get_by_id(int $id): entity
    {
        return $this->base_factory->ai()->feature()->action()->entity(
            (array)$this->db->get_record($this->get_table(), ['id' => $id], strictness: MUST_EXIST)
        );
    }

    /**
     * @param int $feature_id
     * @return \local_mxaimanager\app\collection<entity>
     * @throws \dml_exception
     */
    public function get_all_by_feature_id(int $feature_id): \local_mxaimanager\app\collection
    {
        return $this->base_factory->collection(
            array_map(
                function (object $record) {
                    return $this->base_factory->ai()->feature()->action()->entity((array)$record);
                },
                $this->db->get_records($this->get_table(), ['feature_id' => $feature_id])
            )
        );
    }

    public function delete_all_by_feature_id(int $feature_id): void
    {
        $this->db->delete_records($this->get_table(), ['feature_id' => $feature_id]);
    }

    /**
     * @param string $action_interface
     * @return \local_mxaimanager\app\collection<entity>
     * @throws \dml_exception
     */
    public function get_all_by_action_interface(string $action_interface): \local_mxaimanager\app\collection
    {
        return $this->base_factory->collection(
            array_map(
                function (object $record) {
                    return $this->base_factory->ai()->feature()->action()->entity((array)$record);
                },
                $this->db->get_records($this->get_table(), ['action_interface' => $action_interface])
            )
        );
    }

    /**
     * @param ?int $provider_id
     * @return \local_mxaimanager\app\collection<entity>
     * @throws \dml_exception
     */
    public function get_all_by_provider_id(?int $provider_id): \local_mxaimanager\app\collection
    {
        return $this->base_factory->collection(
            array_map(
                function (object $record) {
                    return $this->base_factory->ai()->feature()->action()->entity((array)$record);
                },
                $this->db->get_records($this->get_table(), ['provider_id' => $provider_id])
            )
        );
    }

    /**
     * List provider assignments and their feature labels, excluding legacy orphaned actions.
     *
     * @param int $provider_id
     * @param int $limit Maximum rows, or zero to return all.
     * @return \stdClass[] Records keyed by action ID.
     */
    public function get_existing_feature_assignments(int $provider_id, int $limit = 0): array
    {
        $feature_table = $this->base_factory->ai()->feature()->repository()->get_table();
        return $this->db->get_records_sql(
            "SELECT a.id, a.action_interface, a.feature_id, f.component, f.name_identifier
               FROM {{$this->get_table()}} a
               JOIN {{$feature_table}} f ON f.id = a.feature_id
              WHERE a.provider_id = :providerid",
            ['providerid' => $provider_id],
            0,
            $limit
        );
    }

    public function get_by_feature_id_and_action_interface(int $feature_id, string $action_interface): entity
    {
        return $this->base_factory->ai()->feature()->action()->entity(
            (array)$this->db->get_record(
                $this->get_table(),
                ['feature_id' => $feature_id, 'action_interface' => $action_interface],
                strictness: MUST_EXIST
            )
        );
    }

    public function get_all(): \local_mxaimanager\app\collection
    {
        return $this->base_factory->collection(
            array_map(
                function (object $record) {
                    return $this->base_factory->ai()->feature()->action()->entity((array)$record);
                },
                $this->db->get_records($this->get_table())
            )
        );
    }
}
