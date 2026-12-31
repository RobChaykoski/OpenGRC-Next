<?php

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Choose a clear user-facing message for HTTP error pages without leaking
 * framework, database or filesystem details in production.
 */
final class UserFacingError
{
    public static function message(?Throwable $exception, string $fallback): string
    {
        if (! $exception instanceof HttpExceptionInterface) {
            return $fallback;
        }

        $message = trim($exception->getMessage());

        if ((bool) config('app.debug', false)) {
            return $message !== '' ? $message : $fallback;
        }

        if ($message === '' || $message === $fallback || ! self::isSafe($message)) {
            return $fallback;
        }

        return $message;
    }

    private static function isSafe(string $message): bool
    {
        if (mb_strlen($message) > 300 || preg_match('/[\r\n<>]/', $message) === 1) {
            return false;
        }

        // Reject accidental framework, database or file-path details while
        // allowing normal prose such as "Access has expired.".
        return preg_match('/(exception|stack trace|sqlstate|vendor[\/\\\\]|\.php\b|#\d+\s)/i', $message) !== 1;
    }
}
