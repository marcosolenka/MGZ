<?php

namespace Core\Database;

class ElasticsearchClient
{
    public static function baseUrl(): string
    {
        $host = $_ENV['ELASTICSEARCH_HOST'] ?? 'elasticsearch';
        $port = $_ENV['ELASTICSEARCH_PORT'] ?? '9200';
        return sprintf('http://%s:%s', $host, $port);
    }

    public static function indexName(): string
    {
        return $_ENV['ELASTICSEARCH_INDEX'] ?? 'mgz_catalog_items';
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @return array{status: int, body: array<string, mixed>|null, error: string|null}
     */
    public static function request(string $method, string $path, array|string|null $body = null, string $contentType = 'application/json'): array
    {
        $ch = curl_init(self::baseUrl() . $path);
        if ($ch === false) {
            return ['status' => 0, 'body' => null, 'error' => 'Failed to initialize cURL'];
        }

        $headers = ['Content-Type: ' . $contentType];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        if ($body !== null) {
            $payload = is_string($body) ? $body : (string) json_encode($body, JSON_UNESCAPED_UNICODE);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['status' => 0, 'body' => null, 'error' => $error ?: 'Connection error'];
        }

        $decoded = json_decode((string) $response, true);
        return [
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : null,
            'error' => null,
        ];
    }

    /**
     * @return array{ok: bool, status: string}
     */
    public static function health(): array
    {
        $res = self::request('GET', '/_cluster/health');
        if ($res['status'] >= 200 && $res['status'] < 300 && is_array($res['body'])) {
            return [
                'ok' => true,
                'status' => (string) ($res['body']['status'] ?? 'unknown'),
            ];
        }

        return ['ok' => false, 'status' => 'unreachable'];
    }

    public static function recreateCatalogIndex(): bool
    {
        $index = self::indexName();
        self::request('DELETE', '/' . $index);

        $mapping = [
            'settings' => [
                'number_of_shards' => 1,
                'number_of_replicas' => 0,
                'analysis' => [
                    'analyzer' => [
                        'mgz_pt' => [
                            'tokenizer' => 'standard',
                            'filter' => ['lowercase', 'asciifolding'],
                        ],
                    ],
                ],
            ],
            'mappings' => [
                'properties' => [
                    'productId' => ['type' => 'keyword'],
                    'categoryId' => ['type' => 'keyword'],
                    'categoryName' => [
                        'type' => 'text',
                        'analyzer' => 'mgz_pt',
                        'fields' => ['keyword' => ['type' => 'keyword']],
                    ],
                    'name' => [
                        'type' => 'text',
                        'analyzer' => 'mgz_pt',
                        'fields' => ['keyword' => ['type' => 'keyword']],
                    ],
                    'description' => ['type' => 'text', 'analyzer' => 'mgz_pt'],
                    'price' => ['type' => 'float'],
                    'images' => ['type' => 'keyword', 'index' => false],
                    'sizes' => ['type' => 'keyword'],
                    'flavors' => [
                        'type' => 'nested',
                        'properties' => [
                            'flavorId' => ['type' => 'keyword'],
                            'name' => ['type' => 'text', 'analyzer' => 'mgz_pt'],
                            'available' => ['type' => 'boolean'],
                        ],
                    ],
                    'extras' => [
                        'type' => 'nested',
                        'properties' => [
                            'extraId' => ['type' => 'keyword'],
                            'name' => ['type' => 'text', 'analyzer' => 'mgz_pt'],
                            'additionalPrice' => ['type' => 'float'],
                            'available' => ['type' => 'boolean'],
                        ],
                    ],
                    'active' => ['type' => 'boolean'],
                    'available' => ['type' => 'boolean'],
                    'syncedAt' => ['type' => 'date'],
                ],
            ],
        ];

        $res = self::request('PUT', '/' . $index, $mapping);
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    /**
     * @param array<int, array<string, mixed>> $docs
     */
    public static function bulkIndexCatalog(array $docs): bool
    {
        if ($docs === []) {
            return true;
        }

        $index = self::indexName();
        $ndjson = '';
        foreach ($docs as $doc) {
            $ndjson .= json_encode(['index' => ['_index' => $index, '_id' => $doc['productId']]], JSON_UNESCAPED_UNICODE) . "\n";
            $ndjson .= json_encode($doc, JSON_UNESCAPED_UNICODE) . "\n";
        }

        $res = self::request('POST', '/_bulk?refresh=true', $ndjson, 'application/x-ndjson');
        return $res['status'] >= 200 && $res['status'] < 300 && empty($res['body']['errors']);
    }

    /**
     * @param array<string, mixed> $partialFields
     */
    public static function updateCatalogDocument(string $productId, array $partialFields): bool
    {
        $index = self::indexName();
        $res = self::request(
            'POST',
            '/' . $index . '/_update/' . rawurlencode($productId) . '?refresh=true',
            ['doc' => $partialFields]
        );
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    /**
     * @param array<string, mixed> $doc
     */
    public static function indexCatalogDocument(array $doc): bool
    {
        $index = self::indexName();
        $id = (string) ($doc['productId'] ?? '');
        if ($id === '') {
            return false;
        }
        $res = self::request('PUT', '/' . $index . '/_doc/' . rawurlencode($id) . '?refresh=true', $doc);
        return $res['status'] >= 200 && $res['status'] < 300;
    }

    public static function deleteCatalogDocument(string $productId): bool
    {
        $index = self::indexName();
        $res = self::request('DELETE', '/' . $index . '/_doc/' . rawurlencode($productId) . '?refresh=true');
        return ($res['status'] >= 200 && $res['status'] < 300) || $res['status'] === 404;
    }

    /**
     * @return array{ok: bool, items: array<int, array<string, mixed>>, total: int}
     */
    public static function searchCatalog(string $queryText): array
    {
        $index = self::indexName();
        $body = [
            'size' => 30,
            'query' => [
                'bool' => [
                    'filter' => [
                        ['term' => ['active' => true]],
                    ],
                    'should' => [
                        [
                            'multi_match' => [
                                'query' => $queryText,
                                'fields' => ['name^3', 'categoryName^2', 'description'],
                                'fuzziness' => 'AUTO',
                            ],
                        ],
                        [
                            'nested' => [
                                'path' => 'flavors',
                                'query' => [
                                    'match' => [
                                        'flavors.name' => [
                                            'query' => $queryText,
                                            'fuzziness' => 'AUTO',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        [
                            'nested' => [
                                'path' => 'extras',
                                'query' => [
                                    'match' => [
                                        'extras.name' => [
                                            'query' => $queryText,
                                            'fuzziness' => 'AUTO',
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'minimum_should_match' => 1,
                ],
            ],
        ];

        $res = self::request('POST', '/' . $index . '/_search', $body);
        if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($res['body'])) {
            return ['ok' => false, 'items' => [], 'total' => 0];
        }

        $hits = $res['body']['hits']['hits'] ?? [];
        $items = [];
        foreach ($hits as $hit) {
            if (isset($hit['_source']) && is_array($hit['_source'])) {
                $item = $hit['_source'];
                $item['_score'] = $hit['_score'] ?? null;
                $items[] = $item;
            }
        }

        $total = (int) ($res['body']['hits']['total']['value'] ?? count($items));
        return ['ok' => true, 'items' => $items, 'total' => $total];
    }
}
