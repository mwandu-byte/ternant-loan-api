<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Business;
use App\Models\SmsPackage;
use App\Models\SmsSenderId;
use App\Models\SmsTopupRequest;
use App\Models\User;
use App\Services\Sms\BusinessSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CareSmart's SMS administration (platform users only): approve sender IDs
 * after registering them with Kilakona, confirm package payments, manage
 * the packages on sale and adjust a business's credits.
 */
class SmsAdminController extends Controller
{
    public function __construct(private readonly BusinessSmsService $sms)
    {
        //
    }

    /**
     * SMS administration overview
     *
     * Sender ID requests and top-ups (pending first), packages and each
     * business's credit balance.
     */
    public function index(): JsonResponse
    {
        $pendingFirst = fn ($query) => $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id');

        return ApiResponse::success([
            'sender_ids' => $pendingFirst(SmsSenderId::query()->with(['business', 'requester']))->limit(200)->get()
                ->map(fn (SmsSenderId $r) => $this->sms->senderIdPayload($r)),
            'topups' => $pendingFirst(SmsTopupRequest::query()->with(['business', 'requester']))->limit(200)->get()
                ->map(fn (SmsTopupRequest $t) => $this->sms->topupPayload($t)),
            'packages' => SmsPackage::orderBy('sort_order')->orderBy('credits')->get()
                ->map(fn (SmsPackage $p) => $this->sms->packagePayload($p)),
            'businesses' => Business::orderBy('name')->get(['id', 'name', 'phone', 'sms_credits'])
                ->map(fn (Business $b) => [
                    'id' => $b->id,
                    'name' => $b->name,
                    'phone' => $b->phone,
                    'sms_credits' => (int) $b->sms_credits,
                    'sender_id' => $b->approvedSenderId(),
                ]),
            'pending' => [
                'sender_ids' => SmsSenderId::where('status', 'pending')->count(),
                'topups' => SmsTopupRequest::where('status', 'pending')->count(),
            ],
        ]);
    }

    /**
     * Approve or reject a sender ID
     */
    public function reviewSenderId(Request $request, SmsSenderId $senderId): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        $reviewed = $this->sms->reviewSenderId($senderId, $this->admin($request), $data['approve'], $data['note'] ?? null);

        return ApiResponse::success($this->sms->senderIdPayload($reviewed->load(['business', 'requester'])), $data['approve'] ? 'Sender ID approved' : 'Sender ID rejected');
    }

    /**
     * Confirm or reject a package payment
     *
     * Approving adds the package's credits to the business.
     */
    public function reviewTopup(Request $request, SmsTopupRequest $topup): JsonResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        $reviewed = $this->sms->reviewTopup($topup, $this->admin($request), $data['approve'], $data['note'] ?? null);

        return ApiResponse::success($this->sms->topupPayload($reviewed->load(['business', 'requester'])), $data['approve'] ? 'Credits added' : 'Top-up rejected');
    }

    public function storePackage(Request $request): JsonResponse
    {
        $package = SmsPackage::create($this->packageData($request));

        return ApiResponse::success($this->sms->packagePayload($package), 'Package created', 201);
    }

    public function updatePackage(Request $request, SmsPackage $package): JsonResponse
    {
        $package->update($this->packageData($request));

        return ApiResponse::success($this->sms->packagePayload($package), 'Package updated');
    }

    public function destroyPackage(SmsPackage $package): JsonResponse
    {
        $package->delete();

        return ApiResponse::success(null, 'Package deleted');
    }

    /**
     * Adjust a business's SMS credits
     *
     * Positive adds, negative removes; recorded in the credit ledger.
     */
    public function adjustCredits(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'credits' => ['required', 'integer', 'not_in:0', 'between:-1000000,1000000'],
            'reason' => ['nullable', 'string', 'max:150'],
        ]);

        $balance = $this->sms->addCredits($business, (int) $data['credits'], $this->admin($request), 'adjustment', $data['reason'] ?? null);

        return ApiResponse::success(['business_id' => $business->id, 'sms_credits' => $balance], 'Credits updated');
    }

    /**
     * @return array<string, mixed>
     */
    private function packageData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'credits' => ['required', 'integer', 'min:1', 'max:10000000'],
            'price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
    }

    private function admin(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
