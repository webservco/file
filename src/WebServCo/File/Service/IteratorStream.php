<?php

declare(strict_types=1);

namespace WebServCo\File\Service;

use Iterator;
use Override;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

use function sprintf;
use function strlen;
use function substr;

use const SEEK_SET;

/** Forward-only PSR-7 body. Retain at most the current item between reads. */
final class IteratorStream implements StreamInterface
{
    private int $position = 0;

    private int $offset = 0;

    /**
     * @var \Iterator<int,string>|null
     */
    private ?Iterator $chunks;

    /** @param \Iterator<int,string> $chunks */
    public function __construct(Iterator $chunks)
    {
        $this->chunks = $chunks;
    }

    #[Override]
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException('Cannot read stream.');
        }

        $chunks = $this->openChunks();
        $result = '';
        while (strlen($result) < $length && $chunks->valid()) {
            $chunk = $chunks->current() ?? throw new RuntimeException('Unexpected null stream chunk.');
            $part = substr($chunk, $this->offset, $length - strlen($result));
            $result .= $part;
            $this->offset += strlen($part);
            if ($this->offset < strlen($chunk)) {
                continue;
            }

            $this->offset = 0;
            $chunks->next();
        }
        $this->position += strlen($result);

        return $result;
    }

    #[Override]
    public function eof(): bool
    {
        return $this->chunks === null || !$this->chunks->valid();
    }

    #[Override]
    public function tell(): int
    {
        $this->openChunks();

        return $this->position;
    }

    #[Override]
    public function getContents(): string
    {
        $this->openChunks();
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(65_536);
        }

        return $contents;
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->chunks !== null;
    }

    #[Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException(sprintf('Cannot seek to offset %d from origin %d.', $offset, $whence));
    }

    #[Override]
    public function rewind(): void
    {
        throw new RuntimeException('Stream is not seekable.');
    }

    #[Override]
    public function write(string $string): int
    {
        throw new RuntimeException(sprintf('Cannot write %d bytes to a read-only stream.', strlen($string)));
    }

    #[Override]
    public function getSize(): ?int
    {
        return null;
    }

    #[Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $key === null
            ? []
            : null;
    }

    #[Override]
    public function close(): void
    {
        $this->chunks = null;
    }

    #[Override]
    public function detach(): mixed
    {
        $this->close();

        return null;
    }

    /** @return \Iterator<int,string> */
    private function openChunks(): Iterator
    {
        return $this->chunks ?? throw new RuntimeException('Stream closed.');
    }

    #[Override]
    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (Throwable) {
            // PSR-7 forbids throwing from a string cast.
            return '';
        }
    }
}
