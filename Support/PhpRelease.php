<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use SimpleXMLElement;
use Throwable;

/**
 * The next planned PHP release: a date and a time slot, typed in on the overview page or read from
 * php.net's news feed. From the start of the slot until some hours after it, the PHP release watch
 * polls every minute instead of every ten, and ignores its daily window.
 *
 * PHP releases are the same for every server, so there is one plan, kept in a file on the local disk.
 */
final class PhpRelease
{
    /** Packages reach the PHP repository after php.net publishes, often hours later, so fast polling runs on this long. */
    public const int FOLLOW_UP_HOURS = 6;

    public const string FEED = 'https://www.php.net/feed.atom';

    private const string FILE = 'server-versions/php-release.json';

    private const string MONTHS = 'January|February|March|April|May|June|July|August|September|October|November|December';

    /**
     * The plan, unless it is over.
     *
     * @return array{date: string, from: string, until: string, timezone: string, source: string, url: ?string, title: ?string}|null
     */
    public static function planned(?CarbonImmutable $now = null): ?array
    {
        $plan = self::state()['plan'];

        if ($plan === null || self::ends($plan)->lessThanOrEqualTo($now ?? CarbonImmutable::now())) {
            return null;
        }

        return $plan;
    }

    /**
     * Whether fast polling runs now.
     */
    public static function active(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now();
        $plan = self::planned($now);

        return $plan !== null && self::starts($plan)->lessThanOrEqualTo($now);
    }

    /**
     * @param  array{date: string, from: string, until: string, timezone: string, source?: string, url?: ?string, title?: ?string}  $plan
     */
    public static function plan(array $plan): void
    {
        $state = self::state();
        $state['plan'] = [
            'date' => $plan['date'],
            'from' => $plan['from'],
            'until' => $plan['until'],
            'timezone' => $plan['timezone'],
            'source' => $plan['source'] ?? 'manual',
            'url' => $plan['url'] ?? null,
            'title' => $plan['title'] ?? null,
        ];
        self::write($state);
    }

    public static function cancel(): void
    {
        $state = self::state();
        $state['plan'] = null;
        self::write($state);
    }

    /**
     * @param  array{date: string, from: string, until: string, timezone: string}  $plan
     */
    public static function starts(array $plan): CarbonImmutable
    {
        return CarbonImmutable::parse($plan['date'].' '.$plan['from'], $plan['timezone']);
    }

    /**
     * When fast polling stops: the end of the slot plus the follow-up hours.
     *
     * @param  array{date: string, from: string, until: string, timezone: string}  $plan
     */
    public static function ends(array $plan): CarbonImmutable
    {
        $until = CarbonImmutable::parse($plan['date'].' '.$plan['until'], $plan['timezone']);

        // A slot such as 23:30–00:30 ends the next day.
        if ($until->lessThanOrEqualTo(self::starts($plan))) {
            $until = $until->addDay();
        }

        return $until->addHours(self::FOLLOW_UP_HOURS);
    }

    /**
     * Reads a date and time slot from announcement text such as
     * "scheduled for Thursday, 17 December 2026, between 14:00 and 14:30 UTC".
     *
     * @return array{date: string, from: string, until: string, timezone: string}|null
     */
    public static function parse(string $text): ?array
    {
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $slot = 'between (\d{1,2}:\d{2}) and (\d{1,2}:\d{2}) (UTC|GMT)';

        if (preg_match('/(\d{1,2}) ('.self::MONTHS.') (\d{4}),? '.$slot.'/i', $text, $m)) {
            [, $day, $month, $year, $from, $until] = $m;
        } elseif (preg_match('/('.self::MONTHS.') (\d{1,2}),? (\d{4}),? '.$slot.'/i', $text, $m)) {
            [, $month, $day, $year, $from, $until] = $m;
        } else {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($day.' '.$month.' '.$year, 'UTC')->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }

        return [
            'date' => $date,
            'from' => str_pad($from, 5, '0', STR_PAD_LEFT),
            'until' => str_pad($until, 5, '0', STR_PAD_LEFT),
            'timezone' => 'UTC',
        ];
    }

    /**
     * Plans the next security release announced on php.net, unless a plan is already running.
     * An announcement is used once, so a cancelled plan stays cancelled.
     *
     * @return array{date: string, from: string, until: string, timezone: string, source: string, url: ?string, title: ?string}|null the new plan
     */
    public static function readFeed(?CarbonImmutable $now = null): ?array
    {
        $now ??= CarbonImmutable::now();

        if (self::planned($now) !== null) {
            return null;
        }

        $xml = @simplexml_load_string(Http::timeout(15)->get(self::FEED)->throw()->body());
        if (! $xml instanceof SimpleXMLElement) {
            return null;
        }

        $state = self::state();
        $found = null;

        foreach ($xml->children('http://www.w3.org/2005/Atom')->entry as $entry) {
            $atom = $entry->children('http://www.w3.org/2005/Atom');
            $id = (string) $atom->id;
            $title = trim((string) $atom->title);

            if (in_array($id, $state['seen'], true) || ! preg_match('/security release/i', $title)) {
                continue;
            }

            $content = $atom->content->asXML();
            $plan = self::parse(html_entity_decode(strip_tags(html_entity_decode($content === false ? '' : $content))));

            if ($plan === null || self::ends($plan)->lessThanOrEqualTo($now)) {
                continue;
            }

            // The feed is newest first; the soonest upcoming release wins.
            if ($found === null || self::starts($plan)->lessThan(self::starts($found))) {
                $found = [...$plan, 'source' => 'php.net', 'url' => $id, 'title' => $title];
            }
        }

        if ($found === null) {
            return null;
        }

        $state['seen'] = array_slice([...$state['seen'], (string) $found['url']], -50);
        $state['plan'] = $found;
        self::write($state);

        return $found;
    }

    /**
     * @return array{plan: array{date: string, from: string, until: string, timezone: string, source: string, url: ?string, title: ?string}|null, seen: array<int, string>}
     */
    private static function state(): array
    {
        $saved = json_decode((string) Storage::disk('local')->get(self::FILE), true);
        $saved = is_array($saved) ? $saved : [];

        return [
            'plan' => is_array($saved['plan'] ?? null) ? $saved['plan'] : null,
            'seen' => array_values(array_map('strval', (array) ($saved['seen'] ?? []))),
        ];
    }

    /**
     * @param  array{plan: array<string, mixed>|null, seen: array<int, string>}  $state
     */
    private static function write(array $state): void
    {
        Storage::disk('local')->put(self::FILE, (string) json_encode($state, JSON_PRETTY_PRINT));
    }
}
