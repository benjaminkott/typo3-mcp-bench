<?php

declare(strict_types=1);

namespace Riverside\SitePackage\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\HtmlResponse;

/**
 * Backend module listing the catalogue items the site package maintains.
 */
final class CatalogueModuleController
{
    public function overviewAction(ServerRequestInterface $request): ResponseInterface
    {
        return new HtmlResponse('<h1>Riverside catalogue</h1>');
    }

    public function detailAction(ServerRequestInterface $request): ResponseInterface
    {
        return new HtmlResponse('<h1>Riverside catalogue — detail</h1>');
    }
}
