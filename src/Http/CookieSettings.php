<?php

namespace NewSolari\Core\Http;

use Illuminate\Support\Facades\Config;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;

/**
 * One cookie's settings from config, typed: `jwt.cookie` (the session JWT) or `jwt.csrf_cookie`
 * (the double-submit CSRF token). config/jwt.php (core, the identity package and the identity
 * service) defines both: name, path, domain (env, null or '' = host-only), secure and http_only
 * (booleans), same_site. A setting of the wrong type is our misconfiguration: a
 * MalformedDataException (Internal, a logged 500), not a cookie set with a coerced value.
 *
 * Read by BaseController::attachAuthCookies() and IdentityController's logout, which set and
 * clear the same two cookies.
 */
final class CookieSettings
{
    private function __construct(
        public readonly string $name,
        public readonly string $path,
        public readonly ?string $domain,
        public readonly bool $secure,
        public readonly bool $httpOnly,
        public readonly ?string $sameSite,
    ) {}

    public static function fromConfig(string $key): self
    {
        $settings = ArrayShape::asObject(Config::array($key), DataOrigin::Internal, $key);
        $domain = ArrayShape::stringOrNull($settings, 'domain', DataOrigin::Internal);

        return new self(
            ArrayShape::string($settings, 'name', DataOrigin::Internal),
            ArrayShape::string($settings, 'path', DataOrigin::Internal),
            $domain === '' ? null : $domain,
            ArrayShape::bool($settings, 'secure', DataOrigin::Internal),
            ArrayShape::bool($settings, 'http_only', DataOrigin::Internal),
            ArrayShape::stringOrNull($settings, 'same_site', DataOrigin::Internal),
        );
    }
}
