<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\MalformedRecordException;
use Vendor\StreamEtl\Transformer\CallableTransformer;
use Vendor\StreamEtl\Transformer\FieldMapperTransformer;
use Vendor\StreamEtl\Transformer\FilterTransformer;
use Vendor\StreamEtl\Transformer\ValidationTransformer;

final class TransformersTest extends TestCase
{
    public function testCallableAndFilterTransformers(): void
    {
        $trimmer = new CallableTransformer(static function (array $record): array {
            $record['email'] = strtolower(trim((string) $record['email']));

            return $record;
        });

        $onlyAdults = new FilterTransformer(static fn (array $record): bool => ((int) $record['age']) >= 18);

        $row = $trimmer->transform(['email' => ' ALICE@Example.COM ', 'age' => 21]);
        self::assertNotNull($row);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame($row, $onlyAdults->transform($row));
        self::assertNull($onlyAdults->transform(['email' => 'kid@example.com', 'age' => 15]));
    }

    public function testFieldMapperRenamesCastsAndAppliesDefaults(): void
    {
        $mapper = new FieldMapperTransformer([
            'user_id' => ['source' => 'id', 'type' => 'int'],
            'amount' => ['source' => 'total', 'type' => 'float'],
            'is_active' => ['source' => 'active', 'type' => 'bool'],
            'status' => ['default' => 'pending'],
            'created_at' => ['type' => 'datetime', 'format' => 'Y-m-d'],
        ]);

        $mapped = $mapper->transform([
            'id' => '42',
            'total' => '19.95',
            'active' => 'yes',
            'created_at' => '2021-01-15T10:30:00Z',
        ]);

        self::assertNotNull($mapped);
        self::assertSame(42, $mapped['user_id']);
        self::assertSame(19.95, $mapped['amount']);
        self::assertTrue($mapped['is_active']);
        self::assertSame('pending', $mapped['status']);
        self::assertSame('2021-01-15', $mapped['created_at']);

        $dtMapper = new FieldMapperTransformer([
            'joined' => ['type' => 'datetime'],
        ]);
        $dtResult = $dtMapper->transform(['joined' => '2021-01-17']);
        self::assertNotNull($dtResult);
        self::assertInstanceOf(DateTimeImmutable::class, $dtResult['joined']);
    }

    public function testValidationTransformerThrowsMalformedRecordException(): void
    {
        $validator = new ValidationTransformer(
            ['id', 'email'],
            ['email' => 'email', 'id' => 'int', 'code' => '/^[A-Z]{3}-\d{2}$/']
        );

        $valid = ['id' => '10', 'email' => 'user@example.com', 'code' => 'ABC-12'];
        self::assertSame($valid, $validator->transform($valid));

        $this->expectException(MalformedRecordException::class);
        $validator->transform(['id' => '10', 'email' => 'not-an-email']);
    }
}
