<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Schema;

use DateTimeImmutable;
use InvalidArgumentException;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class SchemaValidator implements TransformerInterface
{
    /** @var array<string, FieldRule> */
    private array $rules;

    private bool $strictColumns;

    private ValueSanitizer $sanitizer;

    /**
     * @param array<string, FieldRule|array<string, mixed>> $schema
     */
    public function __construct(
        array $schema,
        bool $strictColumns = false,
        ?ValueSanitizer $sanitizer = null
    ) {
        $this->rules = [];
        foreach ($schema as $field => $definition) {
            $this->rules[$field] = $definition instanceof FieldRule
                ? $definition
                : $this->buildRuleFromArray($definition);
        }

        $this->strictColumns = $strictColumns;
        $this->sanitizer = $sanitizer ?? new ValueSanitizer();
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        if ($this->strictColumns) {
            foreach (array_keys($record) as $column) {
                if (!array_key_exists((string) $column, $this->rules)) {
                    throw new MalformedRecordException(
                        sprintf('Unexpected column "%s" not defined in schema.', (string) $column),
                        $record
                    );
                }
            }
        }

        $validated = $record;

        foreach ($this->rules as $field => $rule) {
            $exists = array_key_exists($field, $validated);
            $value = $exists ? $validated[$field] : null;

            if (is_string($value)) {
                $value = $this->sanitizeString($value, $rule);
            }

            $isEmpty = !$exists || $value === null || $value === '';

            if ($isEmpty) {
                if ($rule->isRequired()) {
                    throw new MalformedRecordException(
                        sprintf('Field "%s" is required and cannot be empty.', $field),
                        $record
                    );
                }

                if (!$rule->isNullable() && $value === null) {
                    throw new MalformedRecordException(
                        sprintf('Field "%s" cannot be null.', $field),
                        $record
                    );
                }

                $validated[$field] = $exists ? $value : null;
                continue;
            }

            $this->validateValue($field, $value, $rule, $record);
            $validated[$field] = $value;
        }

        return $validated;
    }

    private function sanitizeString(string $value, FieldRule $rule): string
    {
        if ($rule->shouldStripNullBytes()) {
            $value = $this->sanitizer->stripNullBytes($value);
        }

        if ($rule->shouldTrim()) {
            $value = $this->sanitizer->trim($value);
        }

        if ($rule->shouldNormalizeCurrency() && $value !== '') {
            $value = $this->sanitizer->normalizeDecimal($value);
        }

        return $value;
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $record
     */
    private function validateValue(string $field, $value, FieldRule $rule, array $record): void
    {
        if ($rule->getRegex() !== null) {
            if (!is_scalar($value) || preg_match($rule->getRegex(), (string) $value) !== 1) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" does not match pattern "%s".', $field, $rule->getRegex()),
                    $record
                );
            }
        }

        if ($rule->getEnumValues() !== null) {
            if (!is_scalar($value) || !in_array($value, $rule->getEnumValues(), false)) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" has disallowed value "%s".', $field, is_scalar($value) ? (string) $value : gettype($value)),
                    $record
                );
            }
        }

        $min = $rule->getMin();
        $max = $rule->getMax();
        if ($min !== null || $max !== null) {
            $this->validateBounds($field, $value, $min, $max, $record);
        }

        if ($rule->getDateFormat() !== null) {
            $this->validateDateFormat($field, $value, $rule->getDateFormat(), $record);
        }
    }

    /**
     * @param mixed $value
     * @param int|float|null $min
     * @param int|float|null $max
     * @param array<string, mixed> $record
     */
    private function validateBounds(string $field, $value, $min, $max, array $record): void
    {
        if (is_numeric($value)) {
            $numeric = (float) $value;
            if ($min !== null && $numeric < $min) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" (%s) is below minimum %s.', $field, (string) $value, (string) $min),
                    $record
                );
            }
            if ($max !== null && $numeric > $max) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" (%s) exceeds maximum %s.', $field, (string) $value, (string) $max),
                    $record
                );
            }

            return;
        }

        if (is_string($value)) {
            $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            if ($min !== null && $length < $min) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" length (%d) is below minimum %s.', $field, $length, (string) $min),
                    $record
                );
            }
            if ($max !== null && $length > $max) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" length (%d) exceeds maximum %s.', $field, $length, (string) $max),
                    $record
                );
            }

            return;
        }

        throw new MalformedRecordException(sprintf('Cannot evaluate min/max bounds on field "%s".', $field), $record);
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $record
     */
    private function validateDateFormat(string $field, $value, string $format, array $record): void
    {
        if (!is_string($value)) {
            throw new MalformedRecordException(sprintf('Field "%s" must be a date string.', $field), $record);
        }

        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
        if ($parsed === false || $hasErrors || $parsed->format($format) !== $value) {
            throw new MalformedRecordException(
                sprintf('Field "%s" does not match date format "%s".', $field, $format),
                $record
            );
        }
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function buildRuleFromArray(array $definition): FieldRule
    {
        $rule = FieldRule::create();

        if (!empty($definition['required'])) {
            $rule->required(true);
        }
        if (array_key_exists('nullable', $definition)) {
            $rule->nullable((bool) $definition['nullable']);
        }
        if (isset($definition['regex']) && is_string($definition['regex'])) {
            $rule->regex($definition['regex']);
        }
        if (isset($definition['enum']) && is_array($definition['enum'])) {
            /** @var array<int, scalar> $enum */
            $enum = $definition['enum'];
            $rule->enum($enum);
        }
        if (isset($definition['min']) && (is_int($definition['min']) || is_float($definition['min']))) {
            $rule->min($definition['min']);
        }
        if (isset($definition['max']) && (is_int($definition['max']) || is_float($definition['max']))) {
            $rule->max($definition['max']);
        }
        if (isset($definition['date_format']) && is_string($definition['date_format'])) {
            $rule->dateFormat($definition['date_format']);
        }
        if (!empty($definition['normalize_currency'])) {
            $rule->normalizeCurrency(true);
        }
        if (array_key_exists('trim', $definition)) {
            $rule->trim((bool) $definition['trim']);
        }
        if (array_key_exists('strip_null_bytes', $definition)) {
            $rule->stripNullBytes((bool) $definition['strip_null_bytes']);
        }

        return $rule;
    }
}
