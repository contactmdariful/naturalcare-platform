<?php

namespace App\Edge\Lib;

/** Port of pathao-admin/auto-address.ts (pure helpers). */
class PathaoAddress
{
    /** [english, alternates, bengali] */
    private const DISTRICTS = [
        ['Bagerhat', [], 'বাগেরহাট'], ['Bandarban', [], 'বান্দরবান'], ['Barguna', [], 'বরগুনা'], ['Barishal', ['Barisal'], 'বরিশাল'],
        ['Bhola', [], 'ভোলা'], ['Bogura', ['Bogra'], 'বগুড়া'], ['Brahmanbaria', [], 'ব্রাহ্মণবাড়িয়া'], ['Chandpur', [], 'চাঁদপুর'],
        ['Chapainawabganj', ['Chapai Nawabganj', 'Nawabganj'], 'চাঁপাইনবাবগঞ্জ'], ['Chattogram', ['Chittagong', 'Ctg'], 'চট্টগ্রাম'],
        ['Chuadanga', [], 'চুয়াডাঙ্গা'], ["Cox's Bazar", ['Coxs Bazar', 'Cox Bazar', 'Coxsbazar'], 'কক্সবাজার'], ['Cumilla', ['Comilla'], 'কুমিল্লা'],
        ['Dhaka', [], 'ঢাকা'], ['Dinajpur', [], 'দিনাজপুর'], ['Faridpur', [], 'ফরিদপুর'], ['Feni', [], 'ফেনী'], ['Gaibandha', [], 'গাইবান্ধা'],
        ['Gazipur', [], 'গাজীপুর'], ['Gopalganj', [], 'গোপালগঞ্জ'], ['Habiganj', [], 'হবিগঞ্জ'], ['Jamalpur', [], 'জামালপুর'],
        ['Jashore', ['Jessore'], 'যশোর'], ['Jhalokati', ['Jhalokathi', 'Jhalakathi'], 'ঝালকাঠি'], ['Jhenaidah', [], 'ঝিনাইদহ'],
        ['Joypurhat', ['Jaipurhat'], 'জয়পুরহাট'], ['Khagrachhari', ['Khagrachari'], 'খাগড়াছড়ি'], ['Khulna', [], 'খুলনা'],
        ['Kishoreganj', [], 'কিশোরগঞ্জ'], ['Kurigram', [], 'কুড়িগ্রাম'], ['Kushtia', [], 'কুষ্টিয়া'], ['Lakshmipur', ['Laxmipur'], 'লক্ষ্মীপুর'],
        ['Lalmonirhat', [], 'লালমনিরহাট'], ['Madaripur', [], 'মাদারীপুর'], ['Magura', [], 'মাগুরা'], ['Manikganj', [], 'মানিকগঞ্জ'],
        ['Meherpur', [], 'মেহেরপুর'], ['Moulvibazar', ['Maulvibazar', 'Moulvi Bazar'], 'মৌলভীবাজার'], ['Munshiganj', [], 'মুন্সীগঞ্জ'],
        ['Mymensingh', [], 'ময়মনসিংহ'], ['Naogaon', [], 'নওগাঁ'], ['Narail', [], 'নড়াইল'], ['Narayanganj', [], 'নারায়ণগঞ্জ'],
        ['Narsingdi', [], 'নরসিংদী'], ['Natore', [], 'নাটোর'], ['Netrokona', ['Netrakona'], 'নেত্রকোনা'], ['Nilphamari', [], 'নীলফামারী'],
        ['Noakhali', [], 'নোয়াখালী'], ['Pabna', [], 'পাবনা'], ['Panchagarh', [], 'পঞ্চগড়'], ['Patuakhali', [], 'পটুয়াখালী'],
        ['Pirojpur', [], 'পিরোজপুর'], ['Rajbari', [], 'রাজবাড়ী'], ['Rajshahi', [], 'রাজশাহী'], ['Rangamati', [], 'রাঙ্গামাটি'],
        ['Rangpur', [], 'রংপুর'], ['Satkhira', [], 'সাতক্ষীরা'], ['Shariatpur', [], 'শরীয়তপুর'], ['Sherpur', [], 'শেরপুর'],
        ['Sirajganj', [], 'সিরাজগঞ্জ'], ['Sunamganj', [], 'সুনামগঞ্জ'], ['Sylhet', [], 'সিলেট'], ['Tangail', [], 'টাঙ্গাইল'],
        ['Thakurgaon', [], 'ঠাকুরগাঁও'],
    ];

