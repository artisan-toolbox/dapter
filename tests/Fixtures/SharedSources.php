<?php

declare(strict_types=1);

namespace App\DataSources;

use ArtisanToolbox\Dapter\Contracts\WithCursorScope;
use ArtisanToolbox\Dapter\SharesDataSource;
use InvalidArgumentException;

require_once __DIR__.'/ListingSources.php';

class SharedRecords extends OptionRecords implements WithCursorScope
{
    use SharesDataSource;

    public function cursorScope(): string
    {
        return 'shared-records';
    }
}

final class InheritedShare extends SharedRecords {}

final class NotADataSource
{
    use SharesDataSource;
}

enum ShareRoute: string
{
    case Listing = 'records.shared';
}

final class BrokenShareRecords extends OptionRecords
{
    use SharesDataSource;

    public function source(): array
    {
        throw new InvalidArgumentException('Private connection details.');
    }
}
