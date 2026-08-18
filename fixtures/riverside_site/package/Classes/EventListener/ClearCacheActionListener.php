<?php

declare(strict_types=1);

namespace Riverside\SitePackage\EventListener;

use TYPO3\CMS\Backend\Backend\Event\ModifyClearCacheActionsEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * Adds a Riverside entry to the backend's clear-cache menu, so editors can
 * drop the site's own caches without reaching for the system-wide ones.
 */
#[AsEventListener(identifier: 'riverside/clear-cache-action')]
final class ClearCacheActionListener
{
    public function __invoke(ModifyClearCacheActionsEvent $event): void
    {
        $event->addCacheAction([
            'id' => 'riversideSite',
            'title' => 'Riverside caches',
            'description' => 'Drops the caches the Riverside site package owns.',
            'href' => '#',
            'iconIdentifier' => 'actions-system-cache-clear',
        ]);
    }
}
