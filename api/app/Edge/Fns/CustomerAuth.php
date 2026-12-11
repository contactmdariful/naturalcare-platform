<?php

namespace App\Edge\Fns;

use App\Edge\AuthAdmin;
use App\Edge\EdgeFn;
use App\Edge\Lib\CheckoutRestrictions;
use App\Edge\Net;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use App\Edge\U;
use App\Supa\Http\AuthController;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Port of customer-auth: phone-OTP customer accounts (send/verify OTP, password, profile). */
class CustomerAuth extends EdgeFn
{
    private static function phoneToEmail(string $phone): string
    {
        return $phone.'@customer.local';
    }

    private function sendOtpSms(string $phone, string $otp, Sb $sb): bool
    {
        $row = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data;
        $config = $row['value'] ?? null;
        if (! $config) {
            error_log('SMS not configured');

            return false;
        }
        if (empty($config['is_enabled'])) {
            error_log('SMS disabled');

            return false;
        }
        $lang = ($config['language'] ?? null) ?: 'bn';
        $message = $lang === 'bn'
            ? "Natural Care: আপনার ভেরিফিকেশন কোড {$otp}। ৫ মিনিটের জন্য বৈধ। কাউকে শেয়ার করবেন না।"
            : "Natural Care: Your verification code is {$otp}. Valid for 5 minutes. Do not share.";
        $res = Net::fetch('https://bulksmsbd.net/api/smsapi', ['method' => 'POST',
            'form' => ['api_key' => $config['api_key'] ?? '', 'senderid' => $config['sender_id'] ?? '', 'number' => $phone, 'message' => $message]]);
        $j = $res->json();

        return is_array($j) && in_array($j['response_code'] ?? null, [202, 200], true);
    }

    private function logOtp(Sb $sb, string $phone, string $action, string $outcome, ?string $ip, ?string $ua, ?string $err = null, array $meta = []): void
    {
        try {
            $sb->from('otp_audit_logs')->insert(['phone' => $phone ?: '(invalid)', 'action' => $action, 'outcome' => $outcome, 'ip_address' => $ip,
                'user_agent' => $ua, 'error_message' => $err, 'metadata' => U::obj($meta)])->get();
        } catch (\Throwable $e) {
            error_log('otp_audit_logs insert failed: '.$e->getMessage());
        }
    }

    private function user(Req $req): ?array
    {
        $h = (string) $req->header('authorization');
        if (! str_starts_with($h, 'Bearer ')) {
            return null;
        }
        $r = (new AuthAdmin)->getUser(substr($h, 7));

        return $r['error'] ? null : ($r['data']['user'] ?? null);
    }

