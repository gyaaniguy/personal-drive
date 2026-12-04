<?php

namespace App\Services;

use League\Flysystem\PathNormalizer;
use League\Flysystem\PathTraversalDetected;

/**
 * Flysystem's default normalizer rejects every Unicode \p{C} character. That includes
 * format characters found in ordinary names: ZWNJ in Persian and Urdu, ZWJ in emoji,
 * RLM and soft hyphens in copied text. Name rules live in CommonRequest; this only
 * resolves ".", ".." and empty segments.
 */
class StoragePathNormalizer implements PathNormalizer
{
    public function normalizePath(string $path): string
    {
        $parts = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (!$parts) {
                    throw PathTraversalDetected::forPath($path);
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }

        return implode('/', $parts);
    }
}
