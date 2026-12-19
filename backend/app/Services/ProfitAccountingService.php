<?php

namespace App\Services;

use App\Models\Order;
use App\Models\RobuxPurchaseBatch;
use App\Models\StoreSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Exact FIFO (First-In, First-Out) HPP, Capital Expense Ledger & Full Cash BEP engine for REMIBLOX.
 *
 * - Stock batches (`category = robux_stock`) store exact (robux_amount, total_cost) and are consumed
 *   in strict chronological FIFO order so historical HPP never shifts when supplier rates change.
 * - Additional capital/operational entries (`account`, `roblox_plus`, `other`) do not pollute per-Robux
 *   FIFO HPP, and automatically add into both Full Cash BEP (`totalOutlay`) and Net Profit (`fixedCost`).
 */
class ProfitAccountingService
{
    private const TIMEZONE = 'Asia/Makassar';

    /**
     * @param  Collection<int, Order>  $delivered
     */
    public function buildProfitSummary(Collection $delivered, StoreSetting $setting): array
    {
        $defaultCostPer1000 = (int) ($setting->robux_cost_per_1000 ?: 129295);
        $monthlyFixedCost = (int) ($setting->monthly_fixed_cost ?? 99900);

        $nowWita = Carbon::now(self::TIMEZONE);
        $monthKey = $nowWita->format('Y-m');
        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        $monthLabel = ($monthNames[(int) $nowWita->month] ?? $nowWita->format('F')).' '.$nowWita->year;

        // 1. Load all modal ledger entries in chronological order (oldest first for FIFO)
        $ledgerModels = RobuxPurchaseBatch::query()
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->get();

        $fifoQueue = [];
        $expenseRecords = [];
        $orderedRefs = [];
        $monthPurchasedCost = 0;
        $allTimePurchasedCost = 0;
        $monthExtraCost = 0;
        $allTimeExtraCost = 0;
        $hasRecordedRobloxPlus = false;

        foreach ($ledgerModels as $row) {
            $category = (string) ($row->category ?: RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK);
            $cost = max(0, (int) $row->total_cost);
            $rowTs = $row->purchased_at ?? $row->created_at ?? now();
            $isCurrentMonth = $rowTs->copy()->setTimezone(self::TIMEZONE)->format('Y-m') === $monthKey;

            if ($category === RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK && (int) $row->robux_amount > 0) {
                $qty = max(1, (int) $row->robux_amount);
                $allTimePurchasedCost += $cost;
                if ($isCurrentMonth) {
                    $monthPurchasedCost += $cost;
                }

                $idx = count($fifoQueue);
                $fifoQueue[] = [
                    'id' => (int) $row->id,
                    'category' => RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK,
                    'categoryLabel' => RobuxPurchaseBatch::categoryLabel(RobuxPurchaseBatch::CATEGORY_ROBUX_STOCK),
                    'purchasedAt' => $rowTs->toISOString(),
                    'robuxAmount' => $qty,
                    'totalCost' => $cost,
                    'costPer1000' => (int) round(($cost / $qty) * 1000),
                    'unitCost' => $cost / $qty,
                    'usedRobux' => 0,
                    'remainingRobux' => $qty,
                    'note' => (string) ($row->note ?? ''),
                ];
                $orderedRefs[] = ['kind' => 'stock', 'index' => $idx];
            } else {
                $allTimeExtraCost += $cost;
                if ($isCurrentMonth) {
                    $monthExtraCost += $cost;
                }
                if ($category === RobuxPurchaseBatch::CATEGORY_ROBLOX_PLUS) {
                    $hasRecordedRobloxPlus = true;
                }

                $idx = count($expenseRecords);
                $expenseRecords[] = [
                    'id' => (int) $row->id,
                    'category' => $category,
                    'categoryLabel' => RobuxPurchaseBatch::categoryLabel($category),
                    'purchasedAt' => $rowTs->toISOString(),
                    'robuxAmount' => 0,
                    'totalCost' => $cost,
                    'costPer1000' => 0,
                    'usedRobux' => 0,
                    'remainingRobux' => 0,
                    'usedPct' => 0.0,
                    'status' => 'biaya',
                    'note' => (string) ($row->note ?? ''),
                ];
                $orderedRefs[] = ['kind' => 'expense', 'index' => $idx];
            }
        }

        $hasStockBatches = count($fifoQueue) > 0;

        // Latest stock batch cost (or setting fallback) for any Robux sold beyond recorded stock batches
        $fallbackUnitCost = $hasStockBatches
            ? (float) $fifoQueue[count($fifoQueue) - 1]['unitCost']
            : ($defaultCostPer1000 / 1000.0);

        // 2. Sort delivered orders chronologically for deterministic FIFO allocation
        $chronologicalDelivered = $delivered
            ->sortBy(function (Order $order): string {
                $ts = $order->delivered_at ?? $order->paid_at ?? $order->created_at ?? now();

                return sprintf('%012d_%010d', $ts->getTimestamp(), (int) $order->id);
            })
            ->values();

        $monthAcc = $this->emptyAccumulator();
        $allTimeAcc = $this->emptyAccumulator();
        $untrackedSoldRobux = 0;
        $cursor = 0;
        $queueCount = count($fifoQueue);

        foreach ($chronologicalDelivered as $order) {
            $total = (int) $order->total;
            $robux = max(0, (int) $order->robux);

            // Real gateway fee & net cash credited to SumoPod balance
            if ($order->sumopod_net_amount !== null && (int) $order->sumopod_net_amount > 0) {
                $orderNet = (int) $order->sumopod_net_amount;
                $orderFee = $order->sumopod_fee !== null && (int) $order->sumopod_fee >= 0
                    ? (int) $order->sumopod_fee
                    : max(0, $total - $orderNet);
            } elseif ($order->sumopod_fee !== null && (int) $order->sumopod_fee > 0) {
                $orderFee = (int) $order->sumopod_fee;
                $orderNet = max(0, $total - $orderFee);
            } else {
                $orderFee = $total > 0 ? (int) round($total * 0.007) + 300 : 0;
                $orderNet = max(0, $total - $orderFee);
            }

            // Allocate exact FIFO HPP from oldest available stock batch(es)
            $needed = $robux;
            $orderHppFloat = 0.0;

            while ($needed > 0 && $cursor < $queueCount) {
                $avail = $fifoQueue[$cursor]['remainingRobux'];
                if ($avail <= 0) {
                    $cursor++;
                    continue;
                }

                $take = min($needed, $avail);
                $fifoQueue[$cursor]['usedRobux'] += $take;
                $fifoQueue[$cursor]['remainingRobux'] -= $take;
                $orderHppFloat += $take * $fifoQueue[$cursor]['unitCost'];
                $needed -= $take;

                if ($fifoQueue[$cursor]['remainingRobux'] <= 0) {
                    $cursor++;
                }
            }

            // Overflow beyond recorded stock batches falls back cleanly to latest known unit cost
            if ($needed > 0) {
                $orderHppFloat += $needed * $fallbackUnitCost;
                if ($hasStockBatches) {
                    $untrackedSoldRobux += $needed;
                }
            }

            $allTimeAcc['deliveredOrders']++;
            $allTimeAcc['robuxSold'] += $robux;
            $allTimeAcc['grossRevenue'] += $total;
            $allTimeAcc['gatewayFees'] += $orderFee;
            $allTimeAcc['netReceived'] += $orderNet;
            $allTimeAcc['robuxCostFloat'] += $orderHppFloat;

            $ts = $order->delivered_at ?? $order->paid_at ?? $order->created_at;
            if ($ts !== null && $ts->copy()->setTimezone(self::TIMEZONE)->format('Y-m') === $monthKey) {
                $monthAcc['deliveredOrders']++;
                $monthAcc['robuxSold'] += $robux;
                $monthAcc['grossRevenue'] += $total;
                $monthAcc['gatewayFees'] += $orderFee;
                $monthAcc['netReceived'] += $orderNet;
                $monthAcc['robuxCostFloat'] += $orderHppFloat;
            }
        }

        // 3. Build stock inventory valuation & unified ledger entries (newest first)
        $totalPurchasedRobux = 0;
        $totalPurchasedCost = 0;
        $remainingRobux = 0;
        $remainingValueFloat = 0.0;
        $formattedStocks = [];

        foreach ($fifoQueue as $item) {
            $totalPurchasedRobux += $item['robuxAmount'];
            $totalPurchasedCost += $item['totalCost'];
            $remainingRobux += $item['remainingRobux'];
            $remainingValueFloat += $item['remainingRobux'] * $item['unitCost'];

            $usedPct = $item['robuxAmount'] > 0
                ? round(($item['usedRobux'] / $item['robuxAmount']) * 100, 1)
                : 0.0;

            $status = $item['remainingRobux'] <= 0
                ? 'habis'
                : ($item['usedRobux'] > 0 ? 'terpakai' : 'utuh');

            $formattedStocks[] = [
                'id' => $item['id'],
                'category' => $item['category'],
                'categoryLabel' => $item['categoryLabel'],
                'purchasedAt' => $item['purchasedAt'],
                'robuxAmount' => $item['robuxAmount'],
                'totalCost' => $item['totalCost'],
                'costPer1000' => $item['costPer1000'],
                'usedRobux' => $item['usedRobux'],
                'remainingRobux' => $item['remainingRobux'],
                'usedPct' => $usedPct,
                'status' => $status,
                'note' => $item['note'],
            ];
        }

        $weightedAvgRemainingCostPer1000 = $remainingRobux > 0
            ? (int) round(($remainingValueFloat / $remainingRobux) * 1000)
            : (int) round($fallbackUnitCost * 1000);

        $entriesChronological = [];
        foreach ($orderedRefs as $ref) {
            $entriesChronological[] = $ref['kind'] === 'stock'
                ? $formattedStocks[$ref['index']]
                : $expenseRecords[$ref['index']];
        }

        // Display newest records first in UI
        $batchesForUi = array_reverse($formattedStocks);
        $expensesForUi = array_reverse($expenseRecords);
        $entriesForUi = array_reverse($entriesChronological);

        return [
            'hppMode' => $hasStockBatches ? 'fifo' : 'flat',
            'robuxCostPer1000' => $hasStockBatches ? $weightedAvgRemainingCostPer1000 : $defaultCostPer1000,
            'defaultCostPer1000' => $defaultCostPer1000,
            'monthlyFixedCost' => $monthlyFixedCost,
            'hasRecordedRobloxPlus' => $hasRecordedRobloxPlus,
            'monthLabel' => $monthLabel,
            'month' => $this->finalizeBucket(
                $monthAcc,
                $monthlyFixedCost,
                $fallbackUnitCost,
                $hasStockBatches ? $monthPurchasedCost : null,
                $monthExtraCost
            ),
            'allTime' => $this->finalizeBucket(
                $allTimeAcc,
                $monthlyFixedCost,
                $fallbackUnitCost,
                $hasStockBatches ? $allTimePurchasedCost : null,
                $allTimeExtraCost
            ),
            'inventory' => [
                'batchCount' => $queueCount,
                'expenseCount' => count($expenseRecords),
                'entryCount' => count($entriesForUi),
                'totalPurchasedRobux' => $totalPurchasedRobux,
                'totalPurchasedCost' => $totalPurchasedCost,
                'totalExpenseCost' => $allTimeExtraCost,
                'totalCapitalCost' => $totalPurchasedCost + $allTimeExtraCost,
                'remainingRobux' => $remainingRobux,
                'remainingValue' => (int) round($remainingValueFloat),
                'weightedAvgRemainingCostPer1000' => $weightedAvgRemainingCostPer1000,
                'untrackedSoldRobux' => $untrackedSoldRobux,
                'batches' => $batchesForUi,
                'expenses' => $expensesForUi,
                'entries' => $entriesForUi,
            ],
        ];
    }

