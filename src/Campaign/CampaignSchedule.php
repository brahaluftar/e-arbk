<?php
declare(strict_types=1);

namespace App\Campaign;

use DateTimeImmutable;
use DateTimeZone;

/** When and how much a campaign may send: pure rules, no database. */
final class CampaignSchedule
{
    public const TIMEZONE = 'Europe/Belgrade';

    /**
     * How many e-mails may go out in this minute.
     * @param array{status_code:string,daily_limit:int|string,per_minute:int|string,window_start_hour:int|string,window_end_hour:int|string,send_dates:?string,send_weekdays_from:?string} $campaign
     */
    public static function allowance(array $campaign, DateTimeImmutable $now, int $sentToday): int
    {
        if ($campaign['status_code'] !== 'RUNNING') return 0;
        $local = $now->setTimezone(new DateTimeZone(self::TIMEZONE));
        $hour = (int) $local->format('G');
        if ($hour < (int) $campaign['window_start_hour'] || $hour >= (int) $campaign['window_end_hour']) return 0;
        if (!self::isSendDay($campaign, $local)) return 0;
        return max(0, min((int) $campaign['per_minute'], (int) $campaign['daily_limit'] - $sentToday));
    }

    /** A listed date, or a weekday (Mon–Fri) from send_weekdays_from on; with neither set, every day. */
    public static function isSendDay(array $campaign, DateTimeImmutable $local): bool
    {
        $dates = self::dates((string) ($campaign['send_dates'] ?? ''));
        $from = trim((string) ($campaign['send_weekdays_from'] ?? ''));
        if ($dates === [] && $from === '') return true;
        $day = $local->format('Y-m-d');
        if (in_array($day, $dates, true)) return true;
        return $from !== '' && $day >= substr($from, 0, 10) && (int) $local->format('N') <= 5;
    }

    /** @return list<string> valid Y-m-d dates from a comma/space separated list */
    public static function dates(string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', trim($list)) ?: [] as $d) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if ($parsed !== false && $parsed->format('Y-m-d') === $d) $out[] = $d;
        }
        return array_values(array_unique($out));
    }

    /** Start of today (local) as a UTC 'Y-m-d H:i:s' string, for counting today's e-mails. */
    public static function startOfTodayUtc(DateTimeImmutable $now): string
    {
        $local = $now->setTimezone(new DateTimeZone(self::TIMEZONE))->setTime(0, 0);
        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Stop the campaign when permanent bounces exceed the limit (checked once at least 100 e-mails went out). */
    public static function tooManyBounces(int $sent, int $hardBounces, float $percent): bool
    {
        return $sent >= 100 && $hardBounces * 100 > $percent * $sent;
    }
}
