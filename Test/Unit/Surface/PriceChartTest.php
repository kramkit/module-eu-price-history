<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Test\Unit\Surface;

use KramKit\EuPriceHistory\Model\Input;
use KramKit\EuPriceHistory\Model\Policy\Profiles;
use KramKit\EuPriceHistory\Model\Policy\Rules;
use KramKit\EuPriceHistory\Model\Reduction;
use KramKit\EuPriceHistory\Model\Surface\PriceChart;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PriceChartTest extends TestCase
{
    private const FROM = '2026-10-04 08:00:00';
    private const UNTIL = '2026-11-03 09:00:00';
    private const PRICE_CHANGE = '2026-10-21 10:30:00';

    public function testProjectionClipsTheCivilWindowAndCoalescesIdenticalPrices(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::never())->method('isSetFlag');
        $chart = $this->chart($config)->project($this->decision());

        self::assertSame([
            'timezone' => 'Europe/Paris',
            'steps' => [
                [strtotime(self::FROM . ' UTC'), '85.0000'],
                [strtotime(self::PRICE_CHANGE . ' UTC'), '75.2500'],
            ],
        ], $chart);
    }

    public static function invalidDecisions(): iterable
    {
        yield 'unsupported' => [['status' => 'understated']];
        yield 'progressive' => [['policy_rule' => 'progressive_lowest']];
        yield 'missing day' => [['from_utc' => '2026-10-05 08:00:00']];
        yield 'incorrect civil offset' => [['from_utc' => '2026-10-04 09:00:00']];
        yield 'nonexistent date' => [['from_utc' => '2026-09-31 08:00:00']];
        yield 'prior outside the chart' => [['prior_price' => '60.0000']];
        yield 'prior above a step' => [['prior_price' => '85.0000']];
    }

    #[DataProvider('invalidDecisions')]
    public function testChartRequiresASupportedStandardDecision(array $changes): void
    {
        $chart = $this->chart($this->createStub(ScopeConfigInterface::class));
        self::assertNull($chart->project($changes + $this->decision()));
    }

    public function testChartIsOmittedWhenTheSeriesWouldLosePriceChanges(): void
    {
        $chart = $this->chart($this->createStub(ScopeConfigInterface::class));
        $decision = $this->decision();
        $start = strtotime(self::FROM . ' UTC');
        $rows = [];
        for ($i = 0; $i < 48; ++$i) {
            $rows[] = $this->interval(
                gmdate('Y-m-d H:i:s', $start + $i * 3600),
                gmdate('Y-m-d H:i:s', $start + ($i + 1) * 3600),
                $i % 2 === 0 ? '80' : '75.25'
            );
        }
        $rows[47]['until_utc'] = self::UNTIL;
        self::assertCount(48, $chart->project(['intervals' => $rows] + $decision)['steps']);

        $rows[47]['until_utc'] = '2026-10-08 09:20:00';
        $rows[] = $this->interval('2026-10-08 09:20:00', self::UNTIL, '85');
        self::assertNull($chart->project(['intervals' => $rows] + $decision));
    }

    public function testGapOrOverlapSuppressesTheSeriesEvenForSupportedStatus(): void
    {
        $chart = $this->chart($this->createStub(ScopeConfigInterface::class));
        $decision = $this->decision();
        $decision['intervals'][1]['until_utc'] = '2026-10-21 10:29:59';
        self::assertNull($chart->project($decision));
        $decision['intervals'][1]['until_utc'] = '2026-10-21 10:30:01';
        self::assertNull($chart->project($decision));
    }

    public function testDisplayUsesAnAllowlistAndWithholdsCodeBasedAndMalformedSeries(): void
    {
        $chart = $this->chart($this->createStub(ScopeConfigInterface::class));
        $decision = $this->decision();
        $projection = [
            'rule' => 'lowest_30_days', 'code' => '', 'from_utc' => self::FROM, 'until_utc' => self::UNTIL,
            'price_chart' => $chart->project($decision),
        ];
        $steps = $projection['price_chart']['steps'];
        $projection['price_chart']['source'] = 'ERP-347';
        $projection['price_chart']['steps'][1][] = 'import-409';

        self::assertSame([
            'timezone' => 'Europe/Paris',
            'steps' => $steps,
            'ends' => strtotime(self::UNTIL . ' UTC'),
        ], $chart->display($projection));
        self::assertNull($chart->display(['code' => 'PROMO'] + $projection));
        self::assertNull($chart->display(['rule' => 'new_goods_lowest'] + $projection));
        $projection['price_chart']['steps'][1][0] = strtotime(self::UNTIL . ' UTC');
        self::assertNull($chart->display($projection));
    }

    private function decision(): array
    {
        return [
            'status' => 'supported', 'policy_rule' => 'lowest_30_days',
            'policy_market' => 'FR', 'policy_version' => Profiles::VERSION,
            'from_utc' => self::FROM, 'until_utc' => self::UNTIL, 'prior_price' => '75.25',
            'intervals' => [
                $this->interval('2026-10-01 10:00:00', '2026-10-11 10:00:00', '85.0000'),
                $this->interval('2026-10-11 10:00:00', self::PRICE_CHANGE, '85'),
                $this->interval(self::PRICE_CHANGE, '2026-11-09 09:00:00', '75.25'),
            ],
        ];
    }

    private function interval(string $from, string $until, string $price): array
    {
        return ['from_utc' => $from, 'until_utc' => $until, 'gross_price' => $price, 'source' => 'ERP-347'];
    }

    private function chart(ScopeConfigInterface $config): PriceChart
    {
        $input = new Input();
        $profiles = new Profiles();
        return new PriceChart($config, $profiles, new Rules($input, new Reduction($input), $profiles));
    }
}