    private function j(array $data, int $status = 200): Response
    {
        return Out::json($data, $status);
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        if ($req->method !== 'POST') {
            return $this->j(['error' => 'Method not allowed'], 405);
        }
        $sb = Sb::admin();
        $auth = new AuthAdmin;
        try {
            if (! $req->validJson()) {
                return $this->j(['error' => 'Internal error'], 500);
            }
            $body = $req->json();
            $body = is_array($body) ? $body : [];
            $action = $body['action'] ?? null;
            $ip = $req->ip ?: null;
            $ua = $req->header('user-agent');

            if ($action === 'send-otp') {
                return $this->sendOtp($sb, $body, $ip, $ua);
            }
            if ($action === 'verify-otp') {
                return $this->verifyOtp($sb, $auth, $body, $ip, $ua);
            }
            if ($action === 'set-password') {
                $user = $this->user($req);
                if (! $user) {
                    return $this->j(['error' => 'Unauthorized'], 401);
                }
                $password = $body['password'] ?? null;
                if (! $password || ! is_string($password) || mb_strlen($password) < 6) {
                    return $this->j(['error' => 'Password must be at least 6 characters'], 400);
                }
                $u = $auth->updateUserById($user['id'], ['password' => $password, 'user_metadata' => ['password_set' => true]]);
                if ($u['error']) {
                    return $this->j(['error' => 'Failed to set password'], 500);
                }

                return $this->j(['success' => true]);
            }
            if ($action === 'reset-password') {
                return $this->resetPassword($sb, $auth, $body);
            }
            if ($action === 'get-profile') {
                $user = $this->user($req);
                if (! $user) {
                    return $this->j(['error' => 'Unauthorized'], 401);
                }
                $r = $sb->from('customers')->select('id, name, phone, email, address, city, area')->eq('auth_user_id', $user['id'])->maybeSingle();
                if ($r->error) {
                    return $this->j(['error' => 'Failed to fetch profile'], 500);
                }

                return $this->j(['success' => true, 'profile' => $r->data]);
            }
            if ($action === 'update-profile') {
                $user = $this->user($req);
                if (! $user) {
                    return $this->j(['error' => 'Unauthorized'], 401);
                }
                $updates = [];
                $name = $body['name'] ?? null;
                if ($name && is_string($name) && mb_strlen(trim($name)) >= 2) {
                    $updates['name'] = mb_substr(trim($name), 0, 100);
                }
                foreach (['email' => 255, 'address' => 500, 'city' => 100, 'area' => 100] as $k => $n) {
                    if (is_string($body[$k] ?? null)) {
                        $updates[$k] = mb_substr(trim($body[$k]), 0, $n);
                    }
                }
                if (! $updates) {
                    return $this->j(['error' => 'No valid fields to update'], 400);
                }
                $r = $sb->from('customers')->update($updates)->eq('auth_user_id', $user['id'])->get();
                if ($r->error) {
                    return $this->j(['error' => 'Failed to update profile'], 500);
                }

                return $this->j(['success' => true]);
            }
            if ($action === 'change-password') {
                $user = $this->user($req);
                if (! $user) {
                    return $this->j(['error' => 'Unauthorized'], 401);
                }
                $cur = $body['current_password'] ?? null;
                $new = $body['new_password'] ?? null;
                if (! $cur || ! $new) {
                    return $this->j(['error' => 'Current and new password required'], 400);
                }
                if (! is_string($new) || mb_strlen($new) < 6) {
                    return $this->j(['error' => 'New password must be at least 6 characters'], 400);
                }
                $row = DB::table('users')->where('id', $user['id'])->first();
                if (! $row || ! is_string($cur) || ! password_verify($cur, $row->password)) {
                    return $this->j(['error' => 'Current password is incorrect'], 400);
                }
                $u = $auth->updateUserById($user['id'], ['password' => $new, 'user_metadata' => ['password_set' => true]]);
                if ($u['error']) {
                    return $this->j(['error' => 'Failed to change password'], 500);
                }

                return $this->j(['success' => true]);
            }
            if ($action === 'auto-register') {
                return $this->autoRegister($sb, $auth, $body);
            }

            return $this->j(['error' => 'Unknown action'], 400);
        } catch (\Throwable $e) {
            error_log('customer-auth error: '.$e->getMessage());

            return $this->j(['error' => $e->getMessage() ?: 'Internal error'], 500);
        }
    }

