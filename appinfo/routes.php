<?php

declare(strict_types=1);

return [
    'routes' => [
        ['name' => 'invoice#create', 'url' => '/v1/invoices', 'verb' => 'POST'],
        ['name' => 'invoice#index', 'url' => '/v1/invoices', 'verb' => 'GET'],
        ['name' => 'invoice#show', 'url' => '/v1/invoices/{id}', 'verb' => 'GET'],
        ['name' => 'invoice#cancel', 'url' => '/v1/invoices/{id}/cancel', 'verb' => 'POST'],
        ['name' => 'invoice#refund', 'url' => '/v1/refunds', 'verb' => 'POST'],
        ['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],
        ['name' => 'webhook#receive', 'url' => '/webhook', 'verb' => 'POST'],
    ],
];
