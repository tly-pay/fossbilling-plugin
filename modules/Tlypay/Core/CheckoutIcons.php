<?php

declare(strict_types=1);

namespace Box\Mod\Tlypay\Core;

/**
 * Checkout icons: the options are the catalog of coins TLY Pay supports, then any other mark the
 * Store accepts in Store order, then any other selected mark. Each accepted asset maps to a mark
 * (USDT0 shares the Tether mark). Until the administrator saves a selection it is every mark the
 * Store accepts; a saved selection, which may be empty, is shown exactly as saved, in option order,
 * whether or not the Store accepts its marks.
 */
final class CheckoutIcons
{
    /** Coins TLY Pay supports, in the order the invoice shows their icons. */
    public const CATALOG = ['usdt', 'usdc', 'dai', 'eth', 'btc', 'bnb', 'pol', 'trx', 'ltc'];
    /** Marks with bundled artwork under `assets/images/coins/`; any other mark uses `coin.svg`. */
    public const BUNDLED = [
        'arb', 'base', 'bln', 'bnb', 'btc', 'busd', 'dai', 'doge', 'eth', 'jst', 'link', 'ltc', 'op',
        'pol', 'shib', 'sol', 'sun', 'trx', 'uni', 'usdc', 'usdd', 'usdt', 'wbtc', 'weth',
    ];
    // Symbols that use another asset's mark: USDT0 (Arbitrum One) is Tether USD.
    private const MARKS = ['USDT0' => 'usdt'];

    public static function mark(string $symbol): string
    {
        return self::MARKS[strtoupper($symbol)] ?? strtolower($symbol);
    }

    /**
     * One option per mark, in the order the invoice shows the icons, labelled with the uppercase
     * mark (USDT also stands for USDT0) and flagged with whether the Store accepts it now.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection Selected marks, so each of them stays listed.
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function options(array $assets, array $selection = []): array
    {
        $accepted = self::storeMarks($assets);
        $options = [];
        foreach (array_unique(array_merge(self::CATALOG, $accepted, self::sanitize($selection))) as $mark) {
            $options[] = [
                'mark' => $mark,
                'label' => strtoupper($mark),
                'file' => in_array($mark, self::BUNDLED, true) ? $mark . '.svg' : 'coin.svg',
                'accepted' => in_array($mark, $accepted, true),
            ];
        }
        return $options;
    }

    /**
     * The marks the Store accepts now, in option order: the selection while none was saved, and the
     * one Sync with TLY Pay store saves.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function accepted(array $assets): array
    {
        $accepted = self::storeMarks($assets);
        return array_values(array_intersect(array_unique(array_merge(self::CATALOG, $accepted)), $accepted));
    }

    /**
     * The selection in effect: the saved one, or every accepted mark while none was saved.
     *
     * @param list<string>|null $saved
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function selection(?array $saved, array $assets): array
    {
        return $saved ?? self::accepted($assets);
    }

    /**
     * The icons to show: every selected mark, accepted by the Store or not, in option order.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function shown(array $assets, array $selection): array
    {
        return array_values(array_filter(self::options($assets, $selection),
            static fn(array $option): bool => in_array($option['mark'], $selection, true)));
    }

    /**
     * The labels the coin names sentence lists: those of the icons shown, or of the coins the Store
     * accepts while no icon is selected.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selection
     * @return list<string>
     */
    public static function named(array $assets, array $selection): array
    {
        $labels = array_column(self::shown($assets, $selection), 'label');
        return $labels !== [] ? $labels : array_map('strtoupper', self::accepted($assets));
    }

    /**
     * Lowercase marks of 1 to 32 `[a-z0-9_]` characters, without duplicates; anything else is dropped.
     *
     * @return list<string>
     */
    public static function sanitize(array $marks): array
    {
        $clean = [];
        foreach ($marks as $mark) {
            if (!is_string($mark)) {
                continue;
            }
            $mark = strtolower(trim($mark));
            if (self::valid($mark) && !in_array($mark, $clean, true)) {
                $clean[] = $mark;
            }
        }
        return $clean;
    }

    /**
     * Marks of the payable assets, without duplicates, in Store order. A mark that cannot be saved is
     * skipped; it would also name a file outside the coins directory.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    private static function storeMarks(array $assets): array
    {
        $marks = [];
        foreach ($assets as $asset) {
            $mark = self::mark($asset['symbol']);
            if (self::valid($mark) && !in_array($mark, $marks, true)) {
                $marks[] = $mark;
            }
        }
        return $marks;
    }

    private static function valid(string $mark): bool
    {
        return preg_match('/\A[a-z0-9_]{1,32}\z/D', $mark) === 1;
    }
}