    /**
     * @return array{deliveredOrders: int, robuxSold: int, grossRevenue: int, gatewayFees: int, netReceived: int, robuxCostFloat: float}
     */
    private function emptyAccumulator(): array
    {
        return [
            'deliveredOrders' => 0,
            'robuxSold' => 0,
            'grossRevenue' => 0,
            'gatewayFees' => 0,
            'netReceived' => 0,
            'robuxCostFloat' => 0.0,
        ];
    }

    /**
     * @param  array{deliveredOrders: int, robuxSold: int, grossRevenue: int, gatewayFees: int, netReceived: int, robuxCostFloat: float}  $acc
     */
    private function finalizeBucket(
        array $acc,
        int $baseFixedCost,
        float $fallbackUnitCost,
        ?int $recordedPurchasedCost = null,
        int $extraModalCost = 0
    ): array {
        $robuxCost = (int) round($acc['robuxCostFloat']);
        $grossProfit = $acc['netReceived'] - $robuxCost;
        $totalFixedCost = $baseFixedCost + $extraModalCost;
        $netProfit = $grossProfit - $totalFixedCost;
        $remainingToBepRp = max(0, $totalFixedCost - $grossProfit);
        $bepProgressPct = $totalFixedCost > 0
            ? round(min(100, max(0, ($grossProfit / $totalFixedCost) * 100)), 1)
            : 100.0;

        $avgSoldCostPer1000 = $acc['robuxSold'] > 0
            ? (int) round(($acc['robuxCostFloat'] / $acc['robuxSold']) * 1000)
            : (int) round($fallbackUnitCost * 1000);

        $avgProfitPerRobux = ($acc['robuxSold'] > 0 && $grossProfit > 0)
            ? ($grossProfit / $acc['robuxSold'])
            : max(1.0, 155.77 - $fallbackUnitCost);

        $estimatedRobuxToBep = $remainingToBepRp > 0
            ? (int) ceil($remainingToBepRp / max(1.0, $avgProfitPerRobux))
            : 0;

        // Full Cashflow BEP (Real cash received vs total cash spent on stock batches + extra modal + base fixed cost)
        $purchasedCost = $recordedPurchasedCost !== null ? $recordedPurchasedCost : $robuxCost;
        $totalOutlay = $purchasedCost + $totalFixedCost;
        $cashNetProfit = $acc['netReceived'] - $totalOutlay;
        $cashRemainingToBepRp = max(0, $totalOutlay - $acc['netReceived']);
        $cashBepProgressPct = $totalOutlay > 0
            ? round(min(100, max(0, ($acc['netReceived'] / $totalOutlay) * 100)), 1)
            : 100.0;
        $avgNetReceivedPerRobux = ($acc['robuxSold'] > 0 && $acc['netReceived'] > 0)
            ? ($acc['netReceived'] / $acc['robuxSold'])
            : 155.77;
        $cashEstimatedRobuxToBep = $cashRemainingToBepRp > 0
            ? (int) ceil($cashRemainingToBepRp / max(1.0, $avgNetReceivedPerRobux))
            : 0;

        return [
            'deliveredOrders' => $acc['deliveredOrders'],
            'robuxSold' => $acc['robuxSold'],
            'grossRevenue' => $acc['grossRevenue'],
            'gatewayFees' => $acc['gatewayFees'],
            'netReceived' => $acc['netReceived'],
            'robuxCost' => $robuxCost,
            'purchasedCost' => $purchasedCost,
            'baseFixedCost' => $baseFixedCost,
            'extraModalCost' => $extraModalCost,
            'totalOutlay' => $totalOutlay,
            'cashNetProfit' => $cashNetProfit,
            'isCashProfitable' => $cashNetProfit >= 0,
            'cashBepProgressPct' => $cashBepProgressPct,
            'cashRemainingToBepRp' => $cashRemainingToBepRp,
            'cashEstimatedRobuxToBep' => $cashEstimatedRobuxToBep,
            'avgSoldCostPer1000' => $avgSoldCostPer1000,
            'grossProfit' => $grossProfit,
            'fixedCost' => $totalFixedCost,
            'netProfit' => $netProfit,
            'isProfitable' => $netProfit >= 0,
            'bepProgressPct' => $bepProgressPct,
            'remainingToBepRp' => $remainingToBepRp,
            'estimatedRobuxToBep' => $estimatedRobuxToBep,
        ];
    }
}
