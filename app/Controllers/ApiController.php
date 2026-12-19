<?php

namespace App\Controllers;

use Core\Database\ElasticsearchClient;
use Core\Database\MongoConnection;
use Core\Database\RedisConnection;
use Core\Http\Request;
use Lib\Report\SimplePdfGenerator;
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
     * @return array<int, string>
     */
    private function validTerminalScopes(): array
    {
        return ['totem', 'painel_senhas', 'kds'];
    }

    private function normalizeTerminalScope(string $scope): string
    {
        $s = strtolower(trim($scope));
        if ($s === 'password_panel' || $s === 'panel' || $s === 'painel') {
            return 'painel_senhas';
        }
        if ($s === 'kitchen_kds' || $s === 'kitchen' || $s === 'cozinha') {
            return 'kds';
        }
        return $s;
    }

    private function terminalScopeLabel(string $scope): string
    {
        return match ($scope) {
            'totem' => 'Totem de Autoatendimento',
            'painel_senhas' => 'Painel de Senhas',
            'kds' => 'Tela da Cozinha (KDS)',
            default => $scope,
        };
    }

    private function terminalCookieName(string $scope): string
    {
        return 'mgz_term_' . $scope;
    }

    private function isHttpsRequest(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === 'https') {
            return true;
        }
        $cfVisitor = (string) ($_SERVER['HTTP_CF_VISITOR'] ?? '');
        return str_contains($cfVisitor, '"https"');
    }

    private function setTerminalCookie(string $scope, string $rawKey): void
    {
        setcookie($this->terminalCookieName($scope), $rawKey, [
            'expires' => time() + (365 * 24 * 60 * 60),
            'path' => '/',
            'secure' => $this->isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function clearTerminalCookie(string $scope): void
    {
        setcookie($this->terminalCookieName($scope), '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $this->isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private function getClientIp(): string
    {
        $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '') {
            return $cfIp;
        }
        $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff !== '') {
            $parts = explode(',', $xff);
            $first = trim($parts[0]);
            if ($first !== '') {
                return $first;
            }
        }
        return trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    private function isIpAllowed(string $clientIp, string $allowedConfig): bool
    {
        $config = trim($allowedConfig);
        if ($config === '') {
            return true;
        }
        if ($clientIp === '') {
            return false;
        }

        $entries = array_filter(array_map('trim', explode(',', $config)), static fn (string $v): bool => $v !== '');
        foreach ($entries as $entry) {
            if ($entry === $clientIp) {
                return true;
            }
            if (str_contains($entry, '/')) {
                [$subnet, $bitsRaw] = array_pad(explode('/', $entry, 2), 2, '');
                $bits = (int) $bitsRaw;
                $ipLong = ip2long($clientIp);
                $subnetLong = ip2long($subnet);
                if ($ipLong !== false && $subnetLong !== false && $bits >= 0 && $bits <= 32) {
                    $mask = $bits === 0 ? 0 : (~((1 << (32 - $bits)) - 1));
                    if (($ipLong & $mask) === ($subnetLong & $mask)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function isRateLimited(string $bucket, int $maxAttempts, int $windowSeconds): bool
    {
        try {
            $redis = RedisConnection::getClient();
            if ($redis === null) {
                return false;
            }
            $key = 'ratelimit:' . $bucket;
            $count = (int) $redis->get($key);
            return $count >= $maxAttempts;
        } catch (Throwable) {
            return false;
        }
    }

    private function recordRateLimitFailure(string $bucket, int $windowSeconds): void
    {
        try {
            $redis = RedisConnection::getClient();
            if ($redis === null) {
                return;
            }
            $key = 'ratelimit:' . $bucket;
            $val = (int) $redis->incr($key);
            if ($val === 1) {
                $redis->expire($key, $windowSeconds);
            }
        } catch (Throwable) {
            // Não interrompe fluxo em caso de falha do Redis
        }
    }

    private function clearRateLimit(string $bucket): void
    {
        try {
            $redis = RedisConnection::getClient();
            if ($redis !== null) {
                $redis->del('ratelimit:' . $bucket);
            }
        } catch (Throwable) {
            // Ignora
        }
    }

    private function generateTerminalKey(string $scope): string
    {
        $prefix = match ($scope) {
            'totem' => 'totem',
            'painel_senhas' => 'painel',
            'kds' => 'kds',
            default => 'term',
        };
        return 'mgz_' . $prefix . '_' . bin2hex(random_bytes(20));
    }

    /**
     * RNF04 / RN09 / RF41: Valida credencial de terminal com escopo restrito (cookie HttpOnly ou X-Terminal-Key).
     *
     * @return array<string, mixed>|null
     */
    private function requireTerminalScope(string $requiredScope, bool $allowAdminSession = false): ?array
    {
        if ($allowAdminSession) {
            $user = $this->currentAuthUser();
            if ($user !== null && in_array($user['role'], ['admin', 'root'], true)) {
                return ['_id' => 'staff:' . $user['id'], 'name' => $user['name'], 'scope' => $requiredScope];
            }
        }

        $headerKey = trim((string) ($_SERVER['HTTP_X_TERMINAL_KEY'] ?? ''));
        $cookieName = $this->terminalCookieName($requiredScope);
        $cookieKey = trim((string) ($_COOKIE[$cookieName] ?? ''));
        $rawKey = $headerKey !== '' ? $headerKey : $cookieKey;

        if ($rawKey === '') {
            $this->json([
                'error' => 'Terminal não autorizado. Realize a ativação deste dispositivo com uma chave válida.',
                'code' => 'TERMINAL_AUTH_REQUIRED',
                'requiredScope' => $requiredScope,
            ], 401);
            return null;
        }

        $keyHash = hash('sha256', $rawKey);
        $terminal = MongoConnection::findOne('Terminals', ['apiKeyHash' => $keyHash, 'active' => true]);
        if ($terminal === null) {
            if ($cookieKey !== '') {
                $this->clearTerminalCookie($requiredScope);
            }
            $this->json([
                'error' => 'Credencial de terminal inválida, rotacionada ou revogada.',
                'code' => 'TERMINAL_AUTH_REQUIRED',
                'requiredScope' => $requiredScope,
            ], 401);
            return null;
        }

        $terminalScope = $this->normalizeTerminalScope((string) ($terminal['scope'] ?? $terminal['type'] ?? ''));
        if ($terminalScope !== $requiredScope) {
            $this->json([
                'error' => 'Esta credencial não possui permissão para este tipo de terminal.',
                'code' => 'TERMINAL_SCOPE_MISMATCH',
                'requiredScope' => $requiredScope,
            ], 403);
            return null;
        }

        $allowedIp = trim((string) ($terminal['allowedIp'] ?? ''));
        if ($allowedIp !== '' && !$this->isIpAllowed($this->getClientIp(), $allowedIp)) {
            $this->json([
                'error' => 'Acesso negado: o IP atual não está autorizado para este terminal.',
                'code' => 'TERMINAL_IP_DENIED',
                'requiredScope' => $requiredScope,
            ], 403);
            return null;
        }

        // Atualiza lastSeenAt no máximo 1x por minuto para evitar escritas excessivas durante polling
        $lastSeenIso = isset($terminal['lastSeenAt']) ? (string) $terminal['lastSeenAt'] : '';
        $lastSeenTs = $lastSeenIso !== '' ? strtotime($lastSeenIso) : false;
        if ($lastSeenTs === false || (time() - $lastSeenTs) >= 60) {
            try {
                MongoConnection::updateOne(
                    'Terminals',
                    ['_id' => new ObjectId((string) $terminal['_id'])],
                    ['$set' => ['lastSeenAt' => new UTCDateTime()]]
                );
            } catch (Throwable) {
                // Não interrompe operação do terminal
            }
        }

        return $terminal;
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

    /**
     * Identidade visual pública (nome e logotipo) exibida no Totem, Painel, Login e Header de todos os perfis.
     */
    public function branding(Request $request): void
    {
        $storeKey = 'catalog:store:public';
        $store = RedisConnection::getJson($storeKey);
        if ($store === null) {
            $settings = MongoConnection::findOne('SystemSettings');
            $store = [
                'establishmentName' => (string) ($settings['establishmentName'] ?? 'MGZ'),
                'logoUrl' => (string) ($settings['logoUrl'] ?? '/assets/images/logo-mgz.svg'),
                'totemWelcomePhrase' => (string) ($settings['totemWelcomePhrase'] ?? 'Monte seu pedido do seu jeito em poucos toques!'),
                'totemLogoSizePx' => max(64, min(280, (int) ($settings['totemLogoSizePx'] ?? 120))),
                'cpfEnabled' => (bool) ($settings['cpfEnabled'] ?? true),
                'inactivityTimeoutSeconds' => (int) ($settings['inactivityTimeoutSeconds'] ?? 60),
                'inactivityCountdownSeconds' => (int) ($settings['inactivityCountdownSeconds'] ?? 15),
                'enabledMethods' => $settings['paymentGateway']['enabledMethods'] ?? ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
            ];
            RedisConnection::setJson($storeKey, $store);
        }

        $this->json([
            'establishmentName' => (string) ($store['establishmentName'] ?? 'MGZ'),
            'logoUrl' => (string) ($store['logoUrl'] ?? '/assets/images/logo-mgz.svg'),
            'totemWelcomePhrase' => (string) ($store['totemWelcomePhrase'] ?? 'Monte seu pedido do seu jeito em poucos toques!'),
            'totemLogoSizePx' => max(64, min(280, (int) ($store['totemLogoSizePx'] ?? 120))),
        ]);
    }

    // ==================== AUTH (RF12 / RNF04) ====================

    public function login(Request $request): void
    {
        $ipBucket = 'login:' . $this->getClientIp();
        if ($this->isRateLimited($ipBucket, 20, 300)) {
            $this->json(['error' => 'Muitas tentativas de login. Aguarde alguns minutos e tente novamente.'], 429);
            return;
        }

        $body = $this->jsonBody();
        $username = trim((string) ($body['user'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($username === '' || $password === '') {
            $this->json(['error' => 'Informe usuário e senha.'], 400);
            return;
        }

        $doc = MongoConnection::findOne('Users', ['user' => $username, 'active' => true]);
        if ($doc === null || !password_verify($password, (string) ($doc['hashPassword'] ?? ''))) {
            $this->recordRateLimitFailure($ipBucket, 300);
            $this->logAudit('audit', 'WARN', 'LOGIN_FAILED', null, 'Users', null, ['username' => $username]);
            $this->json(['error' => 'Usuário ou senha inválidos.'], 401);
            return;
        }

        $this->clearRateLimit($ipBucket);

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

    /**
     * Permite que qualquer usuário autenticado (root, admin ou caixa) altere apenas
     * seu próprio nome completo e sua própria senha (com confirmação em 2 campos).
     */
    public function updateOwnProfile(Request $request): void
    {
        $actor = $this->requireRoles(['root', 'admin', 'caixa']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $newPassword = (string) ($body['newPassword'] ?? '');
        $confirmPassword = (string) ($body['confirmPassword'] ?? '');

        if ($name === '') {
            $this->json(['error' => 'O nome completo não pode ficar em branco.'], 422);
            return;
        }

        $passwordChanged = false;
        if ($newPassword !== '' || $confirmPassword !== '') {
            if (strlen($newPassword) < 6) {
                $this->json(['error' => 'A nova senha deve possuir pelo menos 6 caracteres.'], 422);
                return;
            }
            if ($newPassword !== $confirmPassword) {
                $this->json(['error' => 'As senhas digitadas não conferem.'], 422);
                return;
            }
            $passwordChanged = true;
        }

        $oid = new ObjectId($actor['id']);
        $update = [
            'name' => $name,
            'updatedAt' => new UTCDateTime(),
        ];
        if ($passwordChanged) {
            $update['hashPassword'] = password_hash($newPassword, PASSWORD_BCRYPT);
        }

        MongoConnection::updateOne('Users', ['_id' => $oid], ['$set' => $update]);

        $updatedSessionUser = [
            'id' => $actor['id'],
            'name' => $name,
            'user' => $actor['user'],
            'role' => $actor['role'],
        ];
        $_SESSION['mgz_user'] = $updatedSessionUser;

        $this->logAudit('audit', 'INFO', 'SELF_PROFILE_UPDATED', $updatedSessionUser, 'Users', $actor['id'], [
            'passwordChanged' => $passwordChanged,
        ]);

        $this->json(['ok' => true, 'user' => $updatedSessionUser]);
    }

    // ==================== TOTEM (RF01-RF11, RF40, RN01-RN08, RN14, RN15) ====================

    /**
     * RN14: Consulta Redis primeiro (TTL 300s) e faz fallback para MongoDB.
     * Não expõe detalhes internos de infraestrutura ao cliente do totem.
     */
    public function catalog(Request $request): void
    {
        if ($this->requireTerminalScope('totem') === null) {
            return;
        }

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
                'establishmentName' => $settings['establishmentName'] ?? 'MGZ',
                'logoUrl' => $settings['logoUrl'] ?? '/assets/images/logo-mgz.svg',
                'totemWelcomePhrase' => (string) ($settings['totemWelcomePhrase'] ?? 'Monte seu pedido do seu jeito em poucos toques!'),
                'totemLogoSizePx' => max(64, min(280, (int) ($settings['totemLogoSizePx'] ?? 120))),
                'cpfEnabled' => (bool) ($settings['cpfEnabled'] ?? true),
                'inactivityTimeoutSeconds' => (int) ($settings['inactivityTimeoutSeconds'] ?? 60),
                'inactivityCountdownSeconds' => (int) ($settings['inactivityCountdownSeconds'] ?? 15),
                'enabledMethods' => $settings['paymentGateway']['enabledMethods'] ?? ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
            ];
            RedisConnection::setJson($storeKey, $store);
        }

        // Enriquecer sabores/extras com dados e disponibilidade atuais (RF15 / RF18) e ocultar inativos
        $activeFlavorsById = [];
        foreach ($flavors as $f) {
            $activeFlavorsById[(string) $f['_id']] = $f;
        }
        $activeExtrasById = [];
        foreach ($extras as $e) {
            $activeExtrasById[(string) $e['_id']] = $e;
        }

        foreach ($products as &$p) {
            if (!empty($p['flavors']) && is_array($p['flavors'])) {
                $filteredFlavors = [];
                foreach ($p['flavors'] as $pf) {
                    $fId = (string) ($pf['flavorId'] ?? '');
                    if ($fId !== '' && isset($activeFlavorsById[$fId])) {
                        $curr = $activeFlavorsById[$fId];
                        $pf['name'] = (string) ($curr['name'] ?? ($pf['name'] ?? ''));
                        $pf['available'] = (bool) ($curr['available'] ?? true);
                        $filteredFlavors[] = $pf;
                    }
                }
                $p['flavors'] = $filteredFlavors;
            }
            if (!empty($p['extras']) && is_array($p['extras'])) {
                $filteredExtras = [];
                foreach ($p['extras'] as $pe) {
                    $eId = (string) ($pe['extraId'] ?? '');
                    if ($eId !== '' && isset($activeExtrasById[$eId])) {
                        $curr = $activeExtrasById[$eId];
                        $pe['name'] = (string) ($curr['name'] ?? ($pe['name'] ?? ''));
                        $pe['additionalPrice'] = (float) ($curr['additionalPrice'] ?? ($pe['additionalPrice'] ?? 0));
                        $pe['available'] = (bool) ($curr['available'] ?? true);
                        $filteredExtras[] = $pe;
                    }
                }
                $p['extras'] = $filteredExtras;
            }
        }
        unset($p);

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
        if ($this->requireTerminalScope('totem', true) === null) {
            return;
        }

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
        if ($this->requireTerminalScope('totem') === null) {
            return;
        }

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

        // RN02: Revalidação concorrente de estoque diretamente no MongoDB (produtos, sabores e extras)
        $allFlavors = MongoConnection::find('Flavors');
        $flavorAvailByName = [];
        foreach ($allFlavors as $f) {
            $flavorAvailByName[$f['name']] = (bool) ($f['available'] ?? true) && (bool) ($f['active'] ?? true);
        }
        $allExtras = MongoConnection::find('Extras');
        $extraAvailByName = [];
        $extraAvailById = [];
        foreach ($allExtras as $e) {
            $isAvail = (bool) ($e['available'] ?? true) && (bool) ($e['active'] ?? true);
            $extraAvailByName[$e['name']] = $isAvail;
            $extraAvailById[(string) $e['_id']] = $isAvail;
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
            $extraIdByName = [];
            foreach (($prod['extras'] ?? []) as $pe) {
                $extraPrices[$pe['name']] = (float) $pe['additionalPrice'];
                $extraIdByName[$pe['name']] = (string) ($pe['extraId'] ?? '');
            }
            $reqExtras = is_array($reqItem['extras'] ?? null) ? $reqItem['extras'] : [];
            $chosenExtras = [];
            $extrasSum = 0.0;
            $extraSoldOut = null;
            foreach ($reqExtras as $eName) {
                $nameStr = is_array($eName) ? (string) ($eName['name'] ?? '') : (string) $eName;
                if ($nameStr === '') {
                    continue;
                }
                $eIdStr = $extraIdByName[$nameStr] ?? '';
                $isExtraAvailable = $eIdStr !== '' && isset($extraAvailById[$eIdStr])
                    ? $extraAvailById[$eIdStr]
                    : ($extraAvailByName[$nameStr] ?? true);
                if (!$isExtraAvailable) {
                    $extraSoldOut = $nameStr;
                    break;
                }
                if (array_key_exists($nameStr, $extraPrices)) {
                    $chosenExtras[] = ['name' => $nameStr, 'additionalPrice' => $extraPrices[$nameStr]];
                    $extrasSum += $extraPrices[$nameStr];
                }
            }

            if ($extraSoldOut !== null) {
                $unavailableItems[] = [
                    'index' => $idx,
                    'productId' => $prodId,
                    'name' => $prod['name'] . ' (adicional ' . $extraSoldOut . ')',
                    'reason' => 'Adicional esgotado no momento',
                ];
                continue;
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
            'paymentStatus' => $paymentStatus,
            'paymentMethod' => $method,
            'total' => $orderTotal,
            'maskedCpf' => $this->maskCpf($cleanCpf),
            'items' => array_map(static fn (array $it): array => [
                'name' => $it['name'],
                'size' => $it['size'],
                'quantity' => $it['quantity'],
                'flavors' => array_map(static fn (array $f): string => $f['name'], $it['flavors']),
                'extras' => array_map(static fn (array $e): string => $e['name'], $it['extras']),
                'subtotal' => $it['subtotal'],
            ], $orderItems),
            'createdAt' => $nowDt->format(DATE_ATOM),
            'instructions' => $isCash
                ? 'Dirija-se ao balcão/caixa e informe sua senha para realizar o pagamento em dinheiro. O preparo na cozinha só será iniciado após a confirmação do pagamento pelo operador de caixa.'
                : 'Pagamento aprovado! Acompanhe sua senha no painel de retirada.',
        ], 201);
    }

    // ==================== CAIXA (RF23-RF27, RN05, RN08) ====================

    /**
     * RN08: Transiciona automaticamente pedidos 'Pronto' para 'Entregue' após
     * panelReadyDisplayMinutes minutos de exibição no painel sem nova chamada/baixa manual.
     *
     * @param array<string, mixed>|null $settings
     */
    private function expireReadyOrders(?array $settings = null): int
    {
        $cfg = $settings ?? MongoConnection::findOne('SystemSettings');
        $minutes = max(1, min(120, (int) ($cfg['panelReadyDisplayMinutes'] ?? 5)));
        $nowTs = time();
        $cutoff = new UTCDateTime(($nowTs - ($minutes * 60)) * 1000);
        $now = new UTCDateTime($nowTs * 1000);

        $modified = MongoConnection::updateMany(
            'Orders',
            [
                'status' => 'Pronto',
                '$or' => [
                    ['lastCalledAt' => ['$lte' => $cutoff]],
                    ['lastCalledAt' => null, 'readyAt' => ['$lte' => $cutoff]],
                    ['lastCalledAt' => ['$exists' => false], 'readyAt' => ['$lte' => $cutoff]],
                ],
            ],
            [
                '$set' => [
                    'status' => 'Entregue',
                    'doneAt' => $now,
                    'autoDelivered' => true,
                    'updatedAt' => $now,
                ],
                '$inc' => ['statusVersion' => 1],
            ]
        );

        if ($modified > 0) {
            $this->logAudit('audit', 'INFO', 'ORDER_AUTO_DELIVERED', null, 'Orders', null, [
                'expiredCount' => $modified,
                'panelReadyDisplayMinutes' => $minutes,
            ]);
        }

        return $modified;
    }

    public function cashierOrders(Request $request): void
    {
        if ($this->requireRoles(['caixa', 'admin', 'root']) === null) {
            return;
        }

        $this->expireReadyOrders();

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

        $tz = new \DateTimeZone('America/Sao_Paulo');
        $todayKey = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $deliveredToday = MongoConnection::find(
            'Orders',
            ['status' => 'Entregue', 'dailySequenceDate' => $todayKey],
            ['sort' => ['doneAt' => -1, 'createdAt' => -1], 'limit' => 25]
        );

        $this->json([
            'pendingCash' => $pending,
            'activePaid' => $active,
            'deliveredToday' => $deliveredToday,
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

        // RF11 / RN10 / RN11: Em pedidos em dinheiro, a comanda da cozinha só é impressa após confirmação do pagamento pelo caixa
        $confirmedOrder = MongoConnection::findOne('Orders', ['_id' => $oid]);
        $settings = MongoConnection::findOne('SystemSettings');
        $kitchenMode = (string) ($settings['kitchenOutputMode'] ?? 'Híbrido');
        $routing = $settings['printRouting'] ?? [];

        if (
            $confirmedOrder !== null
            && in_array($kitchenMode, ['Impressora Térmica', 'Híbrido'], true)
            && !empty($routing['kitchenTicket']['agentId'])
        ) {
            MongoConnection::insertMany('PrintJobs', [[
                '_id' => new ObjectId(),
                'orderId' => $oid,
                'purpose' => 'kitchen_ticket',
                'agentId' => $routing['kitchenTicket']['agentId'],
                'queueName' => $routing['kitchenTicket']['queueName'],
                'payload' => [
                    'requestNumber' => $confirmedOrder['requestNumber'],
                    'barcode' => $confirmedOrder['barcode'],
                    'itemsCount' => count($confirmedOrder['items'] ?? []),
                    // RN06: CPF nunca impresso na comanda da cozinha
                ],
                'status' => 'PENDING',
                'failureReason' => null,
                'attempts' => 0,
                'createdAt' => $now,
                'processedAt' => null,
            ]]);
        }

        $this->logAudit('audit', 'INFO', 'CASH_PAYMENT_CONFIRMED', $actor, 'Orders', $id);
        $this->json(['ok' => true, 'status' => 'Em Preparo', 'kitchenOutputMode' => $kitchenMode]);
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
            $modified = MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Em Preparo'],
                ['$set' => ['status' => 'Pronto', 'readyAt' => $now, 'lastCalledAt' => $now, 'updatedAt' => $now], '$inc' => ['statusVersion' => 1]]
            );
            if ($modified > 0) {
                $this->logAudit('audit', 'INFO', 'ORDER_ADVANCED', $actor, 'Orders', $id, [
                    'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                    'from' => 'Em Preparo',
                    'to' => 'Pronto',
                    'trigger' => 'manual',
                ]);
            }
            $this->json(['ok' => true, 'status' => 'Pronto', 'idempotentNoOp' => $modified === 0]);
            return;
        }

        if ($order['status'] === 'Pronto') {
            $modified = MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Pronto'],
                ['$set' => ['status' => 'Entregue', 'doneAt' => $now, 'updatedAt' => $now], '$inc' => ['statusVersion' => 1]]
            );
            if ($modified > 0) {
                $this->logAudit('audit', 'INFO', 'ORDER_ADVANCED', $actor, 'Orders', $id, [
                    'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                    'from' => 'Pronto',
                    'to' => 'Entregue',
                    'trigger' => 'manual',
                ]);
            }
            $this->json(['ok' => true, 'status' => 'Entregue', 'idempotentNoOp' => $modified === 0]);
            return;
        }

        $this->json(['ok' => true, 'status' => $order['status'], 'idempotentNoOp' => true]);
    }

    /**
     * RF26 / RN08 / RN13: Avança o status do pedido (Em Preparo -> Pronto -> Entregue)
     * a partir da leitura do código de barras da comanda ou digitação da senha do dia.
     */
    public function cashierAdvanceByBarcode(Request $request): void
    {
        $actor = $this->requireRoles(['caixa', 'admin', 'root']);
        if ($actor === null) {
            return;
        }

        $this->expireReadyOrders();

        $body = $this->jsonBody();
        $code = trim((string) ($body['code'] ?? ''));
        if ($code === '') {
            $this->json(['error' => 'Informe o código de barras ou o número da senha.'], 422);
            return;
        }

        $order = MongoConnection::findOne('Orders', [
            'barcode' => new Regex('^' . preg_quote($code, '/') . '$', 'i'),
        ]);

        // Contingência por digitação da senha numérica do dia (ex.: "12" ou "#012")
        if ($order === null) {
            $digits = preg_replace('/^#/', '', $code);
            if (is_string($digits) && preg_match('/^\d{1,6}$/', $digits) === 1) {
                $seqNum = (int) ltrim($digits, '0');
                if ($seqNum > 0) {
                    $tz = new \DateTimeZone('America/Sao_Paulo');
                    $todayKey = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
                    $order = MongoConnection::findOne(
                        'Orders',
                        [
                            'dailySequenceDate' => $todayKey,
                            'requestNumber' => $seqNum,
                        ],
                        ['sort' => ['createdAt' => -1]]
                    );
                }
            }
        }

        if ($order === null) {
            $this->json(['error' => "Nenhum pedido encontrado para o código \"{$code}\"."], 404);
            return;
        }

        $orderId = (string) $order['_id'];
        $oid = new ObjectId($orderId);
        $ticketLabel = '#' . str_pad((string) ($order['requestNumber'] ?? 0), 3, '0', STR_PAD_LEFT);
        $status = (string) ($order['status'] ?? '');

        if ($status === 'Pendente') {
            $this->json([
                'error' => "A Senha {$ticketLabel} ainda está aguardando pagamento em dinheiro. Confirme o pagamento primeiro.",
            ], 409);
            return;
        }

        if ($status === 'Cancelado') {
            $this->json([
                'error' => "A Senha {$ticketLabel} está cancelada e não pode avançar de status.",
            ], 409);
            return;
        }

        if ($status === 'Entregue') {
            $this->json([
                'ok' => true,
                'idempotentNoOp' => true,
                'orderId' => $orderId,
                'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                'barcode' => (string) ($order['barcode'] ?? ''),
                'previousStatus' => 'Entregue',
                'status' => 'Entregue',
                'message' => "A Senha {$ticketLabel} já foi entregue anteriormente.",
            ]);
            return;
        }

        $now = new UTCDateTime();

        if ($status === 'Em Preparo') {
            $modified = MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Em Preparo'],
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

            if ($modified > 0) {
                $this->logAudit('audit', 'INFO', 'ORDER_ADVANCED_BARCODE', $actor, 'Orders', $orderId, [
                    'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                    'barcode' => (string) ($order['barcode'] ?? ''),
                    'from' => 'Em Preparo',
                    'to' => 'Pronto',
                    'trigger' => 'barcode_scan',
                ]);
            }

            $this->json([
                'ok' => true,
                'idempotentNoOp' => $modified === 0,
                'orderId' => $orderId,
                'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                'barcode' => (string) ($order['barcode'] ?? ''),
                'previousStatus' => 'Em Preparo',
                'status' => 'Pronto',
                'message' => "Senha {$ticketLabel} marcada como PRONTA e chamada no Painel de Senhas!",
            ]);
            return;
        }

        if ($status === 'Pronto') {
            $modified = MongoConnection::updateOne(
                'Orders',
                ['_id' => $oid, 'status' => 'Pronto'],
                [
                    '$set' => [
                        'status' => 'Entregue',
                        'doneAt' => $now,
                        'updatedAt' => $now,
                    ],
                    '$inc' => ['statusVersion' => 1],
                ]
            );

            if ($modified > 0) {
                $this->logAudit('audit', 'INFO', 'ORDER_ADVANCED_BARCODE', $actor, 'Orders', $orderId, [
                    'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                    'barcode' => (string) ($order['barcode'] ?? ''),
                    'from' => 'Pronto',
                    'to' => 'Entregue',
                    'trigger' => 'barcode_scan',
                ]);
            }

            $this->json([
                'ok' => true,
                'idempotentNoOp' => $modified === 0,
                'orderId' => $orderId,
                'requestNumber' => (int) ($order['requestNumber'] ?? 0),
                'barcode' => (string) ($order['barcode'] ?? ''),
                'previousStatus' => 'Pronto',
                'status' => 'Entregue',
                'message' => "Senha {$ticketLabel} marcada como ENTREGUE (baixa concluída)!",
            ]);
            return;
        }

        $this->json(['ok' => true, 'status' => $status, 'idempotentNoOp' => true]);
    }

    /**
     * RF26 / RN16: Rechama uma senha com status Pronto no Painel de Senhas, disparando novo destaque visual e alerta sonoro.
     */
    public function cashierRecallOrder(Request $request): void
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

        if (($order['status'] ?? '') !== 'Pronto') {
            $this->json(['error' => 'Apenas pedidos com status Pronto podem ser rechamados no painel.'], 409);
            return;
        }

        $now = new UTCDateTime();
        MongoConnection::updateOne(
            'Orders',
            ['_id' => $oid, 'status' => 'Pronto'],
            [
                '$set' => [
                    'lastCalledAt' => $now,
                    'updatedAt' => $now,
                ],
                '$inc' => ['recallCount' => 1],
            ]
        );

        $requestNumber = (int) ($order['requestNumber'] ?? 0);
        $this->logAudit('audit', 'INFO', 'ORDER_RECALLED', $actor, 'Orders', $id, [
            'requestNumber' => $requestNumber,
        ]);

        $this->json([
            'ok' => true,
            'orderId' => $id,
            'requestNumber' => $requestNumber,
            'lastCalledAt' => $now->toDateTime()->format(DATE_ATOM),
        ]);
    }

    /**
     * RF27 / RN06 / RN10: Reimpressão de Cupom do Cliente ou Comanda da Cozinha apenas para pedidos pagos.
     */
    public function cashierReprintOrder(Request $request): void
    {
        $actor = $this->requireRoles(['caixa', 'admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de pedido inválido.'], 400);
            return;
        }

        $body = $this->jsonBody();
        $type = strtolower(trim((string) ($body['type'] ?? '')));
        if (!in_array($type, ['customer', 'kitchen'], true)) {
            $this->json(['error' => 'Tipo de reimpressão inválido. Informe customer ou kitchen.'], 422);
            return;
        }

        $oid = new ObjectId($id);
        $order = MongoConnection::findOne('Orders', ['_id' => $oid]);
        if ($order === null) {
            $this->json(['error' => 'Pedido não encontrado.'], 404);
            return;
        }

        $payment = MongoConnection::findOne('Payments', ['orderId' => $oid]);
        $isPaidOrder = in_array($order['status'] ?? '', ['Em Preparo', 'Pronto', 'Entregue'], true)
            && ($payment === null || ($payment['status'] ?? '') === 'Efetuado');

        if (!$isPaidOrder) {
            $this->json(['error' => 'A reimpressão só é permitida para pedidos com pagamento efetuado.'], 409);
            return;
        }

        $settings = MongoConnection::findOne('SystemSettings');
        $storeName = (string) ($settings['establishmentName'] ?? 'MGZ');
        $routing = $settings['printRouting'] ?? [];
        $targetRoute = $routing['cashierReprint']
            ?? ($type === 'kitchen' ? ($routing['kitchenTicket'] ?? null) : ($routing['customerCoupon'] ?? null));

        $formattedItems = [];
        foreach (($order['items'] ?? []) as $it) {
            $formattedItems[] = [
                'name' => (string) ($it['name'] ?? ''),
                'size' => $it['size'] ?? null,
                'quantity' => (int) ($it['quantity'] ?? 1),
                'flavors' => array_map(static fn ($f): string => is_array($f) ? (string) ($f['name'] ?? '') : (string) $f, $it['flavors'] ?? []),
                'extras' => array_map(static fn ($e): string => is_array($e) ? (string) ($e['name'] ?? '') : (string) $e, $it['extras'] ?? []),
                'subtotal' => (float) ($it['subtotal'] ?? 0),
            ];
        }

        $now = new UTCDateTime();
        $reprintedAt = date(DATE_ATOM);

        if ($type === 'customer') {
            $receipt = [
                'type' => 'customer',
                'title' => 'CUPOM DO CLIENTE — 2ª VIA',
                'establishmentName' => $storeName,
                'requestNumber' => (int) $order['requestNumber'],
                'status' => (string) $order['status'],
                'createdAt' => (string) ($order['createdAt'] ?? ''),
                'reprintedAt' => $reprintedAt,
                'paymentMethod' => (string) ($payment['method'] ?? 'Pago'),
                'maskedCpf' => $this->maskCpf(isset($order['customerCpf']) ? (string) $order['customerCpf'] : null),
                'items' => $formattedItems,
                'total' => (float) ($order['total'] ?? 0),
                'instructions' => 'Acompanhe sua senha no painel de retirada.',
            ];
        } else {
            // RN06: CPF NUNCA incluído na comanda da cozinha
            $receipt = [
                'type' => 'kitchen',
                'title' => 'COMANDA DA COZINHA — 2ª VIA',
                'establishmentName' => $storeName,
                'requestNumber' => (int) $order['requestNumber'],
                'status' => (string) $order['status'],
                'createdAt' => (string) ($order['createdAt'] ?? ''),
                'reprintedAt' => $reprintedAt,
                'barcode' => (string) ($order['barcode'] ?? ''),
                'items' => $formattedItems,
            ];
        }

        $jobIdStr = null;
        if (
            is_array($targetRoute)
            && !empty($targetRoute['agentId'])
            && !empty($targetRoute['queueName'])
        ) {
            $jobId = new ObjectId();
            $jobIdStr = (string) $jobId;
            MongoConnection::insertMany('PrintJobs', [[
                '_id' => $jobId,
                'orderId' => $oid,
                'purpose' => 'cashier_reprint',
                'agentId' => (string) $targetRoute['agentId'],
                'queueName' => (string) $targetRoute['queueName'],
                'payload' => $receipt,
                'status' => 'PENDING',
                'failureReason' => null,
                'attempts' => 0,
                'createdAt' => $now,
                'processedAt' => null,
            ]]);
        }

        $this->logAudit('audit', 'INFO', 'ORDER_REPRINTED', $actor, 'Orders', $id, [
            'reprintType' => $type,
            'requestNumber' => (int) $order['requestNumber'],
            'printJobId' => $jobIdStr,
        ]);

        $this->json([
            'ok' => true,
            'printJobId' => $jobIdStr,
            'type' => $type,
            'receipt' => $receipt,
        ], 201);
    }

    // ==================== KDS (RF37-RF39, RN06, RN12, RN13) ====================

    public function kds(Request $request): void
    {
        if ($this->requireTerminalScope('kds') === null) {
            return;
        }

        $settings = MongoConnection::findOne('SystemSettings');
        $this->expireReadyOrders($settings);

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
            'alertSoundUrl' => (string) ($settings['alertSoundUrl'] ?? ''),
            'kdsAlertSoundEnabled' => (bool) ($settings['kdsAlertSoundEnabled'] ?? true),
            'activeQueue' => $preparing,
            'recentHistory' => $recentReady,
        ]);
    }

    public function kdsMarkReady(Request $request): void
    {
        if ($this->requireTerminalScope('kds') === null) {
            return;
        }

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
        if ($this->requireTerminalScope('kds') === null) {
            return;
        }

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
        if ($this->requireTerminalScope('painel_senhas') === null) {
            return;
        }

        $settings = MongoConnection::findOne('SystemSettings');
        $this->expireReadyOrders($settings);
        $displayMinutes = max(1, min(120, (int) ($settings['panelReadyDisplayMinutes'] ?? 5)));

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
            'establishmentName' => $settings['establishmentName'] ?? 'MGZ',
            'logoUrl' => $settings['logoUrl'] ?? '/assets/images/logo-mgz.svg',
            'alertSoundUrl' => (string) ($settings['alertSoundUrl'] ?? ''),
            'panelReadyDisplayMinutes' => $displayMinutes,
            'lastCalled' => $ready[0] ?? null,
            'ready' => $ready,
            'preparing' => $preparing,
        ]);
    }

    // ==================== ADMIN (RF12, RF15, RF20, RNF04) ====================

    private function formatBrl(float $value): string
    {
        return 'R$ ' . number_format($value, 2, ',', '.');
    }

    /**
     * Calcula todos os indicadores e histórico filtrado para o Dashboard e exportação de relatórios.
     *
     * @return array<string, mixed>
     */
    private function computeDashboardData(Request $request, bool $includeFullHistory = false): array
    {
        $startDate = trim((string) $request->getParam('startDate', ''));
        $endDate = trim((string) $request->getParam('endDate', ''));
        $categoryId = trim((string) $request->getParam('categoryId', ''));
        $productId = trim((string) $request->getParam('productId', ''));
        $paymentMethod = trim((string) $request->getParam('paymentMethod', ''));
        $status = trim((string) $request->getParam('status', ''));

        $categories = MongoConnection::find('Categories', [], ['sort' => ['position' => 1, 'name' => 1]]);
        $products = MongoConnection::find('Products', [], ['sort' => ['name' => 1]]);

        $allowedProductOids = null;
        if ($productId !== '' && preg_match('/^[a-f0-9]{24}$/i', $productId) === 1) {
            $allowedProductOids = [new ObjectId($productId)];
        } elseif ($categoryId !== '' && preg_match('/^[a-f0-9]{24}$/i', $categoryId) === 1) {
            $allowedProductOids = [];
            foreach ($products as $p) {
                if (($p['categoryId'] ?? '') === $categoryId) {
                    $allowedProductOids[] = new ObjectId($p['_id']);
                }
            }
        }

        $orderMatch = [];
        if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) === 1) {
            $orderMatch['dailySequenceDate']['$gte'] = $startDate;
        }
        if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) === 1) {
            $orderMatch['dailySequenceDate']['$lte'] = $endDate;
        }
        if ($status !== '') {
            $orderMatch['status'] = $status;
        }
        if ($allowedProductOids !== null) {
            $orderMatch['items.productId'] = ['$in' => $allowedProductOids];
        }

        if ($paymentMethod !== '') {
            $matchingPayments = MongoConnection::find(
                'Payments',
                ['method' => $paymentMethod],
                ['projection' => ['orderId' => 1]]
            );
            $orderOids = [];
            foreach ($matchingPayments as $mp) {
                if (!empty($mp['orderId']) && preg_match('/^[a-f0-9]{24}$/i', (string) $mp['orderId']) === 1) {
                    $orderOids[] = new ObjectId((string) $mp['orderId']);
                }
            }
            $orderMatch['_id'] = ['$in' => $orderOids];
        }

        $baseMatchStage = $orderMatch !== [] ? [['$match' => $orderMatch]] : [];

        $filteredOrdersMeta = MongoConnection::find('Orders', $orderMatch, ['projection' => ['_id' => 1]]);
        $filteredOrderOids = [];
        foreach ($filteredOrdersMeta as $fo) {
            $filteredOrderOids[] = new ObjectId((string) $fo['_id']);
        }

        $orderSummaryPipeline = array_merge($baseMatchStage, [
            [
                '$group' => [
                    '_id' => null,
                    'totalOrders' => ['$sum' => 1],
                    'paidOrders' => [
                        '$sum' => [
                            '$cond' => [
                                ['$in' => ['$status', ['Em Preparo', 'Pronto', 'Entregue']]],
                                1,
                                0,
                            ],
                        ],
                    ],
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
        $summaryRows = MongoConnection::aggregate('Orders', $orderSummaryPipeline);
        $summary = $summaryRows[0] ?? [
            'totalOrders' => 0,
            'paidOrders' => 0,
            'grossRevenue' => 0,
            'firstOrderAt' => null,
            'lastOrderAt' => null,
        ];

        $paidMatch = $orderMatch;
        if (!isset($paidMatch['status'])) {
            $paidMatch['status'] = ['$in' => ['Em Preparo', 'Pronto', 'Entregue']];
        }
        $itemPipelineBase = [
            ['$match' => $paidMatch],
            ['$unwind' => '$items'],
        ];
        if ($allowedProductOids !== null) {
            $itemPipelineBase[] = ['$match' => ['items.productId' => ['$in' => $allowedProductOids]]];
        }

        $itemsTotals = MongoConnection::aggregate('Orders', array_merge($itemPipelineBase, [
            [
                '$group' => [
                    '_id' => null,
                    'totalItemsSold' => ['$sum' => '$items.quantity'],
                    'itemsRevenue' => ['$sum' => '$items.subtotal'],
                ],
            ],
        ]));

        $totalItemsSold = (int) ($itemsTotals[0]['totalItemsSold'] ?? 0);
        if ($allowedProductOids !== null) {
            $summary['grossRevenue'] = round((float) ($itemsTotals[0]['itemsRevenue'] ?? 0), 2);
        } else {
            $summary['grossRevenue'] = round((float) ($summary['grossRevenue'] ?? 0), 2);
        }
        $paidOrdersCount = (int) ($summary['paidOrders'] ?? 0);
        $summary['totalItemsSold'] = $totalItemsSold;
        $summary['averageTicket'] = $paidOrdersCount > 0 ? round($summary['grossRevenue'] / $paidOrdersCount, 2) : 0.0;

        $byStatus = MongoConnection::aggregate('Orders', array_merge($baseMatchStage, [
            ['$group' => ['_id' => '$status', 'count' => ['$sum' => 1], 'total' => ['$sum' => '$total']]],
            ['$sort' => ['count' => -1]],
        ]));

        $paymentMatch = ['status' => 'Efetuado', 'orderId' => ['$in' => $filteredOrderOids]];
        if ($paymentMethod !== '') {
            $paymentMatch['method'] = $paymentMethod;
        }
        $byPaymentMethod = MongoConnection::aggregate('Payments', [
            ['$match' => $paymentMatch],
            ['$group' => ['_id' => '$method', 'count' => ['$sum' => 1], 'amount' => ['$sum' => '$amount']]],
            ['$sort' => ['amount' => -1]],
        ]);

        $topProductsPipeline = array_merge($itemPipelineBase, [
            [
                '$group' => [
                    '_id' => '$items.name',
                    'quantity' => ['$sum' => '$items.quantity'],
                    'revenue' => ['$sum' => '$items.subtotal'],
                ],
            ],
            ['$sort' => ['quantity' => -1]],
        ]);
        if (!$includeFullHistory) {
            $topProductsPipeline[] = ['$limit' => 10];
        }
        $topProducts = MongoConnection::aggregate('Orders', $topProductsPipeline);

        $productToCategory = [];
        foreach ($products as $p) {
            $productToCategory[(string) $p['_id']] = (string) ($p['categoryId'] ?? '');
        }
        $categoryNameById = [];
        foreach ($categories as $c) {
            $categoryNameById[(string) $c['_id']] = (string) $c['name'];
        }
        $productNameById = [];
        foreach ($products as $p) {
            $productNameById[(string) $p['_id']] = (string) $p['name'];
        }

        $itemsByProduct = MongoConnection::aggregate('Orders', array_merge($itemPipelineBase, [
            [
                '$group' => [
                    '_id' => '$items.productId',
                    'quantity' => ['$sum' => '$items.quantity'],
                    'revenue' => ['$sum' => '$items.subtotal'],
                ],
            ],
        ]));

        $catBuckets = [];
        $totalCatRev = 0.0;
        foreach ($itemsByProduct as $row) {
            $pIdStr = (string) ($row['_id'] ?? '');
            $cIdStr = $productToCategory[$pIdStr] ?? 'outros';
            $cName = $categoryNameById[$cIdStr] ?? 'Outros';
            if (!isset($catBuckets[$cIdStr])) {
                $catBuckets[$cIdStr] = [
                    'categoryId' => $cIdStr,
                    'name' => $cName,
                    'quantity' => 0,
                    'revenue' => 0.0,
                ];
            }
            $rev = (float) ($row['revenue'] ?? 0);
            $catBuckets[$cIdStr]['quantity'] += (int) ($row['quantity'] ?? 0);
            $catBuckets[$cIdStr]['revenue'] = round($catBuckets[$cIdStr]['revenue'] + $rev, 2);
            $totalCatRev += $rev;
        }

        $byCategory = array_values($catBuckets);
        usort($byCategory, static fn (array $a, array $b): int => $b['revenue'] <=> $a['revenue']);
        foreach ($byCategory as &$cb) {
            $cb['percentage'] = $totalCatRev > 0 ? round(($cb['revenue'] / $totalCatRev) * 100, 1) : 0.0;
        }
        unset($cb);

        if ($allowedProductOids !== null) {
            $monthlyRevenue = MongoConnection::aggregate('Orders', array_merge($itemPipelineBase, [
                [
                    '$group' => [
                        '_id' => ['$substrBytes' => ['$dailySequenceDate', 0, 7]],
                        'ordersSet' => ['$addToSet' => '$_id'],
                        'revenue' => ['$sum' => '$items.subtotal'],
                    ],
                ],
                ['$project' => ['_id' => 1, 'orders' => ['$size' => '$ordersSet'], 'revenue' => 1]],
                ['$sort' => ['_id' => 1]],
            ]));

            $dailyRevenue = MongoConnection::aggregate('Orders', array_merge($itemPipelineBase, [
                [
                    '$group' => [
                        '_id' => '$dailySequenceDate',
                        'ordersSet' => ['$addToSet' => '$_id'],
                        'revenue' => ['$sum' => '$items.subtotal'],
                    ],
                ],
                ['$project' => ['_id' => 1, 'orders' => ['$size' => '$ordersSet'], 'revenue' => 1]],
                ['$sort' => ['_id' => 1]],
            ]));
        } else {
            $monthlyRevenue = MongoConnection::aggregate('Orders', [
                ['$match' => $paidMatch],
                [
                    '$group' => [
                        '_id' => ['$substrBytes' => ['$dailySequenceDate', 0, 7]],
                        'orders' => ['$sum' => 1],
                        'revenue' => ['$sum' => '$total'],
                    ],
                ],
                ['$sort' => ['_id' => 1]],
            ]);

            $dailyRevenue = MongoConnection::aggregate('Orders', [
                ['$match' => $paidMatch],
                [
                    '$group' => [
                        '_id' => '$dailySequenceDate',
                        'orders' => ['$sum' => 1],
                        'revenue' => ['$sum' => '$total'],
                    ],
                ],
                ['$sort' => ['_id' => 1]],
            ]);
        }

        // Histórico de pedidos (sem CPF para relatórios comerciais — LGPD)
        $orderListOptions = [
            'sort' => ['createdAt' => -1],
            'projection' => ['customerCpf' => 0],
        ];
        if (!$includeFullHistory) {
            $orderListOptions['limit'] = 25;
        } else {
            $orderListOptions['limit'] = 1000;
        }
        $ordersHistoryRaw = MongoConnection::find('Orders', $orderMatch, $orderListOptions);

        // Mapear forma de pagamento de cada pedido listado
        $historyOrderOids = array_map(static fn (array $o): ObjectId => new ObjectId((string) $o['_id']), $ordersHistoryRaw);
        $paymentByOrderId = [];
        if ($historyOrderOids !== []) {
            $histPayments = MongoConnection::find(
                'Payments',
                ['orderId' => ['$in' => $historyOrderOids]],
                ['projection' => ['orderId' => 1, 'method' => 1, 'status' => 1]]
            );
            foreach ($histPayments as $hp) {
                $paymentByOrderId[(string) $hp['orderId']] = [
                    'method' => (string) ($hp['method'] ?? '-'),
                    'status' => (string) ($hp['status'] ?? '-'),
                ];
            }
        }

        $ordersHistory = [];
        foreach ($ordersHistoryRaw as $o) {
            $pay = $paymentByOrderId[(string) $o['_id']] ?? ['method' => '-', 'status' => '-'];
            $itemsDesc = [];
            foreach (($o['items'] ?? []) as $it) {
                $sizeStr = !empty($it['size']) ? ' (' . $it['size'] . ')' : '';
                $itemsDesc[] = ($it['quantity'] ?? 1) . 'x ' . ($it['name'] ?? '') . $sizeStr;
            }
            $ordersHistory[] = [
                '_id' => $o['_id'],
                'requestNumber' => $o['requestNumber'],
                'dailySequenceDate' => $o['dailySequenceDate'] ?? '',
                'createdAt' => $o['createdAt'] ?? '',
                'status' => $o['status'] ?? '',
                'paymentMethod' => $pay['method'],
                'paymentStatus' => $pay['status'],
                'itemsSummary' => implode(', ', $itemsDesc),
                'itemsCount' => count($o['items'] ?? []),
                'total' => (float) ($o['total'] ?? 0),
            ];
        }

        // Descrição legível dos filtros aplicados
        $filterParts = [];
        if ($startDate !== '' || $endDate !== '') {
            $filterParts[] = 'Período: ' . ($startDate !== '' ? date('d/m/Y', strtotime($startDate)) : 'Início')
                . ' até ' . ($endDate !== '' ? date('d/m/Y', strtotime($endDate)) : 'Hoje');
        } else {
            $filterParts[] = 'Período: Todo o histórico';
        }
        if ($categoryId !== '' && isset($categoryNameById[$categoryId])) {
            $filterParts[] = 'Categoria: ' . $categoryNameById[$categoryId];
        }
        if ($productId !== '' && isset($productNameById[$productId])) {
            $filterParts[] = 'Produto: ' . $productNameById[$productId];
        }
        if ($paymentMethod !== '') {
            $filterParts[] = 'Pagamento: ' . $paymentMethod;
        }
        if ($status !== '') {
            $filterParts[] = 'Status: ' . $status;
        }

        return [
            'summary' => $summary,
            'byStatus' => $byStatus,
            'byPaymentMethod' => $byPaymentMethod,
            'byCategory' => $byCategory,
            'topProducts' => $topProducts,
            'monthlyRevenue' => $monthlyRevenue,
            'dailyRevenue' => $dailyRevenue,
            'ordersHistory' => $ordersHistory,
            'activeFilterLabel' => implode(' | ', $filterParts),
            'hasDateFilter' => ($startDate !== '' || $endDate !== ''),
            'filterOptions' => [
                'categories' => array_map(static fn (array $c): array => ['_id' => $c['_id'], 'name' => $c['name']], $categories),
                'products' => array_map(static fn (array $p): array => [
                    '_id' => $p['_id'],
                    'name' => $p['name'],
                    'categoryId' => $p['categoryId'],
                ], $products),
                'paymentMethods' => ['PIX', 'Cartão de Crédito', 'Cartão de Débito', 'Dinheiro'],
                'statuses' => ['Entregue', 'Em Preparo', 'Pronto', 'Pendente', 'Cancelado'],
            ],
        ];
    }

    public function dashboard(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $data = $this->computeDashboardData($request, false);
        $this->json($data);
    }

    /**
     * Exportação de relatórios detalhados em CSV ou PDF por seção ou consolidado.
     */
    public function dashboardExport(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $section = strtolower(trim((string) $request->getParam('section', 'all')));
        $format = strtolower(trim((string) $request->getParam('format', 'csv')));
        $validSections = ['revenue', 'categories', 'payments', 'status', 'products', 'orders', 'all'];
        if (!in_array($section, $validSections, true)) {
            $this->json(['error' => 'Seção de relatório inválida.'], 400);
            return;
        }
        if (!in_array($format, ['csv', 'pdf'], true)) {
            $this->json(['error' => 'Formato inválido. Utilize csv ou pdf.'], 400);
            return;
        }

        $data = $this->computeDashboardData($request, true);
        $settings = MongoConnection::findOne('SystemSettings');
        $storeName = (string) ($settings['establishmentName'] ?? 'MGZ');
        $dateStamp = date('Ymd_His');

        $useDaily = count($data['dailyRevenue']) > 0 && count($data['dailyRevenue']) <= 31 && $data['hasDateFilter'];
        $revSeries = $useDaily ? $data['dailyRevenue'] : $data['monthlyRevenue'];
        $revSectionTitle = $useDaily ? 'Faturamento Diário' : 'Faturamento Mensal';

        $sectionTitles = [
            'revenue' => $revSectionTitle,
            'categories' => 'Faturamento por Categoria',
            'payments' => 'Pagamentos Efetuados por Método',
            'status' => 'Pedidos por Status',
            'products' => 'Desempenho de Produtos',
            'orders' => 'Histórico Detalhado de Pedidos',
            'all' => 'Relatório Gerencial Completo',
        ];
        $title = $sectionTitles[$section];

        $this->logAudit('audit', 'INFO', 'REPORT_EXPORTED', $actor, 'Orders', null, [
            'section' => $section,
            'format' => $format,
            'filters' => $data['activeFilterLabel'],
        ]);

        if ($format === 'csv') {
            $filename = "mgz_{$section}_{$dateStamp}.csv";
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"{$filename}\"");

            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            // BOM UTF-8 para compatibilidade com Excel em português
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$storeName . ' - ' . $title], ';');
            fputcsv($out, [$data['activeFilterLabel']], ';');
            fputcsv($out, ['Gerado em: ' . date('d/m/Y H:i:s')], ';');
            fputcsv($out, [], ';');

            $writeRevenue = static function () use ($out, $revSeries, $useDaily, $revSectionTitle): void {
                fputcsv($out, [$revSectionTitle], ';');
                fputcsv($out, [$useDaily ? 'Data' : 'Mês', 'Pedidos Pagos', 'Faturamento (R$)'], ';');
                foreach ($revSeries as $r) {
                    $label = $useDaily ? date('d/m/Y', strtotime((string) $r['_id'])) : (string) $r['_id'];
                    fputcsv($out, [$label, $r['orders'], number_format((float) $r['revenue'], 2, ',', '')], ';');
                }
                fputcsv($out, [], ';');
            };

            $writeCategories = static function () use ($out, $data): void {
                fputcsv($out, ['Faturamento por Categoria'], ';');
                fputcsv($out, ['Categoria', 'Itens Vendidos', 'Faturamento (R$)', 'Participação (%)'], ';');
                foreach ($data['byCategory'] as $c) {
                    fputcsv($out, [$c['name'], $c['quantity'], number_format((float) $c['revenue'], 2, ',', ''), number_format((float) $c['percentage'], 1, ',', '') . '%'], ';');
                }
                fputcsv($out, [], ';');
            };

            $writePayments = static function () use ($out, $data): void {
                fputcsv($out, ['Pagamentos Efetuados por Método'], ';');
                fputcsv($out, ['Método de Pagamento', 'Quantidade', 'Total (R$)'], ';');
                foreach ($data['byPaymentMethod'] as $p) {
                    fputcsv($out, [$p['_id'], $p['count'], number_format((float) $p['amount'], 2, ',', '')], ';');
                }
                fputcsv($out, [], ';');
            };

            $writeStatus = static function () use ($out, $data): void {
                fputcsv($out, ['Pedidos por Status'], ';');
                fputcsv($out, ['Status', 'Quantidade', 'Volume Total (R$)'], ';');
                foreach ($data['byStatus'] as $s) {
                    fputcsv($out, [$s['_id'], $s['count'], number_format((float) $s['total'], 2, ',', '')], ';');
                }
                fputcsv($out, [], ';');
            };

            $writeProducts = static function () use ($out, $data): void {
                fputcsv($out, ['Desempenho de Produtos'], ';');
                fputcsv($out, ['Produto', 'Quantidade Vendida', 'Receita (R$)'], ';');
                foreach ($data['topProducts'] as $p) {
                    fputcsv($out, [$p['_id'], $p['quantity'], number_format((float) $p['revenue'], 2, ',', '')], ';');
                }
                fputcsv($out, [], ';');
            };

            $writeOrders = static function () use ($out, $data): void {
                fputcsv($out, ['Histórico Detalhado de Pedidos'], ';');
                fputcsv($out, ['Data/Hora', 'Senha', 'Status', 'Pagamento', 'Itens', 'Total (R$)'], ';');
                foreach ($data['ordersHistory'] as $o) {
                    $dtFormatted = $o['createdAt'] ? date('d/m/Y H:i', strtotime((string) $o['createdAt'])) : $o['dailySequenceDate'];
                    fputcsv($out, [
                        $dtFormatted,
                        '#' . str_pad((string) $o['requestNumber'], 3, '0', STR_PAD_LEFT),
                        $o['status'],
                        $o['paymentMethod'],
                        $o['itemsSummary'],
                        number_format((float) $o['total'], 2, ',', ''),
                    ], ';');
                }
                fputcsv($out, [], ';');
            };

            if ($section === 'revenue') {
                $writeRevenue();
            } elseif ($section === 'categories') {
                $writeCategories();
            } elseif ($section === 'payments') {
                $writePayments();
            } elseif ($section === 'status') {
                $writeStatus();
            } elseif ($section === 'products') {
                $writeProducts();
            } elseif ($section === 'orders') {
                $writeOrders();
            } else {
                $writeRevenue();
                $writeCategories();
                $writePayments();
                $writeStatus();
                $writeProducts();
                $writeOrders();
            }

            fclose($out);
            return;
        }

        // Formato PDF
        $pdf = new SimplePdfGenerator($storeName . ' — ' . $title, $data['activeFilterLabel']);
        $sum = $data['summary'];
        $pdf->addSummaryBoxes([
            'Pedidos Encontrados' => (string) ($sum['totalOrders'] ?? 0),
            'Faturamento (Pagos)' => $this->formatBrl((float) ($sum['grossRevenue'] ?? 0)),
            'Ticket Médio' => $this->formatBrl((float) ($sum['averageTicket'] ?? 0)),
            'Itens Vendidos' => (string) ($sum['totalItemsSold'] ?? 0),
        ]);

        $addRevenuePdf = function () use ($pdf, $revSeries, $useDaily, $revSectionTitle): void {
            $pdf->addSectionTitle($revSectionTitle);
            $rows = [];
            foreach ($revSeries as $r) {
                $label = $useDaily ? date('d/m/Y', strtotime((string) $r['_id'])) : (string) $r['_id'];
                $rows[] = [$label, (string) $r['orders'], $this->formatBrl((float) $r['revenue'])];
            }
            $pdf->addTable([
                ['label' => $useDaily ? 'Data' : 'Mês', 'width' => 0.35],
                ['label' => 'Pedidos Pagos', 'width' => 0.30],
                ['label' => 'Faturamento', 'width' => 0.35],
            ], $rows);
        };

        $addCategoriesPdf = function () use ($pdf, $data): void {
            $pdf->addSectionTitle('Faturamento por Categoria');
            $rows = [];
            foreach ($data['byCategory'] as $c) {
                $rows[] = [$c['name'], (string) $c['quantity'], $this->formatBrl((float) $c['revenue']), number_format((float) $c['percentage'], 1, ',', '') . '%'];
            }
            $pdf->addTable([
                ['label' => 'Categoria', 'width' => 0.38],
                ['label' => 'Itens', 'width' => 0.18],
                ['label' => 'Faturamento', 'width' => 0.26],
                ['label' => 'Participação', 'width' => 0.18],
            ], $rows);
        };

        $addPaymentsPdf = function () use ($pdf, $data): void {
            $pdf->addSectionTitle('Pagamentos Efetuados por Método');
            $rows = [];
            foreach ($data['byPaymentMethod'] as $p) {
                $rows[] = [(string) $p['_id'], (string) $p['count'], $this->formatBrl((float) $p['amount'])];
            }
            $pdf->addTable([
                ['label' => 'Método de Pagamento', 'width' => 0.48],
                ['label' => 'Quantidade', 'width' => 0.22],
                ['label' => 'Total Recebido', 'width' => 0.30],
            ], $rows);
        };

        $addStatusPdf = function () use ($pdf, $data): void {
            $pdf->addSectionTitle('Pedidos por Status');
            $rows = [];
            foreach ($data['byStatus'] as $s) {
                $rows[] = [(string) $s['_id'], (string) $s['count'], $this->formatBrl((float) $s['total'])];
            }
            $pdf->addTable([
                ['label' => 'Status', 'width' => 0.45],
                ['label' => 'Quantidade', 'width' => 0.25],
                ['label' => 'Volume Total', 'width' => 0.30],
            ], $rows);
        };

        $addProductsPdf = function () use ($pdf, $data): void {
            $pdf->addSectionTitle('Desempenho de Produtos');
            $rows = [];
            foreach ($data['topProducts'] as $p) {
                $rows[] = [(string) $p['_id'], (string) $p['quantity'], $this->formatBrl((float) $p['revenue'])];
            }
            $pdf->addTable([
                ['label' => 'Produto', 'width' => 0.55],
                ['label' => 'Qtd. Vendida', 'width' => 0.20],
                ['label' => 'Receita', 'width' => 0.25],
            ], $rows);
        };

        $addOrdersPdf = function () use ($pdf, $data): void {
            $pdf->addSectionTitle('Histórico Detalhado de Pedidos');
            $rows = [];
            foreach ($data['ordersHistory'] as $o) {
                $dtFormatted = $o['createdAt'] ? date('d/m/Y H:i', strtotime((string) $o['createdAt'])) : $o['dailySequenceDate'];
                $rows[] = [
                    $dtFormatted,
                    '#' . str_pad((string) $o['requestNumber'], 3, '0', STR_PAD_LEFT),
                    (string) $o['status'],
                    (string) $o['paymentMethod'],
                    (string) $o['itemsSummary'],
                    $this->formatBrl((float) $o['total']),
                ];
            }
            $pdf->addTable([
                ['label' => 'Data/Hora', 'width' => 0.16],
                ['label' => 'Senha', 'width' => 0.09],
                ['label' => 'Status', 'width' => 0.13],
                ['label' => 'Pagamento', 'width' => 0.16],
                ['label' => 'Itens', 'width' => 0.32],
                ['label' => 'Total', 'width' => 0.14],
            ], $rows);
        };

        if ($section === 'revenue') {
            $addRevenuePdf();
        } elseif ($section === 'categories') {
            $addCategoriesPdf();
        } elseif ($section === 'payments') {
            $addPaymentsPdf();
        } elseif ($section === 'status') {
            $addStatusPdf();
        } elseif ($section === 'products') {
            $addProductsPdf();
        } elseif ($section === 'orders') {
            $addOrdersPdf();
        } else {
            $addRevenuePdf();
            $addCategoriesPdf();
            $addPaymentsPdf();
            $addStatusPdf();
            $addProductsPdf();
            $addOrdersPdf();
        }

        $bytes = $pdf->output();
        $filename = "mgz_{$section}_{$dateStamp}.pdf";
        header('Content-Type: application/pdf');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
    }

    private function formatSizeKb(int $kb): string
    {
        if ($kb >= 1024) {
            $mb = $kb / 1024;
            $formatted = fmod($mb, 1.0) === 0.0
                ? (string) (int) $mb
                : rtrim(rtrim(number_format($mb, 2, ',', ''), '0'), ',');
            return $formatted . ' MB';
        }
        return $kb . ' KB';
    }

    private function getMaxProductImageSizeKb(): int
    {
        $settings = MongoConnection::findOne('SystemSettings');
        $kb = (int) ($settings['maxProductImageSizeKb'] ?? 2048);
        return max(10, min(40960, $kb));
    }

    public function adminProducts(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $products = MongoConnection::find('Products', [], ['sort' => ['active' => -1, 'name' => 1]]);
        $categories = MongoConnection::find('Categories', [], ['sort' => ['position' => 1, 'name' => 1]]);
        $flavors = MongoConnection::find('Flavors', ['active' => true], ['sort' => ['name' => 1]]);
        $extras = MongoConnection::find('Extras', ['active' => true], ['sort' => ['name' => 1]]);

        $availableImages = [];
        $maxKb = $this->getMaxProductImageSizeKb();

        $this->json([
            'products' => $products,
            'categories' => $categories,
            'flavors' => $flavors,
            'extras' => $extras,
            'availableImages' => $availableImages,
            'maxImageSizeKb' => $maxKb,
            'maxImageSizeLabel' => $this->formatSizeKb($maxKb),
        ]);
    }

    /**
     * Upload de imagem ilustrativa de produto respeitando limite configurado pelo Root.
     */
    public function adminUploadProductImage(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $maxKb = $this->getMaxProductImageSizeKb();
        $maxBytes = $maxKb * 1024;
        $maxLabel = $this->formatSizeKb($maxKb);

        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            $this->json(['error' => 'Nenhum arquivo de imagem enviado.'], 400);
            return;
        }

        $file = $_FILES['image'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            $this->json(['error' => "A imagem excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            $this->json(['error' => 'Falha ao receber o arquivo de imagem.'], 400);
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            $this->json(['error' => 'O arquivo enviado está vazio.'], 422);
            return;
        }
        if ($size > $maxBytes) {
            $this->json(['error' => "A imagem excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $this->json(['error' => 'Arquivo de upload inválido.'], 400);
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $mimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
        ];
        if (!isset($mimeToExt[$mime])) {
            $this->json(['error' => 'Formato não suportado. Envie uma imagem JPG, PNG, WEBP, GIF ou SVG.'], 422);
            return;
        }

        $uploadDir = __DIR__ . '/../../public/assets/uploads/products';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
            $this->json(['error' => 'Não foi possível criar o diretório de uploads.'], 500);
            return;
        }

        $filename = 'prod_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $mimeToExt[$mime];
        $destPath = $uploadDir . '/' . $filename;

        if (!move_uploaded_file($tmpPath, $destPath)) {
            $this->json(['error' => 'Não foi possível salvar a imagem no servidor.'], 500);
            return;
        }

        $imageUrl = '/assets/uploads/products/' . $filename;
        $this->logAudit('audit', 'INFO', 'PRODUCT_IMAGE_UPLOADED', $actor, 'Products', null, [
            'imageUrl' => $imageUrl,
            'sizeBytes' => $size,
            'mime' => $mime,
        ]);

        $this->json([
            'ok' => true,
            'imageUrl' => $imageUrl,
            'sizeBytes' => $size,
            'maxImageSizeKb' => $maxKb,
            'maxImageSizeLabel' => $maxLabel,
        ], 201);
    }

    /**
     * Monta documento de produto validado para persistência e sincronização ES.
     *
     * @param array<string, mixed> $body
     * @return array{error?: string, mongoDoc?: array<string, mixed>, esDoc?: array<string, mixed>}
     */
    private function buildProductPayload(array $body, ObjectId $productId, UTCDateTime $now, bool $isNew): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $categoryIdStr = trim((string) ($body['categoryId'] ?? ''));
        $price = (float) ($body['price'] ?? 0);
        $image = trim((string) ($body['image'] ?? ''));
        $available = array_key_exists('available', $body) ? (bool) $body['available'] : true;
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        if ($name === '' || $price <= 0 || preg_match('/^[a-f0-9]{24}$/i', $categoryIdStr) !== 1) {
            return ['error' => 'Informe nome, categoria válida e preço maior que zero.'];
        }

        $category = MongoConnection::findOne('Categories', ['_id' => new ObjectId($categoryIdStr)]);
        if ($category === null) {
            return ['error' => 'Categoria selecionada não encontrada.'];
        }

        $sizesRaw = $body['sizes'] ?? [];
        if (is_string($sizesRaw)) {
            $sizes = array_values(array_filter(array_map('trim', explode(',', $sizesRaw)), static fn (string $s): bool => $s !== ''));
        } elseif (is_array($sizesRaw)) {
            $sizes = array_values(array_filter(array_map(static fn ($s): string => trim((string) $s), $sizesRaw), static fn (string $s): bool => $s !== ''));
        } else {
            $sizes = [];
        }

        // Resolver sabores e extras pelos IDs enviados
        $flavorIds = is_array($body['flavorIds'] ?? null) ? $body['flavorIds'] : [];
        $allFlavors = MongoConnection::find('Flavors');
        $flavorsById = [];
        foreach ($allFlavors as $f) {
            $flavorsById[$f['_id']] = $f;
        }
        $mongoFlavors = [];
        $esFlavors = [];
        foreach ($flavorIds as $fId) {
            $fIdStr = (string) $fId;
            if (isset($flavorsById[$fIdStr])) {
                $f = $flavorsById[$fIdStr];
                $mongoFlavors[] = ['flavorId' => new ObjectId($fIdStr), 'name' => $f['name']];
                if (!empty($f['active'])) {
                    $esFlavors[] = ['flavorId' => $fIdStr, 'name' => $f['name'], 'available' => (bool) ($f['available'] ?? true)];
                }
            }
        }

        $extraIds = is_array($body['extraIds'] ?? null) ? $body['extraIds'] : [];
        $allExtras = MongoConnection::find('Extras');
        $extrasById = [];
        foreach ($allExtras as $e) {
            $extrasById[$e['_id']] = $e;
        }
        $mongoExtras = [];
        $esExtras = [];
        foreach ($extraIds as $eId) {
            $eIdStr = (string) $eId;
            if (isset($extrasById[$eIdStr])) {
                $e = $extrasById[$eIdStr];
                $mongoExtras[] = [
                    'extraId' => new ObjectId($eIdStr),
                    'name' => $e['name'],
                    'additionalPrice' => (float) $e['additionalPrice'],
                ];
                if (!empty($e['active'])) {
                    $esExtras[] = [
                        'extraId' => $eIdStr,
                        'name' => $e['name'],
                        'additionalPrice' => (float) $e['additionalPrice'],
                        'available' => (bool) ($e['available'] ?? true),
                    ];
                }
            }
        }

        $images = $image !== '' ? [$image] : [];
        $mongoDoc = [
            'categoryId' => new ObjectId($categoryIdStr),
            'name' => $name,
            'description' => $description,
            'price' => round($price, 2),
            'images' => $images,
            'sizes' => $sizes,
            'flavors' => $mongoFlavors,
            'extras' => $mongoExtras,
            'available' => $available,
            'active' => $active,
            'updatedAt' => $now,
        ];
        if ($isNew) {
            $mongoDoc['_id'] = $productId;
            $mongoDoc['createdAt'] = $now;
        }

        $esDoc = [
            'productId' => (string) $productId,
            'categoryId' => $categoryIdStr,
            'categoryName' => (string) $category['name'],
            'name' => $name,
            'description' => $description,
            'price' => round($price, 2),
            'images' => $images,
            'sizes' => $sizes,
            'flavors' => $esFlavors,
            'extras' => $esExtras,
            'active' => $active,
            'available' => $available,
            'syncedAt' => date(DATE_ATOM),
        ];

        return ['mongoDoc' => $mongoDoc, 'esDoc' => $esDoc];
    }

    /**
     * RF13 / RN14 / RN15: Cadastra novo produto no MongoDB, invalida Redis e indexa no Elasticsearch.
     */
    public function adminCreateProduct(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $productId = new ObjectId();
        $now = new UTCDateTime();
        $built = $this->buildProductPayload($this->jsonBody(), $productId, $now, true);
        if (isset($built['error'])) {
            $this->json(['error' => $built['error']], 422);
            return;
        }

        MongoConnection::insertMany('Products', [$built['mongoDoc']]);
        RedisConnection::deleteByPrefix('catalog:');
        ElasticsearchClient::indexCatalogDocument($built['esDoc']);

        $this->logAudit('audit', 'INFO', 'PRODUCT_CREATED', $actor, 'Products', (string) $productId, [
            'name' => $built['mongoDoc']['name'],
            'price' => $built['mongoDoc']['price'],
        ]);

        $created = MongoConnection::findOne('Products', ['_id' => $productId]);
        $this->json(['ok' => true, 'product' => $created], 201);
    }

    /**
     * RF14 / RN14 / RN15: Atualiza produto existente no MongoDB, invalida Redis e sincroniza Elasticsearch.
     */
    public function adminUpdateProduct(Request $request): void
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

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Products', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Produto não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        if (!array_key_exists('active', $body)) {
            $body['active'] = (bool) ($existing['active'] ?? true);
        }

        $now = new UTCDateTime();
        $built = $this->buildProductPayload($body, $oid, $now, false);
        if (isset($built['error'])) {
            $this->json(['error' => $built['error']], 422);
            return;
        }

        MongoConnection::updateOne('Products', ['_id' => $oid], ['$set' => $built['mongoDoc']]);
        RedisConnection::deleteByPrefix('catalog:');
        ElasticsearchClient::indexCatalogDocument($built['esDoc']);

        $this->logAudit('audit', 'INFO', 'PRODUCT_UPDATED', $actor, 'Products', $id, [
            'name' => $built['mongoDoc']['name'],
            'price' => $built['mongoDoc']['price'],
        ]);

        $updated = MongoConnection::findOne('Products', ['_id' => $oid]);
        $this->json(['ok' => true, 'product' => $updated]);
    }

    /**
     * RF17 / RN14 / RN15: Inativa ou reativa produto preservando histórico de vendas.
     */
    public function adminToggleActive(Request $request): void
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
        $active = (bool) ($body['active'] ?? false);
        $now = new UTCDateTime();

        MongoConnection::updateOne(
            'Products',
            ['_id' => new ObjectId($id)],
            ['$set' => ['active' => $active, 'updatedAt' => $now]]
        );

        RedisConnection::deleteByPrefix('catalog:');
        ElasticsearchClient::updateCatalogDocument($id, [
            'active' => $active,
            'syncedAt' => date(DATE_ATOM),
        ]);

        $this->logAudit('audit', 'INFO', $active ? 'PRODUCT_REACTIVATED' : 'PRODUCT_INACTIVATED', $actor, 'Products', $id);
        $this->json(['ok' => true, 'productId' => $id, 'active' => $active]);
    }

    /**
     * RF16 / RN14 / RN15: Exclui permanentemente apenas se nunca foi registrado em um pedido.
     */
    public function adminDeleteProduct(Request $request): void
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

        $oid = new ObjectId($id);
        $usedInOrder = MongoConnection::findOne('Orders', ['items.productId' => $oid], ['projection' => ['_id' => 1]]);
        if ($usedInOrder !== null) {
            $this->json([
                'error' => 'Este produto já foi registrado em pedidos anteriores e não pode ser excluído permanentemente. Utilize a opção Inativar para removê-lo do cardápio preservando o histórico.',
            ], 409);
            return;
        }

        MongoConnection::deleteOne('Products', ['_id' => $oid]);
        RedisConnection::deleteByPrefix('catalog:');
        ElasticsearchClient::deleteCatalogDocument($id);

        $this->logAudit('audit', 'INFO', 'PRODUCT_DELETED', $actor, 'Products', $id);
        $this->json(['ok' => true, 'deletedId' => $id]);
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

    // ==================== ADMIN — CATEGORIAS (RF19) ====================

    public function adminCategories(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $categories = MongoConnection::find('Categories', [], ['sort' => ['position' => 1, 'name' => 1]]);
        $countsAgg = MongoConnection::aggregate('Products', [
            ['$group' => ['_id' => '$categoryId', 'count' => ['$sum' => 1]]],
        ]);
        $countsByCat = [];
        foreach ($countsAgg as $row) {
            $countsByCat[(string) ($row['_id'] ?? '')] = (int) ($row['count'] ?? 0);
        }

        foreach ($categories as &$cat) {
            $cat['productCount'] = $countsByCat[$cat['_id']] ?? 0;
            $cat['imageUrl'] = (string) ($cat['imageUrl'] ?? '');
        }
        unset($cat);

        $maxKb = $this->getMaxProductImageSizeKb();

        $this->json([
            'categories' => $categories,
            'maxImageSizeKb' => $maxKb,
            'maxImageSizeLabel' => $this->formatSizeKb($maxKb),
        ]);
    }

    /**
     * RF19: Upload de imagem/ícone de categoria respeitando limite configurado pelo Root.
     */
    public function adminUploadCategoryImage(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $maxKb = $this->getMaxProductImageSizeKb();
        $maxBytes = $maxKb * 1024;
        $maxLabel = $this->formatSizeKb($maxKb);

        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            $this->json(['error' => 'Nenhum arquivo de imagem enviado.'], 400);
            return;
        }

        $file = $_FILES['image'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            $this->json(['error' => "A imagem excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            $this->json(['error' => 'Falha ao receber o arquivo de imagem.'], 400);
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            $this->json(['error' => 'O arquivo enviado está vazio.'], 422);
            return;
        }
        if ($size > $maxBytes) {
            $this->json(['error' => "A imagem excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $this->json(['error' => 'Arquivo de upload inválido.'], 400);
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $mimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
        ];
        if (!isset($mimeToExt[$mime])) {
            $this->json(['error' => 'Formato não suportado. Envie uma imagem JPG, PNG, WEBP, GIF ou SVG.'], 422);
            return;
        }

        $uploadDir = __DIR__ . '/../../public/assets/uploads/categories';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
            $this->json(['error' => 'Não foi possível criar o diretório de uploads de categorias.'], 500);
            return;
        }

        $filename = 'cat_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $mimeToExt[$mime];
        $destPath = $uploadDir . '/' . $filename;

        if (!move_uploaded_file($tmpPath, $destPath)) {
            $this->json(['error' => 'Não foi possível salvar a imagem da categoria no servidor.'], 500);
            return;
        }

        $imageUrl = '/assets/uploads/categories/' . $filename;
        $this->logAudit('audit', 'INFO', 'CATEGORY_IMAGE_UPLOADED', $actor, 'Categories', null, [
            'imageUrl' => $imageUrl,
            'sizeBytes' => $size,
            'mime' => $mime,
        ]);

        $this->json([
            'ok' => true,
            'imageUrl' => $imageUrl,
            'sizeBytes' => $size,
            'maxImageSizeKb' => $maxKb,
            'maxImageSizeLabel' => $maxLabel,
        ], 201);
    }

    private function sanitizeAssetUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, '/assets/') && !str_contains($trimmed, '..')) {
            return $trimmed;
        }
        return '';
    }

    public function adminCreateCategory(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            $this->json(['error' => 'Informe o nome da categoria.'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Categories', ['name' => new Regex('^' . preg_quote($name, '/') . '$', 'i')]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe uma categoria cadastrada com este nome.'], 409);
            return;
        }

        $positionRaw = $body['position'] ?? null;
        if ($positionRaw === null || $positionRaw === '') {
            $all = MongoConnection::find('Categories', [], ['sort' => ['position' => -1], 'limit' => 1]);
            $position = isset($all[0]['position']) ? ((int) $all[0]['position'] + 1) : 1;
        } else {
            $position = max(1, (int) $positionRaw);
        }

        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;
        $imageUrl = $this->sanitizeAssetUrl((string) ($body['imageUrl'] ?? ''));
        $catId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('Categories', [[
            '_id' => $catId,
            'name' => $name,
            'imageUrl' => $imageUrl,
            'position' => $position,
            'active' => $active,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'CATEGORY_CREATED', $actor, 'Categories', (string) $catId, [
            'name' => $name,
            'position' => $position,
            'hasImage' => $imageUrl !== '',
        ]);

        $created = MongoConnection::findOne('Categories', ['_id' => $catId]);
        $this->json(['ok' => true, 'category' => $created], 201);
    }

    public function adminUpdateCategory(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Categories', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Categoria não encontrada.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            $this->json(['error' => 'Informe o nome da categoria.'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Categories', [
            '_id' => ['$ne' => $oid],
            'name' => new Regex('^' . preg_quote($name, '/') . '$', 'i'),
        ]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe outra categoria com este nome.'], 409);
            return;
        }

        $position = max(1, (int) ($body['position'] ?? ($existing['position'] ?? 1)));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);
        $imageUrl = array_key_exists('imageUrl', $body)
            ? $this->sanitizeAssetUrl((string) ($body['imageUrl'] ?? ''))
            : (string) ($existing['imageUrl'] ?? '');
        $now = new UTCDateTime();

        MongoConnection::updateOne(
            'Categories',
            ['_id' => $oid],
            [
                '$set' => [
                    'name' => $name,
                    'imageUrl' => $imageUrl,
                    'position' => $position,
                    'active' => $active,
                    'updatedAt' => $now,
                ],
            ]
        );

        RedisConnection::deleteByPrefix('catalog:');

        // Atualiza categoryName no Elasticsearch para produtos desta categoria
        if ($name !== ($existing['name'] ?? '')) {
            $catProducts = MongoConnection::find('Products', ['categoryId' => $oid], ['projection' => ['_id' => 1]]);
            foreach ($catProducts as $cp) {
                ElasticsearchClient::updateCatalogDocument((string) $cp['_id'], [
                    'categoryName' => $name,
                    'syncedAt' => date(DATE_ATOM),
                ]);
            }
        }

        $this->logAudit('audit', 'INFO', 'CATEGORY_UPDATED', $actor, 'Categories', $id, ['name' => $name, 'position' => $position]);
        $updated = MongoConnection::findOne('Categories', ['_id' => $oid]);
        $this->json(['ok' => true, 'category' => $updated]);
    }

    public function adminToggleCategoryActive(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $body = $this->jsonBody();
        $active = (bool) ($body['active'] ?? false);
        MongoConnection::updateOne(
            'Categories',
            ['_id' => new ObjectId($id)],
            ['$set' => ['active' => $active, 'updatedAt' => new UTCDateTime()]]
        );

        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', $active ? 'CATEGORY_REACTIVATED' : 'CATEGORY_INACTIVATED', $actor, 'Categories', $id);
        $this->json(['ok' => true, 'categoryId' => $id, 'active' => $active]);
    }

    public function adminDeleteCategory(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $linkedProducts = MongoConnection::count('Products', ['categoryId' => $oid]);
        if ($linkedProducts > 0) {
            $this->json([
                'error' => "Esta categoria possui {$linkedProducts} produto(s) vinculado(s) e não pode ser excluída. Inative a categoria ou mova os produtos primeiro.",
            ], 409);
            return;
        }

        MongoConnection::deleteOne('Categories', ['_id' => $oid]);
        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'CATEGORY_DELETED', $actor, 'Categories', $id);
        $this->json(['ok' => true, 'deletedId' => $id]);
    }

    // ==================== ADMIN — SABORES E COMPLEMENTOS (RF18 / RF15) ====================

    /**
     * Propaga alterações de sabores/extras nos produtos vinculados (MongoDB + Elasticsearch).
     *
     * @param array<int, array<string, mixed>> $products
     */
    private function syncProductsAfterOptionChange(array $products): void
    {
        if ($products === []) {
            return;
        }

        $categories = MongoConnection::find('Categories');
        $catNameById = [];
        foreach ($categories as $c) {
            $catNameById[(string) $c['_id']] = (string) ($c['name'] ?? '');
        }

        $allFlavors = MongoConnection::find('Flavors');
        $flavorsById = [];
        foreach ($allFlavors as $f) {
            $flavorsById[(string) $f['_id']] = $f;
        }

        $allExtras = MongoConnection::find('Extras');
        $extrasById = [];
        foreach ($allExtras as $e) {
            $extrasById[(string) $e['_id']] = $e;
        }

        $now = new UTCDateTime();

        foreach ($products as $prod) {
            $prodId = (string) ($prod['_id'] ?? '');
            if (preg_match('/^[a-f0-9]{24}$/i', $prodId) !== 1) {
                continue;
            }

            $mongoFlavors = [];
            $esFlavors = [];
            foreach (($prod['flavors'] ?? []) as $pf) {
                $fId = (string) ($pf['flavorId'] ?? '');
                if ($fId !== '' && isset($flavorsById[$fId])) {
                    $curr = $flavorsById[$fId];
                    $mongoFlavors[] = ['flavorId' => new ObjectId($fId), 'name' => (string) $curr['name']];
                    if (!empty($curr['active'])) {
                        $esFlavors[] = [
                            'flavorId' => $fId,
                            'name' => (string) $curr['name'],
                            'available' => (bool) ($curr['available'] ?? true),
                        ];
                    }
                }
            }

            $mongoExtras = [];
            $esExtras = [];
            foreach (($prod['extras'] ?? []) as $pe) {
                $eId = (string) ($pe['extraId'] ?? '');
                if ($eId !== '' && isset($extrasById[$eId])) {
                    $curr = $extrasById[$eId];
                    $price = round((float) ($curr['additionalPrice'] ?? 0), 2);
                    $mongoExtras[] = [
                        'extraId' => new ObjectId($eId),
                        'name' => (string) $curr['name'],
                        'additionalPrice' => $price,
                    ];
                    if (!empty($curr['active'])) {
                        $esExtras[] = [
                            'extraId' => $eId,
                            'name' => (string) $curr['name'],
                            'additionalPrice' => $price,
                            'available' => (bool) ($curr['available'] ?? true),
                        ];
                    }
                }
            }

            MongoConnection::updateOne(
                'Products',
                ['_id' => new ObjectId($prodId)],
                [
                    '$set' => [
                        'flavors' => $mongoFlavors,
                        'extras' => $mongoExtras,
                        'updatedAt' => $now,
                    ],
                ]
            );

            $catId = (string) ($prod['categoryId'] ?? '');
            ElasticsearchClient::indexCatalogDocument([
                'productId' => $prodId,
                'categoryId' => $catId,
                'categoryName' => $catNameById[$catId] ?? '',
                'name' => (string) ($prod['name'] ?? ''),
                'description' => (string) ($prod['description'] ?? ''),
                'price' => round((float) ($prod['price'] ?? 0), 2),
                'images' => is_array($prod['images'] ?? null) ? $prod['images'] : [],
                'sizes' => is_array($prod['sizes'] ?? null) ? $prod['sizes'] : [],
                'flavors' => $esFlavors,
                'extras' => $esExtras,
                'active' => (bool) ($prod['active'] ?? true),
                'available' => (bool) ($prod['available'] ?? true),
                'syncedAt' => date(DATE_ATOM),
            ]);
        }
    }

    public function adminFlavors(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $flavors = MongoConnection::find('Flavors', [], ['sort' => ['active' => -1, 'name' => 1]]);
        $countsAgg = MongoConnection::aggregate('Products', [
            ['$unwind' => '$flavors'],
            ['$group' => ['_id' => '$flavors.flavorId', 'count' => ['$sum' => 1]]],
        ]);
        $countsById = [];
        foreach ($countsAgg as $row) {
            $countsById[(string) ($row['_id'] ?? '')] = (int) ($row['count'] ?? 0);
        }

        foreach ($flavors as &$fl) {
            $fl['description'] = (string) ($fl['description'] ?? '');
            $fl['available'] = (bool) ($fl['available'] ?? true);
            $fl['active'] = (bool) ($fl['active'] ?? true);
            $fl['productCount'] = $countsById[(string) $fl['_id']] ?? 0;
        }
        unset($fl);

        $this->json(['flavors' => $flavors]);
    }

    public function adminCreateFlavor(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $available = array_key_exists('available', $body) ? (bool) $body['available'] : true;
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        if ($name === '') {
            $this->json(['error' => 'Informe o nome do sabor.'], 422);
            return;
        }
        if (mb_strlen($name) > 80) {
            $this->json(['error' => 'O nome do sabor deve ter no máximo 80 caracteres.'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Flavors', ['name' => new Regex('^' . preg_quote($name, '/') . '$', 'i')]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe um sabor cadastrado com este nome.'], 409);
            return;
        }

        $flavorId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('Flavors', [[
            '_id' => $flavorId,
            'name' => $name,
            'description' => $description,
            'available' => $available,
            'active' => $active,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'FLAVOR_CREATED', $actor, 'Flavors', (string) $flavorId, [
            'name' => $name,
            'available' => $available,
        ]);

        $created = MongoConnection::findOne('Flavors', ['_id' => $flavorId]);
        $this->json(['ok' => true, 'flavor' => $created], 201);
    }

    public function adminUpdateFlavor(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Flavors', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Sabor não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $description = trim((string) ($body['description'] ?? ($existing['description'] ?? '')));
        if ($name === '') {
            $this->json(['error' => 'Informe o nome do sabor.'], 422);
            return;
        }
        if (mb_strlen($name) > 80) {
            $this->json(['error' => 'O nome do sabor deve ter no máximo 80 caracteres.'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Flavors', [
            '_id' => ['$ne' => $oid],
            'name' => new Regex('^' . preg_quote($name, '/') . '$', 'i'),
        ]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe outro sabor cadastrado com este nome.'], 409);
            return;
        }

        $available = array_key_exists('available', $body) ? (bool) $body['available'] : (bool) ($existing['available'] ?? true);
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);

        MongoConnection::updateOne(
            'Flavors',
            ['_id' => $oid],
            [
                '$set' => [
                    'name' => $name,
                    'description' => $description,
                    'available' => $available,
                    'active' => $active,
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $linkedProducts = MongoConnection::find('Products', ['flavors.flavorId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', 'FLAVOR_UPDATED', $actor, 'Flavors', $id, [
            'name' => $name,
            'available' => $available,
            'active' => $active,
        ]);

        $updated = MongoConnection::findOne('Flavors', ['_id' => $oid]);
        $this->json(['ok' => true, 'flavor' => $updated]);
    }

    public function adminToggleFlavorAvailability(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Flavors', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Sabor não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $available = (bool) ($body['available'] ?? false);

        MongoConnection::updateOne(
            'Flavors',
            ['_id' => $oid],
            ['$set' => ['available' => $available, 'updatedAt' => new UTCDateTime()]]
        );

        $linkedProducts = MongoConnection::find('Products', ['flavors.flavorId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', 'FLAVOR_AVAILABILITY_UPDATED', $actor, 'Flavors', $id, [
            'name' => (string) ($existing['name'] ?? ''),
            'available' => $available,
        ]);

        $this->json(['ok' => true, 'flavorId' => $id, 'available' => $available]);
    }

    public function adminToggleFlavorActive(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Flavors', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Sabor não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $active = (bool) ($body['active'] ?? false);

        MongoConnection::updateOne(
            'Flavors',
            ['_id' => $oid],
            ['$set' => ['active' => $active, 'updatedAt' => new UTCDateTime()]]
        );

        $linkedProducts = MongoConnection::find('Products', ['flavors.flavorId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', $active ? 'FLAVOR_REACTIVATED' : 'FLAVOR_INACTIVATED', $actor, 'Flavors', $id, [
            'name' => (string) ($existing['name'] ?? ''),
        ]);

        $this->json(['ok' => true, 'flavorId' => $id, 'active' => $active]);
    }

    public function adminDeleteFlavor(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $linkedProducts = MongoConnection::count('Products', ['flavors.flavorId' => $oid]);
        if ($linkedProducts > 0) {
            $this->json([
                'error' => "Este sabor está vinculado a {$linkedProducts} produto(s) e não pode ser excluído. Inative o sabor ou desvincule-o dos produtos primeiro.",
            ], 409);
            return;
        }

        MongoConnection::deleteOne('Flavors', ['_id' => $oid]);
        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'FLAVOR_DELETED', $actor, 'Flavors', $id);
        $this->json(['ok' => true, 'deletedId' => $id]);
    }

    public function adminExtras(Request $request): void
    {
        if ($this->requireRoles(['admin', 'root']) === null) {
            return;
        }

        $extras = MongoConnection::find('Extras', [], ['sort' => ['active' => -1, 'name' => 1]]);
        $countsAgg = MongoConnection::aggregate('Products', [
            ['$unwind' => '$extras'],
            ['$group' => ['_id' => '$extras.extraId', 'count' => ['$sum' => 1]]],
        ]);
        $countsById = [];
        foreach ($countsAgg as $row) {
            $countsById[(string) ($row['_id'] ?? '')] = (int) ($row['count'] ?? 0);
        }

        foreach ($extras as &$ex) {
            $ex['description'] = (string) ($ex['description'] ?? '');
            $ex['additionalPrice'] = round((float) ($ex['additionalPrice'] ?? 0), 2);
            $ex['available'] = (bool) ($ex['available'] ?? true);
            $ex['active'] = (bool) ($ex['active'] ?? true);
            $ex['productCount'] = $countsById[(string) $ex['_id']] ?? 0;
        }
        unset($ex);

        $this->json(['extras' => $extras]);
    }

    public function adminCreateExtra(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $rawPrice = $body['additionalPrice'] ?? 0;
        $additionalPrice = is_numeric($rawPrice) ? round((float) $rawPrice, 2) : -1.0;
        $available = array_key_exists('available', $body) ? (bool) $body['available'] : true;
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        if ($name === '') {
            $this->json(['error' => 'Informe o nome do complemento/adicional.'], 422);
            return;
        }
        if (mb_strlen($name) > 80) {
            $this->json(['error' => 'O nome do complemento deve ter no máximo 80 caracteres.'], 422);
            return;
        }
        if ($additionalPrice < 0) {
            $this->json(['error' => 'Informe um preço adicional válido (maior ou igual a R$ 0,00).'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Extras', ['name' => new Regex('^' . preg_quote($name, '/') . '$', 'i')]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe um complemento/adicional cadastrado com este nome.'], 409);
            return;
        }

        $extraId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('Extras', [[
            '_id' => $extraId,
            'name' => $name,
            'description' => $description,
            'additionalPrice' => $additionalPrice,
            'available' => $available,
            'active' => $active,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'EXTRA_CREATED', $actor, 'Extras', (string) $extraId, [
            'name' => $name,
            'additionalPrice' => $additionalPrice,
            'available' => $available,
        ]);

        $created = MongoConnection::findOne('Extras', ['_id' => $extraId]);
        $this->json(['ok' => true, 'extra' => $created], 201);
    }

    public function adminUpdateExtra(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Extras', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Complemento/adicional não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $description = trim((string) ($body['description'] ?? ($existing['description'] ?? '')));
        $rawPrice = $body['additionalPrice'] ?? ($existing['additionalPrice'] ?? 0);
        $additionalPrice = is_numeric($rawPrice) ? round((float) $rawPrice, 2) : -1.0;

        if ($name === '') {
            $this->json(['error' => 'Informe o nome do complemento/adicional.'], 422);
            return;
        }
        if (mb_strlen($name) > 80) {
            $this->json(['error' => 'O nome do complemento deve ter no máximo 80 caracteres.'], 422);
            return;
        }
        if ($additionalPrice < 0) {
            $this->json(['error' => 'Informe um preço adicional válido (maior ou igual a R$ 0,00).'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Extras', [
            '_id' => ['$ne' => $oid],
            'name' => new Regex('^' . preg_quote($name, '/') . '$', 'i'),
        ]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe outro complemento/adicional com este nome.'], 409);
            return;
        }

        $available = array_key_exists('available', $body) ? (bool) $body['available'] : (bool) ($existing['available'] ?? true);
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);

        MongoConnection::updateOne(
            'Extras',
            ['_id' => $oid],
            [
                '$set' => [
                    'name' => $name,
                    'description' => $description,
                    'additionalPrice' => $additionalPrice,
                    'available' => $available,
                    'active' => $active,
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $linkedProducts = MongoConnection::find('Products', ['extras.extraId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', 'EXTRA_UPDATED', $actor, 'Extras', $id, [
            'name' => $name,
            'additionalPrice' => $additionalPrice,
            'available' => $available,
            'active' => $active,
        ]);

        $updated = MongoConnection::findOne('Extras', ['_id' => $oid]);
        $this->json(['ok' => true, 'extra' => $updated]);
    }

    public function adminToggleExtraAvailability(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Extras', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Complemento/adicional não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $available = (bool) ($body['available'] ?? false);

        MongoConnection::updateOne(
            'Extras',
            ['_id' => $oid],
            ['$set' => ['available' => $available, 'updatedAt' => new UTCDateTime()]]
        );

        $linkedProducts = MongoConnection::find('Products', ['extras.extraId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', 'EXTRA_AVAILABILITY_UPDATED', $actor, 'Extras', $id, [
            'name' => (string) ($existing['name'] ?? ''),
            'available' => $available,
        ]);

        $this->json(['ok' => true, 'extraId' => $id, 'available' => $available]);
    }

    public function adminToggleExtraActive(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Extras', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Complemento/adicional não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $active = (bool) ($body['active'] ?? false);

        MongoConnection::updateOne(
            'Extras',
            ['_id' => $oid],
            ['$set' => ['active' => $active, 'updatedAt' => new UTCDateTime()]]
        );

        $linkedProducts = MongoConnection::find('Products', ['extras.extraId' => $oid]);
        $this->syncProductsAfterOptionChange($linkedProducts);
        RedisConnection::deleteByPrefix('catalog:');

        $this->logAudit('audit', 'INFO', $active ? 'EXTRA_REACTIVATED' : 'EXTRA_INACTIVATED', $actor, 'Extras', $id, [
            'name' => (string) ($existing['name'] ?? ''),
        ]);

        $this->json(['ok' => true, 'extraId' => $id, 'active' => $active]);
    }

    public function adminDeleteExtra(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $linkedProducts = MongoConnection::count('Products', ['extras.extraId' => $oid]);
        if ($linkedProducts > 0) {
            $this->json([
                'error' => "Este complemento está vinculado a {$linkedProducts} produto(s) e não pode ser excluído. Inative o complemento ou desvincule-o dos produtos primeiro.",
            ], 409);
            return;
        }

        MongoConnection::deleteOne('Extras', ['_id' => $oid]);
        RedisConnection::deleteByPrefix('catalog:');
        $this->logAudit('audit', 'INFO', 'EXTRA_DELETED', $actor, 'Extras', $id);
        $this->json(['ok' => true, 'deletedId' => $id]);
    }

    // ==================== ADMIN — USUÁRIOS (RF22 / RN09) ====================

    public function adminUsers(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        // RF22 / RN09: perfil 'admin' nunca visualiza contas 'root'
        $filter = $actor['role'] === 'root'
            ? []
            : ['role' => ['$in' => ['admin', 'caixa']]];

        $users = MongoConnection::find(
            'Users',
            $filter,
            [
                'sort' => ['active' => -1, 'role' => 1, 'name' => 1],
                'projection' => ['hashPassword' => 0],
            ]
        );

        $this->json(['users' => $users]);
    }

    public function adminCreateUser(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $username = strtolower(trim((string) ($body['user'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $role = trim((string) ($body['role'] ?? ''));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        $allowedRoles = $actor['role'] === 'root' ? ['root', 'admin', 'caixa'] : ['admin', 'caixa'];
        if (!in_array($role, $allowedRoles, true)) {
            $this->json(['error' => 'Perfil de acesso inválido ou não permitido para sua conta.'], 403);
            return;
        }

        if ($name === '' || $username === '' || preg_match('/^[a-z0-9._-]{3,40}$/', $username) !== 1) {
            $this->json(['error' => 'Informe um nome válido e um login com 3 a 40 caracteres (letras, números, ponto, hífen ou underline).'], 422);
            return;
        }

        if (strlen($password) < 6) {
            $this->json(['error' => 'A senha deve possuir pelo menos 6 caracteres.'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('Users', ['user' => new Regex('^' . preg_quote($username, '/') . '$', 'i')]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe um usuário cadastrado com este login.'], 409);
            return;
        }

        $userId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('Users', [[
            '_id' => $userId,
            'name' => $name,
            'user' => $username,
            'hashPassword' => password_hash($password, PASSWORD_BCRYPT),
            'role' => $role,
            'active' => $active,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        $this->logAudit('audit', 'INFO', 'USER_CREATED', $actor, 'Users', (string) $userId, [
            'username' => $username,
            'role' => $role,
        ]);

        $created = MongoConnection::findOne('Users', ['_id' => $userId], ['projection' => ['hashPassword' => 0]]);
        $this->json(['ok' => true, 'user' => $created], 201);
    }

    public function adminUpdateUser(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Users', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Usuário não encontrado.'], 404);
            return;
        }

        // RF22 / RN09: admin nunca pode editar conta root
        if ($actor['role'] !== 'root' && ($existing['role'] ?? '') === 'root') {
            $this->json(['error' => 'Acesso negado para editar esta conta.'], 403);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $username = strtolower(trim((string) ($body['user'] ?? '')));
        $role = trim((string) ($body['role'] ?? ($existing['role'] ?? '')));
        $password = (string) ($body['password'] ?? '');
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);

        $allowedRoles = $actor['role'] === 'root' ? ['root', 'admin', 'caixa'] : ['admin', 'caixa'];
        if (!in_array($role, $allowedRoles, true)) {
            $this->json(['error' => 'Perfil de acesso inválido ou não permitido para sua conta.'], 403);
            return;
        }

        if ($name === '' || $username === '' || preg_match('/^[a-z0-9._-]{3,40}$/', $username) !== 1) {
            $this->json(['error' => 'Informe um nome válido e um login com 3 a 40 caracteres (letras, números, ponto, hífen ou underline).'], 422);
            return;
        }

        if ($password !== '' && strlen($password) < 6) {
            $this->json(['error' => 'A nova senha deve possuir pelo menos 6 caracteres.'], 422);
            return;
        }

        if ($id === $actor['id'] && !$active) {
            $this->json(['error' => 'Você não pode inativar a própria conta atualmente conectada.'], 409);
            return;
        }

        // RN09: manter sempre ao menos um root ativo
        if (($existing['role'] ?? '') === 'root' && ($role !== 'root' || !$active)) {
            $otherActiveRoots = MongoConnection::count('Users', [
                '_id' => ['$ne' => $oid],
                'role' => 'root',
                'active' => true,
            ]);
            if ($otherActiveRoots === 0) {
                $this->json(['error' => 'Deve existir ao menos uma conta root ativa no sistema.'], 409);
                return;
            }
        }

        $duplicate = MongoConnection::findOne('Users', [
            '_id' => ['$ne' => $oid],
            'user' => new Regex('^' . preg_quote($username, '/') . '$', 'i'),
        ]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe outro usuário cadastrado com este login.'], 409);
            return;
        }

        $update = [
            'name' => $name,
            'user' => $username,
            'role' => $role,
            'active' => $active,
            'updatedAt' => new UTCDateTime(),
        ];
        if ($password !== '') {
            $update['hashPassword'] = password_hash($password, PASSWORD_BCRYPT);
        }

        MongoConnection::updateOne('Users', ['_id' => $oid], ['$set' => $update]);

        $this->logAudit('audit', 'INFO', 'USER_UPDATED', $actor, 'Users', $id, [
            'username' => $username,
            'role' => $role,
            'passwordChanged' => $password !== '',
        ]);

        $updated = MongoConnection::findOne('Users', ['_id' => $oid], ['projection' => ['hashPassword' => 0]]);
        $this->json(['ok' => true, 'user' => $updated]);
    }

    public function adminToggleUserActive(Request $request): void
    {
        $actor = $this->requireRoles(['admin', 'root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Users', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Usuário não encontrado.'], 404);
            return;
        }

        if ($actor['role'] !== 'root' && ($existing['role'] ?? '') === 'root') {
            $this->json(['error' => 'Acesso negado para alterar esta conta.'], 403);
            return;
        }

        $body = $this->jsonBody();
        $active = (bool) ($body['active'] ?? false);

        if ($id === $actor['id'] && !$active) {
            $this->json(['error' => 'Você não pode inativar a própria conta atualmente conectada.'], 409);
            return;
        }

        if (($existing['role'] ?? '') === 'root' && !$active) {
            $otherActiveRoots = MongoConnection::count('Users', [
                '_id' => ['$ne' => $oid],
                'role' => 'root',
                'active' => true,
            ]);
            if ($otherActiveRoots === 0) {
                $this->json(['error' => 'Deve existir ao menos uma conta root ativa no sistema.'], 409);
                return;
            }
        }

        MongoConnection::updateOne(
            'Users',
            ['_id' => $oid],
            ['$set' => ['active' => $active, 'updatedAt' => new UTCDateTime()]]
        );

        $this->logAudit('audit', 'INFO', $active ? 'USER_REACTIVATED' : 'USER_INACTIVATED', $actor, 'Users', $id, [
            'username' => $existing['user'] ?? '',
        ]);

        $this->json(['ok' => true, 'userId' => $id, 'active' => $active]);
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
        if (
            $settings !== null
            && isset($settings['paymentGateway']['encryptedCredentials'])
            && $settings['paymentGateway']['encryptedCredentials'] !== ''
        ) {
            // RN09: nunca retornar credenciais em texto aberto
            $settings['paymentGateway']['encryptedCredentials'] = '********';
        }
        $agents = MongoConnection::find('PrintAgents', [], ['projection' => ['apiKeyHash' => 0]]);
        $terminals = MongoConnection::find(
            'Terminals',
            [],
            ['sort' => ['active' => -1, 'scope' => 1, 'name' => 1], 'projection' => ['apiKeyHash' => 0]]
        );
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
            'terminals' => $terminals,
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
            $this->json(['error' => 'Modo de operação da cozinha inválido.'], 422);
            return;
        }

        $maxImageKb = max(10, min(40960, (int) ($body['maxProductImageSizeKb'] ?? 2048)));
        $maxAudioKb = max(100, min(40960, (int) ($body['maxAlertAudioSizeKb'] ?? 2048)));
        $totemLogoSizePx = max(64, min(280, (int) ($body['totemLogoSizePx'] ?? 120)));
        $defaultPhrase = 'Monte seu pedido do seu jeito em poucos toques!';
        $totemWelcomePhraseRaw = trim((string) ($body['totemWelcomePhrase'] ?? $defaultPhrase));
        if (mb_strlen($totemWelcomePhraseRaw) > 160) {
            $this->json(['error' => 'A frase inicial do totem deve ter no máximo 160 caracteres.'], 422);
            return;
        }
        $totemWelcomePhrase = $totemWelcomePhraseRaw !== '' ? $totemWelcomePhraseRaw : $defaultPhrase;
        $kdsAlertSoundEnabled = array_key_exists('kdsAlertSoundEnabled', $body)
            ? (bool) $body['kdsAlertSoundEnabled']
            : true;
        $logoUrl = trim((string) ($body['logoUrl'] ?? ''));

        $update = [
            'establishmentName' => trim((string) ($body['establishmentName'] ?? 'MGZ')) ?: 'MGZ',
            'totemWelcomePhrase' => $totemWelcomePhrase,
            'totemLogoSizePx' => $totemLogoSizePx,
            'kitchenOutputMode' => $kitchenMode,
            'cpfEnabled' => (bool) ($body['cpfEnabled'] ?? true),
            'inactivityTimeoutSeconds' => max(15, (int) ($body['inactivityTimeoutSeconds'] ?? 60)),
            'panelReadyDisplayMinutes' => max(1, min(120, (int) ($body['panelReadyDisplayMinutes'] ?? 5))),
            'maxProductImageSizeKb' => $maxImageKb,
            'maxAlertAudioSizeKb' => $maxAudioKb,
            'kdsAlertSoundEnabled' => $kdsAlertSoundEnabled,
            'updatedByUserId' => new ObjectId($actor['id']),
            'updatedAt' => new UTCDateTime(),
        ];
        if ($logoUrl !== '') {
            $update['logoUrl'] = $this->sanitizeAssetUrl($logoUrl) ?: '/assets/images/logo-mgz.svg';
        }
        if (array_key_exists('alertSoundUrl', $body)) {
            $update['alertSoundUrl'] = $this->sanitizeAssetUrl((string) $body['alertSoundUrl']);
        }

        $settings = MongoConnection::findOne('SystemSettings');
        $settingsId = $settings['_id'] ?? null;
        if ($settings !== null) {
            MongoConnection::updateOne('SystemSettings', ['_id' => new ObjectId($settings['_id'])], ['$set' => $update]);
        } else {
            $newSettingsId = new ObjectId();
            $settingsId = (string) $newSettingsId;
            MongoConnection::insertMany('SystemSettings', [array_merge([
                '_id' => $newSettingsId,
                'logoUrl' => '/assets/images/logo-mgz.svg',
                'alertSoundUrl' => '',
                'inactivityCountdownSeconds' => 15,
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
            ], $update)]);
        }

        $finalLogoUrl = $logoUrl !== '' ? $update['logoUrl'] : (string) ($settings['logoUrl'] ?? '/assets/images/logo-mgz.svg');
        $update['logoUrl'] = $finalLogoUrl;
        $update['alertSoundUrl'] = array_key_exists('alertSoundUrl', $update)
            ? $update['alertSoundUrl']
            : (string) ($settings['alertSoundUrl'] ?? '');

        RedisConnection::deleteByPrefix('catalog:store:');
        $this->logAudit('audit', 'INFO', 'ROOT_SETTINGS_UPDATED', $actor, 'SystemSettings', $settingsId, [
            'establishmentName' => $update['establishmentName'],
            'totemLogoSizePx' => $totemLogoSizePx,
            'kitchenOutputMode' => $kitchenMode,
            'cpfEnabled' => $update['cpfEnabled'],
            'inactivityTimeoutSeconds' => $update['inactivityTimeoutSeconds'],
            'panelReadyDisplayMinutes' => $update['panelReadyDisplayMinutes'],
            'maxProductImageSizeKb' => $maxImageKb,
            'maxAlertAudioSizeKb' => $maxAudioKb,
            'kdsAlertSoundEnabled' => $kdsAlertSoundEnabled,
        ]);

        $this->json(['ok' => true, 'settings' => $update]);
    }

    /**
     * RF30: Upload e atualização imediata do logotipo do estabelecimento (somente perfil root).
     */
    public function rootUploadLogo(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $maxKb = max(5120, $this->getMaxProductImageSizeKb());
        $maxBytes = $maxKb * 1024;
        $maxLabel = $this->formatSizeKb($maxKb);

        if (!isset($_FILES['logo']) || !is_array($_FILES['logo'])) {
            $this->json(['error' => 'Nenhum arquivo de logotipo enviado.'], 400);
            return;
        }

        $file = $_FILES['logo'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            $this->json(['error' => "O logotipo excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            $this->json(['error' => 'Falha ao receber o arquivo de logotipo.'], 400);
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $this->json(['error' => "O logotipo deve ter entre 1 byte e {$maxLabel}."], 422);
            return;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $this->json(['error' => 'Arquivo de upload inválido.'], 400);
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $mimeToExt = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
        ];
        if (!isset($mimeToExt[$mime])) {
            $this->json(['error' => 'Formato não suportado. Envie JPG, PNG, WEBP, GIF ou SVG.'], 422);
            return;
        }

        $uploadDir = __DIR__ . '/../../public/assets/uploads/branding';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
            $this->json(['error' => 'Não foi possível criar o diretório de uploads de identidade visual.'], 500);
            return;
        }

        $filename = 'logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $mimeToExt[$mime];
        $destPath = $uploadDir . '/' . $filename;
        if (!move_uploaded_file($tmpPath, $destPath)) {
            $this->json(['error' => 'Não foi possível salvar o logotipo no servidor.'], 500);
            return;
        }

        $logoUrl = '/assets/uploads/branding/' . $filename;
        $settings = MongoConnection::findOne('SystemSettings');
        $settingsId = $settings['_id'] ?? null;
        if ($settings !== null) {
            MongoConnection::updateOne(
                'SystemSettings',
                ['_id' => new ObjectId($settings['_id'])],
                [
                    '$set' => [
                        'logoUrl' => $logoUrl,
                        'updatedByUserId' => new ObjectId($actor['id']),
                        'updatedAt' => new UTCDateTime(),
                    ],
                ]
            );
        } else {
            $newSettingsId = new ObjectId();
            $settingsId = (string) $newSettingsId;
            MongoConnection::insertMany('SystemSettings', [[
                '_id' => $newSettingsId,
                'establishmentName' => 'MGZ',
                'logoUrl' => $logoUrl,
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
                'updatedByUserId' => new ObjectId($actor['id']),
                'updatedAt' => new UTCDateTime(),
            ]]);
        }

        RedisConnection::deleteByPrefix('catalog:store:');
        $this->logAudit('audit', 'INFO', 'ESTABLISHMENT_LOGO_UPDATED', $actor, 'SystemSettings', $settingsId, [
            'logoUrl' => $logoUrl,
            'sizeBytes' => $size,
        ]);

        $this->json([
            'ok' => true,
            'logoUrl' => $logoUrl,
            'establishmentName' => (string) ($settings['establishmentName'] ?? 'MGZ'),
        ], 201);
    }

    private function getMaxAlertAudioSizeKb(): int
    {
        $settings = MongoConnection::findOne('SystemSettings');
        $kb = (int) ($settings['maxAlertAudioSizeKb'] ?? 2048);
        return max(100, min(40960, $kb));
    }

    /**
     * RF37 / RN16: Upload de áudio personalizado de alerta sonoro respeitando limite configurado pelo Root.
     */
    public function rootUploadAlertAudio(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $maxKb = $this->getMaxAlertAudioSizeKb();
        $maxBytes = $maxKb * 1024;
        $maxLabel = $this->formatSizeKb($maxKb);

        if (!isset($_FILES['audio']) || !is_array($_FILES['audio'])) {
            $this->json(['error' => 'Nenhum arquivo de áudio enviado.'], 400);
            return;
        }

        $file = $_FILES['audio'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            $this->json(['error' => "O arquivo de áudio excede o tamanho máximo permitido de {$maxLabel}."], 422);
            return;
        }
        if ($errCode !== UPLOAD_ERR_OK) {
            $this->json(['error' => 'Falha ao receber o arquivo de áudio.'], 400);
            return;
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $this->json(['error' => "O arquivo de áudio deve ter entre 1 byte e {$maxLabel}."], 422);
            return;
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            $this->json(['error' => 'Arquivo de upload inválido.'], 400);
            return;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo !== false ? (string) finfo_file($finfo, $tmpPath) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $mimeToExt = [
            'audio/mpeg' => 'mp3',
            'audio/mp3' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
            'audio/vnd.wave' => 'wav',
            'audio/ogg' => 'ogg',
            'application/ogg' => 'ogg',
            'audio/opus' => 'ogg',
        ];

        $ext = $mimeToExt[$mime] ?? null;
        if ($ext === null && $mime === 'application/octet-stream') {
            $head = @file_get_contents($tmpPath, false, null, 0, 4);
            $origExt = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
            if (
                is_string($head)
                && strlen($head) >= 3
                && $origExt === 'mp3'
                && (str_starts_with($head, 'ID3') || (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0))
            ) {
                $ext = 'mp3';
            }
        }

        if ($ext === null) {
            $this->json(['error' => 'Formato de áudio não suportado. Envie um arquivo MP3, WAV ou OGG.'], 422);
            return;
        }

        $uploadDir = __DIR__ . '/../../public/assets/uploads/audio';
        if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0775, true)) {
            $this->json(['error' => 'Não foi possível criar o diretório de uploads de áudio.'], 500);
            return;
        }

        $filename = 'alert_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
        $destPath = $uploadDir . '/' . $filename;
        if (!move_uploaded_file($tmpPath, $destPath)) {
            $this->json(['error' => 'Não foi possível salvar o arquivo de áudio no servidor.'], 500);
            return;
        }

        $alertSoundUrl = '/assets/uploads/audio/' . $filename;
        $settings = MongoConnection::findOne('SystemSettings');
        $settingsId = $settings['_id'] ?? null;
        if ($settings !== null) {
            MongoConnection::updateOne(
                'SystemSettings',
                ['_id' => new ObjectId($settings['_id'])],
                [
                    '$set' => [
                        'alertSoundUrl' => $alertSoundUrl,
                        'updatedByUserId' => new ObjectId($actor['id']),
                        'updatedAt' => new UTCDateTime(),
                    ],
                ]
            );
        } else {
            $newSettingsId = new ObjectId();
            $settingsId = (string) $newSettingsId;
            MongoConnection::insertMany('SystemSettings', [[
                '_id' => $newSettingsId,
                'establishmentName' => 'MGZ',
                'logoUrl' => '/assets/images/logo-mgz.svg',
                'totemWelcomePhrase' => 'Monte seu pedido do seu jeito em poucos toques!',
                'totemLogoSizePx' => 120,
                'alertSoundUrl' => $alertSoundUrl,
                'maxAlertAudioSizeKb' => $maxKb,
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
                'updatedByUserId' => new ObjectId($actor['id']),
                'updatedAt' => new UTCDateTime(),
            ]]);
        }

        RedisConnection::deleteByPrefix('catalog:store:');
        $this->logAudit('audit', 'INFO', 'ALERT_AUDIO_UPDATED', $actor, 'SystemSettings', $settingsId, [
            'alertSoundUrl' => $alertSoundUrl,
            'sizeBytes' => $size,
            'mime' => $mime,
        ]);

        $this->json([
            'ok' => true,
            'alertSoundUrl' => $alertSoundUrl,
            'sizeBytes' => $size,
            'maxAudioSizeKb' => $maxKb,
            'maxAudioSizeLabel' => $maxLabel,
        ], 201);
    }

    /**
     * RF37 / RN16: Restaura o alerta sonoro para o sinal padrão embutido.
     */
    public function rootResetAlertAudio(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $settings = MongoConnection::findOne('SystemSettings');
        if ($settings !== null) {
            MongoConnection::updateOne(
                'SystemSettings',
                ['_id' => new ObjectId($settings['_id'])],
                [
                    '$set' => [
                        'alertSoundUrl' => '',
                        'updatedByUserId' => new ObjectId($actor['id']),
                        'updatedAt' => new UTCDateTime(),
                    ],
                ]
            );
        }

        RedisConnection::deleteByPrefix('catalog:store:');
        $this->logAudit('audit', 'INFO', 'ALERT_AUDIO_RESTORED', $actor, 'SystemSettings', $settings['_id'] ?? null);
        $this->json(['ok' => true, 'alertSoundUrl' => '']);
    }

    /**
     * RF34 / RNF08: Consulta de logs técnicos de integração (TEF/PIX, impressoras térmicas, sync e auditoria).
     * Estritamente restrito ao perfil root, sem exposição de dados sensíveis.
     */
    public function rootLogs(Request $request): void
    {
        if ($this->requireRoles(['root']) === null) {
            return;
        }

        $category = trim((string) $request->getParam('category', ''));
        $level = strtoupper(trim((string) $request->getParam('level', '')));
        $startDate = trim((string) $request->getParam('startDate', ''));
        $endDate = trim((string) $request->getParam('endDate', ''));
        $q = trim((string) $request->getParam('q', ''));
        $limit = max(10, min(200, (int) $request->getParam('limit', 80)));

        $filter = [];
        if ($category !== '') {
            $filter['category'] = $category;
        }
        if (in_array($level, ['INFO', 'WARN', 'ERROR'], true)) {
            $filter['level'] = $level;
        }

        $tz = new \DateTimeZone('America/Sao_Paulo');
        if ($startDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) === 1) {
            $startDt = new \DateTimeImmutable($startDate . ' 00:00:00', $tz);
            $filter['createdAt']['$gte'] = new UTCDateTime($startDt->getTimestamp() * 1000);
        }
        if ($endDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) === 1) {
            $endDt = new \DateTimeImmutable($endDate . ' 23:59:59', $tz);
            $filter['createdAt']['$lte'] = new UTCDateTime($endDt->getTimestamp() * 1000);
        }

        if ($q !== '') {
            $regex = new Regex(preg_quote($q, '/'), 'i');
            $filter['$or'] = [
                ['action' => $regex],
                ['targetEntity' => $regex],
                ['targetId' => $regex],
                ['details.message' => $regex],
                ['details.queueName' => $regex],
                ['details.provider' => $regex],
                ['details.errorCode' => $regex],
            ];
        }

        $logs = MongoConnection::find(
            'AuditAndIntegrationLogs',
            $filter,
            [
                'sort' => ['createdAt' => -1],
                'limit' => $limit,
            ]
        );

        $counts = [
            'total' => MongoConnection::count('AuditAndIntegrationLogs'),
            'errors' => MongoConnection::count('AuditAndIntegrationLogs', ['level' => 'ERROR']),
            'warnings' => MongoConnection::count('AuditAndIntegrationLogs', ['level' => 'WARN']),
            'tefPix' => MongoConnection::count('AuditAndIntegrationLogs', ['category' => 'integration_tef_pix']),
            'print' => MongoConnection::count('AuditAndIntegrationLogs', ['category' => 'integration_print']),
        ];

        $this->json([
            'counts' => $counts,
            'returned' => count($logs),
            'logs' => $logs,
        ]);
    }

    /**
     * Valida se um par (agentId, queueName) pertence a um agente ativo cadastrado.
     *
     * @param array<string, array<string, mixed>> $agentsById
     */
    private function isValidAgentQueue(array $agentsById, string $agentId, string $queueName): bool
    {
        if ($agentId === '' || $queueName === '' || !isset($agentsById[$agentId])) {
            return false;
        }
        foreach (($agentsById[$agentId]['queues'] ?? []) as $q) {
            if (($q['queueName'] ?? '') === $queueName) {
                return true;
            }
        }
        return false;
    }

    /**
     * RF35 / RN10 / RN11: Mapeia destinos de impressão (Cliente, Cozinha opcional em modo KDS, Reimpressão Caixa).
     */
    public function rootUpdatePrintRouting(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $settings = MongoConnection::findOne('SystemSettings');
        if ($settings === null) {
            $this->json(['error' => 'Configurações do sistema não encontradas.'], 404);
            return;
        }

        $kitchenMode = (string) ($settings['kitchenOutputMode'] ?? 'Híbrido');
        $activeAgents = MongoConnection::find('PrintAgents', ['active' => true]);
        $agentsById = [];
        foreach ($activeAgents as $ag) {
            $agentsById[(string) $ag['agentId']] = $ag;
        }

        $body = $this->jsonBody();
        $cust = is_array($body['customerCoupon'] ?? null) ? $body['customerCoupon'] : [];
        $kit = is_array($body['kitchenTicket'] ?? null) ? $body['kitchenTicket'] : null;
        $reprint = is_array($body['cashierReprint'] ?? null) ? $body['cashierReprint'] : [];

        $custAgent = trim((string) ($cust['agentId'] ?? ''));
        $custQueue = trim((string) ($cust['queueName'] ?? ''));
        if (!$this->isValidAgentQueue($agentsById, $custAgent, $custQueue)) {
            $this->json(['error' => 'Selecione um agente e fila válidos para o Cupom do Cliente.'], 422);
            return;
        }

        $repAgent = trim((string) ($reprint['agentId'] ?? ''));
        $repQueue = trim((string) ($reprint['queueName'] ?? ''));
        if (!$this->isValidAgentQueue($agentsById, $repAgent, $repQueue)) {
            $this->json(['error' => 'Selecione um agente e fila válidos para Reimpressão do Caixa.'], 422);
            return;
        }

        $kitAgent = $kit !== null ? trim((string) ($kit['agentId'] ?? '')) : '';
        $kitQueue = $kit !== null ? trim((string) ($kit['queueName'] ?? '')) : '';
        $kitchenRouting = null;

        if ($kitAgent !== '' || $kitQueue !== '') {
            if (!$this->isValidAgentQueue($agentsById, $kitAgent, $kitQueue)) {
                $this->json(['error' => 'Selecione um agente e fila válidos para a Comanda de Preparo/Cozinha.'], 422);
                return;
            }
            $kitchenRouting = ['agentId' => $kitAgent, 'queueName' => $kitQueue];
        } elseif ($kitchenMode !== 'Tela da Cozinha (KDS)') {
            $this->json([
                'error' => "O mapeamento da Comanda da Cozinha é obrigatório no modo '{$kitchenMode}'. Só pode ficar vazio quando a cozinha operar exclusivamente no modo 'Tela da Cozinha (KDS)'.",
            ], 422);
            return;
        }

        $printRouting = [
            'customerCoupon' => ['agentId' => $custAgent, 'queueName' => $custQueue],
            'kitchenTicket' => $kitchenRouting,
            'cashierReprint' => ['agentId' => $repAgent, 'queueName' => $repQueue],
        ];

        MongoConnection::updateOne(
            'SystemSettings',
            ['_id' => new ObjectId($settings['_id'])],
            [
                '$set' => [
                    'printRouting' => $printRouting,
                    'updatedByUserId' => new ObjectId($actor['id']),
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'PRINT_ROUTING_UPDATED', $actor, 'SystemSettings', (string) $settings['_id'], [
            'customerCoupon' => "{$custAgent}/{$custQueue}",
            'kitchenTicket' => $kitchenRouting !== null ? "{$kitAgent}/{$kitQueue}" : 'DISABLED_KDS_ONLY',
            'cashierReprint' => "{$repAgent}/{$repQueue}",
        ]);

        $this->json(['ok' => true, 'printRouting' => $printRouting]);
    }

    /**
     * RF32 / RF35: Dispara uma impressão de teste para o agente e fila selecionados.
     */
    public function rootTestPrint(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $agentId = trim((string) ($body['agentId'] ?? ''));
        $queueName = trim((string) ($body['queueName'] ?? ''));
        $purposeLabel = trim((string) ($body['purposeLabel'] ?? 'Teste de Impressão'));

        $activeAgents = MongoConnection::find('PrintAgents', ['active' => true]);
        $agentsById = [];
        foreach ($activeAgents as $ag) {
            $agentsById[(string) $ag['agentId']] = $ag;
        }

        if (!$this->isValidAgentQueue($agentsById, $agentId, $queueName)) {
            $this->json(['error' => 'Agente ou fila de impressão inválido/inativo.'], 422);
            return;
        }

        $jobId = new ObjectId();
        $now = new UTCDateTime();
        MongoConnection::insertMany('PrintJobs', [[
            '_id' => $jobId,
            'orderId' => null,
            'purpose' => 'test_print',
            'agentId' => $agentId,
            'queueName' => $queueName,
            'payload' => [
                'title' => 'TESTE DE IMPRESSÃO — MGZ',
                'purposeLabel' => $purposeLabel,
                'testedAt' => date(DATE_ATOM),
                'testedBy' => $actor['user'],
            ],
            'status' => 'PENDING',
            'failureReason' => null,
            'attempts' => 0,
            'createdAt' => $now,
            'processedAt' => null,
        ]]);

        $this->logAudit('integration_print', 'INFO', 'PRINT_TEST_DISPATCHED', $actor, 'PrintJobs', (string) $jobId, [
            'agentId' => $agentId,
            'queueName' => $queueName,
            'purposeLabel' => $purposeLabel,
        ]);

        $this->json([
            'ok' => true,
            'printJobId' => (string) $jobId,
            'message' => "Impressão de teste enviada para {$agentId} ({$queueName}).",
        ], 201);
    }

    /**
     * RF32 / RN09: Cadastra novo agente local de impressão e retorna API Key uma única vez.
     */
    public function rootCreatePrintAgent(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $agentId = strtolower(trim((string) ($body['agentId'] ?? '')));
        $name = trim((string) ($body['name'] ?? ''));
        $osType = trim((string) ($body['osType'] ?? 'linux_cups'));
        $paperWidthMm = in_array((int) ($body['paperWidthMm'] ?? 80), [58, 80], true) ? (int) $body['paperWidthMm'] : 80;
        $allowedIp = trim((string) ($body['allowedIp'] ?? ''));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        if ($name === '' || preg_match('/^[a-z0-9][a-z0-9._-]{2,40}$/', $agentId) !== 1) {
            $this->json(['error' => 'Informe um nome e um agentId válido (3 a 40 caracteres, letras minúsculas, números e hífen).'], 422);
            return;
        }
        if (!in_array($osType, ['linux_cups', 'windows_spooler'], true)) {
            $this->json(['error' => 'Sistema de impressão inválido (use linux_cups ou windows_spooler).'], 422);
            return;
        }

        $duplicate = MongoConnection::findOne('PrintAgents', ['agentId' => $agentId]);
        if ($duplicate !== null) {
            $this->json(['error' => 'Já existe um agente cadastrado com este agentId.'], 409);
            return;
        }

        $plainApiKey = 'mgz_agent_' . bin2hex(random_bytes(20));
        $docId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('PrintAgents', [[
            '_id' => $docId,
            'agentId' => $agentId,
            'name' => $name,
            'osType' => $osType,
            'apiKeyHash' => hash('sha256', $plainApiKey),
            'allowedIp' => $allowedIp !== '' ? $allowedIp : null,
            'paperWidthMm' => $paperWidthMm,
            'status' => 'Offline',
            'queues' => [],
            'lastHeartbeatAt' => null,
            'active' => $active,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        $this->logAudit('audit', 'INFO', 'PRINT_AGENT_CREATED', $actor, 'PrintAgents', $agentId, [
            'name' => $name,
            'osType' => $osType,
            'paperWidthMm' => $paperWidthMm,
        ]);

        $created = MongoConnection::findOne('PrintAgents', ['_id' => $docId], ['projection' => ['apiKeyHash' => 0]]);
        $this->json([
            'ok' => true,
            'agent' => $created,
            'apiKey' => $plainApiKey,
        ], 201);
    }

    /**
     * RF32: Atualiza configurações de um agente local de impressão (nome, OS, largura de papel, IP e status ativo).
     */
    public function rootUpdatePrintAgent(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('PrintAgents', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Agente de impressão não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ($existing['name'] ?? '')));
        $osType = trim((string) ($body['osType'] ?? ($existing['osType'] ?? 'linux_cups')));
        $paperWidthMm = in_array((int) ($body['paperWidthMm'] ?? 80), [58, 80], true) ? (int) $body['paperWidthMm'] : 80;
        $allowedIp = trim((string) ($body['allowedIp'] ?? ''));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);

        if ($name === '' || !in_array($osType, ['linux_cups', 'windows_spooler'], true)) {
            $this->json(['error' => 'Dados inválidos para o agente de impressão.'], 422);
            return;
        }

        MongoConnection::updateOne(
            'PrintAgents',
            ['_id' => $oid],
            [
                '$set' => [
                    'name' => $name,
                    'osType' => $osType,
                    'paperWidthMm' => $paperWidthMm,
                    'allowedIp' => $allowedIp !== '' ? $allowedIp : null,
                    'active' => $active,
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'PRINT_AGENT_UPDATED', $actor, 'PrintAgents', (string) $existing['agentId'], [
            'paperWidthMm' => $paperWidthMm,
            'osType' => $osType,
            'active' => $active,
        ]);

        $updated = MongoConnection::findOne('PrintAgents', ['_id' => $oid], ['projection' => ['apiKeyHash' => 0]]);
        $this->json(['ok' => true, 'agent' => $updated]);
    }

    /**
     * RF32 / RN09: Rotaciona a API Key de um agente de impressão e retorna a nova chave uma única vez.
     */
    public function rootRotatePrintAgentKey(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('PrintAgents', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Agente de impressão não encontrado.'], 404);
            return;
        }

        $plainApiKey = 'mgz_agent_' . bin2hex(random_bytes(20));
        MongoConnection::updateOne(
            'PrintAgents',
            ['_id' => $oid],
            [
                '$set' => [
                    'apiKeyHash' => hash('sha256', $plainApiKey),
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'PRINT_AGENT_KEY_ROTATED', $actor, 'PrintAgents', (string) $existing['agentId']);
        $this->json([
            'ok' => true,
            'agentId' => (string) $existing['agentId'],
            'apiKey' => $plainApiKey,
        ]);
    }

    /**
     * RF32 / RNF04: Recebe heartbeat do agente local reportando filas CUPS/Print Spooler e status em tempo real.
     */
    public function printAgentHeartbeat(Request $request): void
    {
        $headers = array_change_key_case($request->getHeaders(), CASE_LOWER);
        $body = $this->jsonBody();

        $agentId = trim((string) ($headers['x-agent-id'] ?? ($body['agentId'] ?? '')));
        $apiKey = trim((string) ($headers['x-api-key'] ?? ''));

        if ($agentId === '' || $apiKey === '') {
            $this->json(['error' => 'Cabeçalhos X-Agent-Id e X-API-Key são obrigatórios.'], 401);
            return;
        }

        $agent = MongoConnection::findOne('PrintAgents', ['agentId' => $agentId, 'active' => true]);
        if ($agent === null || !hash_equals((string) ($agent['apiKeyHash'] ?? ''), hash('sha256', $apiKey))) {
            $this->json(['error' => 'Agente não autorizado.'], 401);
            return;
        }

        $validStatuses = ['Online', 'Offline', 'Sem Bobina'];
        $status = in_array((string) ($body['status'] ?? ''), $validStatuses, true)
            ? (string) $body['status']
            : 'Online';

        $rawQueues = is_array($body['queues'] ?? null) ? $body['queues'] : [];
        $queues = [];
        foreach ($rawQueues as $q) {
            if (!is_array($q)) {
                continue;
            }
            $qName = trim((string) ($q['queueName'] ?? ''));
            if ($qName === '') {
                continue;
            }
            $qStatus = in_array((string) ($q['printerStatus'] ?? ''), $validStatuses, true)
                ? (string) $q['printerStatus']
                : 'Online';
            $queues[] = ['queueName' => $qName, 'printerStatus' => $qStatus];
        }

        $now = new UTCDateTime();
        MongoConnection::updateOne(
            'PrintAgents',
            ['_id' => new ObjectId($agent['_id'])],
            [
                '$set' => [
                    'status' => $status,
                    'queues' => $queues,
                    'lastHeartbeatAt' => $now,
                    'updatedAt' => $now,
                ],
            ]
        );

        if ($status === 'Sem Bobina' || $status === 'Offline') {
            $this->logAudit('integration_print', $status === 'Offline' ? 'ERROR' : 'WARN', 'PRINT_AGENT_STATUS_ALERT', null, 'PrintAgents', $agentId, [
                'status' => $status,
                'queuesCount' => count($queues),
            ]);
        }

        $this->json([
            'ok' => true,
            'agentId' => $agentId,
            'status' => $status,
            'queuesReceived' => count($queues),
            'serverTime' => date(DATE_ATOM),
        ]);
    }

    // ==================== TERMINAIS — ATIVAÇÃO E PAREAMENTO (RF33, RF41, RNF04, RN09) ====================

    public function terminalStatus(Request $request): void
    {
        $scope = $this->normalizeTerminalScope((string) $request->getParam('scope', ''));
        if (!in_array($scope, $this->validTerminalScopes(), true)) {
            $this->json(['error' => 'Escopo de terminal inválido.'], 400);
            return;
        }

        $terminal = $this->requireTerminalScope($scope);
        if ($terminal === null) {
            return;
        }

        $this->json([
            'authorized' => true,
            'terminal' => [
                'id' => (string) $terminal['_id'],
                'name' => (string) ($terminal['name'] ?? ''),
                'scope' => $scope,
            ],
        ]);
    }

    /**
     * RF41: Ativa/pareia este dispositivo via chave gerada pelo root OU via autenticação única do root no aparelho.
     */
    public function terminalActivate(Request $request): void
    {
        $ipBucket = 'terminal_activate:' . $this->getClientIp();
        if ($this->isRateLimited($ipBucket, 15, 300)) {
            $this->json(['error' => 'Muitas tentativas inválidas de ativação. Aguarde alguns minutos.'], 429);
            return;
        }

        $body = $this->jsonBody();
        $scope = $this->normalizeTerminalScope((string) ($body['scope'] ?? ''));
        if (!in_array($scope, $this->validTerminalScopes(), true)) {
            $this->json(['error' => 'Escopo de terminal inválido. Informe totem, painel_senhas ou kds.'], 422);
            return;
        }

        $apiKey = trim((string) ($body['apiKey'] ?? ''));
        $rootUser = trim((string) ($body['rootUser'] ?? ''));
        $rootPassword = (string) ($body['rootPassword'] ?? '');

        // Modo 1: Ativação por chave gerada pelo Root
        if ($apiKey !== '') {
            $terminal = MongoConnection::findOne('Terminals', [
                'apiKeyHash' => hash('sha256', $apiKey),
                'active' => true,
            ]);

            if ($terminal === null) {
                $this->recordRateLimitFailure($ipBucket, 300);
                $this->logAudit('audit', 'WARN', 'TERMINAL_ACTIVATION_FAILED', null, 'Terminals', null, [
                    'scope' => $scope,
                    'reason' => 'invalid_or_revoked_key',
                ]);
                $this->json(['error' => 'Chave de terminal inválida, rotacionada ou revogada.'], 401);
                return;
            }

            $terminalScope = $this->normalizeTerminalScope((string) ($terminal['scope'] ?? $terminal['type'] ?? ''));
            if ($terminalScope !== $scope) {
                $this->recordRateLimitFailure($ipBucket, 300);
                $this->json([
                    'error' => 'Esta chave pertence ao escopo "' . $this->terminalScopeLabel($terminalScope) . '" e não pode ativar "' . $this->terminalScopeLabel($scope) . '".',
                ], 403);
                return;
            }

            $allowedIp = trim((string) ($terminal['allowedIp'] ?? ''));
            if ($allowedIp !== '' && !$this->isIpAllowed($this->getClientIp(), $allowedIp)) {
                $this->logAudit('audit', 'WARN', 'TERMINAL_ACTIVATION_IP_DENIED', null, 'Terminals', (string) $terminal['_id'], [
                    'scope' => $scope,
                    'clientIp' => $this->getClientIp(),
                ]);
                $this->json(['error' => 'Este dispositivo não está em um IP/rede autorizado para esta chave.'], 403);
                return;
            }

            MongoConnection::updateOne(
                'Terminals',
                ['_id' => new ObjectId((string) $terminal['_id'])],
                ['$set' => ['lastSeenAt' => new UTCDateTime(), 'updatedAt' => new UTCDateTime()]]
            );

            $this->clearRateLimit($ipBucket);
            $this->setTerminalCookie($scope, $apiKey);
            $this->logAudit('audit', 'INFO', 'TERMINAL_ACTIVATED', null, 'Terminals', (string) $terminal['_id'], [
                'name' => (string) ($terminal['name'] ?? ''),
                'scope' => $scope,
            ]);

            $this->json([
                'ok' => true,
                'terminal' => [
                    'id' => (string) $terminal['_id'],
                    'name' => (string) ($terminal['name'] ?? ''),
                    'scope' => $scope,
                ],
            ]);
            return;
        }

        // Modo 2: Pareamento único via autenticação direta do usuário Root no dispositivo
        if ($rootUser !== '' && $rootPassword !== '') {
            $doc = MongoConnection::findOne('Users', ['user' => $rootUser, 'role' => 'root', 'active' => true]);
            if ($doc === null || !password_verify($rootPassword, (string) ($doc['hashPassword'] ?? ''))) {
                $this->recordRateLimitFailure($ipBucket, 300);
                $this->logAudit('audit', 'WARN', 'TERMINAL_ROOT_PAIRING_FAILED', null, 'Terminals', null, [
                    'scope' => $scope,
                    'username' => $rootUser,
                ]);
                $this->json(['error' => 'Credenciais de conta Root inválidas.'], 401);
                return;
            }

            $terminalName = trim((string) ($body['terminalName'] ?? ''));
            if ($terminalName === '') {
                $terminalName = $this->terminalScopeLabel($scope) . ' (' . date('d/m H:i') . ')';
            }

            $plainKey = $this->generateTerminalKey($scope);
            $termId = new ObjectId();
            $now = new UTCDateTime();

            MongoConnection::insertMany('Terminals', [[
                '_id' => $termId,
                'name' => $terminalName,
                'scope' => $scope,
                'apiKeyHash' => hash('sha256', $plainKey),
                'allowedIp' => '',
                'active' => true,
                'lastSeenAt' => $now,
                'createdAt' => $now,
                'updatedAt' => $now,
            ]]);

            $actor = [
                'id' => (string) $doc['_id'],
                'name' => (string) $doc['name'],
                'user' => (string) $doc['user'],
                'role' => 'root',
            ];

            $this->clearRateLimit($ipBucket);
            $this->setTerminalCookie($scope, $plainKey);
            $this->logAudit('audit', 'INFO', 'TERMINAL_PAIRED_BY_ROOT', $actor, 'Terminals', (string) $termId, [
                'name' => $terminalName,
                'scope' => $scope,
            ]);

            $this->json([
                'ok' => true,
                'terminal' => [
                    'id' => (string) $termId,
                    'name' => $terminalName,
                    'scope' => $scope,
                ],
            ], 201);
            return;
        }

        $this->json(['error' => 'Informe a chave do terminal ou autentique com a conta Root para ativar este dispositivo.'], 422);
    }

    public function terminalDeactivate(Request $request): void
    {
        $body = $this->jsonBody();
        $scope = $this->normalizeTerminalScope((string) ($body['scope'] ?? ''));
        if ($scope !== '' && in_array($scope, $this->validTerminalScopes(), true)) {
            $this->clearTerminalCookie($scope);
        } else {
            foreach ($this->validTerminalScopes() as $s) {
                $this->clearTerminalCookie($s);
            }
        }
        $this->json(['ok' => true]);
    }

    // ==================== ROOT — GESTÃO DE TERMINAIS (RF33 / RNF04 / RN09) ====================

    public function rootTerminals(Request $request): void
    {
        if ($this->requireRoles(['root']) === null) {
            return;
        }

        $terminals = MongoConnection::find(
            'Terminals',
            [],
            ['sort' => ['active' => -1, 'scope' => 1, 'name' => 1], 'projection' => ['apiKeyHash' => 0]]
        );
        $this->json(['terminals' => $terminals]);
    }

    public function rootCreateTerminal(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ''));
        $scope = $this->normalizeTerminalScope((string) ($body['scope'] ?? ''));
        $allowedIp = trim((string) ($body['allowedIp'] ?? ''));
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : true;

        if ($name === '') {
            $this->json(['error' => 'Informe um nome descritivo para o terminal.'], 422);
            return;
        }
        if (!in_array($scope, $this->validTerminalScopes(), true)) {
            $this->json(['error' => 'Escopo inválido. Escolha totem, painel_senhas ou kds.'], 422);
            return;
        }

        $plainKey = $this->generateTerminalKey($scope);
        $termId = new ObjectId();
        $now = new UTCDateTime();

        MongoConnection::insertMany('Terminals', [[
            '_id' => $termId,
            'name' => $name,
            'scope' => $scope,
            'apiKeyHash' => hash('sha256', $plainKey),
            'allowedIp' => $allowedIp,
            'active' => $active,
            'lastSeenAt' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ]]);

        $this->logAudit('audit', 'INFO', 'TERMINAL_CREATED', $actor, 'Terminals', (string) $termId, [
            'name' => $name,
            'scope' => $scope,
            'hasIpRestriction' => $allowedIp !== '',
        ]);

        $created = MongoConnection::findOne('Terminals', ['_id' => $termId], ['projection' => ['apiKeyHash' => 0]]);
        $this->json([
            'ok' => true,
            'terminal' => $created,
            'apiKey' => $plainKey,
        ], 201);
    }

    public function rootUpdateTerminal(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de terminal inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Terminals', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Terminal não encontrado.'], 404);
            return;
        }

        $body = $this->jsonBody();
        $name = trim((string) ($body['name'] ?? ($existing['name'] ?? '')));
        $scope = $this->normalizeTerminalScope((string) ($body['scope'] ?? ($existing['scope'] ?? ($existing['type'] ?? ''))));
        $allowedIp = array_key_exists('allowedIp', $body)
            ? trim((string) $body['allowedIp'])
            : (string) ($existing['allowedIp'] ?? '');
        $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) ($existing['active'] ?? true);

        if ($name === '' || !in_array($scope, $this->validTerminalScopes(), true)) {
            $this->json(['error' => 'Informe um nome e um escopo válido (totem, painel_senhas ou kds).'], 422);
            return;
        }

        MongoConnection::updateOne(
            'Terminals',
            ['_id' => $oid],
            [
                '$set' => [
                    'name' => $name,
                    'scope' => $scope,
                    'allowedIp' => $allowedIp,
                    'active' => $active,
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $action = $active ? 'TERMINAL_UPDATED' : 'TERMINAL_REVOKED';
        $this->logAudit('audit', 'INFO', $action, $actor, 'Terminals', $id, [
            'name' => $name,
            'scope' => $scope,
            'active' => $active,
            'hasIpRestriction' => $allowedIp !== '',
        ]);

        $updated = MongoConnection::findOne('Terminals', ['_id' => $oid], ['projection' => ['apiKeyHash' => 0]]);
        $this->json(['ok' => true, 'terminal' => $updated]);
    }

    public function rootRotateTerminalKey(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de terminal inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Terminals', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Terminal não encontrado.'], 404);
            return;
        }

        $scope = $this->normalizeTerminalScope((string) ($existing['scope'] ?? ($existing['type'] ?? 'totem')));
        $plainKey = $this->generateTerminalKey($scope);

        MongoConnection::updateOne(
            'Terminals',
            ['_id' => $oid],
            [
                '$set' => [
                    'apiKeyHash' => hash('sha256', $plainKey),
                    'active' => true,
                    'updatedAt' => new UTCDateTime(),
                ],
            ]
        );

        $this->logAudit('audit', 'INFO', 'TERMINAL_KEY_ROTATED', $actor, 'Terminals', $id, [
            'name' => (string) ($existing['name'] ?? ''),
            'scope' => $scope,
        ]);

        $this->json([
            'ok' => true,
            'terminalId' => $id,
            'name' => (string) ($existing['name'] ?? ''),
            'scope' => $scope,
            'apiKey' => $plainKey,
        ]);
    }

    public function rootDeleteTerminal(Request $request): void
    {
        $actor = $this->requireRoles(['root']);
        if ($actor === null) {
            return;
        }

        $id = (string) $request->getParam('id', '');
        if (preg_match('/^[a-f0-9]{24}$/i', $id) !== 1) {
            $this->json(['error' => 'ID de terminal inválido.'], 400);
            return;
        }

        $oid = new ObjectId($id);
        $existing = MongoConnection::findOne('Terminals', ['_id' => $oid]);
        if ($existing === null) {
            $this->json(['error' => 'Terminal não encontrado.'], 404);
            return;
        }

        MongoConnection::deleteOne('Terminals', ['_id' => $oid]);
        $this->logAudit('audit', 'INFO', 'TERMINAL_DELETED', $actor, 'Terminals', $id, [
            'name' => (string) ($existing['name'] ?? ''),
            'scope' => (string) ($existing['scope'] ?? ''),
        ]);

        $this->json(['ok' => true, 'deletedId' => $id]);
    }
}
