<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A rejected financial command.
 *
 * Rejections are answers, not crashes: they carry a stable machine code (the same
 * vocabulary the mobile engine uses), a human message, and the HTTP status the
 * client should treat them as.
 */
class DomainRejection extends Exception
{
    public function __construct(
        public readonly string $rejectionCode,
        string $message,
        public readonly int $status = 409,
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        $payload = [
            'message' => $this->getMessage(),
            'code' => $this->rejectionCode,
        ];

        if ($this->field !== null) {
            $payload['errors'] = [$this->field => [$this->getMessage()]];
        }

        return response()->json($payload, $this->status);
    }
}
