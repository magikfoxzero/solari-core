<?php

namespace NewSolari\Core\Contracts;

/**
 * Contract for the OIDC token service.
 *
 * Used by BaseController's generateJwtToken() and identity controllers.
 * The identity package provides the concrete RS256 implementation.
 */
interface OidcTokenServiceContract
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function issueAccessToken(array $claims): string;

    public function validateToken(string $token): ?object;

    public function getPublicKeyPem(): string;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function encodeToken(array $payload): string;

    public function decodeTokenWithLeeway(string $token, int $leeway = 0): ?object;

    /**
     * @return array{keys: list<array<string, string>>}
     */
    public function getJwks(): array;
}
