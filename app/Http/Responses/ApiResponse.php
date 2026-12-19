<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

final class ApiResponse
{
    public static function success(mixed $data = null, string $message = 'Success', int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => __($message),
            'data' => $data,
        ], $status);
    }

    public static function error(string $message, int $status = 400, mixed $errors = null): JsonResponse
    {
        $payload = [
            'success' => false,
            'message' => __($message),
        ];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }

        return response()->json($payload, $status);
    }

    /**
     * Messages are passed through the JSON translations (lang/sw.json), so
     * the plain English messages thrown with ValidationException::withMessages()
     * are returned in the request's language too.
     */
    public static function validationError(array $errors, string $message = 'The given data was invalid.'): JsonResponse
    {
        $translated = array_map(
            fn ($messages) => array_map(fn ($text) => is_string($text) ? __($text) : $text, (array) $messages),
            $errors,
        );

        return self::error($message, 422, $translated);
    }

    public static function unauthorized(string $message = 'Unauthenticated'): JsonResponse
    {
        return self::error($message, 401);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.'): JsonResponse
    {
        return self::error($message, 403);
    }
}
