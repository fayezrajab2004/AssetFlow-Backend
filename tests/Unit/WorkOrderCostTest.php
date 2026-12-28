<?php

namespace Tests\Unit;

use App\Models\WorkOrder;
use App\Models\WorkOrderPart;
use App\Support\WorkOrderCost;
use PHPUnit\Framework\TestCase;

class WorkOrderCostTest extends TestCase
{
    public function test_large_snapshots_are_multiplied_without_floating_point_rounding(): void
    {
        $order = new WorkOrder(['maintenance_type' => 'internal']);
        $order->setRelation('parts', collect([
            new WorkOrderPart(['quantity' => 3, 'unit_cost_snapshot' => '9999999999.99']),
            new WorkOrderPart(['quantity' => 2, 'unit_cost_snapshot' => '0.01']),
        ]));

        $this->assertSame('29999999999.99', WorkOrderCost::total($order));
        $this->assertSame('29999999999.97', WorkOrderCost::line('9999999999.99', 3));
    }

    public function test_external_service_cost_is_added_without_counting_stock_movements(): void
    {
        $order = new WorkOrder([
            'maintenance_type' => 'external',
            'external_service_cost' => '125.50',
        ]);
        $order->setRelation('parts', collect([]));

        $this->assertSame('125.50', WorkOrderCost::total($order));
    }
}
