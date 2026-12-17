<?php

namespace App\Edge\Fns;

use App\Edge\Bg;
use App\Edge\EdgeFn;
use App\Edge\Lib\CheckoutRestrictions as CR;
use App\Edge\Lib\RiskEngine;
use App\Edge\Lib\SpinOffer;
use App\Edge\Lib\Velocity;
use App\Edge\Out;
use App\Edge\Registry;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use Illuminate\Http\Response;

/** Port of supabase/functions/create-order-secure/index.ts — the only trusted order-creation path. */
class CreateOrderSecure extends EdgeFn
{
    private const ADMIN_PHONE_UNUSED = '8801XXXXXXXXX';

    /** JS truthiness */
    private static function t(mixed $v): bool
    {
        return ! ($v === null || $v === false || $v === '' || $v === 0 || $v === 0.0);
    }

    private static function normalizeFamilyName(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s*\(\s*[0-9]+\s*capsules?\s*\)\s*$/i', '', $name)));
    }

    private function jsonResponse(array $body, int $status = 200): Response
    {
        return Out::json($body, $status);
    }

    private function businessError(array $payload): Response
    {
        return $this->jsonResponse(['success' => false] + $payload, 200);
    }

    private function logDecision(Sb $sb, array $row): void
    {
        try {
            $r = $sb->from('fraud_check_logs')->insert($row)->get();
            if ($r->error) {
                error_log('fraud_check_logs insert failed: '.($r->error['message'] ?? ''));
            }
        } catch (\Throwable $e) {
            error_log('fraud_check_logs insert failed: '.$e->getMessage());
        }
    }

    private function issueAccessToken(Sb $sb, string $orderId): ?string
    {
        try {
            $r = $sb->rpc('issue_order_access_token', ['_order_id' => $orderId, '_ttl_hours' => 72]);
            if ($r->error) {
                error_log('issue_order_access_token failed: '.($r->error['message'] ?? ''));

                return null;
            }

            return is_string($r->data) ? $r->data : null;
        } catch (\Throwable $e) {
            error_log('issue_order_access_token threw: '.$e->getMessage());

            return null;
        }
    }

    private function resolveShipping(Sb $sb, string $zone, bool $free): float|int
    {
        if ($free) {
            return 0;
        }
        $rates = $sb->from('site_settings')->select('value')->eq('key', 'shipping_rates')->maybeSingle()->data['value'] ?? [];
        $rates = is_array($rates) ? $rates : [];
        $fallback = $zone === 'inside_dhaka' ? 60 : 120;
        $v = U::num($rates[$zone] ?? null);
        // Number(undefined) is NaN (→ fallback); Number(null) is 0
        if (! array_key_exists($zone, $rates)) {
            $v = null;
        }

        return ($v !== null && is_finite($v) && $v >= 0) ? $v : $fallback;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return $this->businessError(['error' => 'Method not allowed']);
        }

        $sb = Sb::admin();
        $clientIp = $req->ip ?: null;
        $userAgent = $req->header('user-agent');

        if (! $req->validJson()) {
            return $this->businessError(['error' => 'Invalid JSON body']);
        }
        $b = $req->json();
        if (! is_array($b)) {
            $b = [];
        }

        // ── 0. Idempotency
        $idem = is_string($b['idempotency_key'] ?? null) ? mb_substr($b['idempotency_key'], 0, 64) : null;
        if ($idem !== null && $idem !== '') {
            try {
                $since = U::iso(U::nowMs() - 10 * 60 * 1000);
                $r = $sb->from('orders')->select('id, order_number, risk_level, manual_review_status, total')
                    ->gte('created_at', $since)->contains('metadata', ['idempotency_key' => $idem])->limit(1)->maybeSingle();
                $existing = $r->data;
                if (! empty($existing['id'])) {
                    return $this->jsonResponse([
                        'success' => true, 'order_id' => $existing['id'], 'order_number' => $existing['order_number'],
                        'access_token' => $this->issueAccessToken($sb, $existing['id']),
                        'risk_level' => $existing['risk_level'], 'manual_review_status' => $existing['manual_review_status'],
                        'requires_advance_payment' => false, 'advance_amount' => 0, 'advance_type' => null, 'deduped' => true,
                    ] + (self::t($b['spin_slug'] ?? null) ? ['order_total' => (float) $existing['total']] : []));
                }
            } catch (\Throwable $e) {
                error_log('idempotency lookup failed: '.$e->getMessage());
            }
        } else {
            $idem = null;
        }

        // ── 1. Phone & basics
        $phone = CR::normalizeBDPhone($b['phone'] ?? null);
        if (! $phone) {
            return $this->businessError(['error' => 'সঠিক বাংলাদেশী ফোন নম্বর দিন (01XXXXXXXXX)', 'code' => 'INVALID_PHONE']);
        }
        if (! self::t($b['name'] ?? null) || mb_strlen(trim((string) $b['name'])) < 2) {
            return $this->businessError(['error' => 'নাম লিখুন', 'code' => 'INVALID_NAME']);
        }

