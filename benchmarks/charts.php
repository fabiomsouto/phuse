<?php

/*
 * Draws the charts in the README from the results of the benchmarks:
 *
 *   php benchmarks/charts.php
 */

const WIDTH = 720;
const HEIGHT = 320;
const LEFT = 56;
const TOP = 92;
const BOTTOM = 52;

// a fuse has the same color in every chart. the backgrounds are the ones that GitHub uses
const THEMES = [
    'light' => [
        'surface' => '#ffffff', 'ink' => '#1f2328', 'secondary' => '#59636e', 'grid' => '#e4e8ec', 'axis' => '#c8d0d8',
        'ApcuFuse' => '#2a78d6', 'UnsafeAPCFuse' => '#eb6834', 'ApcuFuse, half-open' => '#1baf7a', 'No fuse' => '#898781',
        'band' => '#f2f4f7',
    ],
    'dark' => [
        'surface' => '#0d1117', 'ink' => '#f0f6fc', 'secondary' => '#9198a1', 'grid' => '#21262d', 'axis' => '#3d444d',
        'ApcuFuse' => '#3987e5', 'UnsafeAPCFuse' => '#d95926', 'ApcuFuse, half-open' => '#199e70', 'No fuse' => '#898781',
        'band' => '#161b22',
    ],
];

class Chart
{
    private $theme;
    private $svg = [];
    private $maxX;
    private $maxY;
    private $right;

    public function __construct(array $theme, $title, $subtitle, $maxX, $maxY, $right)
    {
        $this->theme = $theme;
        $this->maxX = $maxX;
        $this->maxY = $maxY;
        // the last x, as some charts need room for labels
        $this->right = WIDTH - $right;
        $this->svg[] = sprintf('<rect width="%d" height="%d" rx="6" fill="%s"/>', WIDTH, HEIGHT, $theme['surface']);
        $this->text(16, 26, $title, 'ink', 'start', 'font-size="15" font-weight="600"');
        $this->text(16, 45, $subtitle, 'secondary');
    }

    public function x($value)
    {
        return LEFT + $value / $this->maxX * ($this->right - LEFT);
    }

    public function y($value)
    {
        return HEIGHT - BOTTOM - $value / $this->maxY * (HEIGHT - TOP - BOTTOM);
    }

    public function text($x, $y, $text, $color = 'secondary', $anchor = 'start', $attributes = 'font-size="12"')
    {
        $this->svg[] = sprintf(
            '<text x="%.1f" y="%.1f" fill="%s" text-anchor="%s" %s>%s</text>',
            $x, $y, $this->theme[$color], $anchor, $attributes, htmlspecialchars($text)
        );
    }

    public function line($x1, $y1, $x2, $y2, $color)
    {
        $this->svg[] = sprintf(
            '<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" stroke="%s" stroke-width="1"/>',
            $x1, $y1, $x2, $y2, $this->theme[$color]
        );
    }

    public function yAxis(array $ticks)
    {
        foreach ($ticks as $value => $label) {
            $y = $this->y((float) $value);
            $this->line(LEFT, $y, $this->right, $y, (float) $value === 0.0 ? 'axis' : 'grid');
            $this->text(LEFT - 8, $y + 4, $label, 'secondary', 'end', 'font-size="12" style="font-variant-numeric: tabular-nums"');
        }
    }

    public function xAxis(array $ticks, $title)
    {
        foreach ($ticks as $value => $label) {
            $this->text($this->x((float) $value), HEIGHT - BOTTOM + 18, $label, 'secondary', 'middle');
        }
        $this->text((LEFT + $this->right) / 2, HEIGHT - 12, $title, 'secondary', 'middle');
    }

    public function band($from, $to, $label)
    {
        $this->svg[] = sprintf(
            '<rect x="%.1f" y="%d" width="%.1f" height="%d" fill="%s"/>',
            $this->x($from), TOP, $this->x($to) - $this->x($from), HEIGHT - TOP - BOTTOM, $this->theme['band']
        );
        $this->text(($this->x($from) + $this->x($to)) / 2, TOP - 7, $label, 'secondary', 'middle');
    }

