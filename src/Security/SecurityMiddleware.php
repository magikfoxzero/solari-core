<?php

namespace NewSolari\Core\Security;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Comprehensive Security Middleware
 *
 * Handles:
 * - XSS Prevention via HTML sanitization
 * - IP Whitelist/Blacklist (ACL-style)
 * - Input validation and sanitization
 *
 * Note: CSRF protection is handled by VerifyCsrfToken middleware
 * using the double-submit cookie pattern (XSRF-TOKEN cookie vs X-XSRF-TOKEN header).
 */
class SecurityMiddleware
{
    /**
     * IP Whitelist (if set, only these IPs are allowed)
     * Empty array = whitelist disabled
     * Loaded from config/security.php or SECURITY_IP_WHITELIST env var
     *
     * @var array<string>
     */
    protected array $ipWhitelist;

    /**
     * IP Blacklist (these IPs are always denied)
     * Loaded from config/security.php or SECURITY_IP_BLACKLIST env var
     *
     * @var array<string>
     */
    protected array $ipBlacklist;

    /**
     * Fields that should allow some HTML (with sanitization)
     * All other fields will have HTML completely stripped
     * Loaded from config/security.php
     *
     * @var list<string>
     */
    protected array $richTextFields;

    /**
     * Allowed HTML tags for rich text fields
     * Loaded from config/security.php
     *
     * @var list<string>
     */
    protected array $allowedTags;

    /**
     * Maximum allowed request body size, in bytes: a request whose Content-Length is larger is
     * refused (413). 0 refuses every request with a body (owner, 2026-12-01: kept fail-closed; there
     * is no "unlimited" value). Loaded from config/security.php or SECURITY_MAX_REQUEST_SIZE env var
     */
    protected int $maxRequestSize;

    /**
     * Routes that should allow enhanced HTML (with images, etc.)
     * Loaded from config/security.php
     *
     * @var list<string>
     */
    protected array $enhancedRichTextRoutes;

    /**
     * Enhanced allowed tags for specific routes
     * Loaded from config/security.php
     *
     * @var list<string>
     */
    protected array $enhancedAllowedTags;

    /**
     * Whether the current request is for an enhanced rich text route
     */
    protected bool $isEnhancedRoute = false;

    /**
     * Fields stored exactly as sent, no sanitization (config security.raw_fields): text that is
     * data rather than markup, such as LLM prompt templates whose <answer>-style tags must survive.
     * A plain name is a top-level field; a nested one is a dotted path ('*' = one segment).
     *
     * @var list<string>
     */
    protected array $rawFields;

    /**
     * Path prefixes whose requests are not sanitized at all (config security.raw_routes): the
     * service-token-only AI endpoints, whose payloads are LLM input from other services.
     *
     * @var list<string>
     */
    protected array $rawRoutes;

    /**
     * Top-level secrets are never sanitized, whatever the config says: sanitizing a password
     * changes what gets hashed (it used to turn 'a<b>c&d' into 'ac&amp;d', so 'ac&d' logged in
     * too). Nested keys are sanitized whatever their name — see isRawField().
     */
    // D: '$' is the end of the key, not also "before a final newline" ("x_password\n" is no secret)
    private const SECRET_FIELD = '/(^|_)(password|passphrase|secret)(_confirmation)?$/iD';

    /**
     * Cached HTMLPurifier instances (lazily initialized)
     */
    protected ?\HTMLPurifier $richTextPurifier = null;
    protected ?\HTMLPurifier $enhancedRichTextPurifier = null;