        // ── 1b. Video funnel / spin funnel
        $funnel = null;
        $spinOffer = null;
        $spinFunnel = null;
        if (self::t($b['spin_slug'] ?? null)) {
            $slug = $b['spin_slug'];
            $dev = $b['device_id'] ?? null;
            if (self::t($b['funnel_slug'] ?? null) || ! is_string($slug) || ! preg_match('/^[a-z0-9][a-z0-9-]{1,59}$/', $slug)
                || ! is_string($dev) || ! preg_match('/^[0-9a-f-]{36}$/i', $dev)) {
                return $this->businessError(['error' => 'Invalid spin offer', 'code' => 'SPIN_INVALID']);
            }
            $sf = $sb->from('spin_funnels')->select('id,slug,product_id,is_active')->eq('slug', $slug)->eq('is_active', true)->maybeSingle()->data;
            if (! $sf) {
                return $this->businessError(['error' => 'This spin offer is unavailable.', 'code' => 'SPIN_UNAVAILABLE']);
            }
            $sr = $sb->rpc('spin_funnel_result', ['_slug' => $sf['slug'], '_device_id' => $dev, '_claim' => false]);
            $saved = $sr->data;
            if ($sr->error || ! SpinOffer::isOffer($saved) || ($saved['id'] ?? null) !== ($b['spin_result_id'] ?? null)) {
                return $this->businessError(['error' => 'Complete your spin before ordering.', 'code' => 'SPIN_REQUIRED']);
            }
            $spinOffer = $saved;
            $spinFunnel = ['product_id' => $saved['product_id']] + $sf;
            $b['selected_product_id'] = $saved['product_id'];
            $b['variant_id'] = null;
            $b['landing_product_id'] = null;
            $b['landing_page_id'] = null;
            $b['district'] = null;
            $b['area'] = null;
            $b['shipping_zone'] = 'outside_dhaka';
            $b['items'] = [['product_id' => $saved['product_id'], 'product_name' => '', 'product_price' => 0, 'quantity' => 1]];
            $b['total'] = 0;
        }
        $funnelSlug = is_string($b['funnel_slug'] ?? null) ? mb_substr(mb_strtolower(trim($b['funnel_slug'])), 0, 60) : '';
        if ($funnelSlug !== '') {
            $fr = $sb->from('video_funnels')->select('id, slug, product_id, status, is_active')->eq('slug', $funnelSlug)->maybeSingle();
            $f = $fr->data;
            if ($fr->error || ! $f || ($f['status'] ?? null) !== 'published' || ($f['is_active'] ?? null) !== true) {
                return $this->businessError(['error' => 'এই অফারটি এখন চালু নেই।', 'code' => 'FUNNEL_UNAVAILABLE']);
            }
            $funnel = ['id' => $f['id'], 'slug' => $f['slug'], 'product_id' => $f['product_id']];
            $b['selected_product_id'] = $f['product_id'];
            $b['variant_id'] = null;
            $b['landing_product_id'] = null;
            $b['landing_page_id'] = null;
            $b['district'] = null;
            $b['area'] = null;
            $b['shipping_zone'] = null;
            $b['address'] = is_string($b['address'] ?? null) ? mb_substr(trim($b['address']), 0, 500) : '';
            $b['items'] = [['product_id' => $f['product_id'], 'product_name' => '', 'product_price' => 0, 'quantity' => 1]];
            $b['total'] = 0;
        }
        if (! $funnel && (! self::t($b['address'] ?? null) || mb_strlen(trim((string) $b['address'])) < 10)) {
            return $this->businessError(['error' => 'সম্পূর্ণ ঠিকানা দিন', 'code' => 'INVALID_ADDRESS']);
        }
        if (! is_array($b['items'] ?? null) || ! array_is_list($b['items']) || count($b['items']) === 0) {
            return $this->businessError(['error' => 'অর্ডার আইটেম পাওয়া যায়নি', 'code' => 'NO_ITEMS']);
        }
        $tot = $b['total'] ?? null;
        if (! (is_int($tot) || is_float($tot)) || ! is_finite((float) $tot) || $tot < 0) {
            return $this->businessError(['error' => 'অর্ডার টোটাল ভুল', 'code' => 'BAD_TOTAL']);
        }

        // Server-authoritative pricing
        $firstItem = is_array($b['items'][0] ?? null) ? $b['items'][0] : [];
        $selectedProductId = self::t($b['selected_product_id'] ?? null) ? $b['selected_product_id']
            : (self::t($b['variant_id'] ?? null) ? $b['variant_id'] : ($firstItem['product_id'] ?? null));
        $qty = (int) max(1, U::n0($firstItem['quantity'] ?? null) ?: 1);
        $zone = ($b['shipping_zone'] ?? null) === 'inside_dhaka' ? 'inside_dhaka' : 'outside_dhaka';
        if (! self::t($selectedProductId)) {
            return $this->businessError(['error' => 'প্যাকেজ নির্বাচন করুন', 'code' => 'NO_SELECTED_PRODUCT']);
        }

        $sp = $sb->from('products')->select('id,name,name_en,slug,sku,price,compare_price,cost_price,stock_quantity,free_shipping,is_active')
            ->eq('id', $selectedProductId)->maybeSingle();
        $selectedProduct = $sp->data;
        if ($sp->error || ! $selectedProduct || ($selectedProduct['is_active'] ?? null) !== true) {
            return $this->businessError(['error' => 'নির্বাচিত প্যাকেজ পাওয়া যায়নি', 'code' => 'INVALID_SELECTED_PRODUCT']);
        }

