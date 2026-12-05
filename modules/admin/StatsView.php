<?php

declare(strict_types=1);

namespace Modules\Admin;

/**
 * Formatting and charts for the visitor stats on the dashboard.
 *
 * Charts are plain HTML (so axis text stays readable at any width) plus one
 * SVG polyline for a line series, stretched to the plot with a non-scaling
 * 2px stroke. Each day/hour is a hover target carrying its numbers in data-*
 * attributes for the tooltip in admin.js; the same numbers are in a table
 * under the chart. Every piece of text is escaped here.
 */
final class StatsView
{
    /** 1,284 / 12.9K / 3.4M */
    public static function count(int $n): string
    {
        return match (true) {
            $n >= 1_000_000 => rtrim(rtrim(number_format($n / 1_000_000, 1), '0'), '.') . 'M',
            $n >= 10_000 => rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'K',
            default => number_format($n),
        };
    }

    /** 45s, 3m 05s, 1h 02m; an en dash when there is no data. */
    public static function duration(?int $ms): string
    {
        if ($ms === null) {
            return '–';
        }
        $s = (int) round($ms / 1000);

        return match (true) {
            $s < 60 => $s . 's',
            $s < 3600 => intdiv($s, 60) . 'm ' . sprintf('%02d', $s % 60) . 's',
            default => intdiv($s, 3600) . 'h ' . sprintf('%02d', intdiv($s % 3600, 60)) . 'm',
        };
    }

    public static function percent(?float $ratio): string
    {
        return $ratio === null ? '–' : round($ratio * 100) . '%';
    }

    /**
     * Change against the previous period, or null when there is nothing to
     * compare with. "good" says whether the change is good news.
     *
     * @return array{text: string, up: bool, good: bool}|null
     */
    public static function delta(float|int|null $now, float|int|null $before, bool $upIsGood = true): ?array
    {
        if ($now === null || $before === null || $before == 0) {
            return null;
        }
        $change = ($now - $before) / $before;
        if (abs($change) < 0.005) {
            return ['text' => '0%', 'up' => true, 'good' => true];
        }

        return [
            'text' => ($change > 0 ? '+' : '−') . round(abs($change) * 100) . '%',
            'up' => $change > 0,
            'good' => ($change > 0) === $upIsGood,
        ];
    }

    /**
     * Visitors (line) over pageviews (columns), per day or per hour.
     *
     * @param list<array{key: string, visitors: ?int, views: ?int}> $series  from Report::series(); null = not yet
     */
    public static function trafficChart(array $series, bool $hourly): string
    {
        $n = count($series);
        $points = [];
        foreach ($series as $i => $point) {
            [$label, $tick] = $hourly ? self::hourLabels((int) $point['key']) : self::dayLabels($point['key'], $i, $n);
            $points[] = ['label' => $label, 'tick' => $tick, 'column' => $point['views'], 'line' => $point['visitors']];
        }

        return self::chart($points, 'Pageviews', 'Visitors', $hourly ? 'Visitors and pageviews by hour today' : 'Visitors and pageviews per day');
    }

    /** Pageviews by hour of the day. @param list<int> $hours */
    public static function hoursChart(array $hours): string
    {
        $points = [];
        foreach ($hours as $hour => $views) {
            [$label, $tick] = self::hourLabels($hour);
            $points[] = ['label' => $label, 'tick' => $tick, 'column' => $views, 'line' => null];
        }

        return self::chart($points, 'Pageviews', null, 'Pageviews by hour of the day');
    }

    /** Clean axis maximum and step: 4 steps of 1, 2 or 5 × 10^k. @return array{0: int, 1: int} */
    public static function scale(int $max): array
    {
        $raw = max(1, $max) / 4;
        $magnitude = 10 ** (int) floor(log10($raw));
        foreach ([1, 2, 5, 10] as $m) {
            if ($m * $magnitude >= $raw) {
                $step = (int) max(1, $m * $magnitude);
                return [$step * 4, $step];
            }
        }

        return [(int) ceil($raw) * 4, (int) ceil($raw)]; // unreachable
    }

