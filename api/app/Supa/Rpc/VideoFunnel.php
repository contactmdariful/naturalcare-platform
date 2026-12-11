<?php

namespace App\Supa\Rpc;

use App\Supa\Casts;
use App\Supa\Ctx;
use App\Supa\Policies;
use Illuminate\Support\Facades\DB;

/** Video funnel (public page: stats, likes, shares, comments) + spin funnel results. */
class VideoFunnel extends Base
{
    private static function cmvf(Ctx $ctx): bool
    {
        return $ctx->uid !== null && Policies::for($ctx)->canManageVideoFunnels();
    }

    public static function _requestIpHash(Ctx $ctx, ?string $salt): ?string
    {
        $ip = $ctx->header('cf-connecting-ip') ?? trim(explode(',', (string) ($ctx->header('x-forwarded-for') ?? ''))[0], ' ');

        return $ip !== '' ? hash('sha256', ($salt ?? '').':'.$ip) : null;
    }

    public static function _liveVideoFunnelId(Ctx $ctx, ?string $slug): ?string
    {
        return DB::table('video_funnels as vf')->join('products as p', 'p.id', '=', 'vf.product_id')
            ->where('vf.slug', $slug)->where('vf.status', 'published')->where('vf.is_active', 1)->where('p.is_active', 1)->value('vf.id');
    }

    public static function _videoFunnelStats(Ctx $ctx, ?string $fid, ?string $device): object
    {
        $r = fn ($kind) => DB::table('video_funnel_reactions')->where('funnel_id', $fid)->where('kind', $kind);

        return self::obj([
            'likes' => $r('like')->count(), 'shares' => $r('share')->count(),
            'comments' => DB::table('video_funnel_comments')->where('funnel_id', $fid)->where('status', 'approved')->count(),
            'liked' => $r('like')->where('device_id', $device)->exists(),
        ]);
    }

    public static function getPublicVideoFunnel(Ctx $ctx, ?string $slug): ?object
    {
        $q = DB::table('video_funnels as f')->join('products as p', 'p.id', '=', 'f.product_id')->where('f.slug', $slug);
        if (! self::cmvf($ctx)) {
            $q->where('f.is_active', 1)->where('f.status', 'published')->where('p.is_active', 1);
        }
        $f = $q->first(['f.id', 'f.slug', 'f.youtube_id', 'f.content', 'f.is_active', 'f.status', 'p.is_active as p_active', 'p.id as p_id', 'p.slug as p_slug', 'p.name_en', 'p.name']);
        if (! $f) {
            return null;
        }

        return self::obj(['id' => $f->id, 'slug' => $f->slug, 'youtube_id' => $f->youtube_id, 'content' => $f->content === null ? null : json_decode($f->content),
            'is_live' => (bool) $f->is_active && $f->status === 'published' && (bool) $f->p_active,
            'product' => self::obj(['id' => $f->p_id, 'slug' => $f->p_slug, 'name' => $f->name_en ?? $f->name])]);
    }

    public static function getVideoFunnelComments(Ctx $ctx, ?string $slug, ?int $limit, ?string $before): object
    {
        $q = DB::table('video_funnels as vf')->join('products as p', 'p.id', '=', 'vf.product_id')->where('vf.slug', $slug);
        if (! self::cmvf($ctx)) {
            $q->where('vf.status', 'published')->where('vf.is_active', 1)->where('p.is_active', 1);
        }
        $ids = $q->pluck('vf.id')->all();
        $total = $ids ? DB::table('video_funnel_comments')->whereIn('funnel_id', $ids)->where('status', 'approved')->count() : 0;
        $items = [];
        if ($ids) {
            $c = DB::table('video_funnel_comments')->whereIn('funnel_id', $ids)->where('status', 'approved');
            if ($before !== null) {
                $c->where('created_at', '<', $before);
            }
            foreach ($c->orderByDesc('created_at')->limit(min(max($limit ?? 30, 1), 50))->get(['id', 'name', 'body', 'created_at', 'avatar', 'avatar_mime']) as $r) {
                $items[] = self::obj(['id' => $r->id, 'name' => $r->name, 'body' => $r->body,
                    'created_at' => $r->created_at === null ? null : Casts::timestamptz($r->created_at),
                    'avatar' => $r->avatar === null ? null : ($r->avatar_mime === null ? null : 'data:'.$r->avatar_mime.';base64,'.str_replace("\n", '', $r->avatar))]);
            }
        }

        return self::obj(['total' => $total, 'items' => $items]);
    }

