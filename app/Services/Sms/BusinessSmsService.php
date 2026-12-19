<?php

namespace App\Services\Sms;

use App\Billing\BillingStatus;
use App\Exceptions\Sms\SmsException;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\RepaymentSchedule;
use App\Models\SmsCreditTransaction;
use App\Models\SmsMessage;
use App\Models\SmsPackage;
use App\Models\SmsSenderId;
use App\Models\SmsTopupRequest;
use App\Models\User;
use App\Services\Repayment\OverdueService;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * SMS a business sends to its own customers (payment reminders, overdue
 * notices), checked at tenant level before anything leaves:
 *  1. the business must have its OWN approved sender ID;
 *  2. its SMS credits must cover every message (one credit per segment).
 * Credits are reserved first and refunded for messages Kilakona rejects.
 */
class BusinessSmsService
{
    public const MAX_RECIPIENTS = 200;

    public const SENDER_ID_REGEX = '/^(?=.*[A-Za-z])[A-Za-z0-9 ]{3,11}$/';

    public const LANGS = ['sw', 'en', 'both'];

    public const FILTERS = ['overdue', 'due_soon'];

    /**
     * {name} {business} {amount} (overdue, else next installment) {due_date} {balance}.
     */
    public const TEMPLATES = [
        'payment_reminder' => [
            'en' => 'Hello {name}, a reminder from {business}: your loan installment of {amount} is due on {due_date}. Thank you.',
            'sw' => 'Habari {name}, kumbusho kutoka {business}: rejesho la mkopo wako la {amount} linatakiwa tarehe {due_date}. Asante.',
        ],
        'overdue_notice' => [
            'en' => 'Dear {name}, your loan payment of {amount} at {business} is overdue. Please pay as soon as possible to avoid penalties.',
            'sw' => 'Ndugu {name}, malipo ya mkopo wako ya {amount} kwa {business} yamechelewa. Tafadhali lipa mapema ili kuepuka faini.',
        ],
        'balance_notice' => [
            'en' => 'Hello {name}, your loan balance at {business} is {balance}. Thank you for being our customer.',
            'sw' => 'Habari {name}, salio la mkopo wako kwa {business} ni {balance}. Asante kwa kuwa mteja wetu.',
        ],
    ];

    public function __construct(
        private readonly KilakonaClient $gateway,
        private readonly OverdueService $overdueService,
    ) {
        //
    }

    /**
     * What the SMS screen shows.
     *
     * @return array<string, mixed>
     */
    public function overview(Business $business): array
    {
        $latest = $business->smsSenderIds()->latest('id')->first();

        return [
            'credits' => (int) Business::whereKey($business->id)->value('sms_credits'),
            'sender_id' => $business->approvedSenderId(),
            'sender_id_request' => $latest ? $this->senderIdPayload($latest) : null,
            'packages' => SmsPackage::active()->orderBy('sort_order')->orderBy('credits')->get()
                ->map(fn (SmsPackage $p) => $this->packagePayload($p))->all(),
            'topups' => SmsTopupRequest::where('business_id', $business->id)->latest('id')->limit(10)->get()
                ->map(fn (SmsTopupRequest $t) => $this->topupPayload($t))->all(),
            'templates' => collect(array_keys(self::TEMPLATES))->map(fn (string $key) => [
                'key' => $key,
                'texts' => collect(self::LANGS)->mapWithKeys(fn ($lang) => [$lang => $this->templateText($key, $business, $lang)])->all(),
            ])->all(),
            'recent_messages' => SmsMessage::where('business_id', $business->id)->latest('id')->limit(30)->get()
                ->map(fn (SmsMessage $m) => [
                    'id' => $m->id,
                    'customer_id' => $m->customer_id,
                    'loan_id' => $m->loan_id,
                    'phone' => $m->phone,
                    'recipient_name' => $m->recipient_name,
                    'body' => $m->body,
                    'segments' => $m->segments,
                    'status' => $m->status,
                    'created_at' => $m->created_at?->toISOString(),
                ])->all(),
            // SMS packages are paid to CareSmart, the same Lipa Namba as the subscription.
            'payment_instructions' => app(BillingStatus::class)->paymentInstructions(),
        ];
    }

