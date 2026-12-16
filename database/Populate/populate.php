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

mt_srand(20261215);

function bsonDate(DateTimeImmutable $dt): UTCDateTime
{
    return new UTCDateTime($dt->getTimestamp() * 1000);
}

echo "=== MGZ — Populando MongoDB (65 dias / 2+ meses), Redis e Elasticsearch ===\n";

// 1. Reset do banco MongoDB
MongoConnection::dropDatabase();
echo "[MongoDB] Banco '" . MongoConnection::dbName() . "' limpo.\n";

$now = new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
$createdBase = $now->modify('-70 days');

// 2. Users (root, admin, caixa)
$rootId = new ObjectId();
$admin1Id = new ObjectId();
$admin2Id = new ObjectId();
$caixa1Id = new ObjectId();
$caixa2Id = new ObjectId();

$users = [
    [
        '_id' => $rootId,
        'name' => 'Marcos Olenka (Root)',
        'user' => 'root',
        'hashPassword' => password_hash('root123', PASSWORD_BCRYPT),
        'role' => 'root',
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ],
    [
        '_id' => $admin1Id,
        'name' => 'Administrador Geral',
        'user' => 'admin',
        'hashPassword' => password_hash('admin123', PASSWORD_BCRYPT),
        'role' => 'admin',
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ],
    [
        '_id' => $admin2Id,
        'name' => 'Emilly Zatti',
        'user' => 'emilly',
        'hashPassword' => password_hash('admin123', PASSWORD_BCRYPT),
        'role' => 'admin',
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ],
    [
        '_id' => $caixa1Id,
        'name' => 'Operador Caixa 01',
        'user' => 'caixa1',
        'hashPassword' => password_hash('caixa123', PASSWORD_BCRYPT),
        'role' => 'caixa',
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ],
    [
        '_id' => $caixa2Id,
        'name' => 'Operador Caixa 02',
        'user' => 'caixa2',
        'hashPassword' => password_hash('caixa123', PASSWORD_BCRYPT),
        'role' => 'caixa',
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ],
];
MongoConnection::insertMany('Users', $users);

// 3. Categories
$catSorvetesId = new ObjectId();
$catMilkshakesId = new ObjectId();
$catAcaiId = new ObjectId();
$catBebidasId = new ObjectId();

$categories = [
    ['_id' => $catSorvetesId, 'name' => 'Sorvetes', 'active' => true, 'position' => 1, 'createdAt' => bsonDate($createdBase), 'updatedAt' => bsonDate($createdBase)],
    ['_id' => $catMilkshakesId, 'name' => 'Milkshakes', 'active' => true, 'position' => 2, 'createdAt' => bsonDate($createdBase), 'updatedAt' => bsonDate($createdBase)],
    ['_id' => $catAcaiId, 'name' => 'Açaí', 'active' => true, 'position' => 3, 'createdAt' => bsonDate($createdBase), 'updatedAt' => bsonDate($createdBase)],
    ['_id' => $catBebidasId, 'name' => 'Bebidas', 'active' => true, 'position' => 4, 'createdAt' => bsonDate($createdBase), 'updatedAt' => bsonDate($createdBase)],
];
$categoryMap = [
    (string) $catSorvetesId => 'Sorvetes',
    (string) $catMilkshakesId => 'Milkshakes',
    (string) $catAcaiId => 'Açaí',
    (string) $catBebidasId => 'Bebidas',
];
MongoConnection::insertMany('Categories', $categories);

// 4. Flavors
$flavorDefs = [
    ['Chocolate Belga', true],
    ['Morango Silvestre', true],
    ['Creme Baunilha', true],
    ['Ninho Trufado', true],
    ['Flocos', true],
    ['Doce de Leite', true],
    ['Maracujá', true],
    ['Limão Siciliano', true],
    ['Oreo Cookies', true],
    ['Açaí Tradicional', true],
    ['Açaí com Banana', true],
    ['Pistache Italiano', false], // Indisponível para teste de estoque (RF15/RN02)
];

$flavors = [];
$flavorsByName = [];
foreach ($flavorDefs as [$fName, $fAvail]) {
    $id = new ObjectId();
    $doc = [
        '_id' => $id,
        'name' => $fName,
        'available' => $fAvail,
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ];
    $flavors[] = $doc;
    $flavorsByName[$fName] = $doc;
}
MongoConnection::insertMany('Flavors', $flavors);

// 5. Extras
$extraDefs = [
    ['Nutella', 5.50, true],
    ['Leite em Pó', 3.00, true],
    ['Leite Condensado', 2.50, true],
    ['Granola Crocante', 2.50, true],
    ['Morango Fresco', 4.00, true],
    ['Paçoca Triturada', 2.00, true],
    ['Calda de Chocolate', 2.50, true],
    ['Chantilly', 3.50, true],
    ['Confetes Coloridos', 2.00, true],
    ['Castanha de Caju', 4.50, true],
];