    private static function norm(string $v): string
    {
        $v = mb_strtolower($v);
        $v = str_replace(['’', "'"], '', $v);

        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    public static function findDistrictInText(string $text): ?string
    {
        $t = ' '.(string) preg_replace('/[^a-z0-9\x{0980}-\x{09ff}]+/u', ' ', self::norm($text)).' ';
        foreach (self::DISTRICTS as [$en, $alts, $bn]) {
            if (str_contains($text, $bn)) {
                return $en;
            }
            foreach (array_merge([$en], $alts) as $n) {
                $k = (string) preg_replace('/[^a-z0-9]+/', ' ', self::norm($n));
                if (str_contains($t, " {$k} ")) {
                    return $en;
                }
            }
        }

        return null;
    }

    /** @return array{ok:bool,recipient_address?:string,district?:?string,missing?:list<string>,message?:string} */
    public static function build(?string $address, ?string $thana, ?string $district): array
    {
        $address = trim((string) preg_replace('/\s+/u', ' ', (string) $address));
        $thana = trim((string) $thana);
        $district = trim((string) $district);
        $missing = [];
        if (mb_strlen($address) < 10) {
            $missing[] = 'street / area / house details (at least 10 characters)';
        }
        $lower = mb_strtolower($address);
        $extra = array_values(array_filter([$thana, $district], fn ($v) => $v !== '' && ! str_contains($lower, mb_strtolower($v))));
        $full = $extra ? $address.', '.implode(', ', $extra) : $address;
        $known = $district !== '' ? $district : self::findDistrictInText($full);
        if (! $known) {
            $missing[] = 'district';
        }
        if ($missing) {
            return ['ok' => false, 'missing' => $missing,
                'message' => 'ADDRESS_INCOMPLETE: Pathao needs a complete delivery address. Missing: '.implode(', ', $missing).'. Add it in Customer Information (address, Thana/Upazila and District), save, then send again.'];
        }

        return ['ok' => true, 'recipient_address' => mb_substr($full, 0, 220), 'district' => $known];
    }

    public static function readableError(int $status, string $raw): string
    {
        $msg = '';
        $fields = [];
        $j = json_decode($raw, true);
        if (is_array($j) || $raw === 'null') {
            $msg = is_string($j['message'] ?? null) ? $j['message'] : '';
            foreach (is_array($j['errors'] ?? null) ? $j['errors'] : [] as $k => $v) {
                $fields[] = $k.': '.(is_array($v) ? implode(', ', array_map('strval', $v)) : (string) $v);
            }
        } else {
            $msg = preg_match('/<html/i', $raw) ? '' : mb_substr(trim($raw), 0, 200);
        }
        $kind = match (true) {
            $status === 401 => 'Pathao sign-in was rejected',
            $status === 403 => 'Pathao refused access for this store/account',
            $status === 422 || $status === 400 => 'Pathao rejected the order details',
            $status === 429 => 'Pathao rate limit reached — wait a minute and retry',
            $status >= 500 => 'Pathao server is not responding — retry later',
            default => 'Pathao request failed',
        };
        $detail = mb_substr(implode(' · ', array_filter([$msg, ...$fields])), 0, 400);

        return "PATHAO_API_{$status}: {$kind} (HTTP {$status})".($detail !== '' ? ": {$detail}" : '');
    }
}
