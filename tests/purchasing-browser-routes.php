<?php
declare(strict_types=1);

// Run with: php tests/purchasing-browser-routes.php (no Oracle or vendor dependencies).
spl_autoload_register(static function (string $class): void {
    $prefix = 'MiniErp\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

use MiniErp\shared\Config;
use MiniErp\shared\Kernel;
use MiniErp\shared\database\Connection;

$db = new class implements Connection {
    public bool $granted = true;
    public function query(string $sql, array $parameters = []): array
    {
        if (str_contains($sql, 'JOIN ME_COMPANY')) {
            if (($parameters['company_id'] ?? null) !== 7) {
                throw new RuntimeException('Actor lookup must use the session company.');
            }
            return [['ID' => 'member', 'USERNAME' => 'member', 'IS_ADMIN' => 0,
                'SECURITY_VERSION' => 1, 'MUST_CHANGE_PASSWORD' => 0, 'COMPANY_ID' => 7,
                'COMPANY_NAME' => 'Test company']];
        }
        if (str_contains($sql, 'ME_USER_ROLES')) {
            return [];
        }
        if (str_contains($sql, 'ME_USER_PERMISSIONS')) {
            if (($parameters['company_id'] ?? null) !== 7 || ($parameters['user_id'] ?? null) !== 'member') {
                throw new RuntimeException('Grants must belong to the session user and company.');
            }
            return $this->granted
                ? [['USER_ID' => 'member', 'OBJECT_CODE' => 'purchasing.document', 'OPERATION' => 'read']]
                : [];
        }
        if (str_contains($sql, 'ME_OBJECT_ACTIONS')) {
            return [];
        }
        if (str_contains($sql, 'ME_OBJECTS')) {
            return [['CODE' => 'purchasing.document', 'ACTIVE' => 1,
                'ALLOW_CREATE' => 1, 'ALLOW_READ' => 1, 'ALLOW_UPDATE' => 1, 'ALLOW_DELETE' => 0]];
        }
        if (str_contains($sql, 'ME_PUR_DOC')) {
            if (($parameters['company_id'] ?? null) !== 7) {
                throw new RuntimeException('Documents must be scoped to the session company.');
            }
            return [];
        }
        throw new RuntimeException('Unexpected query: ' . $sql);
    }
    public function execute(string $sql, array $parameters = []): int { throw new RuntimeException('Unexpected write.'); }
    public function executeSchema(string $sql): void { throw new RuntimeException('Unexpected DDL.'); }
    public function begin(): void { throw new RuntimeException('Unexpected transaction.'); }
    public function commit(): void { throw new RuntimeException('Unexpected commit.'); }
    public function rollback(): void { throw new RuntimeException('Unexpected rollback.'); }
};

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
};
$session = ['actor_id' => 'member', 'company_id' => 7, 'security_version' => 1, 'csrf_token' => str_repeat('a', 64)];
$kernel = new Kernel(Config::fromArray([]), $session, $db, '/training/index.php');
$context = $kernel->handle('GET', '/training/api/purchasing/context', []);
$body = json_decode($context['body'], true, flags: JSON_THROW_ON_ERROR);
$check($context['status'] === 200 && $body['success'] === true, 'Context must reach purchasing controller.');
$check($body['result']['permissions'] === ['purchasing.document:read'], 'Context must return the non-admin grants.');
$check($body['result']['warehouse_id'] === 'W01', 'Context must include warehouse metadata.');
$list = $kernel->handle('GET', '/training/api/purchasing/documents', []);
$check($list['status'] === 200 && json_decode($list['body'], true)['result'] === [], 'Granted member must reach company-scoped document list.');
$db->granted = false;
$check($kernel->handle('GET', '/training/api/purchasing/documents', [])['status'] === 403, 'Ungranted member must be denied.');
$context = $kernel->handle('GET', '/training/api/purchasing/context', []);
$check(json_decode($context['body'], true)['result']['permissions'] === [], 'Context must not invent grants.');
$check($kernel->handle('POST', '/training/api/purchasing/documents', [])['status'] === 403, 'Writes require CSRF.');
$headers = ['x-csrf-token' => $session['csrf_token']];
$check($kernel->handle('POST', '/training/api/purchasing/documents', [], $headers)['status'] === 415, 'Writes require JSON.');
$headers['content-type'] = 'application/json';
$check($kernel->handle('POST', '/training/api/purchasing/documents', [], $headers)['status'] === 403, 'Valid CSRF must not bypass permissions.');
$check($kernel->handle('GET', '/training/api/purchasing/context', [], ['authorization' => 'Bearer invalid'])['status'] === 401, 'Bearer clients must use the versioned API.');
$check($kernel->handle('GET', '/training/api/purchasing/missing', [])['status'] === 404, 'Unknown purchasing routes must remain 404.');
$session = [];
$check($kernel->handle('GET', '/training/api/purchasing/context', [])['status'] === 403, 'Context requires sign-in.');
echo "Passed $checks purchasing browser route checks.\n";
