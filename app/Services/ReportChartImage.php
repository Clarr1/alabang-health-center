<?php

namespace App\Services;

class ReportChartImage
{
    private const COLORS = ['#a8dcf0', '#f4a5c4', '#99cbb9', '#c4b5da', '#ebc78a', '#b7c4d7'];

    /**
     * @param  array{type: string, labels: array<int, string>, datasets: array<int, array{label: string, data: array<int, int>}>, horizontal: bool}  $chart
     */
    public function dataUri(array $chart): string
    {
        $content = $chart['type'] === 'doughnut' ? $this->doughnut($chart) : $this->cartesian($chart);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1000" height="420" viewBox="0 0 1000 420"><rect width="1000" height="420" fill="#ffffff"/>'.$content.'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @param array<string, mixed> $chart */
    private function cartesian(array $chart): string
    {
        $count = count($chart['labels']);
        if ($count === 0) {
            return $this->text(500, 200, 'No records in this date range.', 'middle');
        }

        $horizontal = $chart['horizontal'];
        $left = $horizontal ? 300 : 75;
        $width = 940 - $left;
        $top = 25;
        $height = 285;
        $maximum = max(1, ...array_merge(...array_column($chart['datasets'], 'data')));
        $step = max(1, (int) ceil($maximum / 4));
        $ceiling = $step * 4;
        $svg = '';
        for ($tick = 0; $tick <= 4; $tick++) {
            $value = $tick * $step;
            $x = $horizontal ? $left + $width * $tick / 4 : $left;
            $y = $horizontal ? $top + $height : $top + $height - $height * $tick / 4;
            $svg .= $this->line($x, $horizontal ? $top : $y, $horizontal ? $x : $left + $width, $y, '#e2e8f0');
            $svg .= $this->text($horizontal ? $x : $left - 12, $y + ($horizontal ? 24 : 5), number_format($value), $horizontal ? 'middle' : 'end');
        }

        $slot = ($horizontal ? $height : $width) / $count;
        $labelIndexes = $count <= 7 ? range(0, $count - 1) : array_map(fn (int $tick): int => (int) round($tick * ($count - 1) / 6), range(0, 6));
        foreach ($chart['labels'] as $index => $label) {
            if ($horizontal) {
                $svg .= $this->text($left - 12, $top + ($index + 0.5) * $slot + 5, $this->shortLabel($label, 32), 'end');
            } elseif (in_array($index, $labelIndexes, true)) {
                $x = $chart['type'] === 'line' ? $left + $index * $width / max(1, $count - 1) : $left + ($index + 0.5) * $slot;
                $svg .= $this->text($x, $top + $height + 26, $this->shortLabel($label, 15), 'middle');
            }
        }

        foreach ($chart['datasets'] as $seriesIndex => $series) {
            $color = self::COLORS[$seriesIndex % count(self::COLORS)];
            $points = [];
            foreach ($series['data'] as $index => $value) {
                if ($chart['type'] === 'line') {
                    $x = $left + $index * $width / max(1, $count - 1);
                    $y = $top + $height - $value / $ceiling * $height;
                    $points[] = $this->number($x).','.$this->number($y);
                    $svg .= '<circle cx="'.$this->number($x).'" cy="'.$this->number($y).'" r="3" fill="'.$color.'"/>';
                } else {
                    $thickness = min(28, $slot * 0.7 / count($chart['datasets']));
                    $offset = ($slot - $thickness * count($chart['datasets'])) / 2 + $seriesIndex * $thickness;
                    $x = $horizontal ? $left : $left + $index * $slot + $offset;
                    $y = $horizontal ? $top + $index * $slot + $offset : $top + $height - $value / $ceiling * $height;
                    $barWidth = $horizontal ? $value / $ceiling * $width : $thickness;
                    $barHeight = $horizontal ? $thickness : $value / $ceiling * $height;
                    $svg .= '<rect x="'.$this->number($x).'" y="'.$this->number($y).'" width="'.$this->number($barWidth).'" height="'.$this->number($barHeight).'" fill="'.$color.'"/>';
                }
            }
            if ($points !== []) {
                $svg .= '<polyline points="'.implode(' ', $points).'" fill="none" stroke="'.$color.'" stroke-width="3"/>';
            }
            $svg .= '<rect x="75" y="'.(365 + $seriesIndex * 24).'" width="14" height="14" fill="'.$color.'"/>';
            $svg .= $this->text(100, 377 + $seriesIndex * 24, $series['label']);
        }

        return $svg;
    }

    /** @param array<string, mixed> $chart */
    private function doughnut(array $chart): string
    {
        $values = $chart['datasets'][0]['data'];
        $total = array_sum($values);
        if ($total === 0) {
            return $this->text(500, 200, 'No records in this date range.', 'middle');
        }

        $angle = -M_PI / 2;
        $svg = '';
        foreach ($chart['labels'] as $index => $label) {
            $value = $values[$index];
            $color = self::COLORS[$index % count(self::COLORS)];
            $end = $angle + $value / $total * 2 * M_PI;
            if ($value === $total) {
                $svg .= '<circle cx="280" cy="205" r="120" fill="none" stroke="'.$color.'" stroke-width="55"/>';
            } elseif ($value > 0) {
                $large = $end - $angle > M_PI ? 1 : 0;
                $path = 'M '.$this->point($angle, 148).' A 148 148 0 '.$large.' 1 '.$this->point($end, 148)
                    .' L '.$this->point($end, 92).' A 92 92 0 '.$large.' 0 '.$this->point($angle, 92).' Z';
                $svg .= '<path d="'.$path.'" fill="'.$color.'"/>';
            }
            $svg .= '<rect x="520" y="'.(110 + $index * 36).'" width="16" height="16" fill="'.$color.'"/>';
            $svg .= $this->text(550, 123 + $index * 36, $label.': '.number_format($value).' ('.round($value / $total * 100, 1).'%)');
            $angle = $end;
        }

        return $svg.$this->text(280, 210, number_format($total).' patients', 'middle');
    }

    private function point(float $angle, int $radius): string
    {
        return $this->number(280 + cos($angle) * $radius).' '.$this->number(205 + sin($angle) * $radius);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $color): string
    {
        return '<line x1="'.$this->number($x1).'" y1="'.$this->number($y1).'" x2="'.$this->number($x2).'" y2="'.$this->number($y2).'" stroke="'.$color.'"/>';
    }

    private function text(float $x, float $y, string $label, string $anchor = 'start'): string
    {
        return '<text x="'.$this->number($x).'" y="'.$this->number($y).'" text-anchor="'.$anchor.'" font-family="DejaVu Sans" font-size="15" fill="#293952">'
            .htmlspecialchars($label, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</text>';
    }

    private function shortLabel(string $label, int $length): string
    {
        return mb_strlen($label) > $length ? mb_substr($label, 0, $length - 3).'...' : $label;
    }

    private function number(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