    public static function getVideoFunnelStats(Ctx $ctx, ?string $slug, ?string $device): object
    {
        $fid = self::_liveVideoFunnelId($ctx, $slug);
        if ($fid === null && self::cmvf($ctx)) {
            $fid = DB::table('video_funnels')->where('slug', $slug)->value('id');
        }
        if ($fid === null) {
            return self::obj(['likes' => 0, 'shares' => 0, 'comments' => 0, 'liked' => false]);
        }

        return self::_videoFunnelStats($ctx, $fid, mb_substr($device ?? '', 0, 100));
    }

    private static function merged(object $head, object $stats): object
    {
        return self::obj(array_merge((array) $head, (array) $stats));
    }

    public static function recordVideoFunnelShare(Ctx $ctx, ?string $slug, ?string $device): object
    {
        $fid = self::_liveVideoFunnelId($ctx, $slug);
        $dev = self::bt($device);
        if ($fid === null) {
            return self::obj(['ok' => false, 'code' => 'FUNNEL_UNAVAILABLE']);
        }
        if (mb_strlen($dev) < 8 || mb_strlen($dev) > 100) {
            return self::obj(['ok' => false, 'code' => 'INVALID_DEVICE']);
        }
        $iph = self::_requestIpHash($ctx, 'vfr');
        $day = gmdate('Y-m-d H:i:s', time() - 86400);
        if (DB::table('video_funnel_reactions')->where(['funnel_id' => $fid, 'kind' => 'share', 'device_id' => $dev])->where('created_at', '>', $day)->count() >= 3
            || ($iph !== null && DB::table('video_funnel_reactions')->where(['ip_hash' => $iph, 'kind' => 'share'])->where('created_at', '>', $day)->count() >= 10)) {
            return self::merged(self::obj(['ok' => false, 'code' => 'RATE_LIMITED']), self::_videoFunnelStats($ctx, $fid, $dev));
        }
        self::w($ctx)->insertRow('video_funnel_reactions', ['funnel_id' => $fid, 'kind' => 'share', 'device_id' => $dev, 'ip_hash' => $iph]);

        return self::merged(self::obj(['ok' => true]), self::_videoFunnelStats($ctx, $fid, $dev));
    }

