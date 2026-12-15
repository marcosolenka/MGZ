<?php

namespace App\Controllers;

use Core\Database\ElasticsearchClient;
use Core\Database\MongoConnection;
use Core\Database\RedisConnection;
use Core\Http\Request;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use Throwable;

class ApiController
{
    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{id: string, name: string, user: string, role: string}|null
     */
    private function currentAuthUser(): ?array
    {
        if (!isset($_SESSION['mgz_user']) || !is_array($_SESSION['mgz_user'])) {
            return null;
        }
        return $_SESSION['mgz_user'];
    }

    /**
     * RNF04: Valida autenticação e perfil nas rotas protegidas.
     *
     * @param array<int, string> $allowedRoles
     * @return array{id: string, name: string, user: string, role: string}|null
     */
    private function requireRoles(array $allowedRoles): ?array
    {
        $user = $this->currentAuthUser();
        if ($user === null) {
            $this->json(['error' => 'Autenticação obrigatória para acessar este recurso.'], 401);
            return null;
        }

        if (!in_array($user['role'], $allowedRoles, true)) {
            $this->json(['error' => 'Acesso negado para o perfil atual.'], 403);
            return null;
        }

        return $user;
    }

    /**
     * RNF08: Registra trilha de auditoria sem expor senhas, tokens ou CPF.
     *
     * @param array<string, mixed> $details
     */
    private function logAudit(string $category, string $level, string $action, ?array $actor, ?string $entity, ?string $targetId, array $details = []): void
    {
        try {
            MongoConnection::insertMany('AuditAndIntegrationLogs', [[
                '_id' => new ObjectId(),
                'category' => $category,
                'level' => $level,
                'action' => $action,
                'actorUserId' => ($actor !== null && preg_match('/^[a-f0-9]{24}$/i', $actor['id']) === 1) ? new ObjectId($actor['id']) : null,
                'actorRole' => $actor['role'] ?? null,
                'targetEntity' => $entity,
                'targetId' => $targetId,
                'details' => $details,
                'createdAt' => new UTCDateTime(),
            ]]);
        } catch (Throwable) {
            // Não interrompe fluxo principal em caso de erro de log
        }
    }