$extras = [];
$extrasByName = [];
foreach ($extraDefs as [$eName, $ePrice, $eAvail]) {
    $id = new ObjectId();
    $doc = [
        '_id' => $id,
        'name' => $eName,
        'additionalPrice' => $ePrice,
        'available' => $eAvail,
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ];
    $extras[] = $doc;
    $extrasByName[$eName] = $doc;
}
MongoConnection::insertMany('Extras', $extras);

$pickFlavors = static function (array $names) use ($flavorsByName): array {
    $out = [];
    foreach ($names as $n) {
        $f = $flavorsByName[$n];
        $out[] = ['flavorId' => $f['_id'], 'name' => $f['name']];
    }
    return $out;
};

$pickExtras = static function (array $names) use ($extrasByName): array {
    $out = [];
    foreach ($names as $n) {
        $e = $extrasByName[$n];
        $out[] = ['extraId' => $e['_id'], 'name' => $e['name'], 'additionalPrice' => $e['additionalPrice']];
    }
    return $out;
};

// 6. Products
$productDefs = [
    [$catSorvetesId, 'Casquinha Artesanal', 'Casquinha crocante feita na hora com até 2 bolas de sorvete.', 12.00, ['1 Bola', '2 Bolas'], ['Chocolate Belga', 'Morango Silvestre', 'Creme Baunilha', 'Ninho Trufado', 'Flocos'], ['Calda de Chocolate', 'Confetes Coloridos', 'Nutella'], true, true],
    [$catSorvetesId, 'Cascão Recheado', 'Cascão artesanal banhado em chocolate com sorvete cremoso.', 18.50, ['2 Bolas', '3 Bolas'], ['Chocolate Belga', 'Ninho Trufado', 'Doce de Leite', 'Oreo Cookies'], ['Nutella', 'Chantilly', 'Paçoca Triturada'], true, true],
    [$catSorvetesId, 'Sundae Clássico', 'Taça com sorvete de massa, calda quente, chantilly e castanhas.', 21.00, ['300ml'], ['Creme Baunilha', 'Chocolate Belga', 'Morango Silvestre'], ['Calda de Chocolate', 'Chantilly', 'Castanha de Caju'], true, true],
    [$catSorvetesId, 'Pote Sorvete Família', 'Pote térmico para levar com até 3 sabores à escolha.', 42.00, ['500ml', '1L'], ['Chocolate Belga', 'Morango Silvestre', 'Flocos', 'Doce de Leite', 'Limão Siciliano', 'Maracujá'], ['Calda de Chocolate', 'Confetes Coloridos'], true, true],
    [$catSorvetesId, 'Gelato Pistache Especial', 'Edição limitada com pistache italiano torrado.', 24.00, ['1 Bola', '2 Bolas'], ['Pistache Italiano'], ['Calda de Chocolate'], false, true], // Esgotado
    [$catMilkshakesId, 'Milkshake Oreo Supremo', 'Milkshake cremoso batido com biscoito Oreo e borda de chocolate.', 22.90, ['300ml', '500ml'], ['Oreo Cookies', 'Creme Baunilha'], ['Chantilly', 'Nutella', 'Calda de Chocolate'], true, true],
    [$catMilkshakesId, 'Milkshake Morango Cremoso', 'Sorvete de morango silvestre com leite gelado e calda de fruta.', 19.90, ['300ml', '500ml'], ['Morango Silvestre'], ['Chantilly', 'Morango Fresco', 'Leite Condensado'], true, true],
    [$catMilkshakesId, 'Milkshake Chocolate Belga', 'Intenso milkshake de chocolate belga com raspas e calda.', 21.90, ['300ml', '500ml'], ['Chocolate Belga'], ['Chantilly', 'Nutella', 'Calda de Chocolate'], true, true],
    [$catMilkshakesId, 'Milkshake Ninho com Nutella', 'Combinação clássica de leite Ninho trufado e creme de avelã.', 24.50, ['300ml', '500ml'], ['Ninho Trufado'], ['Nutella', 'Leite em Pó', 'Chantilly'], true, true],
    [$catAcaiId, 'Açaí no Copo Tradicional', 'Açaí puro batido na hora, cremoso e gelado.', 18.00, ['300ml', '500ml', '700ml'], ['Açaí Tradicional', 'Açaí com Banana'], ['Leite em Pó', 'Leite Condensado', 'Granola Crocante', 'Morango Fresco', 'Paçoca Triturada', 'Nutella'], true, true],
    [$catAcaiId, 'Tigela Açaí Energia', 'Tigela generosa de açaí acompanhada de frutas e granola.', 26.50, ['400ml', '600ml'], ['Açaí Tradicional', 'Açaí com Banana'], ['Granola Crocante', 'Morango Fresco', 'Castanha de Caju', 'Leite Condensado'], true, true],
    [$catAcaiId, 'Açaí Trufado com Nutella', 'Camadas alternadas de açaí, leite em pó e creme de Nutella.', 28.90, ['300ml', '500ml'], ['Açaí Tradicional'], ['Nutella', 'Leite em Pó', 'Morango Fresco', 'Paçoca Triturada'], true, true],
    [$catBebidasId, 'Água Mineral Sem Gás', 'Garrafa 500ml bem gelada.', 5.00, ['500ml'], [], [], true, true],
    [$catBebidasId, 'Água Mineral Com Gás', 'Garrafa 500ml com gás.', 5.50, ['500ml'], [], [], true, true],
    [$catBebidasId, 'Refrigerante Lata', 'Lata 350ml servida gelada.', 7.00, ['350ml'], [], [], true, true],
    [$catBebidasId, 'Suco Natural de Laranja', 'Suco fresco espremido na hora.', 10.50, ['300ml', '500ml'], [], [], true, true],
    [$catSorvetesId, 'Banana Split Vintage (Inativo)', 'Produto sazonal desativado preservando histórico de vendas.', 25.00, ['Único'], ['Creme Baunilha', 'Chocolate Belga'], ['Chantilly', 'Calda de Chocolate'], false, false],
];

