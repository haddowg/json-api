<?php

declare(strict_types=1);

namespace haddowg\JsonApi\Tests\Resource\Filter;

use haddowg\JsonApi\Resource\Filter\ListValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ListValue::class)]
final class ListValueTest extends TestCase
{
    #[Test]
    public function aMemberLosesItsSpacesAndTabs(): void
    {
        self::assertSame(['1', '3'], ListValue::split(',', '1, 3'));
        self::assertSame(['1', '3'], ListValue::split(',', "1,\t3 "));
        self::assertSame(['1', '3'], ListValue::delimited()->values('id', ' 1 , 3'));
        self::assertSame(['1', '3'], ListValue::delimited()->members("1,\t3"));
    }

    #[Test]
    public function aMemberKeepsANewline(): void
    {
        // A newline is not padding, so a pattern-checked member still sees it.
        self::assertSame(['1', "3\n"], ListValue::split(',', "1,3\n"));
        self::assertSame(["\n1", '3'], ListValue::delimited()->values('id', "\n1,3"));
        self::assertSame(['1', "3\r"], ListValue::delimited()->members("1,3\r"));
    }
}
