<?php

namespace local_mxaimanager\unit\app\vector\elasticsearch;

defined('MOODLE_INTERNAL') || die();

use local_mxaimanager\app\factory as base_factory;
use local_mxaimanager\app\vector\db_config;
use local_mxaimanager\app\vector\elasticsearch\vector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class vector_test extends TestCase
{
    public static function search_conditions(): array
    {
        $must = ['must' => [['terms' => ['category' => ['guides']]]]];
        $must_not = ['must_not' => [['terms' => ['status' => ['archived']]]]];

        return [
            'no conditions' => [[], [], []],
            'inclusion only' => [['category' => 'guides'], [], $must],
            'exclusion only' => [[], ['status' => 'archived'], $must_not],
            'inclusion and exclusion' => [['category' => 'guides'], ['status' => 'archived'], $must + $must_not],
        ];
    }

    #[DataProvider('search_conditions')]
    public function test_search_applies_conditions_to_both_branches(array $equal, array $not_equal, array $expected): void
    {
        if (getenv('GITHUB_ACTIONS') === 'true') {
            $this->markTestSkipped('Elasticsearch regression tests are skipped on GitHub Actions.');
        }
        $curl = $this->createMock(\curl::class);
        $factory = $this->createMock(base_factory::class);
        $factory->method('curl')->willReturn($curl);
        $curl->expects($this->once())->method('post')->willReturnCallback(
            function (string $url, string $body) use ($expected): string {
                $this->assertSame('https://example.test:9200/documents/_search', $url);
                $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame([0.25, 0.75], $payload['knn']['query_vector']);
                if ($expected === []) {
                    $this->assertArrayNotHasKey('query', $payload);
                    $this->assertArrayNotHasKey('filter', $payload['knn']);
                } else {
                    $this->assertSame(['bool' => $expected], $payload['query']);
                    $this->assertSame(['bool' => $expected], $payload['knn']['filter']);
                }

                return '{"hits":{"hits":[]}}';
            }
        );
        $adapter = new vector($factory, new db_config('example.test', '9200', 'user', 'password', true));

        $this->assertSame([], $adapter->search('documents', [0.25, 0.75], [], $equal, $not_equal, 5));
    }
}
