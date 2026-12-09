<?php

namespace App\Http\Controllers;

use App\Services\Stuffing\BatchSender;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Send stuffing to BC: weighings added up per batch ID, sent on request under a send ID. */
class StuffingSendController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    private function range(Request $request): array
    {
        $v = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'q' => 'nullable|string|max:80']);
        $to = $v['to'] ?? today()->toDateString();
        $from = $v['from'] ?? today()->subDays(2)->toDateString();
        // At most 31 days at a time: every open line of the range is read.
        $from = max($from, date('Y-m-d', strtotime($to . ' -31 days')));
        return [$from, $to, $v['q'] ?? null];
    }

    public function index(Request $request, BatchSender $sender)
    {
        [$from, $to, $q] = $this->range($request);
        $installed = BatchSender::installed();
        $sends = $installed ? DB::table('bc_send_batches')->whereNotNull('send_id')->orderByDesc('id')->limit(20)->get() : collect();
        return view('sausage.send-to-bc', [
            'title' => 'Send stuffing to BC', 'from' => $from, 'to' => $to, 'installed' => $installed, 'holds' => BatchSender::holds(),
            'batches' => $installed ? $sender->batches($from, $to, $q) : collect(),
            'sends' => $sends,
            'sent' => $installed ? DB::table('aggregated_production_orders')->whereIn('send_id', $sends->pluck('send_id')->all() ?: [''])
                ->orderByDesc('id')->get()->groupBy('send_id') : collect(),
        ]);
    }

    public function send(Request $request, BatchSender $sender)
    {
        [$from, $to] = $this->range($request);
        $uids = (array) $request->validate(['batches' => 'required|array|min:1', 'batches.*' => 'string|max:80'])['batches'];
        $s = $sender->send($uids, $from, $to, Auth::user()->username ?? null, Auth::id());
        if (!$s['send_id']) {
            Toastr::warning('Nothing was sent: those batches are already sent or have no open weighings.', 'Send to BC');
        } else {
            $text = "{$s['send_id']}: {$s['batches']} batch(es), {$s['orders']} order(s); " . ($s['staged'] + $s['duplicate']) . ' in BC staging';
            $bad = $s['rejected'] + $s['errors'];
            $bad ? Toastr::warning($text . ", {$bad} not accepted. " . implode(' ', array_slice($s['messages'], 0, 3)), 'Send to BC')
                : Toastr::success($text . '.', 'Send to BC');
        }
        return redirect()->route('stuffing_send', ['from' => $from, 'to' => $to]);
    }

    public function refresh(Request $request, BatchSender $sender)
    {
        try {
            $retried = $request->boolean('retry') ? $sender->retry(Auth::user()->username ?? null) : null;
            $n = $sender->refreshStatuses();
            Toastr::success(($retried ? ($retried['staged'] + $retried['duplicate']) . ' order(s) sent again. ' : '') . "{$n} status(es) read from BC.", 'Send to BC');
        } catch (\Throwable $e) {
            Toastr::error('BC could not be read: ' . mb_substr($e->getMessage(), 0, 200), 'Send to BC');
        }
        return back();
    }
}
