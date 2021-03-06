<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vendor\StreamEtl\Exception\MalformedRecordException;
use Vendor\StreamEtl\Schema\FieldRule;
use Vendor\StreamEtl\Schema\SchemaValidator;

final class SchemaValidatorTest extends TestCase
{
    public function testSanitizesAndValidatesProductionRecords(): void
    {
        $schema = new SchemaValidator([
            'sku' => FieldRule::create()->required()->regex('/^[A-Z]{3}-\d{4}$/'),
            'status' => FieldRule::create()->required()->enum(['paid', 'pending', 'refunded']),
            'price' => FieldRule::create()->required()->normalizeCurrency()->min(0.01)->max(10000),
            'created_on' => FieldRule::create()->required()->dateFormat('Y-m-d'),
            'notes' => FieldRule::create()->nullable()->max(50),
        ]);

        $cleaned = $schema->transform([
            'sku' => "  ABC-1042\0 ",
            'status' => ' paid ',
            'price' => ' $1,250.75 ',
            'created_on' => '2021-03-05',
            'notes' => "  Priority\0 shipment ",
        ]);

        self::assertNotNull($cleaned);
        self::assertSame('ABC-1042', $cleaned['sku']);
        self::assertSame('paid', $cleaned['status']);
        self::assertSame('1250.75', $cleaned['price']);
        self::assertSame('2021-03-05', $cleaned['created_on']);
        self::assertSame('Priority shipment', $cleaned['notes']);
    }

    public function testNormalizesEuropeanCommaDecimals(): void
    {
        $schema = new SchemaValidator([
            'amount' => ['required' => true, 'normalize_currency' => true, 'min' => 10, 'max' => 5000],
        ]);

        $result = $schema->transform(['amount' => '€ 1.499,95']);

        self::assertNotNull($result);
        self::assertSame('1499.95', $result['amount']);
    }

    public function testRejectsInvalidDateCalendarOverflow(): void
    {
        $schema = new SchemaValidator([
            'date' => FieldRule::create()->required()->dateFormat('Y-m-d'),
        ]);

        $this->expectException(MalformedRecordException::class);
        $schema->transform(['date' => '2021-02-30']);
    }

    public function testRejectsOutOfRangeValues(): void
    {
        $schema = new SchemaValidator([
            'quantity' => FieldRule::create()->required()->min(1)->max(100),
        ]);

        $this->expectException(MalformedRecordException::class);
        $schema->transform(['quantity' => '150']);
    }
}
