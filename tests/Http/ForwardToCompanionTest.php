<?php

namespace Nwidart\Modules\Tests\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\RouteCollection;
use Nwidart\Modules\Companion;
use Nwidart\Modules\Exceptions\CompanionNotConfigured;
use Nwidart\Modules\Support\CompanionRoutes;
use Nwidart\Modules\Tests\BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ForwardToCompanionTest extends BaseTestCase
{
    /** What the companion below was sent. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        foreach (['rust', 'go'] as $language) {
            config(["modules.companions.{$language}.path" => base_path("modules/.runtime/{$language}")]);
            // module:disable and module:enable pause and continue the module's queue in its companion.
            config(["modules.companions.{$language}.command" => [PHP_BINARY, '-r', 'exit(0);', '--'], "modules.companions.{$language}.build" => null]);
        }
        $this->make('Payments', 'rust');
        $this->make('Blog', 'go');
        CompanionRoutes::register($this->app);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory(base_path('modules/.runtime'));
        $this->artisan('module:delete', ['--all' => true, '--force' => true]);
        parent::tearDown();
    }

    private function make(string $name, string $language): void
    {
        $this->artisan('module:make', ['name' => [$name], '--lang' => $language, '--no-interaction' => true]);
    }

    private function answer(Response|\Throwable ...$answers): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($answers ?: [new Response(200, ['Content-Type' => 'text/plain'], 'from the module')]));
        $stack->push(Middleware::history($this->sent));
        $this->app->instance(Client::class, new Client(['handler' => $stack]));
    }

    private function request(): Request
    {
        $this->assertCount(1, $this->sent);

        return $this->sent[0]['request'];
    }

    private function setting(string $module, array $settings): void
    {
        $file = base_path("modules/{$module}/module.json");
        file_put_contents($file, json_encode($settings + json_decode(file_get_contents($file), true)));
        $this->app['modules']->resetModules();
    }

    public static function addresses(): array
    {
        return [
            'the module' => ['/payments', 8701],
            'a page below it' => ['/payments/a%2Fb%20c?x=1&y', 8701],
            'its API' => ['/api/payments/1', 8701],
            'the other language' => ['/blog', 8702],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_modules_addresses_go_to_its_companion(string $address, int $port)
    {
        $this->answer();
        $response = $this->get($address);

        $this->assertSame('from the module', $response->streamedContent());
        $this->assertSame("http://127.0.0.1:{$port}{$address}", (string) $this->request()->getUri());
        $this->assertSame(Companion::secret(), $this->request()->getHeaderLine('X-Module-Secret'));
    }

    public function test_the_port_comes_from_the_config()
    {
        config(['modules.companions.rust.port' => 9000]);
        $this->answer();
        $this->get('/payments');

        $this->assertSame(9000, $this->request()->getUri()->getPort());
    }

    public static function otherAddresses(): array
    {
        return [['/'], ['/paymentsx'], ['/x/payments'], ['/payments/../blog'], ['/payments/%2e%2e/blog'], ['/payments/..%2fblog'], ['/payments/./x']];
    }

    #[DataProvider('otherAddresses')]
    public function test_other_addresses_stay_in_the_app(string $address)
    {
        $this->answer();
        $this->get($address)->assertNotFound();
        $this->assertSame([], $this->sent);
    }

    public function test_a_disabled_module_is_not_reachable_even_with_cached_routes()
    {
        $this->artisan('module:disable', ['module' => ['Payments']]);
        $this->answer();

        $this->get('/payments')->assertNotFound();
        $this->assertSame([], $this->sent);
    }

    public function test_a_module_disabled_when_the_routes_were_made_is_reachable_once_enabled()
    {
        $this->artisan('module:disable', ['module' => ['Payments']]);
        $this->app['router']->setRoutes(new RouteCollection);
        CompanionRoutes::register($this->app);

        $this->artisan('module:enable', ['module' => ['Payments']]);
        $this->answer();
        $this->get('/payments')->assertOk();
        $this->assertSame('/payments', $this->request()->getUri()->getPath());
    }

    public function test_a_disabled_module_with_a_wrong_prefix_does_not_stop_the_app()
    {
        $this->artisan('module:disable', ['module' => ['Blog']]);
        $this->setting('Blog', ['routes' => ['prefix' => 'payments']]);
        $this->app['router']->setRoutes(new RouteCollection);
        CompanionRoutes::register($this->app);

        $this->answer();
        $this->get('/payments')->assertOk();
        $this->assertSame(8701, $this->request()->getUri()->getPort());
    }

    public function test_the_visitor_cannot_set_what_the_app_says_about_them()
    {
        $this->answer();
        $this->get('/payments', [
            'X-Forwarded-For' => '6.6.6.6', 'X-Forwarded-Host' => 'evil.test', 'X-Forwarded-Prefix' => '/evil', 'Forwarded' => 'for=6.6.6.6',
            'X-Module-Secret' => 'guess', 'Proxy-Authorization' => 'x', 'X-Own' => 'kept',
        ]);

        $headers = $this->request()->getHeaders();
        $this->assertSame(['127.0.0.1'], $headers['x-forwarded-for']);
        $this->assertSame(['localhost'], $headers['x-forwarded-host']);
        $this->assertSame([Companion::secret()], $headers['x-module-secret']);
        $this->assertSame(['kept'], $headers['x-own']);
        $this->assertArrayNotHasKey('x-forwarded-prefix', $headers);
        $this->assertArrayNotHasKey('forwarded', $headers);
        $this->assertArrayNotHasKey('proxy-authorization', $headers);
    }

    public function test_the_secret_does_not_give_the_key_away_and_changes_with_it()
    {
        $secret = Companion::secret();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);

        config(['app.key' => 'base64:'.base64_encode(str_repeat('x', 32))]);
        $this->assertNotSame($secret, Companion::secret());
    }

    /** The module's own framework reads _method and trims, as it would without PHP in front. */
    public function test_a_form_arrives_as_it_was_sent()
    {
        $this->answer();
        $this->call('POST', '/payments', ['_method' => 'DELETE', 'name' => ' spaces '], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], '_method=DELETE&name=+spaces+');

        $this->assertSame('POST', $this->request()->getMethod());
        $this->assertSame('_method=DELETE&name=+spaces+', (string) $this->request()->getBody());
    }

    public function test_an_upload_is_put_together_again()
    {
        $this->answer();
        $file = UploadedFile::fake()->createWithContent('a"b.txt', "line\n");
        $this->call('POST', '/payments', ['name' => ' spaces ', 'empty' => '', 'tags' => ['x', 'y']], [], ['docs' => ['one' => $file]], ['CONTENT_TYPE' => 'multipart/form-data; boundary=old']);

        $type = $this->request()->getHeaderLine('Content-Type');
        $body = (string) $this->request()->getBody();
        $this->assertStringStartsWith('multipart/form-data; boundary=', $type);
        $this->assertStringNotContainsString('old', $type);
        foreach (["name=\"name\"\r\n", "\r\n\r\n spaces \r\n", "name=\"empty\"\r\n", "name=\"tags[1]\"\r\n", "name=\"docs[one]\"; filename=\"a%22b.txt\"\r\n", "line\n"] as $part) {
            $this->assertStringContainsString($part, $body);
        }
    }

    public function test_an_upload_that_php_refused_is_an_error()
    {
        $this->answer();
        $file = new UploadedFile(__FILE__, 'big.zip', null, UPLOAD_ERR_INI_SIZE, true);

        $this->call('POST', '/payments', [], [], ['file' => $file], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'])->assertStatus(413);
        $this->assertSame([], $this->sent);
    }

    public function test_the_answer_comes_back_as_it_is()
    {
        $this->answer(new Response(302, ['Location' => 'http://elsewhere.test/', 'Set-Cookie' => ['a=1; path=/', 'b=2%20; path=/; httponly'], 'X-Own' => 'kept', 'Transfer-Encoding' => 'chunked']));
        $response = $this->get('/payments');

        $response->assertStatus(302)->assertHeader('Location', 'http://elsewhere.test/')->assertHeader('X-Own', 'kept')->assertHeaderMissing('Transfer-Encoding');
        $this->assertSame(['a=1; path=/', 'b=2%20; path=/; httponly'], $response->headers->all('set-cookie'));
    }

    /** Every framework names this cookie the same, so one from a module would break the forms of PHP pages. */
    public function test_a_modules_form_token_only_counts_below_its_own_address()
    {
        $this->answer(new Response(200, ['Set-Cookie' => ['XSRF-TOKEN=abc; path=/; samesite=lax', 'app_rust_session=x; path=/']]));

        $this->assertEqualsCanonicalizing(['XSRF-TOKEN=abc; path=/payments; samesite=lax', 'app_rust_session=x; path=/'], $this->get('/payments/new')->headers->all('set-cookie'));
    }

    public static function failures(): array
    {
        return [
            'nothing listens' => [fn () => new ConnectException('Connection refused', new Request('GET', '/')), 'module:serve'],
            // What a companion answers without the right secret.
            'another app listens' => [fn () => new Response(421), 'another'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_companion_that_cannot_answer_gives_503(\Closure $failure, string $hint)
    {
        config(['app.debug' => true]);
        $this->answer($failure(), $failure());
        $this->assertStringContainsString($hint, (string) $this->get('/payments')->assertStatus(503)->getContent());

        config(['app.debug' => false]);
        $this->assertStringNotContainsString($hint, (string) $this->get('/payments')->assertStatus(503)->getContent());
    }

    public static function prefixes(): array
    {
        return [[''], ['api'], ['a/b'], ['{any}'], ['..'], [null], ['blog']];
    }

    #[DataProvider('prefixes')]
    public function test_a_prefix_that_cannot_be_used_stops_the_app(?string $prefix)
    {
        $this->setting('Payments', ['routes' => ['prefix' => $prefix]]);

        $this->expectException(CompanionNotConfigured::class);
        $this->expectExceptionMessage('Payments');
        CompanionRoutes::register($this->app);
    }

    public function test_the_routes_can_be_cached()
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->prepareForSerialization();
        }
        $this->addToAssertionCount(1);
    }
}
