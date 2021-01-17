<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Transformer;

use DateTimeImmutable;
use Throwable;
use Vendor\StreamEtl\Contract\TransformerInterface;
use Vendor\StreamEtl\Exception\TransformationException;

final class FieldMapperTransformer implements TransformerInterface
{
    /**
     * Field mapping definitions:
     * [
     *   'target_field' => [
     *       'source' => 'old_field',      // optional, defaults to target_field
     *       'type' => 'int',              // optional: int, float, bool, string, datetime
     *       'default' => null,            // optional fallback when missing or empty
     *       'format' => 'Y-m-d H:i:s',    // optional output format for datetime
     *   ]
     * ]
     *
     * @var array<string, array<string, mixed>>
     */
    private array $mappings;

    private bool $keepUnmapped;

    /**
     * @param array<string, array<string, mixed>|string> $mappings
     */
    public function __construct(array $mappings, bool $keepUnmapped = false)
    {
        $normalized = [];

        foreach ($mappings as $target => $definition) {
            if (is_string($definition)) {
                $normalized[$target] = ['source' => $definition];
            } else {
                $normalized[$target] = $definition;
            }
        }

        $this->mappings = $normalized;
        $this->keepUnmapped = $keepUnmapped;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    public function transform(array $record): ?array
    {
        $result = $this->keepUnmapped ? $record : [];
        $consumedSources = [];

        foreach ($this->mappings as $target => $config) {
            $source = isset($config['source']) && is_string($config['source']) ? $config['source'] : $target;
            $consumedSources[] = $source;

            $hasValue = array_key_exists($source, $record) && $record[$source] !== null && $record[$source] !== '';

            if (!$hasValue) {
                $result[$target] = array_key_exists('default', $config) ? $config['default'] : null;
                continue;
            }

            $value = $record[$source];

            if (isset($config['type']) && is_string($config['type'])) {
                $format = isset($config['format']) && is_string($config['format']) ? $config['format'] : null;
                $value = $this->castValue($value, $config['type'], $target, $format);
            }

            $result[$target] = $value;
        }

        if ($this->keepUnmapped) {
            foreach ($consumedSources as $source) {
                if (!array_key_exists($source, $this->mappings)) {
                    unset($result[$source]);
                }
            }
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function castValue($value, string $type, string $field, ?string $format)
    {
        switch (strtolower($type)) {
            case 'int':
            case 'integer':
                if (!is_numeric($value) && !is_bool($value)) {
                    throw new TransformationException(sprintf('Cannot cast field "%s" to int.', $field));
                }

                return (int) $value;

            case 'float':
            case 'double':
                if (!is_numeric($value)) {
                    throw new TransformationException(sprintf('Cannot cast field "%s" to float.', $field));
                }

                return (float) $value;

            case 'bool':
            case 'boolean':
                if (is_bool($value)) {
                    return $value;
                }
                if (is_numeric($value)) {
                    return (int) $value !== 0;
                }
                if (is_string($value)) {
                    $normalized = strtolower(trim($value));
                    if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                        return true;
                    }
                    if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                        return false;
                    }
                }
                throw new TransformationException(sprintf('Cannot cast field "%s" to bool.', $field));

            case 'string':
                if (!is_scalar($value)) {
                    throw new TransformationException(sprintf('Cannot cast non-scalar field "%s" to string.', $field));
                }

                return (string) $value;

            case 'datetime':
                return $this->castDateTime($value, $field, $format);

            default:
                throw new TransformationException(sprintf('Unsupported target cast type "%s" for field "%s".', $type, $field));
        }
    }

    /**
     * @param mixed $value
     * @return DateTimeImmutable|string
     */
    private function castDateTime($value, string $field, ?string $format)
    {
        try {
            if ($value instanceof DateTimeImmutable) {
                $dt = $value;
            } elseif (is_int($value)) {
                $dt = (new DateTimeImmutable())->setTimestamp($value);
            } elseif (is_string($value)) {
                $dt = new DateTimeImmutable($value);
            } else {
                throw new TransformationException(sprintf('Invalid datetime value for field "%s".', $field));
            }
        } catch (TransformationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TransformationException(
                sprintf('Failed parsing datetime for field "%s": %s', $field, $e->getMessage()),
                0,
                $e
            );
        }

        return $format !== null ? $dt->format($format) : $dt;
    }
}