    private function isValidCpf(string $cpf): bool
    {
        $digits = preg_replace('/\D+/', '', $cpf) ?? '';
        if (strlen($digits) !== 11 || preg_match('/^(\d)\1{10}$/', $digits) === 1) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($c = 0; $c < $t; $c++) {
                $sum += (int) $digits[$c] * (($t + 1) - $c);
            }
            $digit = ((10 * $sum) % 11) % 10;
            if ((int) $digits[$t] !== $digit) {
                return false;
            }
        }
        return true;
    }

    private function maskCpf(?string $cpf): ?string
    {
        if ($cpf === null || $cpf === '') {
            return null;
        }
        $d = preg_replace('/\D+/', '', $cpf) ?? '';
        if (strlen($d) !== 11) {
            return null;
        }
        return substr($d, 0, 3) . '.***.***-' . substr($d, 9, 2);
    }

    // ==================== HEALTH (MINIMAL) ====================

    public function health(Request $request): void
    {
        $this->json(['status' => 'ok']);
    }

    // ==================== AUTH (RF12 / RNF04) ====================

    public function login(Request $request): void
    {
        $body = $this->jsonBody();
        $username = trim((string) ($body['user'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($username === '' || $password === '') {
            $this->json(['error' => 'Informe usuário e senha.'], 400);
            return;
        }

        $doc = MongoConnection::findOne('Users', ['user' => $username, 'active' => true]);
        if ($doc === null || !password_verify($password, (string) ($doc['hashPassword'] ?? ''))) {
            $this->logAudit('audit', 'WARN', 'LOGIN_FAILED', null, 'Users', null, ['username' => $username]);
            $this->json(['error' => 'Usuário ou senha inválidos.'], 401);
            return;
        }

        $sessionUser = [
            'id' => (string) $doc['_id'],
            'name' => (string) $doc['name'],
            'user' => (string) $doc['user'],
            'role' => (string) $doc['role'],
        ];
        $_SESSION['mgz_user'] = $sessionUser;

        $this->logAudit('audit', 'INFO', 'LOGIN_SUCCESS', $sessionUser, 'Users', $sessionUser['id']);
        $this->json(['user' => $sessionUser]);
    }

    public function logout(Request $request): void
    {
        $user = $this->currentAuthUser();
        if ($user !== null) {
            $this->logAudit('audit', 'INFO', 'LOGOUT', $user, 'Users', $user['id']);
        }
        unset($_SESSION['mgz_user']);
        $this->json(['ok' => true]);
    }

    public function me(Request $request): void
    {
        $user = $this->currentAuthUser();
        if ($user === null) {
            $this->json(['authenticated' => false, 'user' => null], 401);
            return;
        }
        $this->json(['authenticated' => true, 'user' => $user]);
    }

    // ==================== TOTEM (RF01-RF11, RF40, RN01-RN08, RN14, RN15) ====================

    /**
     * RN14: Consulta Redis primeiro (TTL 300s) e faz fallback para MongoDB.
     * Não expõe detalhes internos de infraestrutura ao cliente do totem.
     */
    public function catalog(Request $request): void
    {
        $categoryId = trim((string) $request->getParam('categoryId', ''));
        $categoriesKey = 'catalog:categories:active';
        $flavorsKey = 'catalog:flavors:active';
        $extrasKey = 'catalog:extras:active';
        $storeKey = 'catalog:store:public';
        $productsKey = $categoryId !== ''
            ? 'catalog:products:category:' . $categoryId
            : 'catalog:products:all';

        $categories = RedisConnection::getJson($categoriesKey);
        if ($categories === null) {
            $categories = MongoConnection::find(
                'Categories',
                ['active' => true],
                ['sort' => ['position' => 1, 'name' => 1]]
            );
            RedisConnection::setJson($categoriesKey, $categories);
        }

        $flavors = RedisConnection::getJson($flavorsKey);
        if ($flavors === null) {
            $flavors = MongoConnection::find('Flavors', ['active' => true], ['sort' => ['name' => 1]]);
            RedisConnection::setJson($flavorsKey, $flavors);
        }

        $extras = RedisConnection::getJson($extrasKey);
        if ($extras === null) {
            $extras = MongoConnection::find('Extras', ['active' => true], ['sort' => ['name' => 1]]);
            RedisConnection::setJson($extrasKey, $extras);
        }

        $products = RedisConnection::getJson($productsKey);
        if ($products === null) {
            $filter = ['active' => true];
            if ($categoryId !== '' && preg_match('/^[a-f0-9]{24}$/i', $categoryId) === 1) {
                $filter['categoryId'] = new ObjectId($categoryId);
            }
            $products = MongoConnection::find('Products', $filter, ['sort' => ['name' => 1]]);
            RedisConnection::setJson($productsKey, $products);
        }

        $store = RedisConnection::getJson($storeKey);
        if ($store === null) {
            $settings = MongoConnection::findOne('SystemSettings');
            $store = [
                'establishmentName' => $settings['establishmentName'] ?? 'MGZ Sorveteria & Açaí',
                'logoUrl' => $settings['logoUrl'] ?? '/assets/images/logo-mgz.svg',
                'cpfEnabled' => (bool) ($settings['cpfEnabled'] ?? true),
                'inactivityTimeoutSeconds' => (int) ($settings['inactivityTimeoutSeconds'] ?? 60),
                'inactivityCountdownSeconds' => (int) ($settings['inactivityCountdownSeconds'] ?? 15),
                'enabledMethods' => $settings['paymentGateway']['enabledMethods'] ?? ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
            ];
            RedisConnection::setJson($storeKey, $store);
        }

        // Enriquecer sabores/extras com disponibilidade atual (RF15)
        $flavorAvail = [];
        foreach ($flavors as $f) {
            $flavorAvail[$f['_id']] = (bool) ($f['available'] ?? true);
        }
        $extraAvail = [];
        foreach ($extras as $e) {
            $extraAvail[$e['_id']] = (bool) ($e['available'] ?? true);
        }

        foreach ($products as &$p) {
            if (!empty($p['flavors']) && is_array($p['flavors'])) {
                foreach ($p['flavors'] as &$pf) {
                    $pf['available'] = $flavorAvail[$pf['flavorId'] ?? ''] ?? true;
                }
            }
            if (!empty($p['extras']) && is_array($p['extras'])) {
                foreach ($p['extras'] as &$pe) {
                    $pe['available'] = $extraAvail[$pe['extraId'] ?? ''] ?? true;
                }
            }
        }
        unset($p, $pf, $pe);

        $this->json([
            'store' => $store,
            'categories' => $categories,
            'products' => $products,
        ]);
    }

    /**
     * RF40 / RN15: Busca textual via Elasticsearch com fallback silencioso para MongoDB.
     */
    public function search(Request $request): void
    {
        $q = trim((string) $request->getParam('q', ''));
        if ($q === '') {
            $this->json(['query' => '', 'total' => 0, 'items' => []]);
            return;
        }

        $esResult = ElasticsearchClient::searchCatalog($q);
        if ($esResult['ok']) {
            $items = array_map(static function (array $item): array {
                $item['_id'] = $item['productId'] ?? ($item['_id'] ?? '');
                unset($item['_score'], $item['syncedAt']);
                return $item;
            }, $esResult['items']);

            $this->json([
                'query' => $q,
                'total' => $esResult['total'],
                'items' => $items,
            ]);
            return;
        }

        $regex = new Regex(preg_quote($q, '/'), 'i');
        $items = MongoConnection::find(
            'Products',
            [
                'active' => true,
                '$or' => [
                    ['name' => $regex],
                    ['description' => $regex],
                    ['flavors.name' => $regex],
                    ['extras.name' => $regex],
                ],
            ],
            ['limit' => 30]
        );

        $this->json([
            'query' => $q,
            'total' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * RF06-RF11, RN02, RN06, RN08, RN10, RN11: Finalização real de pedido no Totem.
     */
    public function createOrder(Request $request): void
    {
        $body = $this->jsonBody();
        $rawItems = $body['items'] ?? [];
        $method = trim((string) ($body['paymentMethod'] ?? ''));
        $rawCpf = isset($body['customerCpf']) ? trim((string) $body['customerCpf']) : '';

        if (!is_array($rawItems) || $rawItems === []) {
            $this->json(['error' => 'O carrinho está vazio.'], 400);
            return;
        }

        $validMethods = ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'];
        if (!in_array($method, $validMethods, true)) {
            $this->json(['error' => 'Forma de pagamento inválida.'], 400);
            return;
        }

        $cleanCpf = null;
        if ($rawCpf !== '') {
            if (!$this->isValidCpf($rawCpf)) {
                $this->json(['error' => 'CPF inválido. Verifique os dígitos informados.'], 422);
                return;
            }
            $cleanCpf = preg_replace('/\D+/', '', $rawCpf);
        }

        // RN02: Revalidação concorrente de estoque diretamente no MongoDB
        $allFlavors = MongoConnection::find('Flavors');
        $flavorAvailByName = [];
        foreach ($allFlavors as $f) {
            $flavorAvailByName[$f['name']] = (bool) ($f['available'] ?? true) && (bool) ($f['active'] ?? true);
        }

        $unavailableItems = [];
        $orderItems = [];
        $orderTotal = 0.0;

        foreach ($rawItems as $idx => $reqItem) {
            $prodId = (string) ($reqItem['productId'] ?? '');
            $qty = max(1, (int) ($reqItem['quantity'] ?? 1));
            if (preg_match('/^[a-f0-9]{24}$/i', $prodId) !== 1) {
                $unavailableItems[] = ['index' => $idx, 'name' => 'Item inválido', 'reason' => 'Produto não encontrado'];
                continue;
            }

            $prod = MongoConnection::findOne('Products', ['_id' => new ObjectId($prodId)]);
            if ($prod === null || empty($prod['active']) || empty($prod['available'])) {
                $unavailableItems[] = [
                    'index' => $idx,
                    'productId' => $prodId,
                    'name' => $prod['name'] ?? ($reqItem['name'] ?? 'Produto'),
                    'reason' => 'Produto esgotado ou indisponível',
                ];
                continue;
            }

            $reqFlavors = is_array($reqItem['flavors'] ?? null) ? $reqItem['flavors'] : [];
            $chosenFlavors = [];
            $flavorSoldOut = null;
            foreach ($reqFlavors as $fName) {
                $nameStr = is_array($fName) ? (string) ($fName['name'] ?? '') : (string) $fName;
                if ($nameStr === '') {
                    continue;
                }
                if (isset($flavorAvailByName[$nameStr]) && !$flavorAvailByName[$nameStr]) {
                    $flavorSoldOut = $nameStr;
                    break;
                }
                $chosenFlavors[] = ['name' => $nameStr];
            }

            if ($flavorSoldOut !== null) {
                $unavailableItems[] = [
                    'index' => $idx,
                    'productId' => $prodId,
                    'name' => $prod['name'] . ' (sabor ' . $flavorSoldOut . ')',
                    'reason' => 'Sabor esgotado no momento',
                ];
                continue;
            }

            $extraPrices = [];
            foreach (($prod['extras'] ?? []) as $pe) {
                $extraPrices[$pe['name']] = (float) $pe['additionalPrice'];
            }
            $reqExtras = is_array($reqItem['extras'] ?? null) ? $reqItem['extras'] : [];
            $chosenExtras = [];
            $extrasSum = 0.0;
            foreach ($reqExtras as $eName) {
                $nameStr = is_array($eName) ? (string) ($eName['name'] ?? '') : (string) $eName;
                if ($nameStr !== '' && array_key_exists($nameStr, $extraPrices)) {
                    $chosenExtras[] = ['name' => $nameStr, 'additionalPrice' => $extraPrices[$nameStr]];
                    $extrasSum += $extraPrices[$nameStr];
                }
            }

            $unitPrice = (float) $prod['price'];
            $subtotal = round(($unitPrice + $extrasSum) * $qty, 2);
            $orderTotal = round($orderTotal + $subtotal, 2);

            $orderItems[] = [
                'productId' => new ObjectId($prodId),
                'name' => (string) $prod['name'],
                'size' => isset($reqItem['size']) && $reqItem['size'] !== '' ? (string) $reqItem['size'] : null,
                'unitaryPrice' => $unitPrice,
                'quantity' => $qty,
                'flavors' => $chosenFlavors,
                'extras' => $chosenExtras,
                'subtotal' => $subtotal,
            ];
        }

        if ($unavailableItems !== []) {
            $this->json([
                'error' => 'Alguns itens do seu carrinho ficaram esgotados. Remova ou substitua para continuar.',
                'code' => 'STOCK_UNAVAILABLE',
                'unavailableItems' => $unavailableItems,
            ], 409);
            return;
        }

        // RF09: Senha sequencial diária atômica (1..999999)
        $tz = new \DateTimeZone('America/Sao_Paulo');
        $nowDt = new \DateTimeImmutable('now', $tz);
        $dateKey = $nowDt->format('Y-m-d');
        $nowBson = new UTCDateTime($nowDt->getTimestamp() * 1000);

        $counter = MongoConnection::findOneAndUpdate(
            'DailyCounters',
            ['_id' => $dateKey],
            ['$inc' => ['lastSequence' => 1], '$set' => ['updatedAt' => $nowBson]],
            true
        );
        $seq = (int) ($counter['lastSequence'] ?? 1);
        $barcode = sprintf('MGZ%s%06d', $nowDt->format('Ymd'), $seq);

        $isCash = ($method === 'Dinheiro');
        $orderStatus = $isCash ? 'Pendente' : 'Em Preparo';
        $paymentStatus = $isCash ? 'Pendente' : 'Efetuado';
        $orderId = new ObjectId();

        MongoConnection::insertMany('Orders', [[
            '_id' => $orderId,
            'requestNumber' => $seq,
            'dailySequenceDate' => $dateKey,
            'barcode' => $barcode,
            'status' => $orderStatus,
            'customerCpf' => $cleanCpf,
            'items' => $orderItems,
            'total' => $orderTotal,
            'statusVersion' => 1,
            'createdAt' => $nowBson,
            'preparingAt' => $isCash ? null : $nowBson,
            'readyAt' => null,
            'lastCalledAt' => null,
            'doneAt' => null,
            'canceledAt' => null,
            'updatedAt' => $nowBson,
        ]]);

        MongoConnection::insertMany('Payments', [[
            '_id' => new ObjectId(),
            'orderId' => $orderId,
            'method' => $method,
            'status' => $paymentStatus,
            'amount' => $orderTotal,
            'transactionId' => $isCash ? null : strtoupper(substr(md5($barcode . microtime()), 0, 16)),
            'confirmedByUserId' => null,
            'paidAt' => $isCash ? null : $nowBson,
            'createdAt' => $nowBson,
            'updatedAt' => $nowBson,
        ]]);

        // RF10 / RF11 / RN10 / RN11: Enfileirar PrintJobs conforme roteamento Root
        $settings = MongoConnection::findOne('SystemSettings');
        $kitchenMode = (string) ($settings['kitchenOutputMode'] ?? 'Híbrido');
        $routing = $settings['printRouting'] ?? [];
        $jobs = [];

        if (!empty($routing['customerCoupon']['agentId'])) {
            $jobs[] = [
                '_id' => new ObjectId(),
                'orderId' => $orderId,
                'purpose' => 'customer_coupon',
                'agentId' => $routing['customerCoupon']['agentId'],
                'queueName' => $routing['customerCoupon']['queueName'],
                'payload' => [
                    'requestNumber' => $seq,
                    'maskedCpf' => $this->maskCpf($cleanCpf),
                    'total' => $orderTotal,
                    'method' => $method,
                    'cashPending' => $isCash,
                ],
                'status' => 'PENDING',
                'failureReason' => null,
                'attempts' => 0,
                'createdAt' => $nowBson,
                'processedAt' => null,
            ];
        }

        if (!$isCash && in_array($kitchenMode, ['Impressora Térmica', 'Híbrido'], true) && !empty($routing['kitchenTicket']['agentId'])) {
            $jobs[] = [
                '_id' => new ObjectId(),
                'orderId' => $orderId,
                'purpose' => 'kitchen_ticket',
                'agentId' => $routing['kitchenTicket']['agentId'],
                'queueName' => $routing['kitchenTicket']['queueName'],
                'payload' => [
                    'requestNumber' => $seq,
                    'barcode' => $barcode,
                    'itemsCount' => count($orderItems),
                    // RN06: CPF nunca incluído na comanda da cozinha
                ],
                'status' => 'PENDING',
                'failureReason' => null,
                'attempts' => 0,
                'createdAt' => $nowBson,
                'processedAt' => null,
            ];
        }

        if ($jobs !== []) {
            MongoConnection::insertMany('PrintJobs', $jobs);
        }

        $this->json([
            'orderId' => (string) $orderId,
            'requestNumber' => $seq,
            'status' => $orderStatus,
            'paymentMethod' => $method,
            'total' => $orderTotal,
            'maskedCpf' => $this->maskCpf($cleanCpf),
            'createdAt' => $nowDt->format(DATE_ATOM),
            'instructions' => $isCash
                ? 'Dirija-se ao caixa informando sua senha para realizar o pagamento em dinheiro e liberar o preparo.'
                : 'Pagamento aprovado! Acompanhe sua senha no painel de retirada.',
        ], 201);
    }

    // ==================== CAIXA (RF23-RF27, RN05, RN08) ====================

    public function cashierOrders(Request $request): void
    {
        if ($this->requireRoles(['caixa', 'admin', 'root']) === null) {
            return;
        }

        $pending = MongoConnection::find(
            'Orders',
            ['status' => 'Pendente'],
            ['sort' => ['createdAt' => 1]]
        );

        $active = MongoConnection::find(
            'Orders',
            ['status' => ['$in' => ['Em Preparo', 'Pronto']]],
            ['sort' => ['createdAt' => -1], 'limit' => 30]
        );

        $this->json([
            'pendingCash' => $pending,
            'activePaid' => $active,
        ]);
    }

    public function cashierConfirmCash(Request $request): void
    {
        $actor = $this->requireRoles(['caixa', 'admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $now = new UTCDateTime();

        // RN05: Confirmação única enquanto status === 'Pendente'
        $modified = MongoConnection::updateOne(
            'Orders',
            ['_id' => $oid, 'status' => 'Pendente'],
            [
                '$set' => [
                    'status' => 'Em Preparo',
                    'preparingAt' => $now,
                    'updatedAt' => $now,
                ],
                '$inc' => ['statusVersion' => 1],
            ]
        );

        if ($modified === 0) {
            $this->json(['error' => 'Pedido não está mais pendente de confirmação.'], 409);
            return;
        }

        MongoConnection::updateOne(
            'Payments',
            ['orderId' => $oid, 'status' => 'Pendente'],
            [
                '$set' => [
                    'status' => 'Efetuado',
                    'confirmedByUserId' => new ObjectId($actor['id']),
                    'paidAt' => $now,
                    'updatedAt' => $now,
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'CASH_PAYMENT_CONFIRMED', $actor, 'Orders', $id);
        $this->json(['ok' => true, 'status' => 'Em Preparo']);
    }

    public function cashierCancelCash(Request $request): void
    {
        $actor = $this->requireRoles(['caixa', 'admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $now = new UTCDateTime();

        $modified = MongoConnection::updateOne(
            'Orders',
            ['_id' => $oid, 'status' => 'Pendente'],
            [
                '$set' => [
                    'status' => 'Cancelado',
                    'canceledAt' => $now,
                    'updatedAt' => $now,
                ],
                '$inc' => ['statusVersion' => 1],
            ]
        );

        if ($modified === 0) {
            $this->json(['error' => 'Pedido não pode ser cancelado neste status.'], 409);
            return;
        }

        MongoConnection::updateOne(
            'Payments',
            ['orderId' => $oid, 'status' => 'Pendente'],
            [
                '$set' => [
                    'status' => 'Cancelado',
                    'confirmedByUserId' => new ObjectId($actor['id']),
                    'updatedAt' => $now,
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'CASH_PAYMENT_CANCELED', $actor, 'Orders', $id);
        $this->json(['ok' => true, 'status' => 'Cancelado']);
    }

    public function cashierAdvanceOrder(Request $request): void
    {
        $actor = $this->requireRoles(['caixa', 'admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $order = MongoConnection::findOne('Orders', ['_id' => $oid]);
        if ($order === null) {
            $this->json(['error' => 'Pedido não encontrado.'], 404);
            return;
        }

        $now = new UTCDateTime();
        if ($order['status'] === 'Em Preparo') {
            MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Em Preparo'],
                ['$set' => ['status' => 'Pronto', 'readyAt' => $now, 'lastCalledAt' => $now, 'updatedAt' => $now], '$inc' => ['statusVersion' => 1]]
            );
            $this->json(['ok' => true, 'status' => 'Pronto']);
            return;
        }

        if ($order['status'] === 'Pronto') {
            MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Pronto'],
                ['$set' => ['status' => 'Entregue', 'doneAt' => $now, 'updatedAt' => $now], '$inc' => ['statusVersion' => 1]]
            );
            $this->json(['ok' => true, 'status' => 'Entregue']);
            return;
        }

        $this->json(['ok' => true, 'status' => $order['status'], 'idempotentNoOp' => true]);
    }

    // ==================== KDS (RF37-RF39, RN06, RN12, RN13) ====================

    public function kds(Request $request): void
    {
        $settings = MongoConnection::findOne('SystemSettings');
        $preparing = MongoConnection::find(
            'Orders',
            ['status' => 'Em Preparo'],
            [
                'sort' => ['preparingAt' => 1, 'createdAt' => 1],
                'projection' => ['customerCpf' => 0],
            ]
        );

        $recentReady = MongoConnection::find(
            'Orders',
            ['status' => 'Pronto'],
            [
                'sort' => ['readyAt' => -1],
                'limit' => 10,
                'projection' => ['customerCpf' => 0],
            ]
        );

        $this->json([
            'kitchenOutputMode' => $settings['kitchenOutputMode'] ?? 'Híbrido',
            'activeQueue' => $preparing,
            'recentHistory' => $recentReady,
        ]);
    }

    public function kdsMarkReady(Request $request): void
    {
        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de pedido inválido'], 400);
            return;
        }

        $now = new UTCDateTime();
        $modified = MongoConnection::updateOne(
            'Orders',
            ['_id' => new ObjectId($id), 'status' => 'Em Preparo'],
            [
                '$set' => [
                    'status' => 'Pronto',
                    'readyAt' => $now,
                    'lastCalledAt' => $now,
                    'updatedAt' => $now,
                ],
                '$inc' => ['statusVersion' => 1],
            ]
        );

        $order = MongoConnection::findOne('Orders', ['_id' => new ObjectId($id)], ['projection' => ['customerCpf' => 0]]);
        if ($order === null) {
            $this->json(['error' => 'Pedido não encontrado'], 404);
            return;
        }

        $this->json(['updated' => $modified > 0, 'idempotentNoOp' => $modified === 0, 'order' => $order]);
    }

    public function kdsReopen(Request $request): void
    {
        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de pedido inválido'], 400);
            return;
        }

        $now = new UTCDateTime();
        $modified = MongoConnection::updateOne(
            'Orders',
            ['_id' => new ObjectId($id), 'status' => 'Pronto'],
            [
                '$set' => [
                    'status' => 'Em Preparo',
                    'readyAt' => null,
                    'updatedAt' => $now,
                ],
                '$inc' => ['statusVersion' => 1],
            ]
        );

        $order = MongoConnection::findOne('Orders', ['_id' => new ObjectId($id)], ['projection' => ['customerCpf' => 0]]);
        if ($order === null) {
            $this->json(['error' => 'Pedido não encontrado'], 404);
            return;
        }

        $this->json(['updated' => $modified > 0, 'order' => $order]);
    }

    // ==================== PAINEL DE SENHAS (RF28, RF29, RN07, RN08) ====================

    public function panel(Request $request): void
    {
        $settings = MongoConnection::findOne('SystemSettings');
        $preparing = MongoConnection::find(
            'Orders',
            ['status' => 'Em Preparo'],
            [
                'sort' => ['preparingAt' => 1],
                'projection' => ['requestNumber' => 1, 'status' => 1, 'preparingAt' => 1],
            ]
        );

        $ready = MongoConnection::find(
            'Orders',
            ['status' => 'Pronto'],
            [
                'sort' => ['lastCalledAt' => -1, 'readyAt' => -1],
                'projection' => ['requestNumber' => 1, 'status' => 1, 'readyAt' => 1, 'lastCalledAt' => 1],
            ]
        );

        $this->json([
            'establishmentName' => $settings['establishmentName'] ?? 'MGZ Sorveteria & Açaí',
            'logoUrl' => $settings['logoUrl'] ?? '/assets/images/logo-mgz.svg',
            'lastCalled' => $ready[0] ?? null,
            'ready' => $ready,
            'preparing' => $preparing,
        ]);
    }

    // ==================== ADMIN (RF12, RF15, RF20, RNF04) ====================

    public function dashboard(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $summary = MongoConnection::aggregate('Orders', [
            [
                '$group' => [
                    '_id' => null,
                    'totalOrders' => ['$sum' => 1],
                    'grossRevenue' => [
                        '$sum' => [
                            '$cond' => [
                                ['$in' => ['$status', ['Em Preparo', 'Pronto', 'Entregue']]],
                                '$total',
                                0,
                            ],
                        ],
                    ],
                    'firstOrderAt' => ['$min' => '$createdAt'],
                    'lastOrderAt' => ['$max' => '$createdAt'],
                ],
            ],
        ]);

        $byStatus = MongoConnection::aggregate('Orders', [
            ['$group' => ['_id' => '$status', 'count' => ['$sum' => 1], 'total' => ['$sum' => '$total']]],
            ['$sort' => ['count' => -1]],
        ]);

        $byPaymentMethod = MongoConnection::aggregate('Payments', [
            ['$match' => ['status' => 'Efetuado']],
            ['$group' => ['_id' => '$method', 'count' => ['$sum' => 1], 'amount' => ['$sum' => '$amount']]],
            ['$sort' => ['amount' => -1]],
        ]);

        $topProducts = MongoConnection::aggregate('Orders', [
            ['$match' => ['status' => ['$in' => ['Em Preparo', 'Pronto', 'Entregue']]]],
            ['$unwind' => '$items'],
            [
                '$group' => [
                    '_id' => '$items.name',
                    'quantity' => ['$sum' => '$items.quantity'],
                    'revenue' => ['$sum' => '$items.subtotal'],
                ],
            ],
            ['$sort' => ['quantity' => -1]],
            ['$limit' => 8],
        ]);

        $monthlyRevenue = MongoConnection::aggregate('Orders', [
            ['$match' => ['status' => ['$in' => ['Em Preparo', 'Pronto', 'Entregue']]]],
            [
                '$group' => [
                    '_id' => ['$substrBytes' => ['$dailySequenceDate', 0, 7]],
                    'orders' => ['$sum' => 1],
                    'revenue' => ['$sum' => '$total'],
                ],
            ],
            ['$sort' => ['_id' => 1]],
        ]);

        $this->json([
            'summary' => $summary[0] ?? null,
            'byStatus' => $byStatus,
            'byPaymentMethod' => $byPaymentMethod,
            'topProducts' => $topProducts,
            'monthlyRevenue' => $monthlyRevenue,
        ]);
    }

    public function adminProducts(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $products = MongoConnection::find('Products', [], ['sort' => ['active' => -1, 'name' => 1]]);
        $this->json(['products' => $products]);
    }

    /**
     * RF15 / RN14 / RN15: Alterna disponibilidade no MongoDB, invalida Redis imediatamente e sincroniza Elasticsearch.
     */
    public function adminToggleAvailability(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido'], 400);
            return;
        }

        $body = $this->jsonBody();
        $available = (bool) ($body['available'] ?? false);
        $now = new UTCDateTime();

        MongoConnection::updateOne(
            'Products',
            ['_id' => new ObjectId($id)],
            ['$set' => ['available' => $available, 'updatedAt' => $now]]
        );

        // RN14: Invalidação imediata do cache Redis
        RedisConnection::deleteByPrefix('catalog:');

        // RN15: Atualização imediata no índice Elasticsearch
        ElasticsearchClient::updateCatalogDocument($id, [
            'available' => $available,
            'syncedAt' => date(DATE_ATOM),
        ]);

        $this->logAudit('audit', 'INFO', 'PRODUCT_AVAILABILITY_UPDATED', $actor, 'Products', $id, ['available' => $available]);
        $this->json(['ok' => true, 'productId' => $id, 'available' => $available]);
    }

    // ==================== ROOT (RF30-RF36, RNF04, RN09, RN11) ====================

    public function rootDiagnostics(Request $request): void
    {
        if ($this->requireRoles(['root']) === null) {
            return;
        }

        $mongoOk = false;
        $collectionsCount = [];
        try {
            $mongoOk = MongoConnection::ping();
            if ($mongoOk) {
                $cols = [
                    'Users', 'Categories', 'Products', 'Flavors', 'Extras',
                    'Orders', 'Payments', 'DailyCounters', 'SystemSettings',
                    'Terminals', 'PrintAgents', 'PrintJobs', 'AuditAndIntegrationLogs',
                ];
                foreach ($cols as $c) {
                    $collectionsCount[$c] = MongoConnection::count($c);
                }
            }
        } catch (Throwable) {
            $mongoOk = false;
        }

        $redisOk = RedisConnection::ping();
        $esHealth = ElasticsearchClient::health();
        $settings = MongoConnection::findOne('SystemSettings');
        if ($settings !== null && isset($settings['paymentGateway']['encryptedCredentials'])) {
            // RN09: nunca retornar credenciais em texto aberto
            $settings['paymentGateway']['encryptedCredentials'] = '********';
        }
        $agents = MongoConnection::find('PrintAgents', [], ['projection' => ['apiKeyHash' => 0]]);
        $logs = MongoConnection::find('AuditAndIntegrationLogs', [], ['sort' => ['createdAt' => -1], 'limit' => 15]);

        $this->json([
            'services' => [
                'php' => ['ok' => true, 'version' => PHP_VERSION],
                'mongodb' => ['ok' => $mongoOk, 'database' => MongoConnection::dbName()],
                'redis' => ['ok' => $redisOk, 'ttlSeconds' => RedisConnection::defaultTtl()],
                'elasticsearch' => ['ok' => $esHealth['ok'], 'clusterStatus' => $esHealth['status'], 'index' => ElasticsearchClient::indexName()],
            ],
            'collections' => $collectionsCount,
            'settings' => $settings,
            'printAgents' => $agents,
            'recentLogs' => $logs,
        ]);
    }

    public function rootUpdateSettings(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $validModes = ['Impressora Térmica', 'Tela da Cozinha (KDS)', 'Híbrido'];
        $kitchenMode = (string) ($body['kitchenOutputMode'] ?? 'Híbrido');
        if (!in_array($kitchenMode, $validModes, true)) {
            $this->json(['error' => 'Modo de operação da cozinha inválido (RN11).'], 422);
            return;
        }

        $update = [
            'establishmentName' => trim((string) ($body['establishmentName'] ?? 'MGZ Sorveteria & Açaí')),
            'kitchenOutputMode' => $kitchenMode,
            'cpfEnabled' => (bool) ($body['cpfEnabled'] ?? true),
            'inactivityTimeoutSeconds' => max(15, (int) ($body['inactivityTimeoutSeconds'] ?? 60)),
            'panelReadyDisplayMinutes' => max(1, (int) ($body['panelReadyDisplayMinutes'] ?? 5)),
            'updatedByUserId' => new ObjectId($actor['id']),
            'updatedAt' => new UTCDateTime(),
        ];

        $settings = MongoConnection::findOne('SystemSettings');
        if ($settings !== null) {
            MongoConnection::updateOne('SystemSettings', ['_id' => new ObjectId($settings['_id'])], ['$set' => $update]);
        }

        RedisConnection::deleteByPrefix('catalog:store:');
        $this->logAudit('audit', 'INFO', 'ROOT_SETTINGS_UPDATED', $actor, 'SystemSettings', $settings['_id'] ?? null, [
            'kitchenOutputMode' => $kitchenMode,
            'cpfEnabled' => $update['cpfEnabled'],
        ]);

        $this->json(['ok' => true, 'settings' => $update]);
    }
}
