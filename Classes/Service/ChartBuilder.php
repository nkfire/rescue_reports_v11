<?php
declare(strict_types=1);

namespace Nkfire\RescueReports\Service;

final class ChartBuilder
{
    public static function pie(array $categories, int $total): array
    {
        $svgPaths = [];
        $cx = 110;
        $cy = 110;
        $r = 100;
        if (count($categories) === 1) {
            $svgPaths[] = [
                'type' => 'circle',
                'color' => $categories[0]['color'],
                'title' => $categories[0]['title'],
                'count' => $categories[0]['count'],
                'percent' => $categories[0]['percent'],
                'categoryUid' => $categories[0]['uid'],
            ];
        } else {
            $startAngle = -M_PI / 2;
            foreach ($categories as $cat) {
                $sliceAngle = $total > 0 ? ($cat['count'] / $total * 2 * M_PI) : 0;
                $endAngle = $startAngle + $sliceAngle;
                $x1 = round($cx + $r * cos($startAngle), 3);
                $y1 = round($cy + $r * sin($startAngle), 3);
                $x2 = round($cx + $r * cos($endAngle), 3);
                $y2 = round($cy + $r * sin($endAngle), 3);
                $largeArc = $sliceAngle > M_PI ? 1 : 0;
                $svgPaths[] = [
                    'type' => 'path',
                    'color' => $cat['color'],
                    'd' => 'M ' . $cx . ' ' . $cy . ' L ' . $x1 . ' ' . $y1
                        . ' A ' . $r . ' ' . $r . ' 0 ' . $largeArc . ' 1 ' . $x2 . ' ' . $y2 . ' Z',
                    'title' => $cat['title'],
                    'count' => $cat['count'],
                    'percent' => $cat['percent'],
                    'categoryUid' => $cat['uid'],
                ];
                $startAngle = $endAngle;
            }
        }

        return $svgPaths;
    }

    /**
     * Berechnet die SVG-Daten für das gruppierte Balkendiagramm (Monat × Jahr).
     *
     * @param array<int,array<int,int>> $raw    [year => [month => count]]
     * @param int[]                     $years  Jahresliste (absteigende Reihenfolge)
     * @param int                       $maxCnt Höchstwert über alle Monate/Jahre
     * @return array
     */
    public static function monthly(array $raw, array $years, int $maxCnt): array
    {
        $W = 700;
        $H = 300;
        $mL = 45;
        $mB = 55;
        $mT = 15;
        $mR = 15;
        $plotW = $W - $mL - $mR;
        $plotH = $H - $mB - $mT;

        $yearColors = ['#3498db', '#e67e22', '#2ecc71', '#9b59b6', '#e74c3c', '#1abc9c', '#f39c12', '#34495e'];
        $monthNames = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
        $nYears = count($years);
        $groupW = $plotW / 12;
        $barW = $nYears > 0 ? max(3.0, ($groupW - 4) / $nYears - 1) : $groupW - 4;
        $yScale = $maxCnt > 0 ? $plotH / $maxCnt : 1.0;

        $step = $maxCnt > 0 ? (int)ceil($maxCnt / 5) : 1;
        $gridLines = [];
        for ($v = $step; $v <= $maxCnt; $v += $step) {
            $y = round($mT + $plotH - $v * $yScale, 2);
            $gridLines[] = [
                'x1' => $mL,
                'y1' => $y,
                'x2' => $mL + $plotW,
                'y2' => $y,
                'label' => $v,
                'labelX' => $mL - 4,
                'labelY' => $y + 4,
            ];
        }

        $bars = [];
        foreach ($years as $yi => $year) {
            $color = $yearColors[$yi % count($yearColors)];
            for ($m = 1; $m <= 12; $m++) {
                $cnt = $raw[$year][$m] ?? 0;
                $bH = round($cnt * $yScale, 2);
                $x = round($mL + ($m - 1) * $groupW + 2 + $yi * ($barW + 1), 2);
                $y = round($mT + $plotH - $bH, 2);
                $bars[] = [
                    'x' => $x,
                    'y' => $y,
                    'width' => round($barW, 2),
                    'height' => max(0.5, $bH),
                    'color' => $color,
                    'tooltip' => $monthNames[$m - 1] . ' ' . $year . ': ' . $cnt,
                ];
            }
        }

        $monthLabels = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthLabels[] = [
                'x' => round($mL + ($m - 1) * $groupW + $groupW / 2, 2),
                'y' => $mT + $plotH + 14,
                'text' => $monthNames[$m - 1],
            ];
        }

        $legendTotalW = $nYears * 65;
        $legendStartX = $mL + ($plotW - $legendTotalW) / 2;
        $legend = [];
        foreach ($years as $yi => $year) {
            $lx = round($legendStartX + $yi * 65, 2);
            $ly = $H - 14;
            $legend[] = [
                'rx' => $lx,
                'ry' => $ly - 9,
                'color' => $yearColors[$yi % count($yearColors)],
                'tx' => $lx + 13,
                'ty' => $ly,
                'label' => (string)$year,
            ];
        }

        return [
            'viewBox' => "0 0 $W $H",
            'axisLeft' => $mL,
            'axisBottom' => $mT + $plotH,
            'axisRight' => $mL + $plotW,
            'gridLines' => $gridLines,
            'monthLabels' => $monthLabels,
            'bars' => $bars,
            'legend' => $legend,
        ];
    }
}
