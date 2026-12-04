<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Queries;

use Carbon\CarbonInterface;

final class SparklineQuery
{
    public function __construct(private readonly NetProfitQuery $netProfit) {}

    /**
     * @return array{points: array<int, float>, labels: array<int, string>}
     */
    public function get(?string $branchId, string $period): array
    {
        $points = [];
        $labels = [];

        if ($period === 'weekly') {
            for ($index = 6; $index >= 0; $index--) {
                $date = now()->subDays($index);
                $points[] = $this->profitBetween(
                    $date->copy()->startOfDay(),
                    $date->copy()->endOfDay(),
                    $branchId
                );
                $labels[] = $date->locale('id')->isoFormat('ddd');
            }

            return ['points' => $points, 'labels' => $labels];
        }

        if ($period === 'monthly') {
            for ($index = 3; $index >= 0; $index--) {
                $week = now()->subWeeks($index);
                $points[] = $this->profitBetween(
                    $week->copy()->startOfWeek()->startOfDay(),
                    $week->copy()->endOfWeek()->endOfDay(),
                    $branchId
                );
                $labels[] = $index === 0 ? 'Minggu Ini' : $index.' mgg lalu';
            }

            return ['points' => $points, 'labels' => $labels];
        }

        for ($index = 0; $index < 6; $index++) {
            $start = now()->startOfDay()->addHours($index * 4);
            $end = now()->startOfDay()->addHours(($index + 1) * 4)->subSecond();

            $points[] = $this->profitBetween($start, $end, $branchId);
        }

        return [
            'points' => $points,
            'labels' => [
                '00:00-04:00',
                '04:00-08:00',
                '08:00-12:00',
                '12:00-16:00',
                '16:00-20:00',
                '20:00-24:00',
            ],
        ];
    }

    private function profitBetween(CarbonInterface $start, CarbonInterface $end, ?string $branchId): float
    {
        return $this->netProfit->totals($branchId, $start, $end)['net_profit'];
    }
}
