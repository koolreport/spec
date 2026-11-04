<?php
/**
 * Dates written relative to today, so a report's default period stays right over time.
 *
 * Days (for "date" params, or a one-day range)
 *   today, yesterday, tomorrow, N days|weeks|months|years ago, in N days|weeks|months|years,
 *   start of|end of current|last|next week|month|quarter|year, YYYY-MM-DD (a time after it is ignored)
 * Ranges (for "dateRange" params)
 *   current|this|last|previous|next day|week|month|quarter|year     whole calendar periods
 *   last|next N days|weeks|months|quarters|years                    rolling, today included
 *   year|quarter|month|week to date
 *   any day phrase (a one-day range), "YYYY-MM-DD..YYYY-MM-DD", ["YYYY-MM-DD", "YYYY-MM-DD"]
 *
 * @category  Spec
 * @package   KoolReport
 * @author    KoolPHP Inc <support@koolphp.net>
 * @copyright 2017-2028 KoolPHP Inc
 * @license   MIT License https://www.koolreport.com/license#mit-license
 * @link      https://www.koolphp.net
 */

namespace koolreport\spec;

class RelativeDate
{
    protected static $units = array("day", "week", "month", "quarter", "year");

    /**
     * Today as a date, from options "today" (a fixed anchor for demos and tests) and "timezone"
     *
     * @param array $options SpecReport options
     *
     * @return \DateTime At midnight
     */
    public static function today($options = array())
    {
        $zone = new \DateTimeZone(isset($options["timezone"]) ? $options["timezone"] : date_default_timezone_get());
        $today = new \DateTime(isset($options["today"]) ? $options["today"] : "now", $zone);
        $today->setTime(0, 0, 0);
        return $today;
    }

