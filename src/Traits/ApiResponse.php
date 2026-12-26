<?php

namespace ESolution\LaravelAccounting\Traits;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use Symfony\Component\HttpFoundation\Response;

/** Legacy {status, message, data} bodies; the laravel-support envelope when ELGIBOR_RESPONSE_ENVELOPE is on. */
trait ApiResponse
{
    protected function successResponse($message = null, $data = null, $code = 200)
    {
        if (Envelope::enabled()) {
            return Envelope::success($data, $message, $code);
        }

        return response()->json([
            'status' => $code,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    protected function errorResponse($data, $code = 422, $message = null)
    {
        if (Envelope::enabled()) {
            return Envelope::error($message ?? (Response::$statusTexts[$code] ?? 'Error'), $code, $data);
        }

        return response()->json([
            'status' => $code,
            'message' => $message,
            'errors' => $data,
            'data' => null,
        ], $code);
    }
}
