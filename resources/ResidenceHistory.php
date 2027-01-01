<?php

declare(strict_types=1);

namespace PottsNet\HistoricalFacts;

/**
 * A conservative residence timeline built from viewer-visible, dated facts.
 * Day numbers are absolute Julian days (not dates in the Julian calendar).
 */
final class ResidenceHistory
{
    /** Resolve only explicit country names in the outermost place component. */
    public static function country(string $place): ?string
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $place)), static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            return null;
        }

        $aliases = [
            'AH' => ['austro-hungarian empire', 'austria-hungary'],
            'AT' => ['austria', 'österreich', 'osterreich'],
            'AU' => ['australia', 'commonwealth of australia', 'new south wales', 'south australia', 'western australia', 'queensland', 'tasmania', 'van diemen’s land', "van diemen's land"],
            'CA' => ['canada'],
            'CN' => ['china', 'people’s republic of china', "people's republic of china"],
            'CZ' => ['czechia', 'czech republic', 'czech lands', 'česko', 'česká republika'],
            'DE' => ['germany', 'deutschland', 'federal republic of germany'],
            'ENG' => ['england'],
            'FR' => ['france'],
            'GB' => ['united kingdom', 'united kingdom of great britain and northern ireland', 'great britain', 'britain', 'uk', 'u.k.', 'northern ireland'],
            'GR' => ['greece', 'hellas', 'ελλάδα'],
            'HU' => ['hungary', 'magyarország'],
            'IE' => ['ireland', 'republic of ireland', 'irish free state', 'éire', 'eire', 'éirinn'],
            'IN' => ['india'],
            'IT' => ['italy', 'italia'],
            'MT' => ['malta'],
            'NL' => ['netherlands', 'the netherlands', 'nederland', 'holland'],
            'NZ' => ['new zealand', 'aotearoa', 'aotearoa new zealand'],
            'PL' => ['poland', 'polska'],
            'SCT' => ['scotland'],
            'SK' => ['slovakia', 'slovensko', 'slovak republic'],
            'US' => ['united states', 'united states of america', 'usa', 'u.s.a.', 'u.s.', 'us'],
            'WLS' => ['wales', 'cymru'],
            'ZA' => ['south africa', 'republic of south africa', 'suid-afrika'],
            'BE' => ['belgium', 'belgië', 'belgique'],
            'CH' => ['switzerland', 'schweiz', 'suisse', 'svizzera'],
            'DK' => ['denmark', 'danmark'],
            'ES' => ['spain', 'españa'],
            'FI' => ['finland', 'suomi'],
            'NO' => ['norway', 'norge'],
            'PT' => ['portugal'],
            'SE' => ['sweden', 'sverige'],
            'IS' => ['iceland', 'ísland'],
            'RU' => ['russia', 'russian federation', 'россия'],
            'UA' => ['ukraine', 'україна'],
            'JP' => ['japan', '日本'],
            'AR' => ['argentina'],
            'BR' => ['brazil', 'brasil'],
            'CL' => ['chile'],
            'MX' => ['mexico', 'méxico'],
            'SG' => ['singapore'],
            'PH' => ['philippines', 'the philippines'],
            'MY' => ['malaysia'],
            'ID' => ['indonesia'],
            'HK' => ['hong kong'],
        ];

        $normalise = static fn (string $value): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value), 'UTF-8');
        $outer = $normalise($parts[count($parts) - 1]);
        foreach ($aliases as $country => $names) {
            if (in_array($outer, $names, true)) {
                // Preserve the UK home nation when the hierarchy includes it.
                if ($country === 'GB' && count($parts) > 1) {
                    $inner = $normalise($parts[count($parts) - 2]);
                    foreach (['ENG', 'SCT', 'WLS'] as $home) {
                        if (in_array($inner, $aliases[$home], true)) {
                            return $home;
                        }
                    }
                }
                return $country;
            }
        }

        return null;
    }

    /** @return ?string Region code, including versioned Gramps collections. */
    public static function collectionRegion(string $code): ?string
    {
        return preg_match('/^[a-z]{2}_([A-Z]{2,3})(?:_data_v\d+_\d+)?$/D', $code, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @param list<array{start:int,end:int,country:?string,tag:string}> $evidence
     * @return list<array{start:int,end:int,country:string}>
     *
     * Changed residence starts on an exact date, or after the last possible day
     * of a partial/range date. Overlapping contradictory evidence leaves a gap.
     * Emigration indicates departure only; it never guesses the destination.
     */
    public static function periods(array $evidence, int $lifeEnd): array
    {
        $evidence = array_values(array_filter($evidence, static fn (array $e): bool => $e['start'] > 0 && $e['end'] >= $e['start'] && $e['start'] <= $lifeEnd));
        usort($evidence, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);

        $groups = [];
        foreach ($evidence as $event) {
            $last = count($groups) - 1;
            if ($last >= 0 && $event['start'] <= $groups[$last]['end']) {
                $groups[$last]['end'] = max($groups[$last]['end'], $event['end']);
                $groups[$last]['events'][] = $event;
            } else {
                $groups[] = ['start' => $event['start'], 'end' => $event['end'], 'events' => [$event]];
            }
        }

        $periods = [];
        $country = null;
        $from = null;

        foreach ($groups as $group) {
            $countries = [];
            $departureCountries = [];
            $departed = false;
            $unknown = false;
            $arrived = [];
            foreach ($group['events'] as $event) {
                if ($event['tag'] === 'EMIG') {
                    $departed = true;
                    $departureCountries[] = $event['country'];
                    continue;
                }
                if ($event['country'] === null) {
                    $unknown = true;
                    continue;
                }
                $countries[$event['country']] = true;
                if ($event['tag'] === 'IMMI') {
                    $arrived[$event['country']] = true;
                }
            }

            $next = null;
            if (count($countries) === 1 && !$unknown && !$departed) {
                $next = array_key_first($countries);
            } elseif (count($countries) === 1 && !$unknown && $departed
                && count($arrived) === 1) {
                $destination = array_key_first($arrived);
                // A same-day pair establishes the destination. A partial-date
                // pair also works when every recorded departure is explicitly
                // from a different country; leave the whole uncertain gap open.
                if ($group['start'] === $group['end']
                    || !array_filter($departureCountries, static fn (?string $origin): bool => $origin === null || $origin === $destination)) {
                    $next = $destination;
                }
            }

            if ($country !== null && $next === $country) {
                continue;
            }

            if ($country !== null && $from !== null && $from < $group['start']) {
                $periods[] = ['start' => $from, 'end' => min($lifeEnd, $group['start'] - 1), 'country' => $country];
            }

            $country = $next;
            // Birth is a starting observation, not a change of country:
            // show it from the earliest recorded birth day when unopposed.
            $onlyBirth = count($group['events']) === 1 && $group['events'][0]['tag'] === 'BIRT';
            $from = $next !== null
                ? ($group['start'] === $group['end'] || $onlyBirth ? $group['start'] : $group['end'] + 1)
                : null;
        }

        if ($country !== null && $from !== null && $from <= $lifeEnd) {
            $periods[] = ['start' => $from, 'end' => $lifeEnd, 'country' => $country];
        }

        return $periods;
    }

    public static function regionMatches(string $country, string $region): bool
    {
        return $country === $region || ($region === 'GB' && in_array($country, ['ENG', 'SCT', 'WLS'], true));
    }

    /** Does the entire recorded start-date interval fit one relevant period? */
    public static function matches(array $periods, string $region, int $start, int $end): bool
    {
        if ($start <= 0 || $end < $start) {
            return false;
        }

        foreach ($periods as $period) {
            if (self::regionMatches($period['country'], $region) && $period['start'] <= $start && $period['end'] >= $end) {
                return true;
            }
        }

        return false;
    }
}
