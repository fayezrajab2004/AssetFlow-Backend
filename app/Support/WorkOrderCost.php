<?php

namespace App\Support;

use App\Models\WorkOrder;

class WorkOrderCost
{
    public static function line(?string $unitCost, int $quantity): ?string
    {
        return $unitCost === null
            ? null
            : self::format(self::multiply(self::cents($unitCost), $quantity));
    }

    public static function total(WorkOrder $order): ?string
    {
        $externalCost = $order->maintenance_type === 'external'
            ? $order->external_service_cost
            : '0.00';

        if ($externalCost === null) {
            return null;
        }

        $total = self::cents($externalCost);

        foreach ($order->parts as $part) {
            if ($part->unit_cost_snapshot === null) {
                return null;
            }

            $total = self::add($total, self::multiply(
                self::cents($part->unit_cost_snapshot),
                $part->quantity,
            ));
        }

        return self::format($total);
    }

    private static function cents(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return ltrim($whole.str_pad($fraction, 2, '0'), '0') ?: '0';
    }

    private static function multiply(string $digits, int $factor): string
    {
        $carry = 0;
        $result = '';

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $value = ((int) $digits[$i] * $factor) + $carry;
            $result = ($value % 10).$result;
            $carry = intdiv($value, 10);
        }

        return ltrim(($carry ? $carry : '').$result, '0') ?: '0';
    }

    private static function add(string $left, string $right): string
    {
        $carry = 0;
        $result = '';
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;

        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = ($i >= 0 ? (int) $left[$i--] : 0)
                + ($j >= 0 ? (int) $right[$j--] : 0) + $carry;
            $result = ($sum % 10).$result;
            $carry = intdiv($sum, 10);
        }

        return $result;
    }

    private static function format(string $cents): string
    {
        $cents = str_pad($cents, 3, '0', STR_PAD_LEFT);

        return substr($cents, 0, -2).'.'.substr($cents, -2);
    }
}
