<?php

namespace PlinCode\PlatformAuthorizer\Tests\Fixtures;

use PlinCode\PlatformAuthorizer\Reports\ProvidesReportFacts;

final class ShopFacts implements ProvidesReportFacts
{
    public function facts(): array
    {
        return ['shop.build' => 'a1b2c3d', 'shop.modules' => '12'];
    }
}
