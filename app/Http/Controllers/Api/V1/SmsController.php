<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Business;
use App\Models\Loan;
use App\Models\SmsPackage;
use App\Models\User;
use App\Services\Sms\BusinessSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * SMS from a business to its own customers. Everything here is scoped to
 * the signed-in user's business: its sender ID, its credits, its loans.
 */
class SmsController extends Controller
{
    public function __construct(private readonly BusinessSmsService $sms)
    {
        //
    }

    /**
     * SMS overview
     *
     * Credit balance, sender ID (approved and latest request), packages on
     * sale, recent top-ups, templates in sw/en/both and recent messages.
     */
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->sms->overview($this->business($request)));
    }

    /**
     * Request a sender ID
     *
     * 3–11 letters/digits. CareSmart registers it with Kilakona and approves it.
     */
    public function requestSenderId(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sender_id' => ['required', 'string', 'max:11'],
            'purpose' => ['nullable', 'string', 'max:500'],
        ]);

        $senderId = $this->sms->requestSenderId($this->business($request), $this->user($request), $data['sender_id'], $data['purpose'] ?? null);

        return ApiResponse::success($this->sms->senderIdPayload($senderId), 'Sender ID request sent. CareSmart will review it.', 201);
    }

    /**
     * Buy an SMS package
     *
     * After paying by M-PESA Lipa Namba, send the transaction reference.
     * Credits are added when CareSmart confirms the payment.
     */
    public function requestTopup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package_id' => ['required', 'integer', Rule::exists('sms_packages', 'id')->where('is_active', true)],
            'payment_reference' => ['required', 'string', 'min:4', 'max:100', Rule::unique('sms_topup_requests', 'payment_reference')],
        ], ['payment_reference.unique' => 'This reference number has already been used.']);

        $topup = $this->sms->requestTopup(
            $this->business($request),
            $this->user($request),
            SmsPackage::findOrFail($data['package_id']),
            $data['payment_reference'],
        );

        return ApiResponse::success($this->sms->topupPayload($topup), 'Payment sent. Credits are added once CareSmart confirms it.', 201);
    }

    /**
     * Preview recipients
     *
     * Who a send would reach (with phone and amounts), for the compose screen.
     */
    public function recipients(Request $request): JsonResponse
    {
        $recipients = $this->resolveRecipients($request);

        return ApiResponse::success([
            'count' => $recipients->count(),
            'with_phone' => $recipients->filter(fn ($r) => $this->sms->normalizePhone($r['phone'] ?? null) !== null)->count(),
            'recipients' => $recipients->take(BusinessSmsService::MAX_RECIPIENTS)->values(),
        ]);
    }

    /**
     * Send SMS
     *
     * To chosen `loan_ids`, chosen `customer_ids`, or a `filter` (overdue,
     * due_soon within `days`). `message` is a template key or custom text
     * using {name} {business} {amount} {due_date} {balance}.
     */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:918'],
            'lang' => ['nullable', Rule::in(BusinessSmsService::LANGS)],
        ]);

        $result = $this->sms->send(
            $this->business($request),
            $this->user($request),
            $this->resolveRecipients($request),
            $data['message'],
            $data['lang'] ?? 'sw',
        );

        return ApiResponse::success($result, 'Messages sent');
    }

    /**
     * Remind one loan's customer
     */
    public function remind(Request $request, Loan $loan): JsonResponse
    {
        $business = $this->business($request);
        abort_unless($loan->business_id === $business->id, 404);

        $data = $request->validate([
            'message' => ['nullable', 'string', 'max:918'],
            'lang' => ['nullable', Rule::in(BusinessSmsService::LANGS)],
        ]);

        $result = $this->sms->send(
            $business,
            $this->user($request),
            $this->sms->recipients($business, loanIds: [$loan->id]),
            $data['message'] ?? 'payment_reminder',
            $data['lang'] ?? 'sw',
        );

        return ApiResponse::success($result, 'Messages sent');
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function resolveRecipients(Request $request): Collection
    {
        $data = $request->validate([
            'loan_ids' => ['array', 'max:'.BusinessSmsService::MAX_RECIPIENTS],
            'loan_ids.*' => ['integer'],
            'customer_ids' => ['array', 'max:'.BusinessSmsService::MAX_RECIPIENTS],
            'customer_ids.*' => ['integer'],
            'filter' => ['nullable', Rule::in(BusinessSmsService::FILTERS)],
            'days' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);

        if (empty($data['loan_ids']) && empty($data['customer_ids']) && empty($data['filter'])) {
            abort(ApiResponse::validationError(['recipients' => ['Choose who to send to.']]));
        }

        return $this->sms->recipients(
            $this->business($request),
            $data['loan_ids'] ?? [],
            $data['customer_ids'] ?? [],
            $data['filter'] ?? null,
            (int) ($data['days'] ?? 3),
        );
    }

    private function business(Request $request): Business
    {
        $businessId = $this->user($request)->business_id;

        // Platform users have no business to send from.
        abort_if($businessId === null, 403, 'SMS are sent from a business account.');

        return Business::findOrFail($businessId);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
