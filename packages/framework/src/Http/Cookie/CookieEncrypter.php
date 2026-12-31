<?php

declare(strict_types=1);

namespace PhoneBurner\Pinch\Framework\Http\Cookie;

use PhoneBurner\Pinch\Component\Cryptography\Natrium;
use PhoneBurner\Pinch\Component\Cryptography\String\Ciphertext;
use PhoneBurner\Pinch\Component\Http\Cookie\Cookie;
use PhoneBurner\Pinch\Framework\Http\Session\Handler\CookieSessionHandler;
use PhoneBurner\Pinch\Framework\Http\Session\SessionManager;
use PhoneBurner\Pinch\String\Encoding\ConstantTimeEncoder;
use PhoneBurner\Pinch\String\Encoding\Encoding;

/**
 * Encrypts and decrypts HTTP cookies using AEAD authenticated encryption with
 * an HMAC prefix derived from the cookie name.
 *
 * All cookies are required to be encrypted by default (fail-closed) unless
 * their names are explicitly allowlisted in IGNORED_COOKIE_NAMES or passed via
 * the $unencrypted_cookie_names constructor parameter. This prevents plaintext
 * forgery attacks where an attacker submits an unencrypted value for a cookie
 * that the application expects to be encrypted.
 *
 * We prepend a 16-byte Blake2b keyed hash prefix of the cookie name (encoded as
 * 22 characters of Base64URLNoPadding) before the Base64URLNoPadding ciphertext,
 * using separate keys derived via HKDF-Blake2b. The cookie name is also bound as
 * AEAD additional authenticated data (AAD) so ciphertexts cannot be transplanted
 * across cookie names.
 */
class CookieEncrypter
{
    public const string HKDF_CONTEXT_COOKIE = 'http-cookie';
    public const string HKDF_CONTEXT_PREFIX = 'http-cookie-prefix';

    /**
     * Cookies that are explicitly allowed to bypass CookieEncrypter decryption
     * because they are known to be unencrypted or handle their own encryption
     * (like the CookieSessionHandler "session_data" cookie, which needs the
     * Session ID to construct the additional data input for decryption).
     */
    public const array IGNORED_COOKIE_NAMES = [
        'XDEBUG_SESSION',
        'XDEBUG_PROFILE',
        CookieSessionHandler::COOKIE_NAME,
        SessionManager::SESSION_ID_COOKIE_NAME,
        SessionManager::XSRF_COOKIE_NAME,
    ];

    /**
     * The 16 bytes for the prefix encode to 22 characters using Base64URLNoPadding
     * The 88 bytes of the minimum ciphertext encode 118 characters in Base64URLNoPadding
     */
    public const int MIN_ENCODED_CHARS = 140;
    public const int PREFIX_ENCODED_CHARS = 22;
    public const int PREFIX_BYTES = 16;

    public const Encoding ENCODING = Encoding::Base64UrlNoPadding;

    /**
     * @param list<string> $unencrypted_cookie_names Additional cookie names explicitly allowed to remain unencrypted
     */
    public function __construct(
        private readonly Natrium $natrium,
        private readonly array $unencrypted_cookie_names = [],
    ) {
    }

    public function isUnencrypted(string $name): bool
    {
        return \in_array($name, self::IGNORED_COOKIE_NAMES, true)
            || \in_array($name, $this->unencrypted_cookie_names, true);
    }

    public function encrypt(Cookie $cookie): Cookie
    {
        // We only need the first 16 bytes of the 512-bit message signature digest
        $prefix = $this->natrium->sign($cookie->name, self::HKDF_CONTEXT_PREFIX)
            ->first(self::PREFIX_BYTES)
            ->export(self::ENCODING);

        $ciphertext = $this->natrium->encrypt(
            $cookie->value,
            self::HKDF_CONTEXT_COOKIE,
            $cookie->name,
        )->export(self::ENCODING);

        // sanity checks that the prefix and ciphertext are the correct lengths
        \assert(\strlen($prefix) === self::PREFIX_ENCODED_CHARS);
        \assert(\strlen($ciphertext) >= self::MIN_ENCODED_CHARS - self::PREFIX_ENCODED_CHARS);

        return $cookie->withValue($prefix . $ciphertext);
    }

    public function decrypt(string $name, string $value): string|null
    {
        // Only allow explicitly allowlisted cookies to pass through unencrypted
        if ($this->isUnencrypted($name)) {
            return $value;
        }

        // Fail closed: any non-allowlisted cookie that is too short, not valid
        // Base64URLNoPadding, missing the expected HMAC prefix, or fails AEAD
        // decryption must return null so plaintext values cannot forge encrypted cookies.
        if (\strlen($value) < self::MIN_ENCODED_CHARS) {
            return null;
        }

        if (! \preg_match(Encoding::BASE64URL_NO_PADDING_REGEX, $value)) {
            return null;
        }

        $prefix = $this->natrium->sign($name, self::HKDF_CONTEXT_PREFIX)
            ->first(self::PREFIX_BYTES)
            ->export(self::ENCODING);

        if (! ConstantTimeEncoder::stringStartsWith($value, $prefix)) {
            return null;
        }

        try {
            return $this->natrium->decrypt(
                Ciphertext::import(\substr($value, self::PREFIX_ENCODED_CHARS), self::ENCODING),
                self::HKDF_CONTEXT_COOKIE,
                $name,
            );
        } catch (\Throwable) { // Decryption failed
            return null;
        }
    }
}
