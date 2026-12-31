<?php

declare(strict_types=1);

namespace PhoneBurner\Pinch\Component\IpAddress;

use PhoneBurner\Pinch\Attribute\Usage\Contract;
use PhoneBurner\Pinch\Component\IpAddress\Exception\InvalidIpAddress;

#[Contract]
final class IpAddress implements \Stringable
{
    /**
     * True for addresses in a private range, i.e.,
     * IPv4: 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16
     * IPv6: addresses starting with "FD" or "FC"
     */
    // phpcs:disable
    public bool $is_private {
        get => \filter_var($this->value, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_PRIV_RANGE) === false;
    }
    // phpcs:enable

    /**
     * True for addresses in ranges that are "reserved by protocol", i.e.,
     * IPv4: 0.0.0.0/8, 169.254.0.0/16, 127.0.0.0/8, 240.0.0.0/4
     * IPv6: ::1/128, ::/128, ::FFFF:0:0/96, FE80::/10
     */
    // phpcs:disable
    public bool $is_reserved {
        get => \filter_var($this->value, \FILTER_VALIDATE_IP, \FILTER_FLAG_NO_RES_RANGE) === false;
    }
    // phpcs:enable

    public IpAddressType $type;

    public function __construct(public string $value)
    {
        \filter_var($value, \FILTER_VALIDATE_IP) ?: throw new InvalidIpAddress('invalid ip address: ' . $value);
        $this->type = \str_contains($this->value, ':') ? IpAddressType::IPv6 : IpAddressType::IPv4;
    }

    public static function make(string $address): self
    {
        return new self($address);
    }

    public static function tryFrom(mixed $address): self|null
    {
        try {
            return match (true) {
                $address instanceof self => $address,
                \is_string($address) => $address !== '' ? new self($address) : null,
                $address instanceof \Stringable => self::tryFrom((string)$address),
                default => null,
            };
        } catch (InvalidIpAddress) {
            return null;
        }
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }

    public function __serialize(): array
    {
        return ['value' => $this->value];
    }

    /**
     * @param array{value: string} $data
     */
    public function __unserialize(array $data): void
    {
        $this->__construct($data['value']);
    }

    /**
     * @param array<string, mixed> $data Often $_SERVER, but could be any array with IP address headers
     * @param list<self|string> $trusted_proxies Trusted proxy IPs or CIDR ranges allowed to supply forwarded headers
     */
    public static function marshall(array $data, array $trusted_proxies = []): self|null
    {
        $remote_addr = self::tryFrom($data['REMOTE_ADDR'] ?? null);
        if ($remote_addr === null) {
            return null;
        }

        if ($trusted_proxies === [] || ! self::isTrustedProxy($remote_addr, $trusted_proxies)) {
            return $remote_addr;
        }

        return self::resolveForwardedHeader($data['HTTP_TRUE_CLIENT_IP'] ?? null, $trusted_proxies)
            ?? self::resolveForwardedHeader($data['HTTP_X_FORWARDED_FOR'] ?? null, $trusted_proxies)
            ?? $remote_addr;
    }

    /**
     * @param list<self|string> $trusted_proxies
     */
    private static function resolveForwardedHeader(mixed $header, array $trusted_proxies): self|null
    {
        if (! \is_scalar($header)) {
            return null;
        }

        $candidates = \explode(',', (string)$header);
        $leftmost_valid = null;

        // Walk right-to-left (closest proxy hop to client) and return the
        // right-most untrusted IP so client-injected left-most entries cannot spoof it.
        foreach (\array_reverse($candidates) as $candidate) {
            $ip = self::tryFrom(\trim($candidate));
            if ($ip === null) {
                continue;
            }

            $leftmost_valid = $ip;
            if (! self::isTrustedProxy($ip, $trusted_proxies)) {
                return $ip;
            }
        }

        return $leftmost_valid;
    }

    /**
     * @param list<self|string> $trusted_proxies
     */
    private static function isTrustedProxy(self $ip, array $trusted_proxies): bool
    {
        foreach ($trusted_proxies as $proxy) {
            if (self::matchesTrustedProxy($ip, (string)$proxy)) {
                return true;
            }
        }

        return false;
    }

    private static function matchesTrustedProxy(self $ip, string $trusted_proxy): bool
    {
        $trusted_proxy = \trim($trusted_proxy);
        if ($trusted_proxy === '') {
            return false;
        }

        $ip_bin = \inet_pton($ip->value);
        if ($ip_bin === false) {
            return false;
        }

        if (! \str_contains($trusted_proxy, '/')) {
            $proxy_bin = \inet_pton($trusted_proxy);
            return $proxy_bin !== false && $ip_bin === $proxy_bin;
        }

        [$subnet, $prefix_length_string] = \explode('/', $trusted_proxy, 2);
        if (! \ctype_digit($prefix_length_string)) {
            return false;
        }

        $subnet_bin = \inet_pton($subnet);
        if ($subnet_bin === false || \strlen($ip_bin) !== \strlen($subnet_bin)) {
            return false;
        }

        $prefix_length = (int)$prefix_length_string;
        $max_bits = \strlen($ip_bin) * 8;
        if ($prefix_length < 0 || $prefix_length > $max_bits) {
            return false;
        }

        $full_bytes = \intdiv($prefix_length, 8);
        if ($full_bytes > 0 && \substr($ip_bin, 0, $full_bytes) !== \substr($subnet_bin, 0, $full_bytes)) {
            return false;
        }

        $remaining_bits = $prefix_length % 8;
        if ($remaining_bits > 0) {
            $shift = 8 - $remaining_bits;
            $mask = 0xFF << $shift & 0xFF;
            if ((\ord($ip_bin[$full_bytes]) & $mask) !== (\ord($subnet_bin[$full_bytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    public static function local(): self
    {
        return new self(\gethostbyname(\gethostname() ?: 'localhost'));
    }
}
