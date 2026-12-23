<?php
declare(strict_types=1);

// Local prototype: shared file lock, independent of cookies; hashed IP only.
final class RateLimiter
{
    public static function check(string $operation): void
    {
        $dir = dirname(__DIR__, 2) . '/storage/rate-limits';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Rate storage unavailable.');
        $path = $dir . '/' . hash('sha256', $operation . '|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')) . '.json';
        $file = fopen($path, 'c+');
        if (!$file || !flock($file, LOCK_EX)) throw new RuntimeException('Rate limiter unavailable.');
        try {
            $state = json_decode(stream_get_contents($file), true) ?: [];
            $now = time();
            if (($state['reset'] ?? 0) <= $now) $state = ['reset' => $now + 900, 'count' => 0];
            if ($state['count'] >= 30) {
                if (PHP_SAPI !== 'cli') header('Retry-After: ' . ($state['reset'] - $now));
                throw new ApiError(429, 'rate_limited', 'Too many attempts. Try again later.');
            }
            $state['count']++;
            ftruncate($file, 0); rewind($file); fwrite($file, json_encode($state, JSON_THROW_ON_ERROR)); fflush($file);
        } finally { flock($file, LOCK_UN); fclose($file); }
    }
}
