<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Schema;

final class FieldRule
{
    private bool $required = false;

    private bool $nullable = true;

    private ?string $regex = null;

    /** @var array<int, scalar>|null */
    private ?array $enumValues = null;

    /** @var int|float|null */
    private $min = null;

    /** @var int|float|null */
    private $max = null;

    private ?string $dateFormat = null;

    private bool $trim = true;

    private bool $stripNullBytes = true;

    private bool $normalizeCurrency = false;

    public static function create(): self
    {
        return new self();
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;
        if ($required) {
            $this->nullable = false;
        }

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function regex(string $pattern): self
    {
        $this->regex = $pattern;

        return $this;
    }

    /**
     * @param array<int, scalar> $allowedValues
     */
    public function enum(array $allowedValues): self
    {
        $this->enumValues = array_values($allowedValues);

        return $this;
    }

    /**
     * @param int|float $min
     */
    public function min($min): self
    {
        $this->min = $min;

        return $this;
    }

    /**
     * @param int|float $max
     */
    public function max($max): self
    {
        $this->max = $max;

        return $this;
    }

    public function dateFormat(string $format): self
    {
        $this->dateFormat = $format;

        return $this;
    }

    public function trim(bool $trim = true): self
    {
        $this->trim = $trim;

        return $this;
    }

    public function stripNullBytes(bool $strip = true): self
    {
        $this->stripNullBytes = $strip;

        return $this;
    }

    public function normalizeCurrency(bool $normalize = true): self
    {
        $this->normalizeCurrency = $normalize;

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function getRegex(): ?string
    {
        return $this->regex;
    }

    /**
     * @return array<int, scalar>|null
     */
    public function getEnumValues(): ?array
    {
        return $this->enumValues;
    }

    /**
     * @return int|float|null
     */
    public function getMin()
    {
        return $this->min;
    }

    /**
     * @return int|float|null
     */
    public function getMax()
    {
        return $this->max;
    }

    public function getDateFormat(): ?string
    {
        return $this->dateFormat;
    }

    public function shouldTrim(): bool
    {
        return $this->trim;
    }

    public function shouldStripNullBytes(): bool
    {
        return $this->stripNullBytes;
    }

    public function shouldNormalizeCurrency(): bool
    {
        return $this->normalizeCurrency;
    }
}