        if (self::t($b['landing_product_id'] ?? null) && $b['landing_product_id'] !== $selectedProduct['id']) {
            $lp = $sb->from('products')->select('id,name,name_en,is_active')->eq('id', $b['landing_product_id'])->maybeSingle()->data;
            if (! $lp || ($lp['is_active'] ?? null) !== true) {
                return $this->businessError(['error' => 'ল্যান্ডিং প্রোডাক্ট পাওয়া যায়নি', 'code' => 'INVALID_LANDING_PRODUCT']);
            }
            $lf = self::normalizeFamilyName((string) (($lp['name_en'] ?? null) ?: ($lp['name'] ?? '')));
            $sfam = self::normalizeFamilyName((string) (($selectedProduct['name_en'] ?? null) ?: ($selectedProduct['name'] ?? '')));
            if ($lf === '' || $lf !== $sfam) {
                return $this->businessError(['error' => 'নির্বাচিত প্যাকেজ এই ল্যান্ডিং পেজের নয়', 'code' => 'PRODUCT_MISMATCH']);
            }
        }

        $serverUnitPrice = $spinOffer ? (U::num($spinOffer['offer_price']) ?? 0) : (U::n0($selectedProduct['price']));
        $freeShip = ($selectedProduct['free_shipping'] ?? null) === true;
        $serverShipping = $this->resolveShipping($sb, $zone, $freeShip);
        $serverSubtotal = $serverUnitPrice * $qty;
        $serverTotal = $serverSubtotal + $serverShipping;
        $b['free_shipping'] = $freeShip;
        $b['shipping_zone'] = $freeShip ? 'inside_dhaka' : $zone;
        $b['shipping_cost'] = $serverShipping;
        $b['subtotal'] = $serverSubtotal;
        $b['total'] = $serverTotal;
        $b['items'] = [[
            'product_id' => $selectedProduct['id'],
            'product_name' => ($selectedProduct['name_en'] ?? null) ?: $selectedProduct['name'],
            'product_price' => $serverUnitPrice, 'quantity' => $qty, 'cost_price' => U::n0($selectedProduct['cost_price'] ?? null),
        ]];

        // ── 2. Restrictions (device-aware) + atomic lock
        $deviceId = CR::sanitizeDeviceId($b['device_id'] ?? null);
        $deviceFp = CR::sanitizeFp($b['device_fp'] ?? null);
        $clientSignals = is_array($b['client_signals'] ?? null) ? $b['client_signals'] : [];
        $lockKey = 'checkout:'.($deviceId ?: 'nodev').':'.$phone;
        $lockAcquired = false;
        try {
            $lr = $sb->rpc('acquire_checkout_lock', ['_key' => $lockKey, '_ttl_seconds' => 20]);
            $lockAcquired = $lr->data === true;
        } catch (\Throwable $e) {
            error_log('acquire_checkout_lock failed: '.$e->getMessage());
        }
        if (! $lockAcquired) {
            return $this->businessError(['error' => 'আপনার অর্ডারটি প্রসেস হচ্ছে। অনুগ্রহ করে অপেক্ষা করুন।', 'code' => 'ORDER_IN_PROGRESS']);
        }
        $releaseLock = function () use ($sb, $lockKey) {
            try {
                $sb->rpc('release_checkout_lock', ['_key' => $lockKey]);
            } catch (\Throwable) {
            }
        };

