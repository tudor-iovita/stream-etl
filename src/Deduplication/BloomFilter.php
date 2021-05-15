<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Deduplication;

use InvalidArgumentException;

final class BloomFilter
{
    private string $bitArray;

    private int $bitSize;

    private int $hashCount;

    public function __construct(int $expectedItems = 1000000, float $falsePositiveRate = 0.001)
    {
        if ($expectedItems < 1) {
            throw new InvalidArgumentException('Expected items must be at least 1.');
        }

        if ($falsePositiveRate <= 0.0 || $falsePositiveRate >= 1.0) {
            throw new InvalidArgumentException('False positive rate must be between 0.0 and 1.0 (exclusive).');
        }

        $this->bitSize = max(64, (int) ceil(-($expectedItems * log($falsePositiveRate)) / (log(2) ** 2)));
        $this->hashCount = max(1, (int) round(($this->bitSize / $expectedItems) * log(2)));
        $byteLength = (int) ceil($this->bitSize / 8);
        $this->bitArray = str_repeat("\0", $byteLength);
    }

    public function add(string $key): void
    {
        foreach ($this->getBitPositions($key) as $pos) {
            $byteIndex = intdiv($pos, 8);
            $bitMask = 1 << ($pos % 8);
            $this->bitArray[$byteIndex] = chr(ord($this->bitArray[$byteIndex]) | $bitMask);
        }
    }

    public function mightContain(string $key): bool
    {
        foreach ($this->getBitPositions($key) as $pos) {
            $byteIndex = intdiv($pos, 8);
            $bitMask = 1 << ($pos % 8);
            if ((ord($this->bitArray[$byteIndex]) & $bitMask) === 0) {
                return false;
            }
        }

        return true;
    }

    public function getByteSize(): int
    {
        return strlen($this->bitArray);
    }

    /**
     * Enhanced double-hashing using unsigned crc32 + 32-bit FNV-1a slices.
     *
     * @return int[]
     */
    private function getBitPositions(string $key): array
    {
        $h1 = crc32($key);
        $h2 = (int) hexdec(hash('fnv1a32', $key));
        if ($h2 === 0) {
            $h2 = 0x9e3779b9;
        }

        $positions = [];
        for ($i = 0; $i < $this->hashCount; $i++) {
            $combined = ($h1 + ($i * $h2)) % $this->bitSize;
            if ($combined < 0) {
                $combined += $this->bitSize;
            }
            $positions[] = $combined;
        }

        return $positions;
    }
}
