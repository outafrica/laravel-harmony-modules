<?php

namespace Nwidart\Modules\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Support\SharedLogin;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sends a request to the companion that runs a module in another language, and its answer back.
 *
 * Its routes stay outside the "web" group: the module has its own session, and reads the cookies itself.
 */
class ForwardToCompanion
{
    /**
     * Headers that belong to one connection, or that only this app may set.
     */
    private const DROP = [
        'connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'te', 'trailer',
        'transfer-encoding', 'upgrade', 'host', 'content-length', 'forwarded', 'expect',
    ];

    /**
     * What a companion answers to a request without its secret.
     */
    private const REFUSED = Response::HTTP_MISDIRECTED_REQUEST;

    public function __construct(private Client $client, private RepositoryInterface $modules) {}

    public function __invoke(Request $request): Response
    {
        $name = (string) $request->route()?->defaults['module'];
        $module = $this->modules->find($name);

        // The routes may be cached, and the module disabled or changed since. Some servers resolve
        // "..", so such an address could reach another module than the one this route is for.
        if ($module === null || $module->isDisabled() || $module->isPhp()
            || preg_match('~(^|[/\\\\])\.\.?([/\\\\]|$)~', rawurldecode($request->getPathInfo()))) {
            abort(404);
        }

        $language = $module->getLanguage();
        $port = Companion::port($language);

        try {
            $response = $this->client->request($request->getRealMethod(), "http://127.0.0.1:{$port}".$this->address($request), [
                ...$this->body($request),
                'stream' => true,
                'http_errors' => false,
                'allow_redirects' => false,
                'decode_content' => false,
                'proxy' => '', // The secret must not leave this machine.
                'timeout' => config("modules.companions.{$language}.timeout", 60),
            ]);
        } catch (GuzzleException $exception) {
            return $this->unavailable("The {$language} companion does not answer on port {$port}. Is [php artisan module:serve] running? {$exception->getMessage()}");
        }

        if ($response->getStatusCode() === self::REFUSED) {
            return $this->unavailable("Port {$port} belongs to another app, or to a companion that started with another APP_KEY. Start [php artisan module:serve] again, or set another port in [modules.companions.{$language}.port].");
        }

        return $this->answer($response, '/'.$module->get('routes')['prefix']);
    }

    /**
     * The address as the visitor sent it. Without a slash first, it could name another host.
     */
    private function address(Request $request): string
    {
        $address = $request->getRequestUri();

        return str_starts_with($address, '/') ? $address : "/{$address}";
    }

    /**
     * The headers and the body.
     *
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            if (! in_array($name, self::DROP, true) && ! str_starts_with($name, 'x-forwarded-') && ! str_starts_with($name, 'x-module-')) {
                $headers[$name] = $values;
            }
        }

        $headers = [
            ...$headers,
            'host' => $request->getHttpHost(),
            'x-forwarded-for' => $request->ip(),
            'x-forwarded-host' => $request->getHttpHost(),
            'x-forwarded-proto' => $request->getScheme(),
            'x-forwarded-port' => (string) $request->getPort(),
            'x-module-secret' => Companion::secret(),
        ];

        if (! str_starts_with(strtolower((string) $request->headers->get('content-type')), 'multipart/form-data')) {
            return ['headers' => $headers, 'body' => $request->getContent(true)];
        }

        unset($headers['content-type']); // It names the old boundary.

        return ['headers' => $headers, 'multipart' => [...$this->parts($request->request->all()), ...$this->parts($request->files->all())]];
    }

    /**
     * The fields and files of an upload. PHP reads it before any code runs and keeps no copy of the
     * original, so it has to be put together again.
     *
     * @param  array<array-key, mixed>  $fields
     * @return list<array<string, mixed>>
     */
    private function parts(array $fields, string $prefix = ''): array
    {
        $parts = [];

        foreach ($fields as $key => $value) {
            $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";

            if (is_array($value)) {
                array_push($parts, ...$this->parts($value, $name));
            } elseif ($value instanceof UploadedFile) {
                if (! $value->isValid()) {
                    // Without this, the module would not know that there was a file.
                    abort(in_array($value->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 413 : 400, $value->getErrorMessage());
                }

                $parts[] = [
                    'name' => $name,
                    'contents' => fopen($value->getPathname(), 'r'),
                    'headers' => [
                        'Content-Disposition' => 'form-data; name="'.$this->quoted($name).'"; filename="'.$this->quoted($value->getClientOriginalName()).'"',
                        'Content-Type' => $value->getClientMimeType(),
                    ],
                ];
            } elseif (is_scalar($value) || $value === null) {
                $parts[] = [
                    'name' => $name,
                    'contents' => (string) $value,
                    'headers' => ['Content-Disposition' => 'form-data; name="'.$this->quoted($name).'"'],
                ];
            }
        }

        return $parts;
    }

    /**
     * Escape a name as browsers do.
     */
    private function quoted(string $name): string
    {
        return strtr($name, ['"' => '%22', "\r" => '%0D', "\n" => '%0A']);
    }

    /**
     * Pass the answer on, each part as it arrives.
     */
    private function answer(ResponseInterface $response, string $prefix): StreamedResponse
    {
        $answer = new StreamedResponse(function () use ($response) {
            $body = $response->getBody();

            while (! $body->eof()) {
                $part = $body->read(8192);

                if ($part === '' && $body->getMetadata('timed_out')) {
                    break;
                }

                echo $part;

                if (! app()->runningUnitTests()) {
                    while (ob_get_level() > 0) {
                        ob_end_flush();
                    }
                }

                flush();
            }
        }, $response->getStatusCode());

        $answer->headers->remove('cache-control');

        foreach ($response->getHeaders() as $name => $values) {
            if (! in_array(strtolower($name), self::DROP, true)) {
                $answer->headers->set($name, $values);
            }
        }

        // PHP, Rust and Go all call this cookie the same, and JavaScript sends it back with forms. Below
        // the module's own address, the browser prefers this one. Anywhere else, the app's own counts.
        // With the shared login there is only one token.
        foreach (SharedLogin::isUsed() ? [] : $answer->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN' && $cookie->getPath() === '/') {
                $answer->headers->removeCookie('XSRF-TOKEN', '/', $cookie->getDomain());
                $answer->headers->setCookie($cookie->withPath($prefix));
            }
        }

        return $answer;
    }

    /**
     * Answer that the module is down. Only a developer gets to see why; the log always has it.
     */
    private function unavailable(string $reason): Response
    {
        report(new \RuntimeException($reason));

        if (config('app.debug')) {
            return response($reason, 503, ['Content-Type' => 'text/plain']);
        }

        abort(503);
    }
}
