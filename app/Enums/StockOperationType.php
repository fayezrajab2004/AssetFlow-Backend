<?php

namespace App\Enums;

enum StockOperationType: string
{
    case StockIn = 'stock_in';
    case StockOut = 'stock_out';
    case Transfer = 'transfer';
    case WorkOrderConsumption = 'work_order_consumption';
}
