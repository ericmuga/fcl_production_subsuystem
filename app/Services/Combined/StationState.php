<?php

namespace App\Services\Combined;

class StationState
{
    public static function of(object $order, string $station): string
    {
        if ($order->status === 'cancelled') {
            return 'cancelled';
        }
        if ($order->status === 'closed' || ($station === 'stuffing' && $order->status === 'stuffed')) {
            return 'completed';
        }
        return ($station === 'packing' ? ((float) $order->output_kg > 0 || $order->status === 'stuffed') : (float) $order->input_kg > 0)
            ? 'in_progress' : 'planned';
    }

    public static function sql(string $station): string
    {
        $done = $station === 'stuffing' ? "o.status IN ('closed', 'stuffed')" : "o.status = 'closed'";
        $quantity = $station === 'stuffing' ? 'o.input_kg' : 'o.output_kg';
        $started = "$quantity > 0".($station === 'packing' ? " OR o.status = 'stuffed'" : '');
        return "CASE WHEN o.status = 'cancelled' THEN 'cancelled' WHEN $done THEN 'completed' WHEN ($started) THEN 'in_progress' ELSE 'planned' END";
    }
}
