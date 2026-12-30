<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Beneficiary;
use App\Support\TanzanianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BeneficiaryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'beneficiaries' => $request->user()->beneficiaries()
                ->latest('id')
                ->get()
                ->map(fn (Beneficiary $beneficiary): array => $this->serialize($beneficiary))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->input('channel') === 'mobile' && $request->filled('destination')) {
            $request->merge(['destination' => TanzanianPhone::normalize((string) $request->input('destination'))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'channel' => ['required', 'in:mobile,bank'],
            'provider' => ['required', 'string', 'max:80'],
            'destination' => [
                'required',
                'string',
                'max:32',
                Rule::unique('beneficiaries', 'destination')
                    ->where('user_id', $request->user()->id)
                    ->where('channel', (string) $request->input('channel')),
            ],
        ]);

        $beneficiary = $request->user()->beneficiaries()->create($data);

        return response()->json([
            'beneficiary' => $this->serialize($beneficiary),
        ], 201);
    }

    public function destroy(Request $request, Beneficiary $beneficiary): JsonResponse
    {
        if ($beneficiary->user_id !== $request->user()->id) {
            abort(404);
        }

        $beneficiary->delete();

        return response()->json(['message' => 'Beneficiary removed.']);
    }

    private function serialize(Beneficiary $beneficiary): array
    {
        return [
            'id' => $beneficiary->id,
            'name' => $beneficiary->name,
            'channel' => $beneficiary->channel,
            'provider' => $beneficiary->provider,
            'destination' => $beneficiary->destination,
            'detail' => $beneficiary->provider.' · '.$beneficiary->destination,
        ];
    }
}
