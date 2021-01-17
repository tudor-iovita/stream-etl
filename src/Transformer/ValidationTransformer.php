<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Exception\MalformedRecordException;

final class ValidationTransformer implements TransformerInterface
{
    /** @var string[] */
    private array $requiredFields;

    /** @var array<string, string> */
    private array $formats;

    /**
     * @param string[] $requiredFields
     * @param array<string, string> $formats Map of field => format ('email', 'numeric', 'int', 'url', 'date', or regex '/.../')
     */
    public function __construct(array $requiredFields = [], array $formats = [])
    {
        $this->requiredFields = $requiredFields;
        $this->formats = $formats;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        foreach ($this->requiredFields as $field) {
            if (!array_key_exists($field, $record) || $record[$field] === null || $record[$field] === '') {
                throw new MalformedRecordException(
                    sprintf('Missing required field "%s".', $field),
                    $record
                );
            }
        }

        foreach ($this->formats as $field => $rule) {
            if (!array_key_exists($field, $record) || $record[$field] === null || $record[$field] === '') {
                continue;
            }

            if (!$this->matchesRule($record[$field], $rule)) {
                throw new MalformedRecordException(
                    sprintf('Field "%s" failed validation rule "%s".', $field, $rule),
                    $record
                );
            }
        }

        return $record;
    }

    /**
     * @param mixed $value
     */
    private function matchesRule($value, string $rule): bool
    {
        switch ($rule) {
            case 'email':
                return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;

            case 'url':
                return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false;

            case 'numeric':
                return is_numeric($value);

            case 'int':
                return filter_var($value, FILTER_VALIDATE_INT) !== false;

            case 'date':
                return is_string($value) && strtotime($value) !== false;

            default:
                if (strlen($rule) >= 2 && $rule[0] === '/') {
                    return is_scalar($value) && preg_match($rule, (string) $value) === 1;
                }

                return false;
        }
    }
}
