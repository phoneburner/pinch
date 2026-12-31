<?php

declare(strict_types=1);

namespace PhoneBurner\Pinch\Framework\Tests\Http\Cookie\Middleware;

use PhoneBurner\Pinch\Component\Cryptography\KeyManagement\KeyChain;
use PhoneBurner\Pinch\Component\Cryptography\Natrium;
use PhoneBurner\Pinch\Component\Cryptography\Symmetric\SharedKey;
use PhoneBurner\Pinch\Component\Http\Cookie\Cookie;
use PhoneBurner\Pinch\Component\Http\Cookie\CookieJar;
use PhoneBurner\Pinch\Component\Http\Domain\HttpHeader;
use PhoneBurner\Pinch\Component\Http\Domain\HttpMethod;
use PhoneBurner\Pinch\Component\Http\Response\EmptyResponse;
use PhoneBurner\Pinch\Framework\Http\Cookie\CookieEncrypter;
use PhoneBurner\Pinch\Framework\Http\Cookie\Middleware\ManageCookies;
use PhoneBurner\Pinch\Framework\Http\Request\RequestFactory;
use PhoneBurner\Pinch\Framework\Http\Session\SessionManager;
use PhoneBurner\Pinch\Time\Clock\StaticClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ManageCookiesTest extends TestCase
{
    #[Test]
    public function processDecryptsValidCookiesStripsForgedPlaintextAndPreservesAllowlisted(): void
    {
        $natrium = new Natrium(new KeyChain(SharedKey::generate()));
        $encrypter = new CookieEncrypter($natrium, unencrypted_cookie_names: ['theme']);
        $cookie_jar = new CookieJar();
        $middleware = new ManageCookies($cookie_jar, $encrypter, new StaticClock());

        $auth_value = '31b85f9d-5901-45e0-b798-05d101383c58';
        $encrypted_auth = $encrypter->encrypt(new Cookie('auth_token', $auth_value, encrypt: true));

        $request = new RequestFactory()->createServerRequest(
            HttpMethod::Get,
            'https://example.com/dashboard',
            cookies: [
                'auth_token' => $encrypted_auth->value(),
                'forged_admin' => 'true',
                'theme' => 'dark',
                SessionManager::SESSION_ID_COOKIE_NAME => 'raw-session-id-value',
            ],
        );

        $handler = new class implements RequestHandlerInterface {
            /**
             * @var array<mixed>|null
             */
            public array|null $captured_cookies = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured_cookies = $request->getCookieParams();
                return new EmptyResponse();
            }
        };

        $response = $middleware->process($request, $handler);

        self::assertSame([
            'auth_token' => $auth_value,
            'theme' => 'dark',
            SessionManager::SESSION_ID_COOKIE_NAME => 'raw-session-id-value',
        ], $handler->captured_cookies);

        $set_cookies = $response->getHeader(HttpHeader::SET_COOKIE);
        self::assertCount(1, $set_cookies);
        self::assertStringStartsWith('forged_admin=deleted;', $set_cookies[0]);
    }
}
