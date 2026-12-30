<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportMessage;
use App\Services\AppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportController extends Controller
{
    public function __construct(private readonly AppNotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'messages' => $request->user()->supportMessages()
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (SupportMessage $message): array => $this->serialize($message))
                ->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:4000'],
        ]);

        $message = $request->user()->supportMessages()->create([
            'subject' => trim($data['subject']),
            'message' => trim($data['message']),
            'status' => 'OPEN',
        ]);

        $this->notifications->send(
            $request->user(),
            'account',
            'Support request received',
            'Our team has your message and will reply by email.',
            ['support_message_id' => $message->id],
            '♧',
        );

        return response()->json([
            'message' => $this->serialize($message),
            'confirmation' => 'Support request received.',
        ], 201);
    }

    private function serialize(SupportMessage $message): array
    {
        return [
            'id' => $message->id,
            'subject' => $message->subject,
            'message' => $message->message,
            'status' => $message->status,
            'at' => $message->created_at?->toIso8601String(),
        ];
    }
}
