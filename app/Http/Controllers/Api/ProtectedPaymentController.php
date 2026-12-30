<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DomainRejection;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProtectedPaymentResource;
use App\Models\ProtectedPayment;
use App\Models\User;
use App\Services\ProtectedPaymentService;
use App\Support\TanzanianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProtectedPaymentController extends Controller
{
    public function __construct(private readonly ProtectedPaymentService $payments) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'state' => ['nullable', 'string', 'max:32'],
            'role' => ['nullable', 'in:all,buyer,seller'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $role = (string) $request->query('role', 'all');

        $payments = ProtectedPayment::query()
            ->with(['buyer', 'seller'])
            ->where(function ($query) use ($user, $role): void {
                if ($role === 'buyer') {
                    $query->where('buyer_id', $user->id);
                } elseif ($role === 'seller') {
                    $query->where('seller_id', $user->id);
                } else {
                    $query->where('buyer_id', $user->id)->orWhere('seller_id', $user->id);
                }
            })
            ->when($request->filled('state'), fn ($query) => $query->where('state', $request->query('state')))
            ->latest('id')
            ->limit((int) $request->query('limit', 50))
            ->get()
            ->map(fn (ProtectedPayment $payment): array => (new ProtectedPaymentResource($payment, $user))->resolve())
            ->all();

        return response()->json([
            'protected_payments' => $payments,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->filled('seller_phone')) {
            $request->merge(['seller_phone' => TanzanianPhone::normalize((string) $request->input('seller_phone'))]);
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'amount' => ['required', 'integer', 'min:1'],
            'seller_email' => ['nullable', 'email', 'max:255', 'required_without:seller_phone'],
            'seller_phone' => ['nullable', 'regex:/^\+255[0-9]{9}$/', 'required_without:seller_email'],
        ]);

        $payment = $this->payments->create($request->user(), $data);

        return response()->json([
            'protected_payment' => (new ProtectedPaymentResource($payment, $request->user(), true))->resolve(),
        ], 201);
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $payment = $this->find($reference);
        $this->authorizeViewer($request->user(), $payment);

        return response()->json([
            'protected_payment' => (new ProtectedPaymentResource($payment, $request->user(), true))->resolve(),
        ]);
    }

    public function share(Request $request, string $reference): JsonResponse
    {
        $payment = $this->find($reference);
        $this->authorizeViewer($request->user(), $payment);

        return response()->json([
            'share' => (new ProtectedPaymentResource($payment, $request->user()))->resolve()['share'],
        ]);
    }

    public function accept(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'channel' => ['nullable', 'in:APP,USSD,WEB,ASSISTED'],
            'language' => ['nullable', 'in:en,sw'],
        ]);

        $payment = $this->payments->accept(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
            $data['channel'] ?? 'APP',
            $data['language'] ?? 'en',
        );

        return $this->respond($payment, $request->user(), 'Terms accepted.');
    }

    public function fund(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->payments->fund(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Payment protected.');
    }

    public function dispatch(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'courier_reference' => ['nullable', 'string', 'max:80'],
        ]);

        $payment = $this->payments->dispatch(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
            $data['courier_reference'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Order dispatched.');
    }

    public function deliver(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'courier_reference' => ['nullable', 'string', 'max:80'],
        ]);

        $payment = $this->payments->deliver(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
            $data['courier_reference'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Delivery recorded.');
    }

    public function release(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:240'],
            'pin' => ['nullable', 'digits:4'],
        ]);

        $payment = $this->payments->release(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
            $data['reason'] ?? null,
            $data['pin'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Money released and settled.');
    }

    public function dispute(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'reason_code' => ['required', 'string', 'in:'.implode(',', ProtectedPayment::DISPUTE_REASONS)],
            'description' => ['nullable', 'string', 'max:2000'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'evidence_refs' => ['nullable', 'array', 'max:5'],
            'evidence_refs.*' => ['string', 'max:160'],
        ]);

        $payment = $this->payments->openDispute(
            $request->user(),
            $this->find($reference),
            $data,
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Dispute opened; the money is frozen.');
    }

    public function withdrawDispute(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->payments->withdrawDispute(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Dispute withdrawn.');
    }

    public function decline(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->payments->sellerDecline(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Order declined and buyer refunded.');
    }

    public function cancel(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $this->payments->cancel(
            $request->user(),
            $this->find($reference),
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Agreement cancelled.');
    }

    public function decideDispute(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'seller_amount' => ['required', 'integer', 'min:0'],
            'buyer_amount' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $payment = $this->payments->decideDispute(
            $request->user(),
            $this->find($reference),
            $data,
            $data['expected_version'] ?? null,
        );

        return $this->respond($payment, $request->user(), 'Dispute decided and paid out.');
    }

    private function find(string $reference): ProtectedPayment
    {
        return ProtectedPayment::query()
            ->where('reference', strtoupper(trim($reference)))
            ->with(['buyer', 'seller', 'events.actor'])
            ->firstOrFail();
    }

    private function authorizeViewer(User $user, ProtectedPayment $payment): void
    {
        if ($user->id !== $payment->buyer_id && $user->id !== $payment->seller_id && ! $user->is_operations) {
            throw new DomainRejection('UNAUTHORIZED_ACTOR', 'You are not a party to this agreement.', 403);
        }
    }

    private function respond(ProtectedPayment $payment, User $viewer, string $message): JsonResponse
    {
        $payment->load(['buyer', 'seller', 'events.actor']);

        return response()->json([
            'message' => $message,
            'protected_payment' => (new ProtectedPaymentResource($payment, $viewer, true))->resolve(),
        ]);
    }
}
