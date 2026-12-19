<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'business_id', 'customer_id', 'loan_id', 'sent_by', 'phone', 'recipient_name',
    'body', 'sender_id', 'segments', 'status', 'provider_response',
])]
class SmsMessage extends Model
{
    protected function casts(): array
    {
        return ['segments' => 'integer', 'provider_response' => 'array'];
    }
}
