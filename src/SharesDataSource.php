<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter;

use BackedEnum;

trait SharesDataSource
{
    public static function share(BackedEnum|string $route, mixed $parameters = []): DataShare
    {
        return new DataShare(static::class, $route, $parameters);
    }
}
