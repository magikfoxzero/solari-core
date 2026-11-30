<?php

namespace NewSolari\Core\Module\Contracts;

interface HasFrontendRoutes
{
    /**
     * @return list<array<string, mixed>>
     */
    public function getFrontendRoutes(): array;
    /**
     * @return list<array<string, mixed>>
     */
    public function getNavigationItems(): array;
}
