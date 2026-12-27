<?php
declare(strict_types=1);
/**
 * Logo für die Schnittstelle laden: aus einer https-Adresse oder als Base64.
 * Adressen kommen von außen, darum: nur https, nur öffentliche IP-Adressen (auch nach Weiterleitungen), Größenlimit.
 */
class LogoLoader
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_PIXELS = 20_000_000;

    /** @param array{url?:mixed,base64?:mixed} $logo */
    public static function load(array $logo): GdImage
    {
        $url = trim((string)($logo['url'] ?? ''));
        $b64 = trim((string)($logo['base64'] ?? ''));
        if (($url === '') === ($b64 === '')) {
            throw new HttpError(422, 'Jedes Logo braucht entweder "url" oder "base64"', 'logo_ungueltig');
        }
        if ($url !== '') return self::decode(self::fetch($url));
        $b64 = preg_replace('#^data:[^,]*;base64,#', '', $b64);
        if (strlen($b64) > self::MAX_BYTES * 4 / 3 + 4) throw new HttpError(422, 'Logo ist größer als 10 MB', 'logo_ungueltig');
        $data = base64_decode($b64, true);
        if (!$data) throw new HttpError(422, 'Logo: "base64" ist ungültig', 'logo_ungueltig');
        return self::decode($data);
    }

    public static function decode(string $data): GdImage
    {
        if (preg_match('/^\s*(<\?xml|<!--|<!DOCTYPE svg|<svg)/i', substr($data, 0, 500))) {
            throw new HttpError(422, 'SVG wird über die Schnittstelle nicht unterstützt. Bitte das Logo als PNG mit transparentem Hintergrund schicken.', 'logo_svg');
        }
        $info = @getimagesizefromstring($data);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new HttpError(422, 'Logo muss ein PNG, JPG oder WebP sein', 'logo_ungueltig');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new HttpError(422, 'Logo hat zu viele Pixel (höchstens 20 Megapixel)', 'logo_ungueltig');
        }
        $im = @imagecreatefromstring($data);
        if (!$im) throw new HttpError(422, 'Logo konnte nicht gelesen werden', 'logo_ungueltig');
        imagepalettetotruecolor($im);
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            // Handyfotos: Drehung aus den Bilddaten übernehmen, wie es der Browser in der App macht
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($data));
            $deg = [3 => 180, 6 => 270, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
            if ($deg) $im = imagerotate($im, $deg, 0);
        }
        return $im;
    }

    private static function fetch(string $url): string
    {
        for ($hop = 0; $hop < 4; $hop++) {
            [$host, $ip] = self::checkUrl($url);
            $body = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => ["$host:443:$ip"], // genau die geprüfte Adresse verwenden
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_USERAGENT => 'Mockup-Generator',
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0; // bricht den Download ab
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $errno = curl_errno($ch);
            curl_close($ch);
            if ($errno === CURLE_WRITE_ERROR) throw new HttpError(422, 'Logo ist größer als 10 MB', 'logo_ungueltig');
            if (!$ok) throw new HttpError(422, 'Logo-Adresse ist nicht erreichbar', 'logo_nicht_erreichbar');
            if ($status >= 300 && $status < 400 && $next !== '') { $url = $next; continue; }
            if ($status !== 200) throw new HttpError(422, "Logo-Adresse antwortet mit Status $status", 'logo_nicht_erreichbar');
            return $body;
        }
        throw new HttpError(422, 'Logo-Adresse leitet zu oft weiter', 'logo_nicht_erreichbar');
    }

    /** @return array{string,string} Host und geprüfte öffentliche IP */
    public static function checkUrl(string $url): array
    {
        $p = parse_url($url) ?: [];
        $host = $p['host'] ?? '';
        if (strtolower($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || ($p['port'] ?? 443) !== 443) {
            throw new HttpError(422, 'Logo-Adresse muss mit https:// beginnen', 'logo_ungueltig');
        }
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) throw new HttpError(422, 'Logo-Adresse ist nicht erreichbar', 'logo_nicht_erreichbar');
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) throw new HttpError(422, 'Logo-Adresse ist nicht erlaubt', 'logo_ungueltig');
        }
        return [$host, $ips[0]];
    }

    public static function isPublicIp(string $ip): bool
    {
        $n = ip2long($ip);
        return $n !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ($n & 0xFFC00000) !== ip2long('100.64.0.0')   // Netze der Provider
            && ($n >> 28) !== 0xE;                            // Multicast
    }
}
