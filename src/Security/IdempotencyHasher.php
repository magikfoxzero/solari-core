<?php

namespace NewSolari\Core\Security;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * IdempotencyHasher — single source of truth for body-hash derivation
 * across the two code paths that consume an Idempotency-Key:
 *
 *   1. BaseController::idempotent() — controller-level helper (in-memory
 *      cache slot, race-loser 409 path).
 *   2. IdempotencyMiddleware       — middleware wrapper that persists the
 *      slot in the `idempotency_keys` table.
 *
 * Phase 24 round 7 HIGH-1+2: prior to this class the two paths derived the
 * body hash via two slightly different implementations:
 *
 *   - BaseController applied a recursive ksort on the parsed body before
 *     `json_encode(... JSON_THROW_ON_ERROR)` so the hash was genuinely
 *     order-insensitive AND surfaced encode failures rather than silently
 *     collapsing them into '' via the legacy `?: ''` fallback.
 *   - IdempotencyMiddleware (via IdempotencyKey::hashRequestBody) called
 *     `json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`
 *     with NO ksort and NO JSON_THROW_ON_ERROR — so the same logical
 *     payload could hash differently depending on PHP array iteration
 *     order, and an encode failure would silently produce the
 *     hash of the literal string "false".
 *
 * That divergence meant a request the middleware accepted as a replay
 * could be treated as a fresh execution by the helper (or vice versa).
 * The two paths now go through this class so any future change is
 * applied to both at once.
 */
final class IdempotencyHasher
{
    /**
     * Build the canonical "body for hashing" for a request:
     *  - parsed scalar/array inputs from $request->input()
     *  - per-upload metadata digest (name + size + sha256 of the file
     *    contents) folded into the body under `__file__<field>` keys.
     *
     * UploadedFile objects are deliberately excluded from the parsed
     * inputs because json_encode silently turns them into `{}`, which
     * would collapse every multipart upload sharing an Idempotency-Key
     * into the same empty-body slot.
     *
     * @return array<array-key, mixed> keyed as the body is (a JSON list body has int keys)
     */
    public static function buildBodyForHash(Request $request): array
    {
        // input() without a key is the whole input source plus the query string: an array
        $input = $request->input();
        $bodyForHash = is_array($input) ? $input : [];

        foreach ($request->allFiles() as $key => $file) {
            if ($file instanceof UploadedFile) {
                $realPath = (string) $file->getRealPath();
                $bodyForHash["__file__{$key}"] = [
                    'name' => (string) $file->getClientOriginalName(),
                    'size' => (int) $file->getSize(),
                    'sha256' => $realPath !== '' && is_file($realPath)
                        ? (hash_file('sha256', $realPath) ?: '')
                        : '',
                ];
            }
        }

        return $bodyForHash;
    }

    /**
     * Hash the parsed body shape produced by `buildBodyForHash()`.
     *
     * Pipeline (must remain identical for the helper and the
     * middleware):
     *
     *  1. Recursively ksort string-keyed associative arrays so the
     *     encode output is independent of PHP's iteration order.
     *     Sequential (list) arrays are left alone — their order is
     *     semantic.
     *  2. json_encode with UNESCAPED_SLASHES | UNESCAPED_UNICODE |
     *     JSON_THROW_ON_ERROR. The throw flag turns an unencodable
     *     input (e.g. an exotic resource handle) into a surfaced
     *     `JsonException` rather than silently producing the hash of
     *     `false` / empty string. If the surfaced exception is hit in
     *     practice we'll add a serialize() fallback; the current input
     *     set (scalar + array + file metadata) is safe to encode
     *     unconditionally.
     *  3. SHA-256 the encoded string.
     *
     * @param  array<array-key, mixed>  $bodyForHash
     * @throws \JsonException when json_encode cannot represent the input.
     */
    public static function hashBody(array $bodyForHash): string
    {
        self::ksortRecursive($bodyForHash);
        $bodyJson = json_encode(
            $bodyForHash,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $bodyJson);
    }

    /**
     * Convenience: build + hash in one call. Both paths use this.
     *
     * @throws \JsonException
     */
    public static function hashRequest(Request $request): string
    {
        return self::hashBody(self::buildBodyForHash($request));
    }

    /**
     * Recursively ksort an array so json_encode of the result is
     * independent of original insertion order. Sequential (list) arrays
     * are left alone — their order is semantic ("first item",
     * "second item" matter), only string-keyed associative levels are
     * sorted.
     *
     * @param  array<array-key, mixed>  $arr
     */
    private static function ksortRecursive(array &$arr): void
    {
        // Sort string-keyed arrays only; PHP treats list-shaped arrays
        // as having integer keys 0..n-1, where ksort would produce a
        // no-op anyway. Avoid touching their order though — sequential
        // arrays often encode an ordered collection where reordering
        // changes meaning.
        if (!array_is_list($arr)) {
            ksort($arr);
        }
        foreach ($arr as &$value) {
            if (is_array($value)) {
                self::ksortRecursive($value);
            }
        }
    }
}
