<?php

namespace App\Services;

use App\Support\ImageStore;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class BountySourcePreview
{
    public function __construct(private EhTagLookupService $eh) {}

    public function isReference(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $address = trim($host, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP)) {
            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        }

        return str_contains($host, '.') && ! str_ends_with($host, '.localhost') && ! str_ends_with($host, '.local');
    }

    /**
     * @return array{title: ?string, tags: list<string>, image: ?string, token: ?string}
     */
    public function lookup(string $source, string $url): array
    {
        $empty = ['title' => null, 'tags' => [], 'image' => null, 'token' => null];
        if (! $this->isReference($url)) {
            return $empty;
        }
        $key = hash('sha256', $source."\n".$url);
        $data = Cache::remember('bounty-preview:'.$key, 600, function () use ($source, $url, $empty): array {
            try {
                $metadata = $source === 'ehentai' ? $this->ehMetadata($url) : $this->webMetadata($url);

                return [
                    'title' => (string) Str::limit(trim((string) ($metadata['title'] ?? '')), 255, '') ?: null,
                    'tags' => $metadata['tags'] ?? [],
                    'image' => isset($metadata['image']) ? $this->image($metadata['image']) : null,
                    'token' => null,
                ];
            } catch (Throwable) {
                return $empty;
            }
        });
        if ($data['image']) {
            Cache::put('bounty-thumbnail:'.$key, ['url' => $url, 'data' => $data['image']], 1800);
            $data['token'] = $key;
        }

        return $data;
    }

    public function saveThumbnail(string $token, string $url): string
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $token), 422, 'Busque a prévia novamente.');
        $image = Cache::get('bounty-thumbnail:'.$token);
        abort_unless(is_array($image) && $image['url'] === $url, 422, 'Busque a prévia novamente.');
        $temporary = tempnam(sys_get_temp_dir(), 'bounty-thumbnail-');
        abort_unless($temporary !== false, 500);
        try {
            $bytes = base64_decode(explode(',', $image['data'], 2)[1], true);
            abort_unless($bytes && file_put_contents($temporary, $bytes) === strlen($bytes), 500);

            return 'storage/'.ImageStore::copyInStorage($temporary, 'bounty-thumbnails');
        } finally {
            unlink($temporary);
        }
    }

    private function ehMetadata(string $url): array
    {
        $gallery = $this->eh->parseGalleryUrl($url);
        if ($gallery === null && $page = $this->eh->parsePageUrl($url)) {
            $token = $this->eh->resolvePageToken($page['page_token'], $page['gid'], $page['page']);
            $gallery = $token ? ['gid' => $page['gid'], 'token' => $token] : null;
        }
        if ($gallery === null) {
            return [];
        }
        $row = $this->eh->fetchMetadata([$gallery])[0] ?? [];
        $tags = EhTagLookupService::normalizeTags(is_array($row['tags'] ?? null) ? $row['tags'] : []);

        return ['title' => $row['title'] ?? null, 'image' => $row['thumb'] ?? null,
            'tags' => array_values(array_unique(array_column($tags, 'name')))];
    }

    private function webMetadata(string $url): array
    {
        $result = $this->download($url, 400_000);
        if ($result === null || ! in_array($result['type'], ['text/html', 'application/xhtml+xml'], true)) {
            return [];
        }
        $document = new DOMDocument;
        if (! @$document->loadHTML('<?xml encoding="UTF-8">'.$result['body'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }
        $xpath = new DOMXPath($document);
        $title = $xpath->evaluate('string((//meta[@property="og:title"]/@content)[1])')
            ?: $xpath->evaluate('string((//title)[1])');
        $image = trim($xpath->evaluate('string((//meta[@property="og:image"]/@content)[1])'));

        return ['title' => $title, 'image' => $image !== '' ? (string) UriResolver::resolve(new Uri($result['url']), new Uri($image)) : null];
    }

    private function image(string $url): ?string
    {
        $download = $this->download($url, 700_000);
        $bytes = $download['body'] ?? '';
        $image = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if (! $image || $image[0] > 4000 || $image[1] > 4000
            || ! in_array($image['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        return 'data:'.$image['mime'].';base64,'.base64_encode($bytes);
    }

    /** @return array{type: string, body: string, url: string}|null */
    protected function download(string $url, int $limit, int $redirects = 0): ?array
    {
        if ($redirects > 2 || ! $this->isReference($url)) {
            return null;
        }
        $uri = new Uri($url);
        $host = $uri->getHost();
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
        if (! in_array($port, [80, 443], true) || ! preg_match('/\A[a-z0-9.-]+\z/i', $host)
            || ! str_contains($host, '.')) {
            return null;
        }
        $addresses = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
        }
        if (! $addresses) {
            return null;
        }
        $curl = curl_init((string) $uri->withFragment(''));
        $body = '';
        $location = null;
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4,
            CURLOPT_RESOLVE => [$host.':'.$port.':'.$addresses[0]], CURLOPT_USERAGENT => 'Comic Bounty Preview',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$location): int {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                }

                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $type = strtolower(trim(explode(';', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE))[0]));
        if ($ok !== false && $status >= 300 && $status < 400 && $location) {
            return $this->download((string) UriResolver::resolve($uri, new Uri($location)), $limit, $redirects + 1);
        }

        return $ok !== false && $status === 200 ? ['type' => $type, 'body' => $body, 'url' => $url] : null;
    }
}
