<?php

declare(strict_types=1);

namespace WebServCo\File\Service\CSV;

use Generator;
use Iterator;
use Override;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use UnexpectedValueException;
use WebServCo\File\Contract\Service\CSV\DataCreatorServiceInterface;
use WebServCo\File\Service\File\ByteOrderMarkService;
use WebServCo\File\Service\IteratorStream;

use function array_keys;
use function fclose;
use function fopen;
use function fputcsv;
use function ftruncate;
use function fwrite;
use function is_array;
use function is_int;
use function is_resource;
use function is_scalar;
use function is_string;
use function rewind;
use function stream_get_contents;
use function strval;

final class DataCreatorService implements DataCreatorServiceInterface
{
    /**
     * Warning
     * When escape is set to anything other than an empty string ("") it can result in CSV that is
     * not compliant with » RFC 4180 or unable to survive a roundtrip through the PHP CSV functions.
     * The default for escape is "\\" so it is recommended to set it to the empty string explicitly.
     * The default value will change in a future version of PHP, no earlier than PHP 9.0.
     */
    public function __construct(private string $delimiter, private string $enclosure, private string $escape = '')
    {
    }

    /**
     * Supply the header as the first row when needed, even for an empty result.
     *
     * @param iterable<array<array-key,scalar|null>> $rows
     */
    public function createCsvStream(iterable $rows): StreamInterface
    {
        return new IteratorStream($this->iterateLines($rows));
    }

    #[Override]
    public function createCsvDataFromIterator(Iterator $iterator, bool $useHeaderLine): string
    {
        $filePointerResource = $this->createFilePointerResource();

        $this->addByteOrderMark($filePointerResource);

        // Check for empty data.
        if (!$iterator->valid()) {
            return $this->getStreamContents($filePointerResource);
        }

        // Add header line (if requested).
        $this->handleHeaderLine($filePointerResource, $iterator, $useHeaderLine);

        /**
         * Psalm error: Unable to determine the type that $data is being assigned to (see https://psalm.dev/032)
         * However this is indeed mixed, no solution but to suppress error.
         *
         * @psalm-suppress MixedAssignment
         */
        foreach ($iterator as $data) {
            $this->writeCsvLine($filePointerResource, $this->getProcessedData($data));
        }

        return $this->getStreamContents($filePointerResource);
    }

    /**
     * @param iterable<array<array-key,scalar|null>> $rows
     * @return \Generator<int,string>
     */
    private function iterateLines(iterable $rows): Generator
    {
        yield ByteOrderMarkService::UTF8_BYTE_ORDER_MARK;

        $buffer = $this->createFilePointerResource();
        try {
            foreach ($rows as $row) {
                $this->writeCsvLine($buffer, $row);
                $line = stream_get_contents($buffer, offset: 0);
                if ($line === false || !ftruncate($buffer, 0) || !rewind($buffer)) {
                    throw new RuntimeException('Error reading CSV line.');
                }

                yield $line;
            }
        } finally {
            fclose($buffer);
        }
    }

    /**
     * @param ?resource $filePointerResource
     */
    private function addByteOrderMark(mixed $filePointerResource): bool
    {
        if (!is_resource($filePointerResource)) {
            throw new UnexpectedValueException('Not a valid resource.');
        }

        // Add Byte Order mark (BOM) for UTF-8. A reader skips it with `ByteOrderMarkService`.
        $result = fwrite($filePointerResource, ByteOrderMarkService::UTF8_BYTE_ORDER_MARK);
        if ($result === false) {
            throw new RuntimeException('Error writing data.');
        }

        return true;
    }

    /**
     * @return resource
     */
    private function createFilePointerResource(): mixed
    {
        // temporary file/memory wrapper; if bigger than 5MB will be written to temp file.
        $filePointerResource = fopen('php://temp/maxmemory:' . strval(5 * 1024 * 1024), 'r+');

        if (!is_resource($filePointerResource)) {
            throw new UnexpectedValueException('Not a valid resource.');
        }

        return $filePointerResource;
    }

    /**
     * @return array<int|string, bool|float|int|string|null>
     */
    private function getProcessedData(mixed $data): array
    {
        if (!is_array($data)) {
            throw new UnexpectedValueException('Data is not an array.');
        }

        $result = [];

        /**
         * Psalm MixedAssignment error.
         * However $value is indeed mixed.
         *
         * @psalm-suppress MixedAssignment
         */
        foreach ($data as $key => $value) {
            $result[$this->getProcessedDataKey($key)] = $this->getProcessedDataValue($value);
        }

        return $result;
    }

    private function getProcessedDataKey(mixed $key): int|string
    {
        if (is_string($key) || is_int($key)) {
            return $key;
        }

        throw new UnexpectedValueException('Unexpected key type.');
    }

    private function getProcessedDataValue(mixed $value): bool|float|int|string|null
    {
        if (is_scalar($value) || $value === null) {
            return $value;
        }

        throw new UnexpectedValueException('Unexpected data type.');
    }

    /**
     * @param ?resource $filePointerResource
     */
    private function getStreamContents(mixed $filePointerResource): string
    {
        if (!is_resource($filePointerResource)) {
            throw new UnexpectedValueException('Not a valid resource.');
        }

        /**
         * Get data.
         *
         * length: default null
         * "the maximum bytes to read. Defaults to null (read all the remaining buffer)."
         * offset: default -1
         * "Seek to the specified offset before reading.
         * If this number is negative, no seeking will occur and reading will start from the current position."
         * We use 0 to make sure we get all the data.
         * Alternative solution: rewind($filePointerResource);
         */
        $csvData = stream_get_contents($filePointerResource, null, 0);
        if ($csvData === false) {
            throw new RuntimeException('Error getting stream contents');
        }

        fclose($filePointerResource);

        return $csvData;
    }

    /**
     * @param ?resource $filePointerResource
     */
    private function handleHeaderLine(mixed $filePointerResource, Iterator $iterator, bool $useHeaderLine): bool
    {
        if (!is_resource($filePointerResource)) {
            throw new UnexpectedValueException('Not a valid resource.');
        }

        if (!$useHeaderLine) {
            return false;
        }

        $currentData = $iterator->current();

        if (!is_array($currentData)) {
            throw new UnexpectedValueException('Data is not an array.');
        }

        $result = fputcsv(
            $filePointerResource,
            array_keys($currentData),
            $this->delimiter,
            $this->enclosure,
            $this->escape,
        );

        if ($result === false) {
            throw new RuntimeException('Error writing data.');
        }

        return true;
    }

    /**
     * @param ?resource $filePointerResource
     * @param array<int|string, bool|float|int|string|null> $data
     */
    private function writeCsvLine(mixed $filePointerResource, array $data): bool
    {
        if (!is_resource($filePointerResource)) {
            throw new UnexpectedValueException('Not a valid resource.');
        }

        $result = fputcsv($filePointerResource, $data, $this->delimiter, $this->enclosure, $this->escape);
        if ($result === false) {
            throw new RuntimeException('Error writing data.');
        }

        return true;
    }
}