    private function sendOtp(Sb $sb, array $body, ?string $ip, ?string $ua): Response
    {
        $raw = $body['phone'] ?? null;
        $phone = CheckoutRestrictions::normalizeBDPhone($raw);
        if (! $phone) {
            $this->logOtp($sb, (string) ($raw ?? ''), 'send', 'invalid_phone', $ip, $ua, 'phone failed normalization');

            return $this->j(['error' => 'সঠিক বাংলাদেশী ফোন নম্বর দিন (01XXXXXXXXX)'], 400);
        }
        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
        $cfg = is_array($cfg) ? $cfg : [];
        $expiry = ($cfg['otp_expiry_minutes'] ?? null) ?: 5;
        $maxReq = ($cfg['otp_max_requests'] ?? null) ?: 3;
        $cooldown = ($cfg['otp_resend_cooldown'] ?? null) ?: 120;

        $otpCfg = $sb->from('site_settings')->select('value')->eq('key', 'checkout_otp_config')->maybeSingle()->data['value'] ?? null;
        $enabled = (is_array($otpCfg) && ($otpCfg['checkout_otp_enabled'] ?? null) === true) || (($cfg['checkout_otp_enabled'] ?? null) === true);
        if (! $enabled) {
            $this->logOtp($sb, $phone, 'send', 'feature_disabled', $ip, $ua);

            return $this->j(['success' => false, 'code' => 'OTP_DISABLED', 'error' => 'OTP ভেরিফিকেশন বর্তমানে নিষ্ক্রিয়।'], 200);
        }
        $since = U::iso(U::nowMs() - 10 * 60 * 1000);
        $count = $sb->from('customer_otps')->select('id', ['count' => 'exact', 'head' => true])->eq('phone', $phone)->gte('created_at', $since)->get()->count ?? 0;
        if ($count >= $maxReq) {
            $this->logOtp($sb, $phone, 'send', 'rate_limited', $ip, $ua, "$count sends in last 10m (limit $maxReq)", ['window_count' => $count, 'limit' => $maxReq]);

            return $this->j(['error' => 'অনেকবার OTP রিকোয়েস্ট হয়েছে। ১০ মিনিট পর আবার চেষ্টা করুন।'], 429);
        }
        $otp = (string) random_int(100000, 999999);
        $ins = $sb->from('customer_otps')->insert(['phone' => $phone, 'otp_code' => $otp, 'expires_at' => U::iso(U::nowMs() + $expiry * 60 * 1000)])->select('id')->single();
        if ($ins->error || ! $ins->data) {
            error_log('OTP DB insert failed: '.json_encode($ins->error));
            $this->logOtp($sb, $phone, 'send', 'db_error', $ip, $ua, $ins->error['message'] ?? 'insert returned no row');

            return $this->j(['success' => false, 'error' => 'OTP সংরক্ষণ করা যায়নি। আবার চেষ্টা করুন।'], 500);
        }
        if (! $this->sendOtpSms($phone, $otp, $sb)) {
            $sb->from('customer_otps')->delete()->eq('id', $ins->data['id'])->get();
            error_log("Failed to send OTP SMS to $phone");
            $this->logOtp($sb, $phone, 'send', 'sms_failed', $ip, $ua, 'BulkSMSBD did not return success');

            return $this->j(['success' => false, 'error' => 'SMS পাঠানো যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন অথবা কল সেন্টারে কল করুন।', 'fallback' => true], 200);
        }
        $this->logOtp($sb, $phone, 'send', 'success', $ip, $ua, null, ['expires_in_minutes' => $expiry]);

        return $this->j(['success' => true, 'sent' => true, 'otp_expiry_minutes' => $expiry, 'otp_resend_cooldown' => $cooldown]);
    }

