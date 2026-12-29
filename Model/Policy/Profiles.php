<?php
declare(strict_types=1);

namespace KramKit\EuPriceHistory\Model\Policy;

/** Versioned national rules for public reductions of fixed-quantity retail goods. */
class Profiles
{
    public const VERSION = '1';

    private const MARKETS = [
        'DE' => [
            'timezone' => 'Europe/Berlin',
            'effective_from' => '2022-05-28',
            'exceptions' => ['perishable' => 'perishable_exemption', 'progressive' => 'progressive_lowest'],
            'bases' => ['kg', 'l', 'm', 'm2', 'm3'],
            'sources' => [
                'https://www.gesetze-im-internet.de/pangv_2022/__11.html',
                'https://www.gesetze-im-internet.de/pangv_2022/BJNR492110021.html',
                'https://www.gesetze-im-internet.de/pangv_2022/__5.html',
            ],
        ],
        'FR' => [
            'timezone' => 'Europe/Paris',
            'effective_from' => '2022-05-28',
            'exceptions' => ['perishable' => 'perishable_exemption', 'progressive' => 'progressive_immediate'],
            'bases' => ['kg', 'l', 'm', 'm2', 'm3'],
            'sources' => [
                'https://www.legifrance.gouv.fr/codes/article_lc/LEGIARTI000044549592/2024-10-03',
                'https://www.legifrance.gouv.fr/loda/id/JORFTEXT000000212306',
            ],
        ],
        'PL' => [
            'timezone' => 'Europe/Warsaw',
            'effective_from' => '2023-01-01',
            'exceptions' => ['new_goods' => 'new_goods_lowest', 'perishable' => 'perishable_immediate'],
            'bases' => ['kg', 'l', 'm', 'm2', 'm3', 't', 'item'],
            'sources' => [
                'https://eli.gov.pl/api/acts/DU/2023/168/text.html',
                'https://eli.gov.pl/api/acts/DU/2022/2581/text.html',
                'https://eli.gov.pl/api/acts/DU/2022/2776/text.html',
            ],
        ],
    ];

    /**
     * Resolve an immutable profile by country code and version.
     *
     * @param string $market
     * @param string $version
     * @return array|null
     */
    public function find(string $market, string $version): ?array
    {
        return $version === self::VERSION ? self::MARKETS[$market] ?? null : null;
    }
}
