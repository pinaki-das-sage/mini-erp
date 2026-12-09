<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/unit/sales/CustomerServiceTest.php';

$db = new MiniErp\Tests\unit\sales\CustomerMemoryConnection();
$actor = new MiniErp\shared\security\Actor('admin', 'admin', [], 7, true);
$path = '/modules/sales/customers/new';
if (($argv[1] ?? 'new') === 'edit') {
    (new MiniErp\sales\customers\CustomerService($db))->create($actor, [
        'customer_name' => 'Example Traders', 'email_address' => 'accounts@example.com',
        'phone_number' => '9876543210', 'billing_address_line_1' => '12 Market Road',
        'city' => 'Bengaluru', 'country' => 'India',
    ]);
    $path = '/modules/sales/customers/1/edit';
}
echo (new MiniErp\sales\SalesPages($db, new MiniErp\shared\WebPath(), 'csrf'))
    ->handle('GET', $path, $actor, [], [])['body'];