    private function verifyOtp(Sb $sb, AuthAdmin $auth, array $body, ?string $ip, ?string $ua): Response
    {
        $raw = $body['phone'] ?? null;
        $submitted = trim((string) ($body['otp'] ?? ''));
        $phone = CheckoutRestrictions::normalizeBDPhone($raw);
        if (! $phone || $submitted === '') {
            $this->logOtp($sb, $phone ?: (string) ($raw ?? ''), 'verify', 'invalid_phone', $ip, $ua, ! $phone ? 'phone failed normalization' : 'missing otp');

            return $this->j(['error' => 'ফোন এবং OTP প্রয়োজন'], 400);
        }
        $cfg = $sb->from('site_settings')->select('value')->eq('key', 'sms_config')->maybeSingle()->data['value'] ?? null;
        $maxAttempts = (is_array($cfg) ? ($cfg['otp_max_attempts'] ?? null) : null) ?: 5;

        $rec = $sb->from('customer_otps')->select('id, otp_code, expires_at, verified_at, attempts, created_at')->eq('phone', $phone)->is('verified_at', null)
            ->order('created_at', ['ascending' => false])->limit(1)->maybeSingle();
        if ($rec->error) {
            $this->logOtp($sb, $phone, 'verify', 'db_error', $ip, $ua, $rec->error['message'] ?? null);

            return $this->j(['error' => 'OTP যাচাই করতে সমস্যা হয়েছে। আবার চেষ্টা করুন।'], 500);
        }
        $o = $rec->data;
        if (! $o) {
            $this->logOtp($sb, $phone, 'verify', 'no_active_otp', $ip, $ua);

            return $this->j(['error' => 'এই নম্বরে কোনো সক্রিয় OTP পাওয়া যায়নি। আবার OTP পাঠান।'], 400);
        }
        if ((U::ms($o['expires_at']) ?? 0) < U::nowMs()) {
            $this->logOtp($sb, $phone, 'verify', 'expired', $ip, $ua, null, ['otp_id' => $o['id'], 'expires_at' => $o['expires_at']]);

            return $this->j(['error' => 'OTP মেয়াদ শেষ হয়েছে। নতুন OTP পাঠান।'], 400);
        }
        $attempts = (int) ($o['attempts'] ?? 0);
        if ($attempts >= $maxAttempts) {
            $this->logOtp($sb, $phone, 'verify', 'max_attempts', $ip, $ua, null, ['attempts' => $o['attempts'], 'limit' => $maxAttempts]);

            return $this->j(['error' => 'অনেকবার ভুল OTP দেওয়া হয়েছে। নতুন OTP পাঠান।'], 400);
        }
        if (trim((string) ($o['otp_code'] ?? '')) !== $submitted) {
            $sb->from('customer_otps')->update(['attempts' => $attempts + 1])->eq('id', $o['id'])->get();
            $this->logOtp($sb, $phone, 'verify', 'wrong_code', $ip, $ua, null, ['attempt_number' => $attempts + 1]);

            return $this->j(['error' => 'OTP কোড সঠিক নয়।'], 400);
        }
        $sb->from('customer_otps')->update(['verified_at' => U::iso()])->eq('id', $o['id'])->get();

        // Provision / sign in the customer auth user
        $email = self::phoneToEmail($phone);
        $existing = $auth->findByEmail($email);
        if ($existing) {
            $userId = $existing['id'];
            $needsPasswordSetup = empty(((array) $existing['user_metadata'])['password_set']);
        } else {
            $created = $auth->createUser(['email' => $email, 'password' => U::uuid(), 'email_confirm' => true, 'user_metadata' => ['phone' => $phone, 'password_set' => false]]);
            if ($created['error'] || empty($created['data']['user'])) {
                error_log('Failed to create user: '.json_encode($created['error']));
                $this->logOtp($sb, $phone, 'verify', 'auth_error', $ip, $ua, $created['error']['message'] ?? 'createUser returned no user');

                return $this->j(['error' => 'Failed to create account'], 500);
            }
            $userId = $created['data']['user']['id'];
            $needsPasswordSetup = true;
            $sb->from('customers')->update(['auth_user_id' => $userId])->eq('phone', $phone)->is('auth_user_id', null)->get();
        }
        // Same flow as the original: set a one-time password, then sign in with it.
        $auth->updateUserById($userId, ['password' => 'otp_'.U::uuid()]);
        $row = DB::table('users')->where('id', $userId)->first();
        if (! $row) {
            $this->logOtp($sb, $phone, 'verify', 'auth_error', $ip, $ua, 'no session');

            return $this->j(['error' => 'Authentication failed'], 500);
        }
        DB::table('users')->where('id', $userId)->update(['last_sign_in_at' => \App\Supa\Casts::nowUtc()]);
        $session = AuthController::createSession(DB::table('users')->where('id', $userId)->first(), $ip, $ua);

        // Single-use OTP verification token for create-order-secure (only its SHA-256 is stored).
        $otpToken = null;
        try {
            $otpToken = bin2hex(random_bytes(32));
            $r = $sb->from('otp_verifications')->insert(['phone' => $phone, 'token_hash' => U::sha256($otpToken), 'expires_at' => U::iso(U::nowMs() + 10 * 60 * 1000),
                'ip_address' => $ip, 'user_agent' => $ua])->get();
            if ($r->error) {
                throw new \RuntimeException($r->error['message'] ?? 'insert failed');
            }
        } catch (\Throwable $e) {
            error_log('otp_verifications insert failed: '.$e->getMessage());
            $otpToken = null;
        }
        $this->logOtp($sb, $phone, 'verify', 'success', $ip, $ua, null, ['user_id' => $userId, 'needs_password_setup' => $needsPasswordSetup, 'token_issued' => (bool) $otpToken]);

        return $this->j(['success' => true, 'session' => $session, 'needs_password_setup' => $needsPasswordSetup, 'user_id' => $userId, 'phone' => $phone, 'otp_token' => $otpToken]);
    }