    public function series(array $points, $color)
    {
        $path = [];
        foreach ($points as $x => $y) {
            $path[] = sprintf('%.1f,%.1f', $this->x((float) $x), $this->y($y));
        }
        $this->svg[] = sprintf(
            '<polyline points="%s" fill="none" stroke="%s" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>',
            implode(' ', $path), $this->theme[$color]
        );
    }

    public function dot($x, $y, $color)
    {
        $this->svg[] = sprintf(
            '<circle cx="%.1f" cy="%.1f" r="4.5" fill="%s" stroke="%s" stroke-width="2"/>',
            $this->x($x), $this->y($y), $this->theme[$color], $this->theme['surface']
        );
    }

    // a column that is square at the baseline, and round at the end
    public function column($left, $width, $value, $color)
    {
        $top = $this->y($value);
        $bottom = $this->y(0);
        $r = min(4, $bottom - $top);
        if ($r > 0) {
            $this->svg[] = sprintf(
                '<path d="M%1$.1f,%2$.1f V%3$.1f Q%1$.1f,%4$.1f %5$.1f,%4$.1f H%6$.1f Q%7$.1f,%4$.1f %7$.1f,%3$.1f V%2$.1f Z" fill="%8$s"/>',
                $left, $bottom, $top + $r, $top, $left + $r, $left + $width - $r, $left + $width, $this->theme[$color]
            );
        }
    }

    public function legend(array $names)
    {
        $x = 16;
        foreach ($names as $name) {
            $this->svg[] = sprintf('<rect x="%d" y="56" width="12" height="4" rx="2" fill="%s"/>', $x, $this->theme[$name]);
            $this->text($x + 18, 62, $name, 'secondary');
            $x += 34 + 7.2 * strlen($name);
        }
    }

    public function save($file, $description)
    {
        file_put_contents($file, sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %2$d" width="%1$d" height="%2$d" role="img" '
            . 'font-family="system-ui, -apple-system, \'Segoe UI\', sans-serif"><title>%3$s</title>' . "\n%4\$s\n</svg>\n",
            WIDTH, HEIGHT, htmlspecialchars($description), implode("\n", $this->svg)
        ));
    }
}

$results = json_decode(file_get_contents(__DIR__ . '/results.json'), true);
$directory = __DIR__ . '/charts';
if (!is_dir($directory)) {
    mkdir($directory);
}