$productImages = [
    'casquinha-artesanal.svg',
    'cascao-recheado.svg',
    'sundae-classico.svg',
    'pote-sorvete-familia.svg',
    'gelato-pistache-especial.svg',
    'milkshake-oreo-supremo.svg',
    'milkshake-morango-cremoso.svg',
    'milkshake-chocolate-belga.svg',
    'milkshake-ninho-com-nutella.svg',
    'acai-no-copo-tradicional.svg',
    'tigela-acai-energia.svg',
    'acai-trufado-com-nutella.svg',
    'agua-mineral-sem-gas.svg',
    'agua-mineral-com-gas.svg',
    'refrigerante-lata.svg',
    'suco-natural-de-laranja.svg',
    'banana-split-vintage-inativo.svg',
];

$products = [];
$activeProducts = [];
foreach ($productDefs as $idx => [$catId, $name, $desc, $price, $sizes, $fNames, $eNames, $avail, $active]) {
    $id = new ObjectId();
    $imgFile = $productImages[$idx] ?? 'casquinha-artesanal.svg';
    $doc = [
        '_id' => $id,
        'categoryId' => $catId,
        'name' => $name,
        'description' => $desc,
        'price' => $price,
        'images' => ['/assets/images/products/' . $imgFile],
        'sizes' => $sizes,
        'flavors' => $pickFlavors($fNames),
        'extras' => $pickExtras($eNames),
        'available' => $avail,
        'active' => $active,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($createdBase),
    ];
    $products[] = $doc;
    if ($active && $avail) {
        $activeProducts[] = $doc;
    }
}
MongoConnection::insertMany('Products', $products);

// 7. PrintAgents
$printAgents = [
    [
        '_id' => new ObjectId(),
        'agentId' => 'agent-balcao-01',
        'name' => 'Terminal Balcão Principal (Linux)',
        'osType' => 'linux_cups',
        'apiKeyHash' => hash('sha256', 'mgz-agent-balcao-01-dev-key'),
        'allowedIp' => '192.168.1.50',
        'paperWidthMm' => 80,
        'status' => 'Online',
        'queues' => [
            ['queueName' => 'EPSON_TM_T20X_CLIENTE', 'printerStatus' => 'Online'],
            ['queueName' => 'EPSON_TM_T20X_CAIXA', 'printerStatus' => 'Online'],
        ],
        'lastHeartbeatAt' => bsonDate($now->modify('-15 seconds')),
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($now),
    ],
    [
        '_id' => new ObjectId(),
        'agentId' => 'agent-cozinha-01',
        'name' => 'Terminal Cozinha Montagem (Windows)',
        'osType' => 'windows_spooler',
        'apiKeyHash' => hash('sha256', 'mgz-agent-cozinha-01-dev-key'),
        'allowedIp' => '192.168.1.55',
        'paperWidthMm' => 80,
        'status' => 'Online',
        'queues' => [
            ['queueName' => 'ELGIN_I9_COZINHA', 'printerStatus' => 'Online'],
        ],
        'lastHeartbeatAt' => bsonDate($now->modify('-22 seconds')),
        'active' => true,
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($now),
    ],
];
MongoConnection::insertMany('PrintAgents', $printAgents);