    // ── Sender ID ────────────────────────────────────────────────────────

    public function requestSenderId(Business $business, User $user, string $senderId, ?string $purpose): SmsSenderId
    {
        $senderId = trim($senderId);

        if (! preg_match(self::SENDER_ID_REGEX, $senderId)) {
            throw new SmsException('A sender ID is 3 to 11 letters or digits, with at least one letter.', 'invalid_sender_id');
        }

        if ($business->smsSenderIds()->where('status', 'pending')->exists()) {
            throw new SmsException('You already have a sender ID request waiting for review.', 'sender_id_pending');
        }

        $request = $business->smsSenderIds()->create([
            'requested_by' => $user->id,
            'sender_id' => $senderId,
            'purpose' => $purpose,
            'status' => 'pending',
        ]);

        $this->notifyAdmins("SLoan: {$business->name} requested SMS sender ID \"{$senderId}\".",
            "Business: {$business->name} (#{$business->id})\nSender ID: {$senderId}\nPurpose: ".($purpose ?: '-')
            ."\n\nRegister it with Kilakona, then approve it in SMS administration.");

        return $request;
    }

    public function reviewSenderId(SmsSenderId $request, User $admin, bool $approve, ?string $note): SmsSenderId
    {
        if ($request->status !== 'pending') {
            throw new SmsException('This request has already been reviewed.', 'already_reviewed', status: 409);
        }

        $request->update([
            'status' => $approve ? 'approved' : 'rejected',
            'admin_note' => $note,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);

        $this->tellBusiness($request->business, $approve
            ? "SLoan: Sender ID \"{$request->sender_id}\" imeidhinishwa. Sasa unaweza kutuma SMS kwa wateja wako."
            : "SLoan: Ombi la Sender ID \"{$request->sender_id}\" halikuidhinishwa.".($note ? " Sababu: {$note}" : ''));

        return $request;
    }

    // ── Credits ──────────────────────────────────────────────────────────

    public function requestTopup(Business $business, User $user, SmsPackage $package, string $reference): SmsTopupRequest
    {
        if (! $package->is_active) {
            throw new SmsException('This SMS package is no longer available.', 'package_unavailable');
        }

        $topup = SmsTopupRequest::create([
            'business_id' => $business->id,
            'sms_package_id' => $package->id,
            'requested_by' => $user->id,
            'package_name' => $package->name,
            'credits' => $package->credits,
            'amount' => $package->price,
            'payment_reference' => strtoupper(trim($reference)),
            'status' => 'pending',
        ]);

        $this->notifyAdmins("SLoan: {$business->name} paid for {$package->credits} SMS credits.",
            "Business: {$business->name} (#{$business->id})\nPackage: {$package->name} ({$package->credits} SMS)\n"
            .'Amount: TZS '.number_format((float) $package->price)."\nReference: {$topup->payment_reference}"
            ."\n\nCheck the payment, then approve it in SMS administration.");

        return $topup;
    }

    public function reviewTopup(SmsTopupRequest $topup, User $admin, bool $approve, ?string $note): SmsTopupRequest
    {
        return DB::transaction(function () use ($topup, $admin, $approve, $note) {
            $locked = SmsTopupRequest::whereKey($topup->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw new SmsException('This request has already been reviewed.', 'already_reviewed', status: 409);
            }

            $locked->update([
                'status' => $approve ? 'approved' : 'rejected',
                'admin_note' => $note,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            if ($approve) {
                $this->addCredits($locked->business, $locked->credits, $admin, 'topup', 'topup #'.$locked->id.' '.$locked->payment_reference);
            }

            DB::afterCommit(fn () => $this->tellBusiness($locked->business, $approve
                ? "SLoan: SMS {$locked->credits} zimeongezwa kwenye akaunti yako. Asante."
                : "SLoan: Malipo ya SMS ({$locked->payment_reference}) hayakuthibitishwa.".($note ? " Sababu: {$note}" : '')));

            return $locked;
        });
    }

    /** Adds (or with a negative number removes) credits; returns the new balance. */
    public function addCredits(Business $business, int $credits, ?User $by, string $reason, ?string $reference = null): int
    {
        if ($credits === 0) {
            throw new SmsException('Enter a number of credits.', 'invalid_credits');
        }

        return DB::transaction(function () use ($business, $credits, $by, $reason, $reference) {
            $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $balance = (int) $locked->sms_credits + $credits;

            if ($balance < 0) {
                throw new SmsException('The balance cannot go below zero.', 'invalid_credits');
            }

            $this->ledger($locked, $credits, $balance, $reason, $reference, $by);

            return $balance;
        });
    }

    // ── Recipients ───────────────────────────────────────────────────────

    /**
     * Who a send goes to: chosen loans, chosen customers, or a filter.
     *
     * @param  array<int, int>  $loanIds
     * @param  array<int, int>  $customerIds
     * @return Collection<int, array<string, mixed>>
     */
    public function recipients(Business $business, array $loanIds = [], array $customerIds = [], ?string $filter = null, int $days = 3): Collection
    {
        $loans = Loan::query()->where('business_id', $business->id)->where('status', 'active')->with('customer');

        if ($filter === 'overdue') {
            $loanIdsDue = $this->overdueService
                ->applyOverdueScope(RepaymentSchedule::query()->whereIn('loan_id', (clone $loans)->select('id')))
                ->pluck('loan_id')->unique();

            return $loans->whereIn('id', $loanIdsDue)->get()->map(fn (Loan $loan) => $this->loanRecipient($loan));
        }

        if ($filter === 'due_soon') {
            $loanIdsDue = RepaymentSchedule::query()
                ->whereIn('loan_id', (clone $loans)->select('id'))
                ->where('outstanding_amount', '>', 0)
                ->whereBetween('due_date', [Carbon::today()->toDateString(), Carbon::today()->addDays(max(0, $days))->toDateString()])
                ->pluck('loan_id')->unique();

            return $loans->whereIn('id', $loanIdsDue)->get()->map(fn (Loan $loan) => $this->loanRecipient($loan));
        }

        if ($loanIds !== []) {
            return Loan::query()->where('business_id', $business->id)->whereIn('id', $loanIds)->with('customer')->get()
                ->map(fn (Loan $loan) => $this->loanRecipient($loan));
        }

        return Customer::query()->where('business_id', $business->id)->whereIn('id', $customerIds)->get()
            ->map(fn (Customer $customer) => $this->customerRecipient($customer));
    }

    // ── Sending ──────────────────────────────────────────────────────────

    /**
     * Sends a template (by key) or custom text to each recipient.
     *
     * @param  Collection<int, array<string, mixed>>  $recipients
     * @return array{sent: int, failed: int, skipped: int, credits_used: int, balance: int, sender_id: string}
     */
    public function send(Business $business, User $user, Collection $recipients, string $message, string $lang = 'sw'): array
    {
        // 1. The business's own approved sender ID — never the platform's.
        $senderId = $business->approvedSenderId();
        if ($senderId === null) {
            throw new SmsException('Request a sender ID first. You can send SMS once CareSmart approves it.', 'sender_id_required');
        }

        $lang = in_array($lang, self::LANGS, true) ? $lang : 'sw';
        $template = isset(self::TEMPLATES[$message]) ? $this->templateText($message, $business, $lang) : $message;

        if (trim($template) === '') {
            throw new SmsException('Write a message to send.', 'empty_message');
        }

        if ($recipients->count() > self::MAX_RECIPIENTS) {
            throw new SmsException('Send to at most :max customers at a time.', 'too_many_recipients', ['max' => self::MAX_RECIPIENTS]);
        }

        $outgoing = [];
        $skipped = 0;
        foreach ($recipients as $recipient) {
            $phone = $this->normalizePhone($recipient['phone'] ?? null);
            if ($phone === null) {
                $skipped++;

                continue;
            }
            $body = $this->render($template, $business, $recipient);
            $outgoing[] = [...$recipient, 'phone' => $phone, 'body' => $body, 'segments' => $this->segments($body)];
        }

        if ($outgoing === []) {
            throw new SmsException('None of the chosen customers has a valid phone number.', 'no_recipients');
        }

        $needed = array_sum(array_column($outgoing, 'segments'));

        // 2. Reserve every credit first so two sends at once can't overspend.
        $balance = DB::transaction(function () use ($business, $user, $needed) {
            $locked = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->sms_credits < $needed) {
                throw new SmsException(
                    'These messages need :needed SMS credits but you have :have. Top up to send.',
                    'insufficient_sms_credits',
                    ['needed' => $needed, 'have' => (int) $locked->sms_credits],
                    402,
                );
            }

            $balance = (int) $locked->sms_credits - $needed;
            $this->ledger($locked, -$needed, $balance, 'send', null, $user);

            return $balance;
        });

        // 3. Out through Kilakona under the business's sender ID.
        $sent = 0;
        $refund = 0;
        foreach ($outgoing as $o) {
            $result = $this->gateway->send($o['phone'], $o['body'], $senderId);
            $ok = $result['status'] === 'success';

            SmsMessage::create([
                'business_id' => $business->id,
                'customer_id' => $o['customer_id'] ?? null,
                'loan_id' => $o['loan_id'] ?? null,
                'sent_by' => $user->id,
                'phone' => $o['phone'],
                'recipient_name' => $o['name'] ?? null,
                'body' => $o['body'],
                'sender_id' => $senderId,
                'segments' => $o['segments'],
                'status' => $ok ? 'sent' : 'failed',
                'provider_response' => is_array($result['data']) ? $result['data'] : ['raw' => $result['data']],
            ]);

            $ok ? $sent++ : $refund += $o['segments'];
        }

        if ($refund > 0) {
            $balance = $this->addCredits($business, $refund, $user, 'refund', 'failed messages');
        }

        return [
            'sent' => $sent,
            'failed' => count($outgoing) - $sent,
            'skipped' => $skipped,
            'credits_used' => $needed - $refund,
            'balance' => $balance,
            'sender_id' => $senderId,
        ];
    }

    /**
     * @param  array<string, mixed>  $recipient
     */
    public function render(string $template, Business $business, array $recipient): string
    {
        $money = fn ($value) => 'TZS '.number_format((float) $value, 0);
        $amount = (float) ($recipient['overdue_amount'] ?? 0) > 0 ? $recipient['overdue_amount'] : ($recipient['next_due_amount'] ?? 0);

        return strtr($template, [
            '{name}' => (string) ($recipient['name'] ?? ''),
            '{business}' => $business->name,
            '{amount}' => $money($amount),
            '{due_date}' => $recipient['next_due_date'] ? Carbon::parse($recipient['next_due_date'])->format('d/m/Y') : '-',
            '{balance}' => $money($recipient['balance'] ?? 0),
        ]);
    }

    /** A template in one language, or Kiswahili then English for `both`, with {business} filled. */
    public function templateText(string $key, Business $business, string $lang): string
    {
        if ($lang === 'both') {
            return $this->templateText($key, $business, 'sw')."\n".$this->templateText($key, $business, 'en');
        }

        return strtr(self::TEMPLATES[$key][$lang === 'en' ? 'en' : 'sw'], ['{business}' => $business->name]);
    }

    /** SMS segments: 160/153 GSM characters, or 70/67 when the text needs Unicode. */
    public function segments(string $body): int
    {
        $unicode = (bool) preg_match('/[^\x0A\x0D\x20-\x7E£¥èéùìòÇØøÅåÄÖÑÜ§¿äöñüà]/u', $body);
        $length = mb_strlen($body);
        [$single, $multi] = $unicode ? [70, 67] : [160, 153];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }

    public function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        try {
            return ltrim(PhoneNumber::normalize($phone, config('customer.default_country_code')), '+');
        } catch (Throwable) {
            return null;
        }
    }

    // ── Payloads ─────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function senderIdPayload(SmsSenderId $request): array
    {
        return [
            'id' => $request->id,
            'business_id' => $request->business_id,
            'business_name' => $request->business?->name,
            'sender_id' => $request->sender_id,
            'purpose' => $request->purpose,
            'status' => $request->status,
            'admin_note' => $request->admin_note,
            'requested_by' => $request->requester?->name,
            'created_at' => $request->created_at?->toISOString(),
            'reviewed_at' => $request->reviewed_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function topupPayload(SmsTopupRequest $topup): array
    {
        return [
            'id' => $topup->id,
            'business_id' => $topup->business_id,
            'business_name' => $topup->business?->name,
            'package_name' => $topup->package_name,
            'credits' => $topup->credits,
            'amount' => $topup->amount,
            'payment_reference' => $topup->payment_reference,
            'status' => $topup->status,
            'admin_note' => $topup->admin_note,
            'requested_by' => $topup->requester?->name,
            'created_at' => $topup->created_at?->toISOString(),
            'reviewed_at' => $topup->reviewed_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    public function packagePayload(SmsPackage $package): array
    {
        return [
            'id' => $package->id,
            'name' => $package->name,
            'credits' => $package->credits,
            'price' => $package->price,
            'is_active' => $package->is_active,
            'sort_order' => $package->sort_order,
        ];
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function loanRecipient(Loan $loan): array
    {
        $figures = $this->figures(collect([$loan->id]));

        return [
            'loan_id' => $loan->id,
            'customer_id' => $loan->customer_id,
            'name' => $loan->customer?->full_name,
            'phone' => $loan->customer?->phone,
            ...$figures,
        ];
    }

    /** @return array<string, mixed> */
    private function customerRecipient(Customer $customer): array
    {
        $loanIds = Loan::where('customer_id', $customer->id)->where('status', 'active')->pluck('id');

        return [
            'loan_id' => $loanIds->count() === 1 ? $loanIds->first() : null,
            'customer_id' => $customer->id,
            'name' => $customer->full_name,
            'phone' => $customer->phone,
            ...$this->figures($loanIds),
        ];
    }

    /**
     * Balance, overdue amount and next installment across the given loans.
     *
     * @param  Collection<int, int>  $loanIds
     * @return array{balance: string, overdue_amount: string, next_due_amount: string, next_due_date: string|null}
     */
    private function figures(Collection $loanIds): array
    {
        $unpaid = RepaymentSchedule::whereIn('loan_id', $loanIds)->where('outstanding_amount', '>', 0)->orderBy('due_date')->get();
        $today = Carbon::today();
        $next = $unpaid->first(fn (RepaymentSchedule $s) => Carbon::parse($s->due_date)->gte($today)) ?? $unpaid->first();

        return [
            'balance' => (string) $unpaid->sum('outstanding_amount'),
            'overdue_amount' => (string) $unpaid->filter(fn (RepaymentSchedule $s) => Carbon::parse($s->due_date)->lt($today))->sum('outstanding_amount'),
            'next_due_amount' => (string) ($next?->outstanding_amount ?? 0),
            'next_due_date' => $next ? Carbon::parse($next->due_date)->toDateString() : null,
        ];
    }

    private function ledger(Business $business, int $change, int $balance, string $reason, ?string $reference, ?User $by): void
    {
        $business->forceFill(['sms_credits' => $balance])->save();

        SmsCreditTransaction::create([
            'business_id' => $business->id,
            'change' => $change,
            'balance_after' => $balance,
            'reason' => $reason,
            'reference' => $reference,
            'user_id' => $by?->id,
        ]);
    }

    /** Emails CareSmart about a request to review; never breaks the request. */
    private function notifyAdmins(string $subject, string $body): void
    {
        $to = config('services.sms.admin_emails', []);
        if ($to === []) {
            return;
        }

        try {
            Mail::raw($body, fn ($mail) => $mail->to($to)->subject($subject));
        } catch (Throwable $e) {
            Log::warning('SMS admin notification failed: '.$e->getMessage());
        }
    }

    /** A free SMS to the business (platform sender) about a decision; never throws. */
    private function tellBusiness(?Business $business, string $text): void
    {
        $phone = $this->normalizePhone($business?->phone);
        if ($phone !== null) {
            $this->gateway->send($phone, $text, $this->gateway->defaultSenderId());
        }
    }
}