    public static function setVideoFunnelLike(Ctx $ctx, ?string $slug, ?string $device, ?bool $liked): object
    {
        $fid = self::_liveVideoFunnelId($ctx, $slug);
        $dev = self::bt($device);
        if ($fid === null) {
            return self::obj(['ok' => false, 'code' => 'FUNNEL_UNAVAILABLE']);
        }
        if (mb_strlen($dev) < 8 || mb_strlen($dev) > 100) {
            return self::obj(['ok' => false, 'code' => 'INVALID_DEVICE']);
        }
        if ($liked) {
            $iph = self::_requestIpHash($ctx, 'vfr');
            if ($iph !== null && DB::table('video_funnel_reactions')->where(['ip_hash' => $iph, 'kind' => 'like'])
                ->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 86400))->count() >= 20) {
                return self::merged(self::obj(['ok' => false, 'code' => 'RATE_LIMITED']), self::_videoFunnelStats($ctx, $fid, $dev));
            }
            // ON CONFLICT (funnel_id, device_id) WHERE kind = 'like' DO NOTHING — partial unique index emulated
            DB::selectOne('SELECT GET_LOCK(?, 5) AS l', ['vf_like:'.sha1($fid.$dev)]);
            if (! DB::table('video_funnel_reactions')->where(['funnel_id' => $fid, 'device_id' => $dev, 'kind' => 'like'])->exists()) {
                self::w($ctx)->insertRow('video_funnel_reactions', ['funnel_id' => $fid, 'kind' => 'like', 'device_id' => $dev, 'ip_hash' => $iph]);
            }
            DB::selectOne('SELECT RELEASE_LOCK(?)', ['vf_like:'.sha1($fid.$dev)]);
        } else {
            self::w($ctx)->deleteWhere('video_funnel_reactions', ['funnel_id' => $fid, 'kind' => 'like', 'device_id' => $dev]);
        }

        return self::merged(self::obj(['ok' => true]), self::_videoFunnelStats($ctx, $fid, $dev));
    }

    public static function submitVideoFunnelComment(Ctx $ctx, ?string $slug, ?string $name, ?string $body, ?string $avatar, ?string $device): object
    {
        $fid = self::_liveVideoFunnelId($ctx, $slug);
        if ($fid === null) {
            return self::obj(['ok' => false, 'code' => 'FUNNEL_UNAVAILABLE']);
        }
        $n = trim(preg_replace('/[[:cntrl:]]+/u', ' ', $name ?? ''), ' ');
        $b = trim(preg_replace('/[\x01-\x09\x0B-\x1F\x7F]+/u', ' ', $body ?? ''), ' ');
        $n = preg_replace('/\s+/u', ' ', $n);
        $b = preg_replace('/\n{3,}/u', "\n\n", $b);
        if (mb_strlen($n) < 2 || mb_strlen($n) > 50) {
            return self::obj(['ok' => false, 'code' => 'INVALID_NAME']);
        }
        if (mb_strlen($b) < 2 || mb_strlen($b) > 500) {
            return self::obj(['ok' => false, 'code' => 'INVALID_BODY']);
        }
        if (preg_match('~(https?://|www\.|<\s*[a-z/!])~i', $b) || preg_match('~(https?://|www\.|<)~i', $n)) {
            return self::obj(['ok' => false, 'code' => 'LINKS_NOT_ALLOWED']);
        }
        $mime = null;
        $img = null;
        if ($avatar !== null && $avatar !== '') {
            if (strlen($avatar) > 40000) {
                return self::obj(['ok' => false, 'code' => 'IMAGE_TOO_LARGE']);
            }
            $img = base64_decode(preg_replace('/\s+/', '', $avatar), true);
            if ($img === false) {
                return self::obj(['ok' => false, 'code' => 'INVALID_IMAGE']);
            }
            if (substr($img, 0, 4) === 'RIFF' && substr($img, 8, 4) === 'WEBP') {
                $mime = 'image/webp';
            } elseif (substr($img, 0, 3) === "\xff\xd8\xff") {
                $mime = 'image/jpeg';
            } elseif (substr($img, 0, 8) === "\x89PNG\r\n\x1a\n") {
                $mime = 'image/png';
            } else {
                return self::obj(['ok' => false, 'code' => 'INVALID_IMAGE']);
            }
        }
        $ip = $ctx->header('cf-connecting-ip') ?? trim(explode(',', (string) ($ctx->header('x-forwarded-for') ?? ''))[0], ' ');
        $iph = $ip !== '' ? hash('sha256', 'vfc:'.$ip) : null;
        if ($iph !== null) {
            if (DB::table('video_funnel_comments')->where('ip_hash', $iph)->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 600))->count() >= 3
                || DB::table('video_funnel_comments')->where('ip_hash', $iph)->where('created_at', '>', gmdate('Y-m-d H:i:s', time() - 86400))->count() >= 10) {
                return self::obj(['ok' => false, 'code' => 'RATE_LIMITED']);
            }
        }
        if (DB::table('video_funnel_comments')->where('funnel_id', $fid)->where('status', 'pending')->count() >= 500) {
            return self::obj(['ok' => false, 'code' => 'RATE_LIMITED']);
        }
        $dev = self::nb($device);
        self::w($ctx)->insertRow('video_funnel_comments', ['funnel_id' => $fid, 'name' => $n, 'body' => $b,
            'avatar' => $mime !== null ? base64_encode($img) : null, 'avatar_mime' => $mime, 'ip_hash' => $iph,
            'device_id' => $dev === null ? null : mb_substr($dev, 0, 100)]);

        return self::obj(['ok' => true]);
    }
}