// 8. Terminals
$terminals = [
    [
        '_id' => new ObjectId(),
        'name' => 'Totem Autoatendimento 01',
        'type' => 'totem',
        'apiKeyHash' => hash('sha256', 'mgz-totem-01-dev-key'),
        'allowedIp' => '192.168.1.20',
        'active' => true,
        'lastSeenAt' => bsonDate($now->modify('-10 seconds')),
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($now),
    ],
    [
        '_id' => new ObjectId(),
        'name' => 'Painel de Senhas Salão',
        'type' => 'password_panel',
        'apiKeyHash' => hash('sha256', 'mgz-panel-01-dev-key'),
        'allowedIp' => '192.168.1.30',
        'active' => true,
        'lastSeenAt' => bsonDate($now->modify('-5 seconds')),
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($now),
    ],
    [
        '_id' => new ObjectId(),
        'name' => 'Tablet Cozinha KDS',
        'type' => 'kitchen_kds',
        'apiKeyHash' => hash('sha256', 'mgz-kds-01-dev-key'),
        'allowedIp' => '192.168.1.40',
        'active' => true,
        'lastSeenAt' => bsonDate($now->modify('-8 seconds')),
        'createdAt' => bsonDate($createdBase),
        'updatedAt' => bsonDate($now),
    ],
];
MongoConnection::insertMany('Terminals', $terminals);

// 9. SystemSettings
$settings = [
    [
        '_id' => new ObjectId(),
        'establishmentName' => 'MGZ Sorveteria & Açaí',
        'logoUrl' => '/assets/images/logo-mgz.svg',
        'inactivityTimeoutSeconds' => 60,
        'inactivityCountdownSeconds' => 15,
        'panelReadyDisplayMinutes' => 5,
        'maxProductImageSizeKb' => 2048,
        'cpfEnabled' => true,
        'kitchenOutputMode' => 'Híbrido',
        'paymentGateway' => [
            'environment' => 'homologacao',
            'apiEndpoint' => 'https://sandbox.tef-pix.local/v1',
            'encryptedCredentials' => 'enc:v1:' . base64_encode('sandbox-encrypted-placeholder'),
            'enabledMethods' => ['Cartão de Crédito', 'Cartão de Débito', 'PIX', 'Dinheiro'],
        ],
        'printRouting' => [
            'customerCoupon' => ['agentId' => 'agent-balcao-01', 'queueName' => 'EPSON_TM_T20X_CLIENTE'],
            'kitchenTicket' => ['agentId' => 'agent-cozinha-01', 'queueName' => 'ELGIN_I9_COZINHA'],
            'cashierReprint' => ['agentId' => 'agent-balcao-01', 'queueName' => 'EPSON_TM_T20X_CAIXA'],
        ],
        'updatedByUserId' => $rootId,
        'updatedAt' => bsonDate($now),
    ],
];
MongoConnection::insertMany('SystemSettings', $settings);

// 10. Orders, Payments, PrintJobs, DailyCounters, AuditLogs — 65 dias (2+ meses)
$orders = [];
$payments = [];
$printJobs = [];
$dailyCounters = [];
$auditLogs = [];

$methodsWeighted = ['PIX', 'PIX', 'Cartão de Débito', 'Cartão de Débito', 'Cartão de Crédito', 'Cartão de Crédito', 'Dinheiro'];
$sampleCpfs = [null, null, null, '11144477735', '52998224725', '39053344705'];
$cashierUsers = [$caixa1Id, $caixa2Id];

$buildItems = static function () use ($activeProducts): array {
    $itemCount = mt_rand(1, 3);
    $items = [];
    $orderTotal = 0.0;

    for ($i = 0; $i < $itemCount; $i++) {
        $prod = $activeProducts[mt_rand(0, count($activeProducts) - 1)];
        $qty = mt_rand(1, 2);
        $size = $prod['sizes'] !== [] ? $prod['sizes'][mt_rand(0, count($prod['sizes']) - 1)] : null;

        $chosenFlavors = [];
        if ($prod['flavors'] !== []) {
            $fCount = min(count($prod['flavors']), mt_rand(1, 2));
            $fPool = $prod['flavors'];
            shuffle($fPool);
            for ($f = 0; $f < $fCount; $f++) {
                $chosenFlavors[] = ['name' => $fPool[$f]['name']];
            }
        }

        $chosenExtras = [];
        $extrasSum = 0.0;
        if ($prod['extras'] !== [] && mt_rand(1, 100) <= 65) {
            $eCount = min(count($prod['extras']), mt_rand(1, 2));
            $ePool = $prod['extras'];
            shuffle($ePool);
            for ($e = 0; $e < $eCount; $e++) {
                $chosenExtras[] = [
                    'name' => $ePool[$e]['name'],
                    'additionalPrice' => $ePool[$e]['additionalPrice'],
                ];
                $extrasSum += (float) $ePool[$e]['additionalPrice'];
            }
        }

        $unitPrice = (float) $prod['price'];
        $subtotal = round(($unitPrice + $extrasSum) * $qty, 2);
        $orderTotal = round($orderTotal + $subtotal, 2);

        $items[] = [
            'productId' => $prod['_id'],
            'name' => $prod['name'],
            'size' => $size,
            'unitaryPrice' => $unitPrice,
            'quantity' => $qty,
            'flavors' => $chosenFlavors,
            'extras' => $chosenExtras,
            'subtotal' => $subtotal,
        ];
    }

    return [$items, $orderTotal];
};

