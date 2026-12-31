<?php

namespace Webimpian\LogCentral\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The visitor's address for the records, also when the app only sees Cloudflare's.
 * Never use it for access checks: it relies on a header.
 */
class VisitorIp
{
    // https://www.cloudflare.com/ips
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function of(?Request $request): string
    {
        $ip = $request === null ? '' : (string) $request->ip();

        // Anyone can call from Cloudflare with a Worker and name another visitor, so those keep Cloudflare's address.
        if ($ip === '' || $request->headers->has('CF-Worker') || ! IpUtils::checkIp($ip, self::CLOUDFLARE)) {
            return $ip;
        }

        $visitor = (string) $request->headers->get('CF-Connecting-IP', '');

        return filter_var($visitor, FILTER_VALIDATE_IP) !== false ? $visitor : $ip;
    }
}
