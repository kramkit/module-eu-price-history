<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Capture;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\EuPriceHistory\Model\Capture\CartRules;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Rule\Condition\Combine;
use Magento\SalesRule\Model\Rule\Condition\Product\Combine as ProductCombine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartRulesTest extends TestCase
{
    private const UNCONDITIONAL = [
        'rule_id' => '7',
        'simple_action' => Rule::BY_PERCENT_ACTION,
        'discount_amount' => '10.0000',
        'discount_qty' => null,
        'discount_step' => '0',
        'apply_to_shipping' => '0',
        'simple_free_shipping' => null,
        'uses_per_customer' => '0',
        'uses_per_coupon' => '0',
        'conditions_serialized' => null,
        'actions_serialized' => null,
    ];

    public function testReadsOneNativeGuestNoCouponStackForTheObservation(): void
    {
        $conditions = json_encode(['type' => Combine::class, 'aggregator' => 'all', 'value' => 1], JSON_THROW_ON_ERROR);
        $actions = json_encode(['type' => ProductCombine::class, 'conditions' => []], JSON_THROW_ON_ERROR);
        $rules = $this->rules([
            array_replace(self::UNCONDITIONAL, ['conditions_serialized' => $conditions, 'actions_serialized' => $actions]),
            array_replace(self::UNCONDITIONAL, ['rule_id' => '9', 'simple_action' => Rule::BY_FIXED_ACTION]),
            array_replace(self::UNCONDITIONAL, ['rule_id' => '5', 'simple_action' => Rule::CART_FIXED_ACTION]),
        ]);

        self::assertSame([7, 9, 5], $rules->eligible(3, '2026-12-29'));
    }

    public function testEmptyGuestRuleStackLeavesCaptureEligible(): void
    {
        self::assertSame([], $this->rules([])->eligible(3, '2026-12-29'));
    }

    public function testFastPathChecksForAnyNativeGuestRuleOnTheCurrentDate(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('reset')->with(Select::COLUMNS)->willReturnSelf();
        $select->expects(self::once())->method('columns')->with(self::callback(
            static fn(\Zend_Db_Expr $column) => (string)$column === '1'
        ))->willReturnSelf();
        $select->expects(self::once())->method('limit')->with(1)->willReturnSelf();
        $rules = new CartRules(
            $this->createStub(ResourceConnection::class),
            $this->collection($select, null),
            $this->createStub(TimezoneInterface::class)
        );

        self::assertSame($select, $rules->exists(3));
    }

    #[DataProvider('unsupportedRules')]
    public function testHoldsWhenAnyEffectiveGuestRuleHasUncertainEligibility(array $changes): void
    {
        $rules = $this->rules([self::UNCONDITIONAL, array_replace(self::UNCONDITIONAL, ['rule_id' => '9'], $changes)]);

        self::assertNull($rules->eligible(3, '2026-12-29'));
    }

    public static function unsupportedRules(): iterable
    {
        yield 'buy X get Y' => [['simple_action' => Rule::BUY_X_GET_Y_ACTION]];
        yield 'quantity step larger than one' => [['discount_step' => '2']];
        yield 'fractional maximum quantity' => [['discount_qty' => '0.5000']];
        yield 'no monetary saving' => [['discount_amount' => '0.0000']];
        yield 'shipping discount' => [['apply_to_shipping' => '1']];
        yield 'free shipping' => [['simple_free_shipping' => '1']];
        yield 'shopper usage limit' => [['uses_per_customer' => '2']];
        yield 'coupon usage limit' => [['uses_per_coupon' => '2']];
        yield 'malformed rule tree' => [['conditions_serialized' => '{']];
        yield 'non-native root' => [['actions_serialized' => '{"type":"Vendor\\\\Module\\\\Condition"}']];
        yield 'checkout condition' => [['conditions_serialized' => json_encode([
            'type' => Combine::class, 'conditions' => [['attribute' => 'base_subtotal', 'value' => 100]],
        ], JSON_THROW_ON_ERROR)]];
        yield 'item condition' => [['actions_serialized' => json_encode([
            'type' => ProductCombine::class, 'conditions' => [['attribute' => 'sku', 'value' => 'Zürich-01']],
        ], JSON_THROW_ON_ERROR)]];
    }

    public function testRuleStackReadIsBounded(): void
    {
        $rules = $this->rules(array_fill(0, 65, self::UNCONDITIONAL));

        self::assertNull($rules->eligible(3, '2026-12-29'));
    }

    public function testUsesStoreLocalDateAtDatabaseObservation(): void
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->expects(self::once())->method('scopeDate')->with(
            2,
            new DateTimeImmutable('2026-12-28 23:30:00', new DateTimeZone('UTC')),
            true
        )->willReturn(new \DateTime('2026-12-29 00:30:00', new DateTimeZone('Europe/Berlin')));
        $rules = new CartRules(
            $this->createStub(ResourceConnection::class),
            $this->createStub(CollectionFactory::class),
            $timezone
        );

        self::assertSame('2026-12-29', $rules->date(2, '2026-12-28 23:30:00'));
    }

    private function rules(array $rows): CartRules
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('limit')->with(65)->willReturnSelf();
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('fetchAll')->with($select)->willReturn($rows);
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);

        return new CartRules($resource, $this->collection($select, '2026-12-29'), $this->createStub(TimezoneInterface::class));
    }

    private function collection(Select $select, ?string $date): CollectionFactory
    {
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::once())->method('setValidationFilter')->with(3, 0, '', $date)->willReturnSelf();
        $collection->expects(self::once())->method('getSelect')->willReturn($select);
        $factory = $this->createStub(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        return $factory;
    }
}