// Histórico: últimos 64 dias (dia -64 até ontem)
for ($daysAgo = 64; $daysAgo >= 1; $daysAgo--) {
    $dayDate = $now->modify("-{$daysAgo} days");
    $dateKey = $dayDate->format('Y-m-d');
    $dayOfWeek = (int) $dayDate->format('N'); // 6,7 = fim de semana
    $ordersToday = ($dayOfWeek >= 6) ? mt_rand(4, 6) : mt_rand(3, 5);

    for ($seq = 1; $seq <= $ordersToday; $seq++) {
        $orderId = new ObjectId();
        $hour = mt_rand(13, 21);
        $minute = mt_rand(0, 59);
        $orderTime = $dayDate->setTime($hour, $minute, mt_rand(0, 59));

        [$items, $total] = $buildItems();
        $method = $methodsWeighted[mt_rand(0, count($methodsWeighted) - 1)];
        $isCanceled = ($method === 'Dinheiro' && mt_rand(1, 100) <= 22);
        $cpf = $sampleCpfs[mt_rand(0, count($sampleCpfs) - 1)];
        $barcode = sprintf('MGZ%s%06d', $dayDate->format('Ymd'), $seq);

        $preparingAt = null;
        $readyAt = null;
        $lastCalledAt = null;
        $doneAt = null;
        $canceledAt = null;

        if ($isCanceled) {
            $status = 'Cancelado';
            $canceledAt = $orderTime->modify('+' . mt_rand(3, 12) . ' minutes');
            $payStatus = 'Cancelado';
            $paidAt = null;
            $confirmedBy = $cashierUsers[mt_rand(0, 1)];
        } else {
            $status = 'Entregue';
            $preparingAt = ($method === 'Dinheiro') ? $orderTime->modify('+2 minutes') : $orderTime;
            $readyAt = $preparingAt->modify('+' . mt_rand(4, 11) . ' minutes');
            $lastCalledAt = $readyAt;
            $doneAt = $readyAt->modify('+' . mt_rand(1, 4) . ' minutes');
            $payStatus = 'Efetuado';
            $paidAt = $preparingAt;
            $confirmedBy = ($method === 'Dinheiro') ? $cashierUsers[mt_rand(0, 1)] : null;
        }

        $orders[] = [
            '_id' => $orderId,
            'requestNumber' => $seq,
            'dailySequenceDate' => $dateKey,
            'barcode' => $barcode,
            'status' => $status,
            'customerCpf' => $cpf,
            'items' => $items,
            'total' => $total,
            'statusVersion' => $isCanceled ? 2 : 3,
            'createdAt' => bsonDate($orderTime),
            'preparingAt' => $preparingAt ? bsonDate($preparingAt) : null,
            'readyAt' => $readyAt ? bsonDate($readyAt) : null,
            'lastCalledAt' => $lastCalledAt ? bsonDate($lastCalledAt) : null,
            'doneAt' => $doneAt ? bsonDate($doneAt) : null,
            'canceledAt' => $canceledAt ? bsonDate($canceledAt) : null,
            'updatedAt' => bsonDate($doneAt ?? $canceledAt ?? $orderTime),
        ];

        $payments[] = [
            '_id' => new ObjectId(),
            'orderId' => $orderId,
            'method' => $method,
            'status' => $payStatus,
            'amount' => $total,
            'transactionId' => ($method === 'Dinheiro') ? null : strtoupper(substr(md5($barcode), 0, 16)),
            'confirmedByUserId' => $confirmedBy,
            'paidAt' => $paidAt ? bsonDate($paidAt) : null,
            'createdAt' => bsonDate($orderTime),
            'updatedAt' => bsonDate($paidAt ?? $canceledAt ?? $orderTime),
        ];

        // PrintJobs para alguns pedidos recentes (últimos 10 dias) para manter volume leve
        if ($daysAgo <= 10) {
            $printJobs[] = [
                '_id' => new ObjectId(),
                'orderId' => $orderId,
                'purpose' => 'customer_coupon',
                'agentId' => 'agent-balcao-01',
                'queueName' => 'EPSON_TM_T20X_CLIENTE',
                'payload' => ['requestNumber' => $seq, 'total' => $total, 'method' => $method],
                'status' => 'PRINTED',
                'failureReason' => null,
                'attempts' => 1,
                'createdAt' => bsonDate($orderTime),
                'processedAt' => bsonDate($orderTime->modify('+2 seconds')),
            ];

            if (!$isCanceled) {
                $simulatedFail = ($daysAgo === 2 && $seq === 1);
                $printJobs[] = [
                    '_id' => new ObjectId(),
                    'orderId' => $orderId,
                    'purpose' => 'kitchen_ticket',
                    'agentId' => 'agent-cozinha-01',
                    'queueName' => 'ELGIN_I9_COZINHA',
                    'payload' => ['requestNumber' => $seq, 'barcode' => $barcode, 'itemsCount' => count($items)],
                    'status' => $simulatedFail ? 'FAILED' : 'PRINTED',
                    'failureReason' => $simulatedFail ? 'Sem Bobina' : null,
                    'attempts' => $simulatedFail ? 2 : 1,
                    'createdAt' => bsonDate($preparingAt),
                    'processedAt' => bsonDate($preparingAt->modify('+3 seconds')),
                ];
            }
        }

        if ($method === 'Dinheiro') {
            $auditLogs[] = [
                '_id' => new ObjectId(),
                'category' => 'audit',
                'level' => 'INFO',
                'action' => $isCanceled ? 'CASH_PAYMENT_CANCELED' : 'CASH_PAYMENT_CONFIRMED',
                'actorUserId' => $confirmedBy,
                'actorRole' => 'caixa',
                'targetEntity' => 'Orders',
                'targetId' => (string) $orderId,
                'details' => ['requestNumber' => $seq, 'amount' => $total],
                'createdAt' => bsonDate($paidAt ?? $canceledAt ?? $orderTime),
            ];
        }
    }

    $dailyCounters[] = [
        '_id' => $dateKey,
        'lastSequence' => $ordersToday,
        'updatedAt' => bsonDate($dayDate->setTime(22, 0, 0)),
    ];
}

