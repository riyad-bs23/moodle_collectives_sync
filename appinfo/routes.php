<?php
declare(strict_types=1);

return [
    'ocs' => [
        ['name' => 'webhook#receive', 'url' => '/api/v1/webhook', 'verb' => 'POST'],
        ['name' => 'health#status',   'url' => '/api/v1/health',  'verb' => 'GET'],
    ],
    'routes' => [
        // Phase 2. Declared now so the route table is stable.
        ['name' => 'launch#launch', 'url' => '/launch', 'verb' => 'GET'],
        // Session-authenticated admin settings save, unlike the OCS routes above.
        ['name' => 'settings#save', 'url' => '/settings/save', 'verb' => 'POST'],
    ],
];
