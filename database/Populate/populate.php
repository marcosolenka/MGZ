<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Core\Database\ElasticsearchClient;
use Core\Database\MongoConnection;
use Core\Database\RedisConnection;
use Core\Env\EnvLoader;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

EnvLoader::init();

function bsonDate(DateTimeImmutable $dt): UTCDateTime
{
    return new UTCDateTime($dt->getTimestamp() * 1000);
}

echo "=== MGZ — Inicialização limpa (MongoDB, Redis e Elasticsearch) ===\n";

// 1. Reset completo do banco MongoDB
MongoConnection::dropDatabase();
echo "[MongoDB] Banco '" . MongoConnection::dbName() . "' limpo.\n";

$now = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));

// 2. Usuário root mínimo inicial (RN09: deve existir ao menos um perfil root ativo)
$rootId = new ObjectId();
$rootName = trim((string) ($_ENV['ROOT_NAME'] ?? getenv('ROOT_NAME') ?: 'Administrador Root'));
$rootUser = trim((string) ($_ENV['ROOT_USER'] ?? getenv('ROOT_USER') ?: 'root'));
$rootPassword = (string) ($_ENV['ROOT_PASSWORD'] ?? getenv('ROOT_PASSWORD') ?: 'root123');

MongoConnection::insertMany('Users', [[
    '_id' => $rootId,
    'name' => $rootName !== '' ? $rootName : 'Administrador Root',
    'user' => $rootUser !== '' ? $rootUser : 'root',
    'hashPassword' => password_hash($rootPassword !== '' ? $rootPassword : 'root123', PASSWORD_BCRYPT),
    'role' => 'root',
    'active' => true,
    'createdAt' => bsonDate($now),
    'updatedAt' => bsonDate($now),
]]);

// 3. Configurações mínimas iniciais (sem dados fictícios de integrações ou impressoras)
MongoConnection::insertMany('SystemSettings', [[
    '_id' => new ObjectId(),
    'establishmentName' => 'MGZ',
    'logoUrl' => '/assets/images/logo-mgz.svg',
    'totemWelcomePhrase' => 'Monte seu pedido do seu jeito em poucos toques!',
    'totemLogoSizePx' => 120,
    'alertSoundUrl' => '',
    'maxAlertAudioSizeKb' => 2048,
    'kdsAlertSoundEnabled' => true,
    'inactivityTimeoutSeconds' => 60,
    'inactivityCountdownSeconds' => 15,
    'panelReadyDisplayMinutes' => 5,
    'maxProductImageSizeKb' => 2048,
    'cpfEnabled' => true,
    'kitchenOutputMode' => 'Tela da Cozinha (KDS)',
    'paymentGateway' => [
        'environment' => 'homologacao',
        'apiEndpoint' => '',
        'encryptedCredentials' => '',
        'enabledMethods' => ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
    ],
    'printRouting' => [
        'customerCoupon' => null,
        'kitchenTicket' => null,
        'cashierReprint' => null,
    ],
    'updatedByUserId' => $rootId,
    'updatedAt' => bsonDate($now),
]]);

// 4. Índices MongoDB
MongoConnection::createIndexes('Users', [
    ['key' => ['user' => 1], 'name' => 'uniq_user', 'unique' => true],
]);
MongoConnection::createIndexes('Orders', [
    ['key' => ['dailySequenceDate' => 1, 'requestNumber' => 1], 'name' => 'uniq_daily_seq', 'unique' => true],
    ['key' => ['barcode' => 1], 'name' => 'uniq_barcode', 'unique' => true],
    ['key' => ['status' => 1, 'preparingAt' => 1], 'name' => 'idx_status_preparing'],
]);
MongoConnection::createIndexes('Payments', [
    ['key' => ['orderId' => 1], 'name' => 'idx_order_id'],
]);
MongoConnection::createIndexes('PrintAgents', [
    ['key' => ['agentId' => 1], 'name' => 'uniq_agent_id', 'unique' => true],
]);
MongoConnection::createIndexes('PrintJobs', [
    ['key' => ['agentId' => 1, 'status' => 1, 'createdAt' => 1], 'name' => 'idx_agent_queue'],
]);
MongoConnection::createIndexes('Terminals', [
    ['key' => ['apiKeyHash' => 1], 'name' => 'uniq_terminal_api_key_hash', 'unique' => true],
    ['key' => ['scope' => 1, 'active' => 1], 'name' => 'idx_terminal_scope_active'],
]);

echo "[MongoDB] Bootstrap mínimo concluído: 1 usuário root ('{$rootUser}'), 1 SystemSettings limpo e índices criados.\n";
echo "[MongoDB] Demais coleções zeradas (sem categorias, produtos, sabores, extras, pedidos, terminais ou agentes pré-cadastrados).\n";

// 5. Limpeza do Cache Redis
RedisConnection::deleteByPrefix('catalog:');
echo "[Redis] Cache 'catalog:*' limpo.\n";

// 6. Recriação do índice vazio no Elasticsearch
$esIndexOk = ElasticsearchClient::recreateCatalogIndex();
echo $esIndexOk
    ? "[Elasticsearch] Índice '" . ElasticsearchClient::indexName() . "' recriado vazio (0 documentos).\n"
    : "[Elasticsearch] AVISO: não foi possível recriar o índice no Elasticsearch.\n";

echo "=== Inicialização limpa concluída com sucesso! ===\n";
