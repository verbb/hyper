<?php
namespace verbb\hyper\http;

use Throwable;

use Embed\Http\NetworkException;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The transport for embed/embed v4, used for the first page, every redirect and the
 * oEmbed/detector requests the library makes from it. Each request must be http(s) and
 * resolve only to public addresses, and curl connects to the exact address that was
 * checked, so a second DNS answer can't point it somewhere else.
 *
 * Otherwise it behaves like embed/embed's own `CurlClient`, and honours the same
 * `embedClientSettings` (timeouts, redirects, TLS checks, user agent, cookies, ignored errors).
 */
class EmbedClient implements ClientInterface
{
    // Static Methods
    // =========================================================================

    /**
     * Whether a URL is safe to fetch: http(s), no credentials, and a host that resolves
     * only to public addresses. Used before any fetch, including the Embed v3 path.
     */
    public static function isFetchableUrl(string $url): bool
    {
        try {
            $uri = new Uri(trim($url));
        } catch (Throwable $e) {
            return false;
        }

        return self::_resolvePublicIps($uri) !== [];
    }

    public static function isPublicIp(string $ip): bool
    {
        $packed = @inet_pton(trim($ip, '[]'));

        if ($packed === false) {
            return false;
        }

        $blocked = strlen($packed) === 4
            ? ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
            : ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

        // Only global unicast IPv6, which also excludes IPv4-mapped and other translated forms.
        if (strlen($packed) === 16 && (ord($packed[0]) & 0xe0) !== 0x20) {
            return false;
        }

        foreach ($blocked as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $network = inet_pton($network);
            $bytes = intdiv((int)$bits, 8);
            $remaining = (int)$bits % 8;

            if (substr($packed, 0, $bytes) === substr($network, 0, $bytes)
                && (!$remaining || (ord($packed[$bytes]) & (0xff << (8 - $remaining))) === (ord($network[$bytes]) & (0xff << (8 - $remaining))))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve a URI's host to its addresses, or an empty array when the URI isn't
     * http(s), carries credentials, or any address it resolves to isn't public.
     */
    private static function _resolvePublicIps(Uri $uri): array
    {
        $scheme = strtolower($uri->getScheme());
        $host = strtolower(trim($uri->getHost(), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $uri->getUserInfo() !== '' || $host === '') {
            return [];
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $host)) {
                $host = (string)idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            }

            // Plain DNS names only. Anything else could be read differently by curl.
            if (!preg_match('/^[a-z0-9.-]+$/i', $host) || !preg_match('/[a-z]/i', $host)) {
                return [];
            }

            // embed/embed's own client only connects over IPv4, so only IPv4 is resolved here.
            $ips = @gethostbynamel(rtrim($host, '.')) ?: [];
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return [];
            }
        }

        return array_values(array_unique($ips));
    }


    // Properties
    // =========================================================================

    private array $_settings;


    // Public Methods
    // =========================================================================

    public function __construct(array $settings = [])
    {
        $this->_settings = $settings;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $maxRedirects = (int)($this->_settings['max_redirs'] ?? 10);
        $followLocation = (bool)($this->_settings['follow_location'] ?? true);

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $uri = $request->getUri();
            $ips = self::_resolvePublicIps(new Uri((string)$uri));

            if ($ips === []) {
                throw new NetworkException('Embed URLs must use http or https and point to a public address.', 0, $request);
            }

            $response = $this->_requestPinned($request, $ips[0]);
            $status = $response->getStatusCode();
            $location = $response->getHeaderLine('location');

            if (!$followLocation || $location === '' || !in_array($status, [301, 302, 303, 307, 308], true)) {
                return $response;
            }

            // Follow redirects here rather than in curl, so every hop gets the same checks.
            $next = UriResolver::resolve($uri, new Uri($location));

            if ($next->getHost() !== $uri->getHost() || $next->getScheme() !== $uri->getScheme() || $next->getPort() !== $uri->getPort()) {
                $request = $request->withoutHeader('Authorization')->withoutHeader('Cookie');
            }

            $request = $request->withUri($next)->withHeader('Referer', (string)$uri);
        }

        throw new NetworkException('Embed URL exceeded the redirect limit.', CURLE_TOO_MANY_REDIRECTS, $request);
    }


