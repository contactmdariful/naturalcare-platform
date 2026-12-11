<?php

namespace App\Edge\Lib;

use App\Edge\Net;

/** BulkSMSBD helpers shared by send-sms, sms-retry and the notification functions. */
class Sms
{
    /** Normalise and validate a Bangladesh mobile number → "8801XXXXXXXXX". */
    public static function format(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }
        $c = preg_replace('/\D/', '', $phone);
        if (str_starts_with($c, '880')) {
            $c = substr($c, 3);
        } elseif (str_starts_with($c, '0')) {
            $c = substr($c, 1);
        }

        return preg_match('/^1[3-9]\d{8}$/', $c) ? '880'.$c : null;
    }

    /** @return array{success:bool,response:mixed,error:?string} */
    public static function send(string $phone, string $message, string $apiKey, string $senderId): array
    {
        $f = self::format($phone);
        if (! $f) {
            return ['success' => false, 'response' => null, 'error' => 'invalid_bd_phone:'.$phone];
        }
        $res = Net::fetch('https://bulksmsbd.net/api/smsapi', ['method' => 'POST', 'form' => ['api_key' => $apiKey, 'senderid' => $senderId, 'number' => $f, 'message' => $message]]);
        if ($res->status === 0) {
            return ['success' => false, 'response' => null, 'error' => $res->networkError ?: 'Unknown error'];
        }
        $j = $res->json();
        if (! is_array($j)) {
            return ['success' => false, 'response' => null, 'error' => 'Unexpected token in JSON response'];
        }
        $code = $j['response_code'] ?? null;
        if ($code === 202 || $code === 200 || $code === '202' || $code === '200') {
            return ['success' => true, 'response' => $j, 'error' => null];
        }

        return ['success' => false, 'response' => $j, 'error' => ($j['error_message'] ?? null) ?: 'Failed with code: '.json_encode($code)];
    }
}
