<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Audience;
use KramKit\EuPriceHistory\Model\GroupId;
use KramKit\EuPriceHistory\Model\Surface\Scope;
use Magento\Customer\Model\Context;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AudienceTest extends TestCase
{
    #[DataProvider('identities')]
    public function testRequireConsistentStoreMembership(
        bool $on,
        bool $auth,
        int $contextGroup,
        int $sessionGroup,
        int $customerId,
        bool $matches,
        ?int $expected
    ): void {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn(2);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn($on);
        $session = $this->createStub(Session::class);
        $session->method('getCustomerId')->willReturn($customerId);
        $session->method('getCustomerGroupId')->willReturn($sessionGroup);
        $session->method('isLoggedIn')->willReturn($customerId > 0);
        $http = $this->createStub(HttpContext::class);
        $http->method('getValue')->willReturnMap([
            [Context::CONTEXT_AUTH, $auth],
            [Context::CONTEXT_GROUP, $contextGroup],
        ]);
        $membership = $this->createStub(Audience::class);
        $membership->method('allowed')->willReturnMap([[2, 2, 17, $matches]]);
        $scope = new Scope($config, $this->createStub(Manager::class), $http, $session, $membership);
        self::assertSame($expected, $scope->audience($store));
        self::assertFalse($scope->ownsCart(18));
        self::assertFalse($scope->ownsCart(0));
        self::assertSame($customerId === 17, $scope->ownsCart(17));
    }

    public static function identities(): array
    {
        return [
            'guest' => [false, false, 0, 0, 0, false, 0],
            'member' => [true, true, 2, 2, 17, true, 2],
            'disabled' => [false, true, 2, 2, 17, true, null],
            'expired' => [true, true, 2, 2, 0, true, null],
            'session lost' => [true, true, 2, 0, 0, false, null],
            'changed group' => [true, true, 2, 2, 17, false, null],
            'stale group context' => [true, true, 1, 2, 17, true, null],
            'stale guest context' => [true, false, 0, 2, 17, true, null],
            'missing authenticated group' => [true, true, 0, 0, 17, false, null],
        ];
    }

    public function testInvalidValuesCannotFallBackToThePublicGroup(): void
    {
        foreach ([null, true, false, [], '1.0', 0.5, ' 0', '01', '0a', '32000', '4294967296', -1] as $input) {
            try {
                new GroupId($input);
                self::fail('Malformed group accepted.');
            } catch (LocalizedException $error) {
                self::assertStringContainsString('group', $error->getMessage());
            }
        }
        self::assertSame(0, (new GroupId('0'))->value);
        self::assertSame(2, (new GroupId(2))->value);
    }
}