    // Private Methods
    // =========================================================================

    private function _requestPinned(RequestInterface $request, string $ip): ResponseInterface
    {
        $uri = $request->getUri();
        $host = $uri->getHost();
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
        $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $cookies = $this->_settings['cookies_path'] ?? str_replace('//', '/', sys_get_temp_dir() . '/embed-cookies.txt');

        $headers = [];
        $isBinary = false;
        $body = Utils::streamFor(fopen('php://temp', 'w+'));
        $requestHeaders = [];

        foreach ($request->getHeaders() as $name => $values) {
            if (strtolower($name) !== 'user-agent') {
                $requestHeaders[] = $name . ': ' . implode(', ', $values);
            }
        }

        // Pin both forms older and newer curl versions may use for an absolute DNS name.
        $resolve = [$host . ':' . $port . ':' . $address];

        if (str_ends_with($host, '.')) {
            $resolve[] = rtrim($host, '.') . ':' . $port . ':' . $address;
        }

        $curl = curl_init((string)$uri);

        // Mirror embed/embed's `CurlDispatcher`, except that curl never follows a redirect or
        // makes its own DNS decision, and only speaks http(s).
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => $this->_settings['connect_timeout'] ?? 10,
            CURLOPT_TIMEOUT => $this->_settings['timeout'] ?? 10,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYHOST => $this->_settings['ssl_verify_host'] ?? 0,
            CURLOPT_SSL_VERIFYPEER => $this->_settings['ssl_verify_peer'] ?? false,
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => $resolve,
            CURLOPT_NOBODY => strtoupper($request->getMethod()) === 'HEAD',
            CURLOPT_USERAGENT => $this->_settings['user_agent'] ?? $request->getHeaderLine('User-Agent'),
            CURLOPT_COOKIEJAR => $cookies,
            CURLOPT_COOKIEFILE => $cookies,
            CURLOPT_HEADERFUNCTION => function($curl, string $line) use (&$headers, &$isBinary): int {
                if (preg_match('/^([\w-]+):(.*)$/', $line, $matches) === 1) {
                    $name = strtolower($matches[1]);
                    $value = trim($matches[2]);
                    $headers[] = [$name, $value];

                    if ($name === 'content-type') {
                        $isBinary = preg_match('/(text|html|json)/', strtolower($value)) === 0;
                    }
                } elseif (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif ($headers !== [] && trim($line) !== '') {
                    $headers[array_key_last($headers)][1] .= ' ' . trim($line);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function($curl, string $chunk) use ($body, &$isBinary): int {
                // Stop binary downloads, and keep at most 5MB of a page, as embed/embed does.
                if ($isBinary) {
                    return -1;
                }

                if ($body->getSize() > 5000000) {
                    return strlen($chunk);
                }

                return $body->write($chunk);
            },
        ]);

        curl_exec($curl);

        $errno = curl_errno($curl);
        $info = curl_getinfo($curl);

        if ($errno !== 0 && !($isBinary && $errno === CURLE_WRITE_ERROR) && !$this->_isIgnoredError($errno)) {
            throw new NetworkException(curl_error($curl), $errno, $request);
        }

        $response = new Response((int)$info['http_code']);

        foreach ($headers as [$name, $value]) {
            $response = $response->withAddedHeader($name, $value);
        }

        $body->rewind();

        return $response
            ->withAddedHeader('Content-Location', (string)$uri)
            ->withAddedHeader('X-Request-Time', sprintf('%.3f ms', $info['total_time']))
            ->withBody($body);
    }

    private function _isIgnoredError(int $code): bool
    {
        $ignored = $this->_settings['ignored_errors'] ?? null;

        return $ignored === true || (is_array($ignored) && in_array($code, $ignored, true));
    }
}