// Pedidos de HOJE (em múltiplos status ativos para testar Totem, Caixa, KDS e Painel de Senhas!)
$todayKey = $now->format('Y-m-d');
$todaySpecs = [
    ['status' => 'Entregue', 'method' => 'PIX', 'minsAgo' => 75],
    ['status' => 'Entregue', 'method' => 'Cartão de Crédito', 'minsAgo' => 58],
    ['status' => 'Entregue', 'method' => 'Dinheiro', 'minsAgo' => 42],
    ['status' => 'Pronto', 'method' => 'PIX', 'minsAgo' => 14],
    ['status' => 'Pronto', 'method' => 'Cartão de Débito', 'minsAgo' => 9],
    ['status' => 'Em Preparo', 'method' => 'PIX', 'minsAgo' => 8],
    ['status' => 'Em Preparo', 'method' => 'Cartão de Crédito', 'minsAgo' => 6],
    ['status' => 'Em Preparo', 'method' => 'Dinheiro', 'minsAgo' => 4],
    ['status' => 'Em Preparo', 'method' => 'Cartão de Débito', 'minsAgo' => 2],
    ['status' => 'Pendente', 'method' => 'Dinheiro', 'minsAgo' => 3],
    ['status' => 'Pendente', 'method' => 'Dinheiro', 'minsAgo' => 1],
];