    /**
     * Resolve a day
     *
     * @param mixed     $value     A day phrase or "YYYY-MM-DD"
     * @param \DateTime $today     Today
     * @param string    $weekStart "monday" or "sunday"
     *
     * @return string|null "YYYY-MM-DD", null when the value is not a day
     */
    public static function day($value, \DateTime $today, $weekStart = "monday")
    {
        if (!is_string($value)) {
            return null;
        }
        $s = strtolower(trim(preg_replace('/\s+/', " ", $value)));
        if (static::isDate($s)) {
            return $s;
        }
        // a date with a time, as date pickers send it: the day
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ t]\d{2}:\d{2}(:\d{2})?$/', $s, $m) && static::isDate($m[1])) {
            return $m[1];
        }
        $offsets = array("today" => 0, "yesterday" => -1, "tomorrow" => 1);
        if (isset($offsets[$s])) {
            return static::format(static::addDays($today, $offsets[$s]));
        }
        if (preg_match('/^(\d+) (day|week|month|year)s? ago$/', $s, $m)) {
            return static::format(static::add($today, $m[2], -(int)$m[1]));
        }
        if (preg_match('/^in (\d+) (day|week|month|year)s?$/', $s, $m)) {
            return static::format(static::add($today, $m[2], (int)$m[1]));
        }
        if (preg_match('/^(start|end) of (.+)$/', $s, $m)) {
            $range = static::period($m[2], $today, $weekStart);
            return $range === null ? null : $range[$m[1]];
        }
        return null;
    }

    /**
     * Resolve a date range
     *
     * @param mixed     $value     A range phrase, a day phrase, "from..to", [from, to] or
     *                             {"start": from, "end": to}
     * @param \DateTime $today     Today
     * @param string    $weekStart "monday" or "sunday"
     *
     * @return array|null array("start" => "YYYY-MM-DD", "end" => "YYYY-MM-DD"), null when not a range
     */
    public static function range($value, \DateTime $today, $weekStart = "monday")
    {
        if (is_array($value)) {
            $from = isset($value["start"]) ? $value["start"] : (isset($value[0]) ? $value[0] : null);
            $to = isset($value["end"]) ? $value["end"] : (isset($value[1]) ? $value[1] : null);
            return static::between($from, $to, $today, $weekStart);
        }
        if (!is_string($value)) {
            return null;
        }
        if (strpos($value, "..") !== false) {
            $parts = explode("..", $value, 2);
            return static::between($parts[0], $parts[1], $today, $weekStart);
        }
        $s = strtolower(trim(preg_replace('/\s+/', " ", $value)));
        $range = static::period($s, $today, $weekStart);
        if ($range !== null) {
            return $range;
        }
        if (preg_match('/^(last|past|next) (\d+) (day|week|month|quarter|year)s?$/', $s, $m) && (int)$m[2] > 0) {
            $n = (int)$m[2];
            if ($m[1] === "next") {
                return array("start" => static::format($today), "end" => static::format(static::addDays(static::add($today, $m[3], $n), -1)));
            }
            return array("start" => static::format(static::addDays(static::add($today, $m[3], -$n), 1)), "end" => static::format($today));
        }
        if (preg_match('/^(year|quarter|month|week) to date$/', $s, $m)) {
            $current = static::period("current " . $m[1], $today, $weekStart);
            return array("start" => $current["start"], "end" => static::format($today));
        }
        $day = static::day($s, $today, $weekStart);
        return $day === null ? null : array("start" => $day, "end" => $day);
    }

    /**
     * A whole calendar period: "current|this|last|previous|next day|week|month|quarter|year"
     */
    protected static function period($s, \DateTime $today, $weekStart)
    {
        if (!preg_match('/^(current|this|last|previous|next) (day|week|month|quarter|year)$/', $s, $m)) {
            return null;
        }
        $shift = array("current" => 0, "this" => 0, "last" => -1, "previous" => -1, "next" => 1);
        $y = (int)$today->format("Y");
        $mo = (int)$today->format("n");
        switch ($m[2]) {
        case "day":
            $start = clone $today;
            break;
        case "week":
            $back = ((int)$today->format("N") - ($weekStart === "sunday" ? 0 : 1)) % 7;
            $start = static::addDays($today, -$back);
            break;
        case "month":
            $start = static::make($y, $mo, 1, $today);
            break;
        case "quarter":
            $start = static::make($y, (int)(($mo - 1) / 3) * 3 + 1, 1, $today);
            break;
        default:
            $start = static::make($y, 1, 1, $today);
        }
        $start = static::add($start, $m[2], $shift[$m[1]]);
        $end = static::addDays(static::add($start, $m[2], 1), -1);
        return array("start" => static::format($start), "end" => static::format($end));
    }

    protected static function between($from, $to, \DateTime $today, $weekStart)
    {
        $start = static::day($from, $today, $weekStart);
        $end = static::day($to, $today, $weekStart);
        if ($start === null || $end === null || $start > $end) {
            return null;
        }
        return array("start" => $start, "end" => $end);
    }

    /**
     * Whether a string is a real calendar date "YYYY-MM-DD"
     */
    public static function isDate($s)
    {
        return is_string($s) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    protected static function make($y, $m, $d, \DateTime $like)
    {
        $date = clone $like;
        $date->setDate($y, $m, $d);
        return $date;
    }

    protected static function addDays(\DateTime $date, $n)
    {
        $result = clone $date;
        $result->modify(($n < 0 ? "-" : "+") . abs($n) . " days");
        return $result;
    }

    /**
     * Add N units. Months, quarters and years keep the day of month where it exists and
     * otherwise take the month's last day (Jan 31 + 1 month = Feb 28/29, never Mar 3).
     */
    protected static function add(\DateTime $date, $unit, $n)
    {
        if ($unit === "day") {
            return static::addDays($date, $n);
        }
        if ($unit === "week") {
            return static::addDays($date, 7 * $n);
        }
        $months = $n * ($unit === "year" ? 12 : ($unit === "quarter" ? 3 : 1));
        $index = (int)$date->format("Y") * 12 + (int)$date->format("n") - 1 + $months;
        $y = (int)floor($index / 12);
        $m = $index - $y * 12 + 1;
        $last = (int)static::make($y, $m, 1, $date)->format("t");
        return static::make($y, $m, min((int)$date->format("j"), $last), $date);
    }

    protected static function format(\DateTime $date)
    {
        return $date->format("Y-m-d");
    }
}