        // Everything from here releases the lock on any exit, including unexpected exceptions.
        try {
            return $this->createUnderLock($sb, $b, $req, $phone, $deviceId, $clientIp, $userAgent, $idem, $funnel, $spinOffer, $spinFunnel, $selectedProduct, $releaseLock);
        } catch (\Throwable $e) {
            $releaseLock();
            throw $e;
        }
    }

    /** risk_config.otp_on_risk (default on) and SMS must be enabled, otherwise customers could never complete the OTP. */
    private function otpOnRiskEnabled(Sb $sb): bool
    {
        try {
            $risk = $sb->from('site_settings')->select('value')->eq('key', 'risk_config')->maybeSingle()->data['value'] ?? null;
            if (is_array($risk) && ($risk['otp_on_risk'] ?? null) === false) {
                return false;
            }
            $sms = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;

            return is_array($sms) && ($sms['is_enabled'] ?? null) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function createUnderLock(Sb $sb, array $b, Req $req, string $phone, ?string $deviceId, ?string $clientIp, ?string $userAgent, ?string $idem,
        ?array $funnel, ?array $spinOffer, ?array $spinFunnel, array $selectedProduct, \Closure $releaseLock): Response
    {
        $deviceFp = CR::sanitizeFp($b['device_fp'] ?? null);
        $decision = CR::evaluate($sb, ['phone' => $phone, 'deviceId' => $deviceId, 'ip' => $clientIp, 'fp' => $b['device_fp'] ?? null,
            'name' => $b['name'] ?? null, 'address' => $b['address'] ?? null,
            'productIds' => array_column($b['items'], 'product_id')]);

        if (! $decision['allowed']) {
            $this->logDecision($sb, [
                'phone' => $phone, 'customer_type' => 'blocked',
                'action_taken' => $decision['code'] === 'BLOCKED_PERMANENT' ? 'blocked' : 'rate_limited',
                'blocked_reason' => $decision['reason'], 'ip_address' => $clientIp, 'user_agent' => $userAgent,
                'metadata' => ['restriction_code' => $decision['code'], 'matched_by' => $decision['matched_by'], 'device_id' => $deviceId,
                    'matched_orders' => array_map(fn ($o) => $o['order_number'], $decision['orders'])],
            ]);
            CR::recordDeviceLink($sb, $deviceId, $phone, null, false);
            $releaseLock();

            return $this->businessError([
                'error' => CR::message($decision['code']),
                'code' => $decision['code'] === 'BLOCKED_PERMANENT' ? 'BLOCKED' : $decision['code'],
                'restriction_code' => $decision['code'], 'matched_by' => $decision['matched_by'],
                'existing_orders' => array_map(fn ($o) => ['order_number' => $o['order_number'], 'status' => $o['status']], $decision['orders']),
                'retry_after_seconds' => $decision['retry_after_seconds'],
            ]);
        }

        // ── 3a. Velocity
        $velocityCfg = Velocity::readConfig($sb);
        $velocity = Velocity::evaluate($sb, $phone, $deviceId, $velocityCfg);
        Velocity::recordAttempt($sb, $phone, $deviceId, $clientIp, 'attempt');

        if ($velocityCfg['enabled'] && $velocity['exceeded'] && $velocityCfg['action'] === 'block') {
            $this->logDecision($sb, [
                'phone' => $phone, 'customer_type' => 'blocked', 'action_taken' => 'rate_limited',
                'blocked_reason' => 'velocity_'.$velocity['attempts'].'_in_'.$velocityCfg['windowMinutes'].'m',
                'ip_address' => $clientIp, 'user_agent' => $userAgent,
                'metadata' => ['restriction_code' => 'VELOCITY_LIMIT', 'device_id' => $deviceId, 'matched_by' => $velocity['matched_by'],
                    'attempts' => $velocity['attempts'], 'window_minutes' => $velocityCfg['windowMinutes'],
                    'max_attempts' => $velocityCfg['maxAttempts'], 'retry_after_seconds' => $velocity['retry_after_seconds']],
            ]);
            CR::recordDeviceLink($sb, $deviceId, $phone, null, false);
            $releaseLock();

            return $this->businessError(['error' => Velocity::blockMessage($velocity['retry_after_seconds']), 'code' => 'VELOCITY_LIMIT',
                'restriction_code' => 'VELOCITY_LIMIT', 'matched_by' => $velocity['matched_by'], 'retry_after_seconds' => $velocity['retry_after_seconds']]);
        }

        // ── 3b. DB-backed new-customer detection
        $isExisting = false;
        try {
            $cc = $sb->from('customers')->select('id', ['count' => 'exact', 'head' => true])->eq('phone', $phone)->get();
            $oc = $sb->from('orders')->select('id', ['count' => 'exact', 'head' => true])->eq('customer_phone', $phone)->eq('is_deleted', false)
                ->not('status', 'in', ['cancelled', 'trash'])->get();
            $isExisting = ($cc->count ?? 0) > 0 || ($oc->count ?? 0) > 0;
        } catch (\Throwable $e) {
            error_log('existing-customer lookup failed: '.$e->getMessage());
            $isExisting = false;
        }

        // ── 4. toggles / risk_config
        $otpFeature = $this->flag($sb, 'otp');
        $fraudFeature = $this->flag($sb, 'fraud');
        $safeThreshold = 80;
        $mediumThreshold = 60;
        $ratingCheckEnabled = $fraudFeature;
        $otpEnabled = $otpFeature;
        $autoFlagHigh = true;
        $autoFlagNew = false;
        try {
            $v = $sb->from('site_settings')->select('value')->eq('key', 'risk_config')->maybeSingle()->data['value'] ?? null;
            if (is_array($v)) {
                if (($n = U::num($v['safe_threshold'] ?? null)) !== null && array_key_exists('safe_threshold', $v)) {
                    $safeThreshold = $n;
                }
                if (($n = U::num($v['medium_threshold'] ?? null)) !== null && array_key_exists('medium_threshold', $v)) {
                    $mediumThreshold = $n;
                }
                if (is_bool($v['rating_check_enabled'] ?? null)) {
                    $ratingCheckEnabled = $v['rating_check_enabled'];
                }
                if (is_bool($v['otp_enabled'] ?? null)) {
                    $otpEnabled = $v['otp_enabled'];
                }
                if (is_bool($v['auto_flag_high'] ?? null)) {
                    $autoFlagHigh = $v['auto_flag_high'];
                }
                if (is_bool($v['auto_flag_new'] ?? null)) {
                    $autoFlagNew = $v['auto_flag_new'];
                }
            }
        } catch (\Throwable $e) {
            error_log('risk_config read failed, using defaults: '.$e->getMessage());
        }
        if ($mediumThreshold >= $safeThreshold) {
            $mediumThreshold = max(0, $safeThreshold - 1);
        }

        $rating = null;
        $totalDeliveries = 0;
        $deliveredCount = 0;
        $isFallback = false;
        $gatewayConfigured = true;
        $threshold = 60;
        // Courier rating is not checked at checkout (speed); the admin panel shows it.
        $ratingCheckEnabled = false;

        $successRate = $totalDeliveries > 0 ? (int) round(($deliveredCount / $totalDeliveries) * 100) : 0;

        $customerType = 'new';
        $requireOtp = false;
        $requireAdvance = false;
        $advanceAmount = 0;
        $advanceType = null;
        $riskLevel = 'unknown';

        if (! $isExisting) {
            $customerType = 'new';
            $requireOtp = $otpEnabled;
            $riskLevel = 'new';
        } elseif (! $ratingCheckEnabled) {
            $customerType = 'good';
            $riskLevel = 'safe';
        } elseif ($isFallback || $totalDeliveries === 0) {
            $customerType = 'new';
            $requireOtp = $otpEnabled;
            $riskLevel = 'new';
        } elseif ($successRate >= $safeThreshold) {
            $customerType = 'good';
            $riskLevel = 'safe';
        } elseif ($successRate >= $mediumThreshold) {
            $customerType = 'low';
            $riskLevel = 'medium';
        } else {
            $customerType = 'low';
            $riskLevel = 'high';
        }

        $flaggedByRating = ($autoFlagHigh && ($riskLevel === 'high' || $riskLevel === 'medium')) || ($autoFlagNew && $riskLevel === 'new');

        // ── 4b. Risk engine
        $riskCfg = RiskEngine::readConfig($sb);
        $risk = RiskEngine::assess($sb, [
            'phone' => $phone, 'deviceId' => $deviceId, 'ip' => $clientIp, 'fp' => $b['device_fp'] ?? null, 'clientSignals' => $b['client_signals'] ?? null,
            'name' => $b['name'] ?? null, 'address' => $b['address'] ?? null,
            'courier' => $ratingCheckEnabled ? ['totalOrders' => $totalDeliveries, 'successRate' => $successRate, 'isNew' => $isFallback || $totalDeliveries === 0] : null,
            'courierThreshold' => $mediumThreshold,
        ], $riskCfg);

        if ($risk['decision'] === 'block') {
            $this->logDecision($sb, [
                'phone' => $phone, 'customer_type' => $customerType, 'action_taken' => 'blocked', 'blocked_reason' => 'risk_score_'.$risk['score'],
                'success_rate' => $successRate, 'total_orders' => $totalDeliveries, 'delivered_orders' => $deliveredCount,
                'ip_address' => $clientIp, 'user_agent' => $userAgent,
                'metadata' => ['restriction_code' => 'RISK_BLOCKED', 'device_id' => $deviceId, 'risk_score' => $risk['score'],
                    'risk_engine_level' => $risk['level'], 'risk_signals' => $risk['signals']],
            ]);
            CR::recordDeviceLink($sb, $deviceId, $phone, null, false);
            $releaseLock();

            return $this->businessError(['error' => RiskEngine::blockMessage(), 'code' => 'RISK_BLOCKED', 'restriction_code' => 'RISK_BLOCKED']);
        }

        // Suspicious (review level or worse) → ask for an SMS OTP when SMS can actually be sent; otherwise the order still goes to manual review.
        $riskOtp = false;
        if (! $requireOtp && in_array($risk['level'], ['review', 'high', 'block'], true) && $this->otpOnRiskEnabled($sb)) {
            $requireOtp = true;
            $riskOtp = true;
            $riskLevel = 'suspicious';
        }

        $velocityNeedsReview = $velocityCfg['enabled'] && $velocity['exceeded'];
        $needsReview = $flaggedByRating || $risk['decision'] === 'review' || $velocityNeedsReview;
        $manualReviewStatus = $needsReview ? 'pending_review' : 'none';

        // ── 5. OTP token consumption (new customers only)
        $otpSatisfied = null;
        if ($requireOtp) {
            $token = trim((string) ($b['otp_token'] ?? ''));
            $logBase = ['phone' => $phone, 'customer_type' => $customerType, 'success_rate' => $successRate, 'threshold' => $threshold,
                'total_orders' => $totalDeliveries, 'delivered_orders' => $deliveredCount, 'action_taken' => 'require_otp', 'otp_required' => true];
            if ($token === '') {
                $this->logDecision($sb, $logBase + ['otp_satisfied' => false, 'ip_address' => $clientIp, 'user_agent' => $userAgent]);
                $releaseLock();

                return $this->businessError(['error' => $riskOtp ? 'নিরাপত্তার জন্য আপনার মোবাইল নম্বরটি OTP দিয়ে ভেরিফাই করুন।' : 'নতুন কাস্টমার হিসেবে অর্ডার করতে মোবাইল OTP ভেরিফাই করুন।', 'code' => 'OTP_REQUIRED', 'reason' => $riskOtp ? 'risk' : 'new_customer']);
            }
            $otpRow = $sb->from('otp_verifications')->select('id, phone, expires_at, consumed_at')->eq('token_hash', U::sha256($token))->maybeSingle()->data;
            $valid = $otpRow && $otpRow['phone'] === $phone && empty($otpRow['consumed_at']) && (U::ms($otpRow['expires_at']) ?? 0) > U::nowMs();
            if (! $valid) {
                $otpSatisfied = false;
                $this->logDecision($sb, $logBase + [
                    'otp_satisfied' => false,
                    'blocked_reason' => ! $otpRow ? 'token_not_found' : ($otpRow['phone'] !== $phone ? 'token_phone_mismatch' : (! empty($otpRow['consumed_at']) ? 'token_already_consumed' : 'token_expired')),
                    'ip_address' => $clientIp, 'user_agent' => $userAgent,
                ]);
                $releaseLock();

                return $this->businessError(['error' => 'OTP ভেরিফিকেশন মেয়াদ শেষ। আবার OTP নিন।', 'code' => 'OTP_INVALID']);
            }
            $otpSatisfied = true;
            $sb->from('otp_verifications')->update(['consumed_at' => U::iso()])->eq('id', $otpRow['id'])->get();
        }

        // ── 8. Insert order + items
        $customerId = null;
        $orderId = U::uuid();
        $tempOrderNumber = '';
        $sr = $sb->rpc('next_order_number');
        if ($sr->error || ! $sr->data) {
            error_log('next_order_number failed: '.json_encode($sr->error));
        }
        $tempOrderNumber = $sr->data ? (string) $sr->data : '';
        if ($tempOrderNumber === '') {
            $tempOrderNumber = 'SM-'.strtoupper(base_convert((string) U::nowMs(), 10, 36));
        }

        $a = is_array($b['attribution'] ?? null) ? $b['attribution'] : [];
        $g = fn (string $k) => $a[$k] ?? null;
        $lower = fn ($v) => mb_strtolower((string) ($v ?: ''));
        $mobile = (bool) preg_match('/mobile|iphone|android/', mb_strtolower((string) ($userAgent ?? '')));
        $fbHit = self::t($g('fbclid')) || self::t($g('fbc')) || str_contains($lower($g('utm_source')), 'facebook');

        $trafficSource = match (true) {
            $fbHit => 'facebook',
            $lower($g('utm_source')) === 'google' => 'google',
            $lower($g('utm_source')) === 'tiktok' => 'tiktok',
            self::t($g('utm_source')) => 'referral',
            self::t($g('referrer')) => 'referral',
            default => 'direct',
        };
        $trafficMedium = match (true) {
            $fbHit => $mobile ? 'facebook_mobile' : 'facebook_desktop',
            $lower($g('utm_medium')) === 'cpc' => 'cpc',
            default => 'organic',
        };
        $sourcePlatform = (self::t($g('fbclid')) || self::t($g('fbc')) || self::t($g('campaign_id')) || str_contains($lower($g('utm_source')), 'facebook')) ? 'meta'
            : (self::t($g('ttclid')) ? 'tiktok' : null);
        $campaign = ($g('campaign_name') ?: $g('utm_campaign')) ?: null;
        $none = fn ($v) => self::t($v) ? $v : null;
        $freeShip = ($selectedProduct['free_shipping'] ?? null) === true;
        $orderSource = $funnel ? 'video_funnel' : 'website_checkout';

        $risk_score = $risk['score'] > 0 ? $risk['score'] : ($rating !== null ? max(0, 100 - (float) $rating) : 0);

        $orderRow = [
            'id' => $orderId, 'order_number' => $tempOrderNumber, 'customer_id' => $customerId,
            'customer_name' => trim((string) $b['name']), 'customer_phone' => $phone, 'customer_email' => $none($b['email'] ?? null),
            'customer_address' => $funnel ? (trim((string) ($b['address'] ?? '')) ?: null) : trim((string) $b['address']),
            'shipping_district' => $none($b['district'] ?? null), 'shipping_area' => $none($b['area'] ?? null),
            'shipping_zone' => ($b['free_shipping'] ?? false) ? 'inside_dhaka' : $none($b['shipping_zone'] ?? null),
            'shipping_cost' => U::n0($b['shipping_cost'] ?? null), 'subtotal' => U::n0($b['subtotal'] ?? null), 'total' => U::n0($b['total'] ?? null),
            'notes' => $none($b['notes'] ?? null), 'device_id' => $deviceId, 'device_fp' => $deviceFp, 'ip_address' => $clientIp, 'user_agent' => $userAgent,
            'risk_score' => $risk_score, 'risk_level' => $riskLevel, 'manual_review_status' => $manualReviewStatus,
            'customer_rating' => $rating !== null ? (float) $rating : null, 'is_flagged' => $needsReview,
            'requires_advance_payment' => false, 'advance_payment_status' => 'not_required', 'advance_payment_amount' => null, 'payment_method' => 'cod',
            'fbp' => $none($g('fbp')), 'fbc' => $none($g('fbc')), 'utm_source' => $none($g('utm_source')), 'utm_medium' => $none($g('utm_medium')),
            'utm_campaign' => $none($g('utm_campaign')), 'attribution_data' => U::obj($a),
            'purchase_event_id' => 'purchase:'.$tempOrderNumber, 'purchase_event_status' => 'pending',
            'landing_page_id' => $none($b['landing_page_id'] ?? null),
            'source' => $spinFunnel ? 'spin_funnel' : ($funnel ? 'video_funnel' : (($b['source'] ?? null) ?: 'landing')),
            'order_source' => $orderSource,
            'traffic_source' => $trafficSource, 'traffic_medium' => $trafficMedium, 'campaign_name' => $campaign,
            'source_platform' => $sourcePlatform, 'source_campaign' => $campaign,
            'source_adset' => ($g('adset_name') ?: $g('utm_content')) ?: null, 'source_ad' => ($g('ad_name') ?: $g('utm_term')) ?: null,
            'metadata' => [
                'created_via' => 'create-order-secure', 'idempotency_key' => $idem,
            ] + ($spinFunnel && $spinOffer ? ['spin_offer' => ['funnel_id' => $spinFunnel['id'], 'slug' => $spinFunnel['slug'], 'result_id' => $spinOffer['id'],
                'original_price' => U::num($spinOffer['original_price']), 'offer_price' => U::num($spinOffer['offer_price']), 'wheel_result' => $spinOffer['wheel_result']]] : [])
            + ($funnel ? ['funnel' => ['id' => $funnel['id'], 'slug' => $funnel['slug'], 'address_pending' => trim((string) ($b['address'] ?? '')) === '']] : [])
            + [
                'selected_product_id' => $selectedProduct['id'],
                'selected_product_name' => ($selectedProduct['name_en'] ?? null) ?: $selectedProduct['name'],
                'selected_product_slug' => $selectedProduct['slug'], 'selected_product_sku' => $selectedProduct['sku'],
                'selected_compare_price' => $spinOffer ? U::num($spinOffer['original_price']) : $selectedProduct['compare_price'],
                'selected_free_shipping' => $freeShip, 'customer_type' => $customerType, 'success_rate' => $successRate, 'threshold' => $threshold,
                'otp_required' => $requireOtp,
                'risk' => ['level' => $riskLevel, 'customer_type' => $customerType, 'success_rate' => $successRate, 'total_deliveries' => $totalDeliveries,
                    'delivered' => $deliveredCount, 'rating' => $rating, 'safe_threshold' => $safeThreshold, 'medium_threshold' => $mediumThreshold,
                    'manual_review_status' => $manualReviewStatus],
                'risk_engine' => ['score' => $risk['score'], 'level' => $risk['level'], 'decision' => $risk['decision'], 'degraded' => $risk['degraded'],
                    'signals' => $risk['signals'], 'review_threshold' => $riskCfg['reviewThreshold'], 'high_threshold' => $riskCfg['highThreshold'],
                    'block_threshold' => $riskCfg['blockThreshold'], 'auto_block' => $riskCfg['autoBlock']],
                'velocity' => ['enabled' => $velocityCfg['enabled'], 'attempts' => $velocity['attempts'], 'exceeded' => $velocity['exceeded'],
                    'window_minutes' => $velocityCfg['windowMinutes'], 'max_attempts' => $velocityCfg['maxAttempts'], 'action' => $velocityCfg['action'],
                    'scope' => $velocityCfg['scope'], 'degraded' => $velocity['degraded']],
                'source_attribution' => [
                    'order_source' => $orderSource, 'attribution_source' => 'matched_by_checkout',
                    'landing_page_slug' => $funnel ? null : ($none($b['landing_page_slug'] ?? null)),
                ] + ($funnel ? ['funnel_slug' => $funnel['slug']] : []) + [
                    'product_slug' => $none($b['product_slug'] ?? null), 'campaign_id' => $none($g('campaign_id')), 'adset_id' => $none($g('adset_id')),
                    'ad_id' => $none($g('ad_id')), 'campaign_name' => $campaign, 'adset_name' => ($g('adset_name') ?: $g('utm_content')) ?: null,
                    'ad_name' => ($g('ad_name') ?: $g('utm_term')) ?: null, 'fbclid' => $none($g('fbclid')), 'fbp' => $none($g('fbp')), 'fbc' => $none($g('fbc')),
                ],
            ],
        ];

        $ins = $sb->from('orders')->insert([$orderRow])->get();
        $orderErr = $ins->error;
        if ($orderErr && ($orderErr['code'] ?? null) === '23505' && $idem && str_contains((string) ($orderErr['message'] ?? ''), 'orders_idempotency_key_uniq')) {
            $existing = $sb->from('orders')->select('id, order_number, risk_level, manual_review_status, total')->eq('metadata->>idempotency_key', $idem)->maybeSingle()->data;
            $releaseLock();
            if (! empty($existing['id'])) {
                return $this->jsonResponse([
                    'success' => true, 'order_id' => $existing['id'], 'order_number' => $existing['order_number'],
                    'access_token' => $this->issueAccessToken($sb, $existing['id']), 'risk_level' => $existing['risk_level'],
                    'manual_review_status' => $existing['manual_review_status'], 'requires_advance_payment' => false, 'advance_amount' => 0,
                    'advance_type' => null, 'deduped' => true,
                ] + (self::t($b['spin_slug'] ?? null) ? ['order_total' => (float) $existing['total']] : []));
            }

            return $this->businessError(['error' => 'অর্ডার তৈরি করা যায়নি। আবার চেষ্টা করুন।', 'code' => 'ORDER_INSERT_FAILED']);
        }
        // Self-heal order-number collisions: draw a fresh sequence number and retry.
        for ($attempt = 0; $orderErr && ($orderErr['code'] ?? null) === '23505' && $attempt < 5; $attempt++) {
            $nr = $sb->rpc('next_order_number');
            if (! $nr->data) {
                break;
            }
            $orderRow['order_number'] = (string) $nr->data;
            $orderRow['purchase_event_id'] = 'purchase:'.$nr->data;
            $tempOrderNumber = $orderRow['order_number'];
            $orderErr = $sb->from('orders')->insert([$orderRow])->get()->error;
        }
        if ($orderErr) {
            error_log('order insert failed: '.json_encode($orderErr));
            $this->logDecision($sb, [
                'phone' => $phone, 'customer_type' => $customerType, 'success_rate' => $successRate, 'threshold' => $threshold,
                'total_orders' => $totalDeliveries, 'delivered_orders' => $deliveredCount, 'action_taken' => 'blocked',
                'blocked_reason' => 'order_insert_failed: '.($orderErr['message'] ?? ''), 'otp_required' => $requireOtp, 'otp_satisfied' => $otpSatisfied,
                'ip_address' => $clientIp, 'user_agent' => $userAgent,
            ]);
            $releaseLock();

            return $this->businessError(['error' => 'অর্ডার তৈরি করা যায়নি। আবার চেষ্টা করুন।', 'code' => 'ORDER_INSERT_FAILED']);
        }

        $itemRows = array_map(fn ($it) => [
            'order_id' => $orderId, 'product_id' => $it['product_id'], 'product_name' => $it['product_name'],
            'product_price' => U::n0($it['product_price'] ?? null), 'quantity' => max(1, U::n0($it['quantity'] ?? null) ?: 1),
            'total' => U::n0($it['product_price'] ?? null) * (U::n0($it['quantity'] ?? null) ?: 1), 'cost_price' => U::n0($it['cost_price'] ?? null),
        ], $b['items']);
        $itemErr = $sb->from('order_items')->insert($itemRows)->get()->error;
        if ($itemErr) {
            error_log('order_items insert failed: '.json_encode($itemErr));
            $sb->from('orders')->delete()->eq('id', $orderId)->get();
            $releaseLock();

            return $this->jsonResponse(['error' => 'অর্ডার আইটেম যুক্ত করা যায়নি।', 'code' => 'ITEMS_INSERT_FAILED'], 500);
        }

        $releaseLock();

        // Server-side conversion: any open incomplete/draft checkout of this phone becomes part of this order.
        // (The browser-side cleanup call was fire-and-forget and was lost on navigation; funnel/spin pages never sent it.)
        try {
            $ph = preg_replace('/\D/', '', (string) $phone);
            $variants = array_values(array_unique(array_filter([$ph, preg_match('/^880\d{10}$/', $ph) ? '0'.substr($ph, 3) : null])));
            \Illuminate\Support\Facades\DB::table('abandoned_checkouts')->whereIn('phone', $variants)->whereIn('status', ['draft', 'incomplete'])
                ->whereNull('converted_order_id')->update(['status' => 'converted', 'admin_status' => 'converted', 'converted_order_id' => $orderId, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            error_log('abandoned convert failed: '.$e->getMessage());
        }

        // Post-order bookkeeping runs after the response is sent.
        $name = $b['name'];
        $address = trim((string) ($b['address'] ?? ''));
        Bg::defer(function () use ($sb, $phone, $name, $address, $deviceId, $orderId, $itemRows, $customerType, $successRate, $threshold, $totalDeliveries, $deliveredCount,
            $requireAdvance, $advanceAmount, $requireOtp, $otpSatisfied, $clientIp, $userAgent, $advanceType, $risk, $manualReviewStatus, $velocity, $deviceFp) {
            $customerId = null;
            try {
                $cr = Registry::invoke('check-courier-history', ['phone' => $phone, 'action' => 'upsert', 'name' => $name,
                    'address' => $address !== '' ? $address : null, 'device_id' => $deviceId]);
                $customerId = $cr->data['customerId'] ?? null;
                if ($customerId) {
                    $sb->from('orders')->update(['customer_id' => $customerId])->eq('id', $orderId)->get();
                }
            } catch (\Throwable $e) {
                error_log('customer upsert failed: '.$e->getMessage());
            }
            foreach ($itemRows as $row) {
                if (empty($row['product_id']) || empty($row['quantity'])) {
                    continue;
                }
                $r = $sb->rpc('apply_stock_delta', ['_product_id' => $row['product_id'], '_delta' => -$row['quantity'], '_reason' => 'order_create', '_reference_id' => $orderId]);
                if ($r->error) {
                    error_log('apply_stock_delta failed: '.json_encode($r->error));
                }
            }
            CR::recordDeviceLink($sb, $deviceId, $phone, $customerId, true, $deviceFp);
            $this->logDecision($sb, [
                'phone' => $phone, 'customer_type' => $customerType, 'success_rate' => $successRate, 'threshold' => $threshold,
                'total_orders' => $totalDeliveries, 'delivered_orders' => $deliveredCount,
                'action_taken' => $requireAdvance ? 'require_advance' : 'allowed', 'advance_required' => $requireAdvance,
                'advance_amount' => $requireAdvance ? $advanceAmount : null, 'otp_required' => $requireOtp, 'otp_satisfied' => $otpSatisfied,
                'order_id' => $orderId, 'ip_address' => $clientIp, 'user_agent' => $userAgent,
                'metadata' => ['advance_type' => $advanceType, 'risk_score' => $risk['score'], 'risk_engine_level' => $risk['level'],
                    'risk_signals' => $risk['signals'], 'manual_review_status' => $manualReviewStatus,
                    'velocity_attempts' => $velocity['attempts'], 'velocity_exceeded' => $velocity['exceeded']],
            ]);
        });

        return $this->jsonResponse([
            'success' => true, 'order_id' => $orderId, 'order_number' => $tempOrderNumber,
            'access_token' => $this->issueAccessToken($sb, $orderId), 'customer_type' => $customerType, 'risk_level' => $riskLevel,
            'manual_review_status' => $manualReviewStatus, 'order_total' => (float) U::n0($orderRow['total']), 'success_rate' => $successRate,
            'threshold' => $threshold, 'requires_advance_payment' => false, 'advance_amount' => 0, 'advance_type' => null,
            'gateway_configured' => $gatewayConfigured,
        ]);
    }

    /** _shared/settings.ts toggles (default OFF). */
    private function flag(Sb $sb, string $which): bool
    {
        try {
            if ($which === 'otp') {
                $a = $sb->from('site_settings')->select('value')->eq('key', 'checkout_otp_config')->maybeSingle()->data['value'] ?? null;
                if (is_array($a) && is_bool($a['checkout_otp_enabled'] ?? null)) {
                    return $a['checkout_otp_enabled'];
                }
                $b = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
                if (is_array($b) && is_bool($b['checkout_otp_enabled'] ?? null)) {
                    return $b['checkout_otp_enabled'];
                }

                return false;
            }
            $key = $which === 'fraud' ? 'fraud_check_config' : 'advance_payment_config';
            $v = $sb->from('site_settings')->select('value')->eq('key', $key)->maybeSingle()->data['value'] ?? null;

            return is_array($v) && ($v['is_enabled'] ?? null) === true;
        } catch (\Throwable $e) {
            error_log("flag($which) read failed: ".$e->getMessage());

            return false;
        }
    }
}