foreach ($todaySpecs as $idx => $spec) {
    $seq = $idx + 1;
    $orderId = new ObjectId();
    $orderTime = $now->modify("-{$spec['minsAgo']} minutes");
    [$items, $total] = $buildItems();
    $barcode = sprintf('MGZ%s%06d', $now->format('Ymd'), $seq);
    $status = $spec['status'];
    $method = $spec['method'];

    $preparingAt = in_array($status, ['Em Preparo', 'Pronto', 'Entregue'], true) ? $orderTime : null;
    $readyAt = in_array($status, ['Pronto', 'Entregue'], true) ? $orderTime->modify('+4 minutes') : null;
    $doneAt = ($status === 'Entregue') ? $orderTime->modify('+7 minutes') : null;
    $payStatus = ($status === 'Pendente') ? 'Pendente' : 'Efetuado';

    $orders[] = [
        '_id' => $orderId,
        'requestNumber' => $seq,
        'dailySequenceDate' => $todayKey,
        'barcode' => $barcode,
        'status' => $status,
        'customerCpf' => ($seq % 3 === 0) ? '52998224725' : null,
        'items' => $items,
        'total' => $total,
        'statusVersion' => 1,
        'createdAt' => bsonDate($orderTime),
        'preparingAt' => $preparingAt ? bsonDate($preparingAt) : null,
        'readyAt' => $readyAt ? bsonDate($readyAt) : null,
        'lastCalledAt' => $readyAt ? bsonDate($readyAt) : null,
        'doneAt' => $doneAt ? bsonDate($doneAt) : null,
        'canceledAt' => null,
        'updatedAt' => bsonDate($doneAt ?? $readyAt ?? $orderTime),
    ];

    $payments[] = [
        '_id' => new ObjectId(),
        'orderId' => $orderId,
        'method' => $method,
        'status' => $payStatus,
        'amount' => $total,
        'transactionId' => ($method === 'Dinheiro') ? null : strtoupper(substr(md5($barcode), 0, 16)),
        'confirmedByUserId' => ($method === 'Dinheiro' && $payStatus === 'Efetuado') ? $caixa1Id : null,
        'paidAt' => ($payStatus === 'Efetuado') ? bsonDate($orderTime) : null,
        'createdAt' => bsonDate($orderTime),
        'updatedAt' => bsonDate($orderTime),
    ];
}

$dailyCounters[] = [
    '_id' => $todayKey,
    'lastSequence' => count($todaySpecs),
    'updatedAt' => bsonDate($now),
];

