<?php

declare(strict_types=1);

namespace App\Shared\Notifications\Gateways;

use App\Shared\Http\HttpClient;
use App\Shared\Http\HttpClientError;
use App\Shared\Notifications\SendResult;

/**
 * Africa's Talking bulk SMS API, one recipient per call so each message gets its own id and cost.
 * The API key travels only in the apiKey header and is never logged.
 */
final class AfricasTalkingGateway implements SmsGateway
{
    private const LIVE_URL = 'https://api.africastalking.com/version1/messaging';
    private const SANDBOX_URL = 'https://api.sandbox.africastalking.com/version1/messaging';

    /** Per-recipient status codes that sending again will not fix. */
    private const PERMANENT = [
        401 => 'RiskHold',
        402 => 'InvalidSenderId',
        403 => 'InvalidPhoneNumber',
        404 => 'UnsupportedNumberType',
        406 => 'UserInBlacklist',
        407 => 'CouldNotRoute',
        409 => 'DoNotDisturbRejection',
    ];

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $username,
        private readonly string $apiKey,
        private readonly string $senderId = '',
    ) {
    }

    public function send(string $to, string $body): SendResult
    {
        if ($this->username === '' || $this->apiKey === '') {
            return SendResult::retryLater("Africa's Talking is not configured (AT_USERNAME, AT_API_KEY).");
        }

        $form = ['username' => $this->username, 'to' => $to, 'message' => $body];
        if ($this->senderId !== '') {
            $form['from'] = $this->senderId;
        }

        try {
            $response = $this->http->postForm(
                $this->username === 'sandbox' ? self::SANDBOX_URL : self::LIVE_URL,
                $form,
                ['apiKey' => $this->apiKey, 'Accept' => 'application/json'],
            );
        } catch (HttpClientError $e) {
            return SendResult::retryLater($e->getMessage());
        }

        if ($response->status >= 500 || $response->status === 401 || $response->status === 429) {
            // Server trouble, a key being rotated, or throttling: try again later.
            return SendResult::retryLater("Africa's Talking HTTP {$response->status}");
        }

        $data = $response->json();
        $sms = is_array($data['SMSMessageData'] ?? null) ? $data['SMSMessageData'] : [];
        $recipient = is_array($sms['Recipients'][0] ?? null) ? $sms['Recipients'][0] : null;

        if ($recipient === null) {
            $why = is_string($sms['Message'] ?? null) ? $sms['Message'] : "HTTP {$response->status}";

            return SendResult::failed("Africa's Talking refused the message: " . mb_substr($why, 0, 200));
        }

        $code = (int) ($recipient['statusCode'] ?? 0);
        $status = is_string($recipient['status'] ?? null) ? $recipient['status'] : 'unknown';

        if (in_array($code, [100, 101, 102], true) && is_string($recipient['messageId'] ?? null)) {
            return SendResult::sent($recipient['messageId'], self::cost($recipient['cost'] ?? null));
        }
        if (isset(self::PERMANENT[$code])) {
            return SendResult::failed("{$code} {$status}");
        }

        // 405 InsufficientBalance, 5xx gateway errors and anything new: retry.
        return SendResult::retryLater("{$code} {$status}");
    }

    /** 'KES 0.8000' -> '0.8000'. Other currencies or shapes are not stored. */
    private static function cost(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^KES\s+(\d{1,6}(?:\.\d{1,4})?)$/', trim($value), $m) === 1) {
            return $m[1];
        }

        return null;
    }
}
