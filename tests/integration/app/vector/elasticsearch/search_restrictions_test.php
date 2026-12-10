<?php

namespace local_mxaimanager\integration\app\vector\elasticsearch;

use local_mxaimanager\app\factory;
use local_mxaimanager\app\vector\db_config;
use local_mxaimanager\app\vector\elasticsearch\vector;

defined('MOODLE_INTERNAL') || die();

/** Live regression tests for restrictions on Elasticsearch search hits. */
final class search_restrictions_test extends \advanced_testcase
{
    public function test_restrictions_apply_to_nearest_neighbors(): void
    {
        $this->check_search_results([
            1 => ['category' => 'guides', 'status' => 'active', 'vector' => [0.8, 0.6]],
            2 => ['category' => 'news', 'status' => 'active', 'vector' => [1, 0]],
            3 => ['category' => 'guides', 'status' => 'archived', 'vector' => [1, 0]],
        ], ['1', '2', '3']);
    }

    public function test_restrictions_apply_to_query_hits_without_vectors(): void
    {
        // Without embeddings, these documents can only match the regular query, never kNN.
        $this->check_search_results([
            1 => ['category' => 'guides', 'status' => 'active'],
            2 => ['category' => 'news', 'status' => 'active'],
            3 => ['category' => 'guides', 'status' => 'archived'],
        ], []);
    }

    private function check_search_results(array $documents, array $unfilteredids): void
    {
        global $CFG;

        if (getenv('GITHUB_ACTIONS') === 'true') {
            $this->markTestSkipped('Elasticsearch regression tests are skipped on GitHub Actions.');
        }
        $url = getenv('MXAIMANAGER_TEST_ES_URL');
        if (!$url) {
            $this->markTestSkipped('Set MXAIMANAGER_TEST_ES_URL to run against a test Elasticsearch node.');
        }
        $this->resetAfterTest();
        $tls = parse_url($url, PHP_URL_SCHEME) === 'https';
        $port = (string)(parse_url($url, PHP_URL_PORT) ?? ($tls ? 443 : 80));
        $username = (string)getenv('MXAIMANAGER_TEST_ES_USER');
        $password = (string)getenv('MXAIMANAGER_TEST_ES_PASSWORD');
        $config = new db_config(parse_url($url, PHP_URL_HOST), $port, $username, $password, $tls);
        // The opt-in fixture may run on a private Docker address and nonstandard port.
        $CFG->curlsecurityblockedhosts = '';
        $CFG->curlsecurityallowedport = $port;
        $factory = factory::make();
        $adapter = new vector($factory, $config);
        $curl = $factory->curl();
        $curl->setHeader(['Content-Type: application/json', 'Authorization: Basic ' . base64_encode("$username:$password")]);
        $index = 'mxaimanager-test-' . bin2hex(random_bytes(8));
        $endpoint = rtrim($url, '/') . '/' . $index;
        $mapping = ['properties' => [
            'vector' => ['type' => 'dense_vector', 'dims' => 2, 'index' => true, 'similarity' => 'cosine'],
            'category' => ['type' => 'keyword'],
            'status' => ['type' => 'keyword'],
        ]];
        $created = $curl->put($endpoint, json_encode(['mappings' => $mapping], JSON_THROW_ON_ERROR));
        $this->assertSame(200, $curl->get_info()['http_code'] ?? null, $created);
        try {
            foreach ($documents as $id => $document) {
                $this->assertSame($id, $adapter->upsert($index, ['id' => $id] + $document));
            }
            $refresh = $curl->post("$endpoint/_refresh");
            $this->assertSame(200, $curl->get_info()['http_code'] ?? null, $refresh);

            $include = ['category' => 'guides'];
            $exclude = ['status' => 'archived'];
            $actual = [];
            foreach (['control' => [[], []], 'include' => [$include, []],
                    'exclude' => [[], $exclude], 'both' => [$include, $exclude]] as $case => [$equal, $notEqual]) {
                $rows = $adapter->search($index, [1, 0], [], $equal, $notEqual, 3);
                $ids = array_column($rows, 'id');
                sort($ids, SORT_STRING);
                $actual[$case] = $ids;
            }
            $this->assertSame([
                'control' => $unfilteredids, 'include' => ['1', '3'],
                'exclude' => ['1', '2'], 'both' => ['1'],
            ], $actual);
        } finally {
            $deleted = $curl->delete($endpoint);
            $this->assertSame(200, $curl->get_info()['http_code'] ?? null, $deleted);
        }
    }
}
