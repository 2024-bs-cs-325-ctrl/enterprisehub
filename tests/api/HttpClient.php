<?php
declare(strict_types=1);

/**
 * Minimal browser-like HTTP client for integration tests: keeps its own
 * cookie jar (= its own session) and CSRF token, like a separate browser.
 */
final class HttpClient
{
    private string $jar;
    public ?string $csrf = null;
    public array $lastHeaders = [];
    /** last response of a helper flow (e.g. a login) */
    public array $last = [];

    public function __construct(private readonly string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'ehjar');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{status:int, body:string, json:?array, headers:array} */
    public function request(string $method, string $path, ?array $data = null, bool $withCsrf = true, array $extraHeaders = []): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['Accept: application/json'];
        if ($withCsrf && $this->csrf) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        if ($data !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        }
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_HTTPHEADER     => array_merge($headers, $extraHeaders),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))][] = trim($v);
                }
                return strlen($line);
            },
        ]);
        $body = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->lastHeaders = $respHeaders;
        $json = json_decode($body, true);
        if (is_array($json) && isset($json['data']['csrf_token'])) {
            $this->csrf = $json['data']['csrf_token'];      // token rotates on login
        }
        return ['status' => $status, 'body' => $body, 'json' => is_array($json) ? $json : null, 'headers' => $respHeaders];
    }

    /** Load a page and pick up its CSRF token from <meta name="csrf-token">. */
    public function page(string $path): array
    {
        $r = $this->request('GET', $path, null, false, ['Accept: text/html']);
        if (preg_match('/<meta name="csrf-token" content="([a-f0-9]+)"/', $r['body'], $m)) {
            $this->csrf = $m[1];
        }
        return $r;
    }

    public function get(string $path): array               { return $this->request('GET', $path); }
    public function post(string $path, array $data = []): array { return $this->request('POST', $path, $data); }
    public function delete(string $path): array            { return $this->request('DELETE', $path, []); }

    public function sessionId(): ?string
    {
        $content = (string)@file_get_contents($this->jar);
        return preg_match('/EHSESSID\s+(\S+)/', $content, $m) ? $m[1] : null;
    }
}