    /** @param list<array{label: string, tick: string, column: ?int, line: ?int}> $points  a null column is a time still to come */
    private static function chart(array $points, string $columnName, ?string $lineName, string $title): string
    {
        $n = max(1, count($points));
        $max = 0;
        foreach ($points as $p) {
            $max = max($max, $p['column'] ?? 0, $p['line'] ?? 0);
        }
        [$top, $step] = self::scale($max);
        $pct = static fn (int $v): string => rtrim(rtrim(number_format($v / $top * 100, 3, '.', ''), '0'), '.');

        $html = '<figure class="chart" aria-label="' . e($title) . '">';
        $html .= '<div class="chart-plot" style="--bands: ' . $n . '">';

        $html .= '<div class="chart-grid" aria-hidden="true">';
        for ($k = 0; $k <= 4; $k++) {
            $html .= '<span class="chart-gridline" style="bottom: ' . ($k * 25) . '%"><b>' . e(self::count($k * $step)) . '</b></span>';
        }
        $html .= '</div>';

        $html .= '<div class="chart-bands">';
        foreach ($points as $p) {
            if ($p['column'] === null) {
                $html .= '<div class="chart-band is-future"></div>';
                continue;
            }
            $tip = [[$columnName, $p['column'], 'column']];
            if ($lineName !== null) {
                array_unshift($tip, [$lineName, (int) $p['line'], 'line']);
            }
            $html .= '<div class="chart-band" data-tip-label="' . e($p['label']) . '" data-tip="' . e((string) json_encode($tip)) . '">'
                . ($p['column'] > 0 ? '<span class="chart-column" style="height: ' . $pct($p['column']) . '%"></span>' : '')
                . '</div>';
        }
        $html .= '</div>';

        if ($lineName !== null) {
            $coords = [];
            $lastIndex = 0;
            foreach ($points as $i => $p) {
                if ($p['line'] !== null) {
                    $coords[] = ($i + 0.5) . ',' . (100 - (float) $pct($p['line']));
                    $lastIndex = $i;
                }
            }
            $html .= '<svg class="chart-line" viewBox="0 0 ' . $n . ' 100" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
                . '<polyline points="' . implode(' ', $coords) . '" vector-effect="non-scaling-stroke"/></svg>';
            $html .= '<span class="chart-dot" aria-hidden="true" style="left: ' . round(($lastIndex + 0.5) / $n * 100, 3) . '%; bottom: '
                . $pct((int) $points[$lastIndex]['line']) . '%"></span>';
        }
        $html .= '</div>';

        $html .= '<div class="chart-x" aria-hidden="true" style="--bands: ' . $n . '">';
        foreach ($points as $i => $p) {
            if ($p['tick'] !== '') {
                $html .= '<span style="left: ' . round(($i + 0.5) / $n * 100, 3) . '%">' . e($p['tick']) . '</span>';
            }
        }
        $html .= '</div>';

        // Two series get a legend; a single series is named by the card's heading.
        if ($lineName !== null) {
            $html .= '<figcaption class="chart-legend">'
                . '<span><i class="key key-line"></i>' . e($lineName) . '</span>'
                . '<span><i class="key key-column"></i>' . e($columnName) . '</span>'
                . '</figcaption>';
        }
        $html .= '</figure>';

        return $html;
    }

    /** Tooltip label and axis tick for a day; ticks are thinned so they never collide. @return array{0: string, 1: string} */
    private static function dayLabels(string $key, int $i, int $n): array
    {
        $day = new \DateTimeImmutable($key);
        if ($n > 120) {
            $tick = $day->format('j') === '1' ? $day->format('M') : '';
        } else {
            $every = (int) ceil($n / 6);
            $tick = ($n - 1 - $i) % $every === 0 ? $day->format('M j') : '';
        }

        return [$day->format('D, M j'), $tick];
    }

    /** @return array{0: string, 1: string} */
    private static function hourLabels(int $hour): array
    {
        $name = static fn (int $h): string => ($h % 12 === 0 ? 12 : $h % 12) . ($h < 12 || $h === 24 ? ' AM' : ' PM');

        return [$name($hour) . '–' . $name($hour + 1), $hour % 6 === 0 ? $name($hour) : ''];
    }
}