foreach (THEMES as $name => $theme) {
    // the outage
    $outage = $results['outage'];
    $chart = new Chart($theme, 'A dependency goes down for 3 seconds', '95th percentile of the response time, in seconds', 10, 3, 24);
    $chart->band($outage['from'], $outage['to'], 'dependency down');
    $chart->yAxis(['0' => '0', '1' => '1', '2' => '2', '3' => '3']);
    $chart->xAxis(['0' => '0', '2' => '2', '4' => '4', '6' => '6', '8' => '8', '10' => '10'], 'when the request arrived, in seconds');
    $chart->legend(['No fuse', 'ApcuFuse', 'ApcuFuse, half-open']);
    $seconds = function ($ms) {
        return $ms / 1000;
    };
    $without = array_map($seconds, $outage['p95']['No fuse']);
    $with = array_map($seconds, $outage['p95']['ApcuFuse']);
    $chart->series($without, 'No fuse');
    $halfOpen = array_map($seconds, $outage['p95']['ApcuFuse, half-open']);
    $chart->series($with, 'ApcuFuse');
    $chart->series($halfOpen, 'ApcuFuse, half-open');
    $peak = array_keys($without, max($without))[0];
    $chart->dot((float) $peak, $without[$peak], 'No fuse');
    $chart->text($chart->x((float) $peak) + 10, $chart->y($without[$peak]) + 1, sprintf('%.1f s without a fuse', $without[$peak]), 'ink');
    $peak = array_keys($with, max($with))[0];
    $chart->dot((float) $peak, $with[$peak], 'ApcuFuse');
    $chart->text($chart->x((float) $peak) - 10, $chart->y($with[$peak]) - 4, sprintf('%.1f s with a fuse', $with[$peak]), 'ink', 'end');
    // after the fuse blows for the first time, which is the same with and without half-open
    $later = array_filter($halfOpen, function ($time) use ($outage) {
        return $time >= $outage['from'] + 1;
    }, ARRAY_FILTER_USE_KEY);
    $peak = array_keys($later, max($later))[0];
    $chart->dot((float) $peak, $halfOpen[$peak], 'ApcuFuse, half-open');
    // the lines are close together there, so put the label above them, with a leader line
    $labelX = $chart->x((float) $peak) - 14;
    $labelY = $chart->y(0.65);
    $chart->line($labelX + 4, $labelY + 4, $chart->x((float) $peak) - 3, $chart->y($halfOpen[$peak]) - 5, 'secondary');
    $chart->text($labelX, $labelY, sprintf('%.1f s half-open', $halfOpen[$peak]), 'ink', 'end');
    $chart->save("$directory/outage-$name.svg", 'Response time over time, without a fuse, with a fuse, and with a half-open fuse, when a dependency goes down for 3 seconds');

    // the bursts
    $burst = $results['burst'];
    $count = count($burst['ApcuFuse']);
    $chart = new Chart($theme, 'Does a burst of failures blow the fuse?', 'How often 12 processes that melt once each blow a fuse with M = 10', $count, 100, 120);
    $chart->yAxis(['0' => '0%', '25' => '25%', '50' => '50%', '75' => '75%', '100' => '100%']);
    $labels = [];
    foreach (array_keys($burst['ApcuFuse']) as $i => $spread) {
        $labels[(string) ($i + 0.5)] = $spread;
        $center = $chart->x($i + 0.5);
        $chart->column($center - 25, 24, $burst['ApcuFuse'][$spread], 'ApcuFuse');
        $chart->column($center + 1, 24, $burst['UnsafeAPCFuse'][$spread], 'UnsafeAPCFuse');
        $chart->text($center + 13, $chart->y($burst['UnsafeAPCFuse'][$spread]) - 5, round($burst['UnsafeAPCFuse'][$spread]) . '%', 'ink', 'middle');
    }
    $chart->xAxis($labels, 'the melts are spread over');
    $chart->legend(['ApcuFuse', 'UnsafeAPCFuse']);
    $chart->text(WIDTH - 110, $chart->y(100) + 4, 'ApcuFuse: 100%', 'ink');
    $chart->save("$directory/burst-$name.svg", 'How often a burst of melts blows the fuse, by how spread out the melts are. ApcuFuse always blows.');

    // the contention
    $contention = $results['contention'];
    $chart = new Chart($theme, 'What does ok() cost when many processes call it non-stop?', 'Microseconds per call, as seen by each process', 12, 1.5, 168);
    $chart->yAxis(['0' => '0', '0.5' => '0.5', '1' => '1.0', '1.5' => '1.5']);
    $chart->xAxis(['1' => '1', '2' => '2', '4' => '4', '6' => '6', '8' => '8', '10' => '10', '12' => '12'], 'processes');
    $chart->legend(['ApcuFuse', 'UnsafeAPCFuse']);
    foreach (['UnsafeAPCFuse', 'ApcuFuse'] as $fuse) {
        $chart->series($contention[$fuse], $fuse);
        foreach ($contention[$fuse] as $processes => $us) {
            $chart->dot($processes, $us, $fuse);
        }
        $chart->text($chart->x(12) + 12, $chart->y($contention[$fuse][12]) + 4, sprintf('%s %.2f µs', $fuse, $contention[$fuse][12]), 'ink');
    }
    $chart->save("$directory/contention-$name.svg", 'Cost of ok() by how many processes call it non-stop');
}
