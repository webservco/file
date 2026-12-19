<?php

declare(strict_types=1);

namespace Tests\Unit\WebServCo\File\Service\CSV;

use ArrayIterator;
use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use WebServCo\File\Service\CSV\DataCreatorService;
use WebServCo\File\Service\IteratorStream;

use function sprintf;

use const PHP_EOL;

#[CoversClass(DataCreatorService::class)]
#[CoversClass(IteratorStream::class)]
final class DataCreatorServiceTest extends TestCase
{
    public function testCsvStreamReadsAcrossRowsWithoutCollectingTheIterator(): void
    {
        $rows = static function (): Generator {
            yield ['id', 'text'];
            yield [1, 'a,"b"'];
            yield [2, null];
        };
        $source = $rows();
        $creator = new DataCreatorService(',', '"');
        $stream = $creator->createCsvStream($source);

        self::assertFalse($stream->isSeekable());
        self::assertNull($stream->getSize());
        self::assertSame("\xEF\xBB\xBFid", $stream->read(5));
        self::assertSame(0, $source->key());
        self::assertSame(5, $stream->tell());
        self::assertSame(",text\n1,\"a,\"\"b\"\"\"\n2,\n", $stream->getContents());
        self::assertTrue($stream->eof());
        $stream->close();
        self::assertFalse($stream->isReadable());
    }

    public function testDataCreatorServiceWithArrayNoHeaderLine(): void
    {
        $creator = new DataCreatorService(',', '"');

        /**
         * Create an iterator implementation from a simple array.
         * Use ArrayIterator and not ArrayObject: https://stackoverflow.com/a/24224719/14583382
         */
        $iterator = new ArrayIterator([]);

        $expected = sprintf("%s", "﻿");
        $result = $creator->createCsvDataFromIterator($iterator, true);

        self::assertEquals($expected, $result);
    }

    public function testDataCreatorServiceWithArrayYesHeaderLine(): void
    {
        $creator = new DataCreatorService(',', '"');

        /**
         * Create an iterator implementation from a simple array.
         * Use ArrayIterator and not ArrayObject: https://stackoverflow.com/a/24224719/14583382
         */
        $iterator = new ArrayIterator([['foo' => 'foo_value1', 'bar' => 'bar_value1']]);

        $expected = sprintf("%sfoo,bar%sfoo_value1,bar_value1%s", "﻿", PHP_EOL, PHP_EOL);
        $result = $creator->createCsvDataFromIterator($iterator, true);

        self::assertEquals($expected, $result);
    }
}