    /**
     * Create a new SecurityMiddleware instance.
     * Loads configuration from config/security.php
     */
    public function __construct()
    {
        // Load from config with fallbacks to default values (lists of strings; anything else is a
        // misconfiguration: InvalidArgumentException, a logged 500)
        $this->ipWhitelist = self::stringList('security.ip_whitelist', Config::array('security.ip_whitelist', []));
        $this->ipBlacklist = self::stringList('security.ip_blacklist', Config::array('security.ip_blacklist', []));
        $this->richTextFields = self::stringList('security.rich_text_fields', Config::array('security.rich_text_fields', ['notes', 'description', 'content', 'body']));
        $this->allowedTags = self::stringList('security.allowed_tags', Config::array('security.allowed_tags', ['p', 'br', 'strong', 'em', 'u', 'ul', 'ol', 'li', 'a']));
        // Every app's config/security.php casts env('SECURITY_MAX_REQUEST_SIZE') (filter_var:
        // false when it is not a whole number, 2026-11-30); the digits as text are read too, for a
        // config that does not cast it. (int) of anything else was 0, which refuses every body.
        $maxRequestSize = config('security.max_request_size', 2147483648);
        $this->maxRequestSize = match (true) {
            is_int($maxRequestSize) => $maxRequestSize,
            is_string($maxRequestSize) && ctype_digit($maxRequestSize) => (int) $maxRequestSize,
            default => throw new \InvalidArgumentException('Configuration value for key [security.max_request_size] must be a whole number of bytes.'),
        };

        // Enhanced settings for specific routes (e.g., News with embedded images)
        $this->enhancedRichTextRoutes = self::stringList('security.enhanced_rich_text_routes', Config::array('security.enhanced_rich_text_routes', []));
        $this->enhancedAllowedTags = self::stringList('security.enhanced_allowed_tags', Config::array('security.enhanced_allowed_tags', $this->allowedTags));

        $this->rawFields = self::stringList('security.raw_fields', Config::array('security.raw_fields', ['prompt_text', 'system_prompt']));
        $this->rawRoutes = self::stringList('security.raw_routes', Config::array('security.raw_routes', ['api/ai/']));

        // Ensure HTMLPurifier cache directory exists
        $cachePath = storage_path('framework/cache/htmlpurifier');
        if (!is_dir($cachePath)) {
            @mkdir($cachePath, 0775, true);
        }
    }