    private function resetPassword(Sb $sb, AuthAdmin $auth, array $body): Response
    {
        $phone = CheckoutRestrictions::normalizeBDPhone($body['phone'] ?? null);
        $submitted = trim((string) ($body['otp'] ?? ''));
        $new = $body['new_password'] ?? null;
        if (! $phone || $submitted === '' || ! $new) {
            return $this->j(['error' => 'ফোন, OTP এবং নতুন পাসওয়ার্ড প্রয়োজন'], 400);
        }
        if (! is_string($new) || mb_strlen($new) < 6) {
            return $this->j(['error' => 'Password must be at least 6 characters'], 400);
        }
        $rec = $sb->from('customer_otps')->select('id, otp_code, expires_at, verified_at, attempts')->eq('phone', $phone)->is('verified_at', null)
            ->order('created_at', ['ascending' => false])->limit(1)->maybeSingle();
        $o = $rec->data;
        if ($rec->error || ! $o) {
            return $this->j(['error' => 'এই নম্বরে কোনো সক্রিয় OTP পাওয়া যায়নি। আবার OTP পাঠান।'], 400);
        }
        if ((U::ms($o['expires_at']) ?? 0) < U::nowMs()) {
            return $this->j(['error' => 'OTP মেয়াদ শেষ হয়েছে।'], 400);
        }
        $attempts = (int) ($o['attempts'] ?? 0);
        if ($attempts >= 5) {
            return $this->j(['error' => 'অনেকবার ভুল OTP দেওয়া হয়েছে।'], 400);
        }
        if (trim((string) ($o['otp_code'] ?? '')) !== $submitted) {
            $sb->from('customer_otps')->update(['attempts' => $attempts + 1])->eq('id', $o['id'])->get();

            return $this->j(['error' => 'OTP কোড সঠিক নয়।'], 400);
        }
        $sb->from('customer_otps')->update(['verified_at' => U::iso()])->eq('id', $o['id'])->get();
        $existing = $auth->findByEmail(self::phoneToEmail($phone));
        if (! $existing) {
            return $this->j(['error' => 'এই নম্বরে কোনো অ্যাকাউন্ট পাওয়া যায়নি'], 404);
        }
        $u = $auth->updateUserById($existing['id'], ['password' => $new, 'user_metadata' => ['password_set' => true]]);
        if ($u['error']) {
            return $this->j(['error' => 'Failed to reset password'], 500);
        }

        return $this->j(['success' => true]);
    }

    private function autoRegister(Sb $sb, AuthAdmin $auth, array $body): Response
    {
        $customerId = $body['customer_id'] ?? null;
        $phone = CheckoutRestrictions::normalizeBDPhone($body['phone'] ?? null);
        if (! $phone) {
            return $this->j(['error' => 'Phone required'], 400);
        }
        $email = self::phoneToEmail($phone);
        $existing = $auth->findByEmail($email);
        if ($existing) {
            if ($customerId) {
                $sb->from('customers')->update(['auth_user_id' => $existing['id']])->eq('id', $customerId)->is('auth_user_id', null)->get();
            }

            return $this->j(['success' => true, 'user_id' => $existing['id'], 'existing' => true]);
        }
        $created = $auth->createUser(['email' => $email, 'password' => U::uuid(), 'email_confirm' => true, 'user_metadata' => ['phone' => $phone, 'password_set' => false]]);
        if ($created['error'] || empty($created['data']['user'])) {
            error_log('Auto-register error: '.json_encode($created['error']));

            return $this->j(['error' => 'Failed to create account'], 500);
        }
        if ($customerId) {
            $sb->from('customers')->update(['auth_user_id' => $created['data']['user']['id']])->eq('id', $customerId)->get();
        }

        return $this->j(['success' => true, 'user_id' => $created['data']['user']['id'], 'existing' => false]);
    }
}
