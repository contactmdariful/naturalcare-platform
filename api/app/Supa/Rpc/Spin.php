<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use Illuminate\Support\Facades\DB;

class Spin extends Base
{
    public static function spinFunnelResult(Ctx $ctx, ?string $slug, ?string $device, ?bool $claim): ?object
    {
        if ($device === null) {
            self::raise('Visitor identity required');
        }
        $f = DB::table('spin_funnels')->where('slug', $slug)->where('is_active', 1)->first();
        if (! $f) {
            return null;
        }
        $h = md5($device.':'.$f->id);
        if ($claim) {
            // ON CONFLICT (funnel_id, visitor_hash) DO NOTHING
            if (! DB::table('spin_funnel_results')->where('funnel_id', $f->id)->where('visitor_hash', $h)->lockForUpdate()->exists()) {
                try {
                    self::w($ctx)->insertRow('spin_funnel_results', ['funnel_id' => $f->id, 'visitor_hash' => $h, 'product_id' => $f->product_id,
                        'original_price' => $f->original_price, 'offer_price' => $f->offer_price, 'wheel_result' => $f->wheel_result]);
                } catch (\App\Supa\PgError $e) {
                    if ($e->pgCode !== '23505') {
                        throw $e;
                    }
                }
            }
        }
        $r = DB::table('spin_funnel_results')->where('funnel_id', $f->id)->where('visitor_hash', $h)->first();
        if (! $r) {
            return null;
        }

        return self::obj(['id' => $r->id, 'product_id' => $r->product_id, 'original_price' => N::json($r->original_price), 'offer_price' => N::json($r->offer_price),
            'wheel_result' => $r->wheel_result === null ? null : (int) $r->wheel_result, 'created_at' => $r->created_at === null ? null : Casts::timestamptz($r->created_at)]);
    }
}