    /**
     * A config list of strings (keys dropped: the IP lists come from array_filter()).
     *
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     *
     * @throws \InvalidArgumentException an entry that is not a string
     */
    private static function stringList(string $key, array $values): array
    {
        $strings = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new \InvalidArgumentException("Configuration value for key [{$key}] must be a list of strings.");
            }
            $strings[] = $value;
        }

        return $strings;
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 1. Check IP ACLs (whitelist/blacklist)
        if (! $this->checkIpAccess($request)) {
            Log::warning('IP access denied', [
                'ip' => $request->ip(),
                'path' => $request->path(),
                'method' => $request->method(),
            ]);

            return response()->json([
                'value' => false,
                'result' => 'Access denied',
                'code' => 403,
            ], 403);
        }

        // 2. Check if this is an enhanced rich text route (e.g., News)
        $this->isEnhancedRoute = $this->isEnhancedRichTextRoute($request);

        // 3. Validate Content-Type for POST/PUT/PATCH requests
        if ($request->isMethod('POST') || $request->isMethod('PUT') || $request->isMethod('PATCH')) {
            $contentTypeError = $this->validateContentType($request);
            if ($contentTypeError) {
                return $contentTypeError;
            }

            // 4. Validate request size
            $sizeError = $this->validateRequestSize($request);
            if ($sizeError) {
                return $sizeError;
            }

            // 5. Sanitize input data to prevent XSS
            if (! $this->isRawRoute($request)) {
                $this->sanitizeInput($request);
            }
        }

        return $next($request);
    }

    /**
     * Validate Content-Type header for POST/PUT/PATCH requests
     *
     * API-MED-NEW-011: Handle edge cases per RFC 7231:
     * - Case insensitivity (APPLICATION/JSON, Application/Json)
     * - Whitespace handling
     * - Charset parameters (application/json; charset=utf-8)
     * - +json suffix types (application/json-patch+json per RFC 6902)
     * - Alternative JSON types (text/json)
     */
    protected function validateContentType(Request $request): ?Response
    {
        $rawContentType = $request->header('Content-Type', '');
        $contentType = $this->normalizeContentType($rawContentType);

        // Skip validation for truly empty requests (no body)
        if (empty($request->getContent())) {
            return null;
        }

        // Allow multipart/form-data for file uploads
        if (str_starts_with($contentType, 'multipart/form-data')) {
            return null;
        }

        // Allow application/x-www-form-urlencoded for simple forms
        if (str_starts_with($contentType, 'application/x-www-form-urlencoded')) {
            return null;
        }

        // Allow application/json and text/json
        if ($contentType === 'application/json' || $contentType === 'text/json') {
            return null;
        }

        // Handle +json suffix types (RFC 6838) - e.g., application/json-patch+json
        if (preg_match('/^application\/[\w.-]+\+json$/', $contentType)) {
            return null;
        }

        // Fall back to Laravel's isJson() detection
        if ($request->isJson()) {
            return null;
        }

        // The request has content (an empty body returned above) with no accepted Content-Type
        Log::warning('Invalid Content-Type header', [
            'content_type' => $rawContentType,
            'normalized' => $contentType,
            'path' => $request->path(),
            'method' => $request->method(),
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'value' => false,
            'result' => 'Invalid Content-Type. Expected application/json, multipart/form-data, or application/x-www-form-urlencoded',
            'code' => 415,
        ], 415);
    }

    /**
     * Normalize Content-Type header for consistent comparison.
     *
     * API-MED-NEW-011: Handles RFC 7231 edge cases:
     * - Converts to lowercase
     * - Trims whitespace
     * - Extracts media type (removes charset and other parameters)
     * - Validates format (type/subtype)
     */
    protected function normalizeContentType(string $contentType): string
    {
        // Trim and convert to lowercase
        $contentType = strtolower(trim($contentType));

        // Extract media type (part before semicolon)
        if (str_contains($contentType, ';')) {
            $parts = explode(';', $contentType, 2);
            $contentType = trim($parts[0]);
        }

        // Validate format: type/subtype (RFC 7231)
        // Allow word chars, dots, dashes, and plus signs
        if (! empty($contentType) && ! preg_match('/^[\w!#$&\-^.+]+\/[\w!#$&\-^.+]+$/', $contentType)) {
            return '';
        }

        return $contentType;
    }

    /**
     * Validate request body size
     */
    protected function validateRequestSize(Request $request): ?Response
    {
        $contentLength = $request->header('Content-Length');

        // If Content-Length header is present, validate it
        if ($contentLength !== null && (int) $contentLength > $this->maxRequestSize) {
            Log::warning('Request size exceeded', [
                'content_length' => $contentLength,
                'max_size' => $this->maxRequestSize,
                'path' => $request->path(),
                'method' => $request->method(),
                'ip' => $request->ip(),
            ]);

            $sizeMb = $this->maxRequestSize / 1048576;
            $sizeDisplay = $sizeMb >= 1024 ? round($sizeMb / 1024, 1).' GB' : $sizeMb.' MB';

            return response()->json([
                'value' => false,
                'result' => 'Request body too large. Maximum size is '.$sizeDisplay,
                'code' => 413,
            ], 413);
        }

        return null;
    }

    /**
     * Check IP whitelist/blacklist (ACL-style processing)
     *
     * Top-down processing:
     * 1. If in blacklist -> DENY
     * 2. If whitelist enabled and not in whitelist -> DENY
     * 3. Otherwise -> ALLOW
     *
     * A request with no client address (no REMOTE_ADDR) cannot be checked against either list,
     * so it is refused whenever one is configured: a deny list cannot rule it out and an allow
     * list cannot admit it. Only with no lists at all (nothing to check) is it allowed. The null
     * used to reach isIpInList(string), a TypeError, so such a request answered 500.
     */
    protected function checkIpAccess(Request $request): bool
    {
        $clientIp = $request->ip();

        if ($clientIp === null) {
            return $this->ipBlacklist === [] && $this->ipWhitelist === [];
        }

        // Rule 1: Blacklist takes precedence (explicit deny)
        if ($this->isIpInList($clientIp, $this->ipBlacklist)) {
            return false;
        }

        // Rule 2: If whitelist is enabled, IP must be in whitelist
        if (! empty($this->ipWhitelist)) {
            return $this->isIpInList($clientIp, $this->ipWhitelist);
        }

        // Rule 3: Default allow (no whitelist configured)
        return true;
    }

    /**
     * Check if IP is in given list (supports CIDR notation)
     *
     * @param  array<string>  $list
     */
    protected function isIpInList(string $ip, array $list): bool
    {
        foreach ($list as $range) {
            if ($this->ipMatchesRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if IP matches a range (supports CIDR notation for IPv4 and IPv6)
     */
    protected function ipMatchesRange(string $ip, string $range): bool
    {
        // Exact match
        if ($ip === $range) {
            return true;
        }

        // CIDR notation (e.g., 192.168.1.0/24 or 2001:db8::/32)
        if (strpos($range, '/') !== false) {
            [$subnet, $maskText] = explode('/', $range, 2);

            // Determine IP version
            $isIpv6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            $isSubnetIpv6 = filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

            // IP and subnet must be same version
            if ($isIpv6 !== $isSubnetIpv6) {
                return false;
            }

            // The mask is a whole number of bits within the family's width (0-32, 0-128). Any other
            // entry ('10.0.0.0/', '/abc', '/-8', '/33', '/8/16', '2001:db8::/129') is no range and
            // matches nothing, as one whose subnet is no address does. The mask was read with
            // (int): '' and 'abc' became /0 and a negative mask shifted past every bit, so one typo
            // in an allow list admitted every client of its family (a deny list refused them all);
            // an IPv4 mask over 32 threw ArithmeticError, so every request answered 500, and an
            // IPv6 one over 128 read past the end of the address (2026-11-30,
            // SecurityMiddlewareMalformedRangeTest).
            if (! ctype_digit($maskText)) {
                return false;
            }
            $mask = (int) $maskText;
            if ($mask > ($isIpv6 ? 128 : 32)) {
                return false;
            }

            if ($isIpv6) {
                // IPv6 CIDR matching using inet_pton()
                return $this->ipv6CidrMatch($ip, $subnet, $mask);
            } else {
                // IPv4 CIDR matching
                $ipLong = ip2long($ip);
                $subnetLong = ip2long($subnet);

                // Handle invalid IP/subnet
                if ($ipLong === false || $subnetLong === false) {
                    return false;
                }

                $maskLong = -1 << (32 - $mask);

                return ($ipLong & $maskLong) === ($subnetLong & $maskLong);
            }
        }

        return false;
    }

    /**
     * Check if IPv6 address matches CIDR range
     */
    protected function ipv6CidrMatch(string $ip, string $subnet, int $mask): bool
    {
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);

        // Handle invalid addresses
        if ($ipBin === false || $subnetBin === false) {
            return false;
        }

        // Calculate how many full bytes and remaining bits to compare
        $fullBytes = intdiv($mask, 8);
        $remainingBits = $mask % 8;

        // Compare full bytes
        for ($i = 0; $i < $fullBytes; $i++) {
            if ($ipBin[$i] !== $subnetBin[$i]) {
                return false;
            }
        }

        // Compare remaining bits if any
        if ($remainingBits > 0 && $fullBytes < 16) {
            $bitMask = 0xFF << (8 - $remainingBits);
            if ((ord($ipBin[$fullBytes]) & $bitMask) !== (ord($subnetBin[$fullBytes]) & $bitMask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sanitize all input data to prevent XSS attacks
     */
    protected function sanitizeInput(Request $request): void
    {
        // Replace each bag with its sanitized contents. This used merge(), which writes every
        // top-level key back through data_set() — and data_set() treats '.' and '*' as path
        // syntax: {"a.b": "<img ...>"} kept the raw value under the literal key 'a.b' (and added
        // an empty a.b), and a top-level "*" key overwrote every other field.
        if ($request->isJson()) {
            $request->json()->replace($this->sanitizeArray($request->json()->all()));
        } else {
            $request->request->replace($this->sanitizeArray($request->request->all()));
        }
        $request->query->replace($this->sanitizeArray($request->query->all()));
    }

    /**
     * Recursively sanitize an array. $path is the list of keys leading here — a list, not a
     * dot-joined string: keys may themselves contain '.', and a joined path made
     * {"prompts.0.prompt_text": ...} or {"": {"x_password": ...}} look like exempt fields.
     *
     * @template TKey of array-key
     *
     * @param  list<string>  $path
     * @param  array<TKey, mixed>  $data
     * @return array<TKey, mixed> the same keys
     */
    protected function sanitizeArray(array $data, array $path = []): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            $keyPath = [...$path, (string) $key];

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value, $keyPath);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeString($value, $keyPath);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize a string value based on field type.
     *
     * @param  list<string>|string  $fieldKey  key path; a string is split on '.' (legacy callers)
     */
    protected function sanitizeString(string $value, array|string $fieldKey): string
    {
        $path = is_array($fieldKey) ? $fieldKey : explode('.', $fieldKey);

        if ($this->isRawField($path)) {
            return $value;
        }

        // Rich text is decided by the field's own key (the last path segment)
        if (in_array((string) end($path), $this->richTextFields, true)) {
            return $this->sanitizeRichText($value);
        }

        // For all other fields, strip ALL HTML tags
        return $this->sanitizePlainText($value);
    }

    /**
     * Whether a field is exempt from sanitization: a TOP-LEVEL secret-named field (SECRET_FIELD)
     * or raw field (security.raw_fields), or a nested field whose dotted path security.raw_fields
     * lists ('prompts.*.prompt_text', '*' = one key segment).
     *
     * Both exemptions used to match the last key segment at any depth, so any free-form object
     * could carry a key named '..._password' (or 'prompt_text') and store markup unsanitized:
     * PUT /api/investigations/{id}/nodes/{node} {"tags":{"x_password":"<img ...>"}} kept it.
     *
     * @param  array<string>|string  $fieldKey  key path (any keys: they are renumbered), or dotted
     */
    protected function isRawField(array|string $fieldKey): bool
    {
        $segments = is_array($fieldKey) ? array_values($fieldKey) : explode('.', $fieldKey);

        if (count($segments) === 1) {
            $key = (string) $segments[0];

            return preg_match(self::SECRET_FIELD, $key) === 1
                || in_array($key, array_filter($this->rawFields, fn (string $f) => ! str_contains($f, '.')), true);
        }

        foreach ($this->rawFields as $path) {
            if (! str_contains($path, '.')) {
                continue;
            }
            $pattern = explode('.', $path);
            if (count($pattern) !== count($segments)) {
                continue;
            }
            foreach ($pattern as $i => $segment) {
                if ($segment !== '*' && $segment !== (string) $segments[$i]) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Get the base field name from a dotted key (e.g., "addresses.0.notes" -> "notes")
     */
    protected function getFieldName(string $key): string
    {
        $parts = explode('.', $key);

        return end($parts);
    }

    /**
     * Sanitize plain text fields - strip ALL HTML, keep the text as typed (no entity encoding)
     */
    protected function sanitizePlainText(string $value): string
    {
        return PlainTextSanitizer::clean($value);
    }

    /**
     * Sanitize rich text fields - allow safe HTML only
     */
    protected function sanitizeRichText(string $value): string
    {
        return $this->getRichTextPurifier()->purify($value);
    }

    /**
     * Get or create the rich text HTMLPurifier instance (allows safe HTML).
     * Returns the enhanced or standard variant based on the current route.
     */
    private function getRichTextPurifier(): \HTMLPurifier
    {
        $prop = $this->isEnhancedRoute ? 'enhancedRichTextPurifier' : 'richTextPurifier';
        if ($this->$prop === null) {
            $tags = $this->isEnhancedRoute ? $this->enhancedAllowedTags : $this->allowedTags;
            $config = \HTMLPurifier_Config::createDefault();
            $config->set('HTML.Allowed', $this->buildHtmlPurifierAllowedString($tags));
            $config->set('HTML.Nofollow', true);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
            // Only the schemes listed: HTMLPurifier keeps its schemes in one registry per process and
            // by default allows any scheme already loaded there, so after one enhanced (data:) field
            // every other purifier of the process allowed data: links too (2026-11-30,
            // SecurityMiddlewareRichTextTest)
            $config->set('URI.OverrideAllowedSchemes', false);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('Cache.SerializerPath', storage_path('framework/cache/htmlpurifier'));
            if ($this->isEnhancedRoute) {
                $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'data' => true]);
                // Restrict data: URIs to images only (prevent data:text/html XSS)
                $config->set('Cache.DefinitionImpl', null);
                $uri = $config->getDefinition('URI');
                if (! $uri instanceof \HTMLPurifier_URIDefinition) {
                    // never a purifier that would let data:text/html through
                    throw new \LogicException('HTMLPurifier returned no URI definition: cannot restrict data: URIs to images');
                }
                $uri->addFilter(new class extends \HTMLPurifier_URIFilter {
                    /** @var string */
                    public $name = 'RestrictDataUri';

                    /**
                     * @param \HTMLPurifier_URI $uri
                     * @param \HTMLPurifier_Config $config
                     * @param \HTMLPurifier_Context $context
                     * @return bool
                     */
                    public function filter(&$uri, $config, $context)
                    {
                        if ($uri->scheme === 'data') {
                            return is_string($uri->path) && str_starts_with($uri->path, 'image/');
                        }
                        return true;
                    }
                }, $config);
            }
            $this->$prop = new \HTMLPurifier($config);
        }
        return $this->$prop;
    }

    /**
     * Build the HTMLPurifier allowed elements string from the tags array.
     *
     * $tagAttrMap is the one reviewed allowlist of attributes: config chooses which tags are
     * allowed (security.allowed_tags / enhanced_allowed_tags), never which attributes. The config
     * keys security.allowed_attributes and enhanced_allowed_attributes were loaded but never used
     * (they disagreed with this map: data-size, title on links), so they were removed; a new
     * attribute is added here, with its review.
     *
     * @param  list<string>  $tags
     */
    protected function buildHtmlPurifierAllowedString(array $tags): string
    {
        $tagAttrMap = [
            'a' => 'a[href|target|rel|class]',
            'img' => 'img[src|alt|title|width|class]',
            'table' => 'table[class]',
            'td' => 'td[class]',
            'th' => 'th[class]',
            'div' => 'div[class]',
            'span' => 'span[class]',
        ];

        $parts = [];
        foreach ($tags as $tag) {
            $parts[] = $tagAttrMap[$tag] ?? $tag;
        }
        return implode(',', $parts);
    }

    /**
     * Check if the current request is for an enhanced rich text route
     */
    protected function isRawRoute(Request $request): bool
    {
        $path = $request->path();

        foreach ($this->rawRoutes as $route) {
            if (str_starts_with($path, $route)) {
                return true;
            }
        }

        return false;
    }

    protected function isEnhancedRichTextRoute(Request $request): bool
    {
        $path = $request->path();

        foreach ($this->enhancedRichTextRoutes as $route) {
            if (str_starts_with($path, $route)) {
                return true;
            }
        }

        return false;
    }


    /**
     * Add IP to whitelist (for runtime configuration)
     */
    public function addToWhitelist(string $ip): void
    {
        if (! in_array($ip, $this->ipWhitelist)) {
            $this->ipWhitelist[] = $ip;
            Log::info('IP added to whitelist', ['ip' => $ip]);
        }
    }

    /**
     * Add IP to blacklist (for runtime configuration)
     */
    public function addToBlacklist(string $ip): void
    {
        if (! in_array($ip, $this->ipBlacklist)) {
            $this->ipBlacklist[] = $ip;
            Log::info('IP added to blacklist', ['ip' => $ip]);
        }
    }

    /**
     * Remove IP from whitelist
     */
    public function removeFromWhitelist(string $ip): void
    {
        $this->ipWhitelist = array_filter($this->ipWhitelist, fn ($item) => $item !== $ip);
        Log::info('IP removed from whitelist', ['ip' => $ip]);
    }

    /**
     * Remove IP from blacklist
     */
    public function removeFromBlacklist(string $ip): void
    {
        $this->ipBlacklist = array_filter($this->ipBlacklist, fn ($item) => $item !== $ip);
        Log::info('IP removed from blacklist', ['ip' => $ip]);
    }
}