// Logs técnicos adicionais
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'audit',
    'level' => 'INFO',
    'action' => 'ROOT_SETTINGS_UPDATED',
    'actorUserId' => $rootId,
    'actorRole' => 'root',
    'targetEntity' => 'SystemSettings',
    'targetId' => (string) $settings[0]['_id'],
    'details' => ['kitchenOutputMode' => 'Híbrido'],
    'createdAt' => bsonDate($now->modify('-10 days')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'integration_print',
    'level' => 'WARN',
    'action' => 'PRINTER_OUT_OF_PAPER',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'PrintAgents',
    'targetId' => 'agent-cozinha-01',
    'details' => [
        'queueName' => 'ELGIN_I9_COZINHA',
        'message' => 'Sensor de bobina reportou falta de papel durante impressão de comanda',
        'fallback' => 'KDS ativo em modo Híbrido',
    ],
    'createdAt' => bsonDate($now->modify('-2 days')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'integration_print',
    'level' => 'ERROR',
    'action' => 'PRINT_AGENT_HEARTBEAT_TIMEOUT',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'PrintAgents',
    'targetId' => 'agent-balcao-01',
    'details' => [
        'queueName' => 'EPSON_TM_T20X_CLIENTE',
        'errorCode' => 'AGENT_OFFLINE_60S',
        'message' => 'Agente local ficou sem responder heartbeat por 65 segundos e reconectou em seguida',
    ],
    'createdAt' => bsonDate($now->modify('-5 days')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'integration_tef_pix',
    'level' => 'ERROR',
    'action' => 'TEF_GATEWAY_TIMEOUT',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'Payments',
    'targetId' => 'totem-01',
    'details' => [
        'provider' => 'TEF-Sandbox',
        'method' => 'Cartão de Crédito',
        'errorCode' => 'HTTP_504_TIMEOUT',
        'latencyMs' => 15020,
        'message' => 'Tempo limite excedido ao aguardar resposta da maquininha TEF',
    ],
    'createdAt' => bsonDate($now->modify('-1 day')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'integration_tef_pix',
    'level' => 'WARN',
    'action' => 'PIX_QRCODE_EXPIRED',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'Payments',
    'targetId' => 'totem-01',
    'details' => [
        'provider' => 'PIX-Sandbox',
        'method' => 'PIX',
        'errorCode' => 'PIX_TIMEOUT_90S',
        'message' => 'QR Code PIX expirou sem confirmação de pagamento do cliente',
    ],
    'createdAt' => bsonDate($now->modify('-3 hours')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'integration_tef_pix',
    'level' => 'ERROR',
    'action' => 'PIX_API_CONNECTION_REFUSED',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'Payments',
    'targetId' => 'totem-01',
    'details' => [
        'provider' => 'PIX-Sandbox',
        'errorCode' => 'CURL_7_CONN_REFUSED',
        'message' => 'Falha temporária de conexão TLS com endpoint PIX; nova tentativa bem-sucedida em 8s',
    ],
    'createdAt' => bsonDate($now->modify('-6 days')),
];
$auditLogs[] = [
    '_id' => new ObjectId(),
    'category' => 'sync_elasticsearch',
    'level' => 'INFO',
    'action' => 'CATALOG_RECONCILIATION_OK',
    'actorUserId' => null,
    'actorRole' => null,
    'targetEntity' => 'Products',
    'targetId' => null,
    'details' => ['indexedDocuments' => count($products), 'intervalMinutes' => 15],
    'createdAt' => bsonDate($now->modify('-5 minutes')),
];

MongoConnection::insertMany('Orders', $orders);
MongoConnection::insertMany('Payments', $payments);
MongoConnection::insertMany('PrintJobs', $printJobs);
MongoConnection::insertMany('DailyCounters', $dailyCounters);
MongoConnection::insertMany('AuditAndIntegrationLogs', $auditLogs);

// Índices MongoDB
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

echo sprintf(
    "[MongoDB] Inseridos: %d Users, %d Categories, %d Flavors, %d Extras, %d Products, %d Orders (65 dias), %d Payments, %d DailyCounters, %d PrintJobs, %d Logs.\n",
    count($users),
    count($categories),
    count($flavors),
    count($extras),
    count($products),
    count($orders),
    count($payments),
    count($dailyCounters),
    count($printJobs),
    count($auditLogs)
);

// 11. Aquecimento do Cache Redis (TTL 5 min / 300s — RN14)
RedisConnection::deleteByPrefix('catalog:');
$normCategories = MongoConnection::find('Categories', ['active' => true], ['sort' => ['position' => 1]]);
$normProductsAll = MongoConnection::find('Products', ['active' => true], ['sort' => ['name' => 1]]);
$normFlavors = MongoConnection::find('Flavors', ['active' => true], ['sort' => ['name' => 1]]);
$normExtras = MongoConnection::find('Extras', ['active' => true], ['sort' => ['name' => 1]]);

RedisConnection::setJson('catalog:categories:active', $normCategories);
RedisConnection::setJson('catalog:products:all', $normProductsAll);
RedisConnection::setJson('catalog:flavors:active', $normFlavors);
RedisConnection::setJson('catalog:extras:active', $normExtras);

foreach ($normCategories as $cat) {
    $catProducts = array_values(array_filter(
        $normProductsAll,
        static fn (array $p): bool => ($p['categoryId'] ?? '') === $cat['_id']
    ));
    RedisConnection::setJson('catalog:products:category:' . $cat['_id'], $catProducts);
}
echo "[Redis] Chaves 'catalog:*' populadas com TTL de " . RedisConnection::defaultTtl() . " segundos (5 min).\n";

// 12. Criação e Indexação no Elasticsearch (RN15)
$esIndexOk = ElasticsearchClient::recreateCatalogIndex();
$esDocs = [];
$syncedAt = date(DATE_ATOM);

$flavorAvailMap = [];
foreach ($flavors as $f) {
    $flavorAvailMap[(string) $f['_id']] = (bool) $f['available'];
}
$extraAvailMap = [];
foreach ($extras as $e) {
    $extraAvailMap[(string) $e['_id']] = (bool) $e['available'];
}

foreach ($products as $p) {
    $catIdStr = (string) $p['categoryId'];
    $esFlavors = [];
    foreach ($p['flavors'] as $f) {
        $fId = (string) $f['flavorId'];
        $esFlavors[] = [
            'flavorId' => $fId,
            'name' => $f['name'],
            'available' => $flavorAvailMap[$fId] ?? true,
        ];
    }
    $esExtras = [];
    foreach ($p['extras'] as $e) {
        $eId = (string) $e['extraId'];
        $esExtras[] = [
            'extraId' => $eId,
            'name' => $e['name'],
            'additionalPrice' => (float) $e['additionalPrice'],
            'available' => $extraAvailMap[$eId] ?? true,
        ];
    }

    $esDocs[] = [
        'productId' => (string) $p['_id'],
        'categoryId' => $catIdStr,
        'categoryName' => $categoryMap[$catIdStr] ?? '',
        'name' => $p['name'],
        'description' => $p['description'],
        'price' => (float) $p['price'],
        'images' => $p['images'],
        'sizes' => $p['sizes'],
        'flavors' => $esFlavors,
        'extras' => $esExtras,
        'active' => (bool) $p['active'],
        'available' => (bool) $p['available'],
        'syncedAt' => $syncedAt,
    ];
}

$esBulkOk = $esIndexOk && ElasticsearchClient::bulkIndexCatalog($esDocs);
echo $esBulkOk
    ? "[Elasticsearch] Índice '" . ElasticsearchClient::indexName() . "' criado e populado com " . count($esDocs) . " documentos.\n"
    : "[Elasticsearch] AVISO: não foi possível indexar no Elasticsearch.\n";

echo "=== População concluída com sucesso! ===\n";
