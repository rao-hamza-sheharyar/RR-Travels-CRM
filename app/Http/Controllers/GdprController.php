<?php

namespace App\Http\Controllers;

use App\Models\UserConsent;
use App\Services\CustomerPrivacyErasureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GdprController extends Controller
{
    public function __construct(private readonly CustomerPrivacyErasureService $erasure)
    {
    }

    public function consents(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'customer_id' => ['nullable', 'integer', 'exists:crm_customers,id'],
            'consent_purpose' => ['nullable', 'string', 'max:80'],
            'limit' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $query = UserConsent::query()->orderByDesc('consented_at')->orderByDesc('id');
        if (! empty($data['user_id'])) {
            $query->where('user_id', $data['user_id']);
        }
        if (! empty($data['customer_id'])) {
            $query->where('customer_id', $data['customer_id']);
        }
        if (! empty($data['consent_purpose'])) {
            $query->where('consent_purpose', $data['consent_purpose']);
        }

        return response()->json($query->limit((int) ($data['limit'] ?? 100))->get());
    }

    public function recordConsent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id', 'required_without:customer_id'],
            'customer_id' => ['nullable', 'integer', 'exists:crm_customers,id', 'required_without:user_id'],
            'consent_given' => ['required', 'boolean'],
            'consent_purpose' => ['required', Rule::in(['booking', 'marketing', 'service_updates', 'terms'])],
            'consented_at' => ['nullable', 'date', 'before_or_equal:now'],
            'source' => ['nullable', 'string', 'max:60'],
            'metadata' => ['nullable', 'array'],
        ]);

        $consent = UserConsent::create([
            ...$data,
            'consented_at' => $data['consented_at'] ?? now(),
            'source' => $data['source'] ?? 'crm',
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return response()->json($consent, 201);
    }

    public function erasurePreview(int $customerId): JsonResponse
    {
        return response()->json($this->erasure->preview($customerId));
    }

    public function eraseCustomer(Request $request, int $customerId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'confirmation' => ['required', 'string'],
        ]);

        $expected = 'ERASE CUSTOMER '.$customerId;
        abort_unless(hash_equals($expected, trim($data['confirmation'])), 422, 'Confirmation phrase does not match.');

        $result = $this->erasure->erase(
            $customerId,
            (int) $request->user()->id,
            $data['reason'],
        );

        return response()->json([
            'completed' => true,
            'customer_id' => $customerId,
            'result' => $result,
        ]);
    }
}
