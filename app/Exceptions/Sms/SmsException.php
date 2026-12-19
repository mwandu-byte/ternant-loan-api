<?php

namespace App\Exceptions\Sms;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A refused SMS action (no approved sender ID, not enough credits...). The
 * code lets the clients react, e.g. open the top-up screen.
 */
class SmsException extends Exception
{
    /**
     * @param  array<string, string|int>  $replace
     */
    public function __construct(string $message, public readonly string $errorCode, public readonly array $replace = [], public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $this->errorCode,
            'message' => __($this->getMessage(), $this->replace),
        ], $this->status);
    }
}
