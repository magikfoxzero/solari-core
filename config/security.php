<?php

/**
 * Security Middleware Configuration
 *
 * This configuration file controls the security middleware settings including
 * IP access control lists, rich text sanitization, and request size limits.
 *
 * @see App\Http\Middleware\SecurityMiddleware
 */

return [
    /*
    |--------------------------------------------------------------------------
    | IP Access Control
    |--------------------------------------------------------------------------
    |
    | Configure IP whitelisting and blacklisting for API access.
    | Supports individual IPs and CIDR notation (e.g., '192.168.1.0/24').
    |
    | Whitelist: If non-empty, ONLY these IPs can access the API.
    |            Set to empty array to disable whitelist (allow all).
    |
    | Blacklist: These IPs are ALWAYS denied access, even if whitelisted.
    |
    */

    'ip_whitelist' => array_filter(
        explode(',', env('SECURITY_IP_WHITELIST', '')),
        fn ($ip) => !empty(trim($ip))
    ),

    'ip_blacklist' => array_filter(
        explode(',', env('SECURITY_IP_BLACKLIST', '')),
        fn ($ip) => !empty(trim($ip))
    ),

    /*
    |--------------------------------------------------------------------------
    | Rich Text Fields
    |--------------------------------------------------------------------------
    |
    | Field names that should allow limited HTML content (with sanitization).
    | All other fields will have HTML completely stripped.
    |
    */

    'rich_text_fields' => [
        'notes',
        'description',
        'content',
        'body',
    ],

    /*
    |--------------------------------------------------------------------------
    | Raw Fields and Routes
    |--------------------------------------------------------------------------
    |
    | raw_fields: fields stored exactly as sent - text that is data, not
    | markup (LLM prompt templates keep their <answer>-style tags, '<' and '&').
    | A plain name matches a TOP-LEVEL field only; a nested field must be listed
    | as its dotted path, '*' standing for one key segment. Top-level password,
    | passphrase and secret fields are always raw (hard-coded in the
    | middleware) so what gets hashed is what the user typed; nested ones are
    | sanitized like any other text (any free-form object could name a key
    | '..._password' and store markup otherwise).
    |
    | raw_routes: path prefixes that are not sanitized at all. /api/ai/* is
    | service-token-only and carries LLM input from other services.
    |
    | Plain-text fields (everything not rich text or raw) have tags removed but
    | are otherwise kept as typed - no HTML entity encoding.
    |
    */

    'raw_fields' => [
        // inventory CSV import body: one string holding many cells; sanitizing it as one value
        // cut out everything between a '<' in one cell and a '>' in a later one. Each
        // imported row is sanitized on its own (InventoryObjectsPlugin importRowFilter).
        'csv_data',
        'prompt_text',
        'system_prompt',
        'prompts.*.prompt_text', // prompt import; '*' is one key segment
    ],

    'raw_routes' => [
        'api/ai/',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed HTML Tags
    |--------------------------------------------------------------------------
    |
    | HTML tags that are permitted in rich text fields. All other tags
    | will be removed during sanitization.
    |
    */

    'allowed_tags' => [
        'p', 'br', 'strong', 'em', 'u', 'ul', 'ol', 'li', 'a',
    ],

    /*
    |--------------------------------------------------------------------------
    | Enhanced Rich Text Routes
    |--------------------------------------------------------------------------
    |
    | Routes that should allow enhanced HTML including images. These routes
    | bypass the standard sanitization and use a more permissive set of
    | allowed tags (including img with data: URLs).
    |
    */

    'enhanced_rich_text_routes' => [
        'api/news',
    ],

    'enhanced_allowed_tags' => [
        'p', 'br', 'strong', 'em', 'u', 'ul', 'ol', 'li', 'a',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'blockquote', 'code', 'pre', 'hr',
        'img', 's', 'span', 'div',
    ],

    // Attributes per tag are not configurable: SecurityMiddleware::buildHtmlPurifierAllowedString()
    // holds the one reviewed allowlist.

    /*
    |--------------------------------------------------------------------------
    | Maximum Request Size
    |--------------------------------------------------------------------------
    |
    | Maximum allowed request body size in bytes. Default is 2GB to support
    | large file uploads. 0 refuses every request with a body: there is no
    | "unlimited" value (SecurityMiddleware answers 413 above the limit).
    |
    */

    // bytes, an int (env() gives the digits as text). Not a whole number: false, which
    // SecurityMiddleware refuses (a misconfiguration, loud) - never 0, which refuses every body
    'max_request_size' => filter_var(env('SECURITY_MAX_REQUEST_SIZE', 2147483648), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]), // 2GB default

    /*
    |--------------------------------------------------------------------------
    | Shared Security Cache Database
    |--------------------------------------------------------------------------
    |
    | Redis database for the 'solari-shared' cache store (token revocation, see
    | NewSolari\Core\Security\TokenRevocation). Separate from the cache database
    | so `cache:clear` (FLUSHDB) can't wipe it. Every app must use the same value.
    |
    */

    'shared_cache_redis_db' => (int) env('REDIS_SHARED_DB', 2),

    /*
    |--------------------------------------------------------------------------
    | Reserved Usernames
    |--------------------------------------------------------------------------
    |
    | Comma-separated usernames nobody may register (exact, or as a prefix),
    | read by NewSolari\Core\Services\UsernameValidator. Empty: its built-in
    | DEFAULT_RESERVED list. Read here, not in the validator, so it survives
    | `config:cache` (env() outside config/ returns null once config is cached).
    |
    */

    'reserved_usernames' => env('RESERVED_USERNAMES', ''),

    /*
    |--------------------------------------------------------------------------
    | Naughty Words List
    |--------------------------------------------------------------------------
    |
    | Comma-separated words that usernames and user-generated content must not
    | contain, read by NewSolari\Core\Security\NaughtyWordsFilter (the
    | NoNaughtyWords rule, ValidUsername -> UsernameValidator). Empty string
    | disables the check. Defined here, in core's package defaults, so every
    | service reads it (CoreServiceProvider merges this file under the app's own
    | config/security.php); until 2026-12-01 only the apps that copied the key
    | had it, and the identity service, which had none, skipped the check.
    |
    */

    'naughty_words_list' => env('NAUGHTY_WORDS_LIST', ''),
];
