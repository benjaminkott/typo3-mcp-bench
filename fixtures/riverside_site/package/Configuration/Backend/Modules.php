<?php

declare(strict_types=1);

use Riverside\SitePackage\Controller\CatalogueModuleController;

return [
    'web_riverside' => [
        'parent' => 'web',
        'position' => ['after' => 'web_info'],
        'access' => 'user',
        'path' => '/module/web/riverside',
        'iconIdentifier' => 'content-widget-list',
        'labels' => [
            'title' => 'Riverside',
            'shortDescription' => 'Catalogue items maintained by the Riverside site package',
        ],
        'routes' => [
            '_default' => [
                'target' => CatalogueModuleController::class . '::overviewAction',
            ],
            'detail' => [
                'path' => '/detail',
                'target' => CatalogueModuleController::class . '::detailAction',
            ],
        ],
    ],
];
