<?php

namespace App\Services;

use Closure;
use DOMDocument;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * リンク先のOGP情報（タイトル・説明・画像・サイト名）を取得し、キャッシュする
 * ・YouTube は公式の oEmbed で取得（取れない場合も動画IDからサムネイルを表示）
 * ・取得結果は7日間キャッシュ（取れなかった場合は6時間後に再挑戦）
 * ・安全対策
 *   - http / https・標準ポート（80 / 443）のみ。ユーザー名付きURLは不可
 *   - サーバー内部・社内向けのアドレス（127.0.0.1、10.x、192.168.x、169.254.x など）には接続しない
 *   - 名前解決で確認したIPアドレスに固定して接続し、リダイレクト先も毎回同じ確認をする（最大3回）
 *   - 読み込むのは最大2MB（超えたら途中で打ち切り）、接続3秒・全体5秒まで
 */
class LinkPreview
{
    private const CACHE_PREFIX = 'link_preview:v1:';
    private const TTL_OK = 60 * 60 * 24 * 7;
    private const TTL_FAILED = 60 * 60 * 6;

    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;
    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 5;

    private const USER_AGENT = 'Mozilla/5.0 (compatible; DIYLAB-LinkPreview/1.0; +https://diy-lab.net)';

    /** ホスト名 → IPアドレス一覧（テストで差し替えられるようにしている） */
    private Closure $resolver;

    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? static fn (string $host): array => self::resolveHost($host);
    }

    /** キャッシュ済みの情報。まだ取得していなければ null */
    public function cached(string $url): ?array
    {
        $data = Cache::get($this->cacheKey($url));

        return is_array($data) ? $data : null;
    }

    /** キャッシュ済みならそれを、無ければ取得してキャッシュしたものを返す */
    public function get(string $url): array
    {
        if ($cached = $this->cached($url)) {
            return $cached;
        }

        $data = $this->fetch($url);
        Cache::put($this->cacheKey($url), $data, $data['ok'] ? self::TTL_OK : self::TTL_FAILED);

        return $data;
    }

    /** リンク先から取得する（失敗しても例外は投げず、ok=false を返す） */
    public function fetch(string $url): array
    {
        $failed = ['ok' => false, 'host' => self::hostOf($url)];

        try {
            $videoId = self::youtubeId($url);

            $data = $videoId !== null
                ? $this->fetchYoutube($videoId)
                : $this->fetchPage($url);

            return $data ?? $failed;
        } catch (Throwable $e) {
            return $failed;
        }
    }

    /** YouTube の動画ID（YouTubeのURLでなければ null） */
    public static function youtubeId(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $host = preg_replace('/^(www\.|m\.|music\.)/', '', strtolower($parts['host'] ?? ''));
        $path = $parts['path'] ?? '';
        $id = '';

        if ($host === 'youtu.be') {
            $id = explode('/', ltrim($path, '/'))[0];
        } elseif ($host === 'youtube.com' || $host === 'youtube-nocookie.com') {
            if ($path === '/watch') {
                parse_str($parts['query'] ?? '', $query);
                $id = is_string($query['v'] ?? null) ? $query['v'] : '';
            } elseif (preg_match('~^/(?:shorts|embed|live|v)/([^/?#]+)~', $path, $m)) {
                $id = $m[1];
            }
        }

        return preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }

    /* ================================================================
     * YouTube
     * ================================================================ */

    private function fetchYoutube(string $id): array
    {
        $watchUrl = 'https://www.youtube.com/watch?v=' . $id;
        $response = $this->request(
            'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($watchUrl),
            'application/json'
        );

        $json = $response !== null ? json_decode($response['body'], true) : null;
        $json = is_array($json) ? $json : [];

        $title = self::clean($json['title'] ?? '', 100);
        $image = is_string($json['thumbnail_url'] ?? null) && self::isHttpUrl($json['thumbnail_url'])
            ? $json['thumbnail_url']
            : "https://i.ytimg.com/vi/{$id}/hqdefault.jpg";

        return [
            'ok'          => true,
            'title'       => $title !== '' ? $title : 'YouTube動画',
            'description' => self::clean($json['author_name'] ?? '', 60),
            'image'       => $image,
            'site_name'   => 'YouTube',
            'host'        => 'youtube.com',
            'is_video'    => true,
        ];
    }

    /* ================================================================
     * 一般のページ（OGP）
     * ================================================================ */

    private function fetchPage(string $url): ?array
    {
        $response = $this->request($url, 'text/html,application/xhtml+xml');
        if ($response === null) {
            return null;
        }

        $type = strtolower($response['content_type']);
        if (! str_contains($type, 'text/html') && ! str_contains($type, 'application/xhtml+xml')) {
            return null;
        }

        $meta = self::parseMeta(self::toUtf8($response['body'], $type));
        $finalUrl = $response['url'];

        $title = self::clean($meta['og:title'] ?? $meta['twitter:title'] ?? $meta['title'] ?? '', 100);
        if ($title === '') {
            return null; // タイトルも取れないページは、簡易カード（URLのみ）にする
        }

        $image = '';
        foreach (['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src'] as $key) {
            if (! empty($meta[$key]) && ($image = self::absoluteUrl($meta[$key], $finalUrl)) !== '') {
                break;
            }
        }

        $siteName = self::clean($meta['og:site_name'] ?? '', 50);

        return [
            'ok'          => true,
            'title'       => $title,
            'description' => self::clean($meta['og:description'] ?? $meta['twitter:description'] ?? $meta['description'] ?? '', 140),
            'image'       => $image,
            'site_name'   => $siteName !== '' ? $siteName : self::hostOf($finalUrl),
            'host'        => self::hostOf($url),
            'is_video'    => false,
        ];
    }

    /** <head> 内の meta タグと title を読む */
    private static function parseMeta(string $html): array
    {
        $end = stripos($html, '</head>');
        if ($end !== false) {
            $html = substr($html, 0, $end + 7);
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $meta = [];
        foreach ($dom->getElementsByTagName('meta') as $tag) {
            $name = strtolower(trim($tag->getAttribute('property') ?: $tag->getAttribute('name')));
            $content = $tag->getAttribute('content');

            if ($name !== '' && trim($content) !== '' && ! isset($meta[$name])) {
                $meta[$name] = $content;
            }
        }

        $titles = $dom->getElementsByTagName('title');
        if ($titles->length > 0) {
            $meta['title'] = $titles->item(0)->textContent;
        }

        return $meta;
    }

    /** 文字コードを UTF-8 にそろえる（Shift_JIS・EUC-JP のサイト対策） */
    private static function toUtf8(string $html, string $contentType): string
    {
        $charset = null;
        if (preg_match('/charset=["\']?([\w\-]+)/i', $contentType, $m)) {
            $charset = $m[1];
        } elseif (preg_match('/<meta[^>]+charset=["\']?([\w\-]+)/i', substr($html, 0, 4096), $m)) {
            $charset = $m[1];
        }

        $aliases = [
            'SHIFT_JIS' => 'SJIS-win', 'SHIFT-JIS' => 'SJIS-win', 'SJIS' => 'SJIS-win', 'X-SJIS' => 'SJIS-win',
            'WINDOWS-31J' => 'SJIS-win', 'CP932' => 'SJIS-win', 'EUC-JP' => 'eucJP-win',
        ];

        $from = null;
        if ($charset !== null && ! in_array(strtoupper($charset), ['UTF-8', 'UTF8'], true)) {
            $from = $aliases[strtoupper($charset)] ?? $charset;
        } elseif (! mb_check_encoding($html, 'UTF-8')) {
            $from = mb_detect_encoding($html, ['SJIS-win', 'eucJP-win'], true) ?: null;
        }

        if ($from !== null) {
            try {
                $converted = mb_convert_encoding($html, 'UTF-8', $from);
                // 変換後は UTF-8 として読ませるため、元の文字コード指定を外す
                return (string) preg_replace('/<meta[^>]+charset=[^>]*>/i', '', $converted);
            } catch (Throwable $e) {
                // 知らない文字コード → そのまま読む
            }
        }

        return $html;
    }

    /* ================================================================
     * 安全に GET する
     * ================================================================ */

    /**
     * 接続先を確認しながら GET する
     * 成功時は ['body' => 本文（最大2MB）, 'content_type' => ..., 'url' => 最終URL]、失敗時は null
     */
    private function request(string $url, string $accept): ?array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->checkTarget($url);
            if ($target === null) {
                return null;
            }

            $response = Http::withHeaders([
                    'User-Agent'      => self::USER_AGENT,
                    'Accept'          => $accept,
                    'Accept-Language' => 'ja,en;q=0.8',
                ])
                ->withOptions([
                    'allow_redirects' => false,
                    'connect_timeout' => self::CONNECT_TIMEOUT,
                    'timeout'         => self::TIMEOUT,
                    'curl'            => [
                        // 確認したIPアドレスに固定して接続する（確認後に別のアドレスへ向けられるのを防ぐ）
                        CURLOPT_RESOLVE     => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
                        CURLOPT_MAXFILESIZE => self::MAX_BYTES,
                    ],
                    // 大きすぎるページは途中で打ち切る（古い curl でも止まるよう、受信量でも確認）
                    'progress'        => static function ($downloadTotal, $downloaded): void {
                        if ($downloaded > self::MAX_BYTES) {
                            throw new \RuntimeException('too large');
                        }
                    },
                ])
                ->get($url);

            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $url = self::absoluteUrl($response->header('Location'), $url);
                if ($url === '') {
                    return null;
                }
                continue;
            }

            if ($response->status() !== 200) {
                return null;
            }

            return [
                'body'         => substr($response->body(), 0, self::MAX_BYTES),
                'content_type' => $response->header('Content-Type'),
                'url'          => $url,
            ];
        }

        return null; // リダイレクトが多すぎる
    }

    /** 接続してよいURLか確認する。よければ ['host', 'port', 'ip'] を返す */
    private function checkTarget(string $url): ?array
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = $scheme === 'https' ? 443 : 80;
        if (isset($parts['port']) && (int) $parts['port'] !== $port) {
            return null;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolver)($host);
        if ($ips === []) {
            return null;
        }

        // 1つでも内部向けのアドレスが含まれていれば接続しない
        foreach ($ips as $ip) {
            if (! $this->isAllowedIp($ip)) {
                return null;
            }
        }

        $ip = $ips[0];

        return [
            'host' => $host,
            'port' => $port,
            'ip'   => str_contains($ip, ':') ? "[{$ip}]" : $ip,
        ];
    }

    /** 接続してよいIPアドレスか（インターネット上の公開アドレスのみ） */
    protected function isAllowedIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // 上の判定に含まれない内部向けの範囲
            foreach (['0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15'] as $cidr) {
                [$network, $bits] = explode('/', $cidr);
                $mask = -1 << (32 - (int) $bits);
                if ((ip2long($ip) & $mask) === (ip2long($network) & $mask)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function resolveHost(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];

        if ($ips === [] && function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return $ips;
    }

    /* ================================================================
     * 文字列・URLの整形
     * ================================================================ */

    private static function clean(mixed $text, int $limit): string
    {
        if (! is_string($text)) {
            return '';
        }

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return Str::limit($text, $limit);
    }

    /** 相対URLを絶対URLにする（http / https 以外は空文字） */
    private static function absoluteUrl(string $reference, string $base): string
    {
        $reference = trim($reference);
        if ($reference === '') {
            return '';
        }

        if (preg_match('~^https?://~i', $reference)) {
            return self::isHttpUrl($reference) ? $reference : '';
        }

        $baseParts = parse_url($base);
        if (! is_array($baseParts) || empty($baseParts['scheme']) || empty($baseParts['host'])) {
            return '';
        }

        if (str_starts_with($reference, '//')) {
            $absolute = $baseParts['scheme'] . ':' . $reference;

            return self::isHttpUrl($absolute) ? $absolute : '';
        }

        // data: や javascript: などは使わない
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $reference)) {
            return '';
        }

        $origin = $baseParts['scheme'] . '://' . $baseParts['host'] . (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');

        if (str_starts_with($reference, '/')) {
            $path = $reference;
        } elseif (str_starts_with($reference, '?') || str_starts_with($reference, '#')) {
            $path = ($baseParts['path'] ?? '/') . $reference;
        } else {
            $path = preg_replace('~/[^/]*$~', '/', $baseParts['path'] ?? '/') . $reference;
        }

        // ./ と ../ を解決（クエリ部分は対象外）
        [$pathOnly, $rest] = array_pad(preg_split('/(?=[?#])/', $path, 2), 2, '');
        $segments = [];
        foreach (explode('/', $pathOnly) as $segment) {
            if ($segment === '..') {
                if (count($segments) > 1) {
                    array_pop($segments);
                }
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $resolved = implode('/', $segments);
        if (! str_starts_with($resolved, '/')) {
            $resolved = '/' . $resolved;
        }

        $absolute = $origin . $resolved . $rest;

        return self::isHttpUrl($absolute) ? $absolute : '';
    }

    private static function isHttpUrl(string $url): bool
    {
        return preg_match('~^https?://[^\s/?#]+~i', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function hostOf(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return (string) preg_replace('/^www\./', '', $host);
    }

    private function cacheKey(string $url): string
    {
        return self::CACHE_PREFIX . sha1($url);
    }
}
