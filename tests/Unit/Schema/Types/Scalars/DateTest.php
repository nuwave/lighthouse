<?php declare(strict_types=1);

namespace Tests\Unit\Schema\Types\Scalars;

use Nuwave\Lighthouse\Schema\Types\Scalars\Date;

final class DateTest extends DateScalarTestBase
{
    protected function scalarInstance(): Date
    {
        return new Date();
    }

    public static function validDates(): iterable
    {
        yield ['2020-04-20'];
    }

    public static function canonicalizeDates(): iterable
    {
        yield ['2020-4-20', '2020-04-20'];
    }

    public static function nonexistentDates(): iterable
    {
        yield ['2020-02-30'];
        yield ['2021-02-29'];
        yield ['2020-13-01'];
        yield ['2020-04-31'];
    }
}
