<?php

namespace SocialiteProviders\Kneu\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use JsonException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use SocialiteProviders\Kneu\KneuExtendSocialite;
use SocialiteProviders\Kneu\Provider;
use SocialiteProviders\Manager\OAuth2\User;
use SocialiteProviders\Manager\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

/**
 * The bodies of the responses are those that the tests of kneu-auth expect
 * (tests/Feature/Api/CurrentUserTest.php, app/Http/Controllers/OAuth/TokenController.php).
 */
class ProviderTest extends TestCase
{
    private const STUDENT = [
        'id' => 2,
        'email' => 'student1@example.com',
        'name' => 'Тестенко Іван Петрович',
        'last_name' => 'Тестенко',
        'first_name' => 'Іван',
        'middle_name' => 'Петрович',
        'type' => 'student',
        'student_id' => 50001,
        'group_id' => 1001,
        'gender' => 'male',
    ];

    private const TEACHER = [
        'id' => 6,
        'email' => 'teacher1@example.com',
        'name' => 'Викладенко Петро Іванович',
        'last_name' => 'Викладенко',
        'first_name' => 'Петро',
        'middle_name' => 'Іванович',
        'type' => 'teacher',
        'teacher_id' => 7001,
        'department_id' => 11,
    ];

    private const SIMPLE = [
        'id' => 10,
        'email' => 'simple1@example.com',
        'name' => 'Простий Сергій',
        'last_name' => 'Простий',
        'first_name' => 'Сергій',
        'middle_name' => '',
        'type' => 'simple',
    ];

    private const TOKEN = [
        'access_token' => 'the-token',
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'user_id' => 2,
    ];

    /** @var array<int, array{request: RequestInterface}> requests sent to auth.kneu.edu.ua */
    private array $sent = [];

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('services.kneu', [
            'client_id' => '42',
            'client_secret' => 'the-secret',
            'redirect' => 'https://app.example.com/login/complete',
        ]);

        Event::listen(SocialiteWasCalled::class, [KneuExtendSocialite::class, 'handle']);
    }

    public function test_driver_is_registered(): void
    {
        $this->assertInstanceOf(Provider::class, Socialite::driver('kneu'));
    }

    public function test_redirect_to_the_authorization_page(): void
    {
        $request = $this->request();

        $url = $this->provider($request)->redirect()->getTargetUrl();
        $query = $this->queryOf($url);

        $this->assertStringStartsWith('https://auth.kneu.edu.ua/oauth?', $url);
        $this->assertSame('42', $query['client_id']);
        $this->assertSame('https://app.example.com/login/complete', $query['redirect_uri']);
        $this->assertSame('code', $query['response_type']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame($request->session()->get('state'), $query['state']);
        $this->assertArrayNotHasKey('client_secret', $query);
    }

    public function test_pkce_challenge_matches_the_verifier_sent_for_the_token(): void
    {
        $request = $this->request();
        $challenge = $this->queryOf($this->provider($request)->redirect()->getTargetUrl());

        $callback = $this->request(['code' => 'the-code', 'state' => $challenge['state']]);
        $callback->setLaravelSession($request->session());
        $this->provider($callback, $this->jsonResponse(self::TOKEN), $this->jsonResponse(self::STUDENT))->user();

        // the same checks as App\OAuth\Pkce of kneu-auth
        $verifier = $this->form(0)['code_verifier'];
        $this->assertSame('S256', $challenge['code_challenge_method']);
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier);
        $this->assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            $challenge['code_challenge'],
        );
    }

    public function test_code_is_exchanged_for_the_user(): void
    {
        $user = $this->provider($this->returnRequest(), $this->jsonResponse(self::TOKEN), $this->jsonResponse(self::STUDENT))->user();

        $this->assertCount(2, $this->sent);

        $tokenRequest = $this->sent[0]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://auth.kneu.edu.ua/oauth/token', (string) $tokenRequest->getUri());
        $this->assertSame([
            'grant_type' => 'authorization_code',
            'client_id' => '42',
            'client_secret' => 'the-secret',
            'code' => 'the-code',
            'redirect_uri' => 'https://app.example.com/login/complete',
            'code_verifier' => 'the-verifier',
        ], $this->form(0));

        $userRequest = $this->sent[1]['request'];
        $this->assertSame('GET', $userRequest->getMethod());
        $this->assertSame('https://auth.kneu.edu.ua/api/user/me', (string) $userRequest->getUri());
        $this->assertSame('Bearer the-token', $userRequest->getHeaderLine('Authorization'));

        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('the-token', $user->token);
        $this->assertSame(3600, $user->expiresIn);
        $this->assertNull($user->refreshToken);
        $this->assertSame(self::TOKEN, $user->accessTokenResponseBody);
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $optional
     */
    #[DataProvider('profiles')]
    public function test_profile_is_mapped(array $profile, array $optional): void
    {
        $user = $this->provider($this->request(), $this->jsonResponse($profile))->userFromToken('the-token');

        $this->assertSame($profile, $user->getRaw());
        $this->assertSame($profile['id'], $user->getId());
        $this->assertSame($profile['email'], $user->getEmail());
        $this->assertSame($profile['name'], $user->getName());

        foreach (['last_name', 'first_name', 'middle_name', 'type'] as $name) {
            $this->assertSame($profile[$name], $user->$name, $name);
        }

        foreach ($optional as $name => $value) {
            $this->assertSame($value, $user->$name, $name);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function profiles(): iterable
    {
        $none = [
            'student_id' => null, 'group_id' => null, 'gender' => null, 'sex' => null,
            'teacher_id' => null, 'department_id' => null,
        ];

        yield 'student' => [self::STUDENT, ['student_id' => 50001, 'group_id' => 1001, 'gender' => 'male', 'sex' => 'male'] + $none];
        yield 'teacher' => [self::TEACHER, ['teacher_id' => 7001, 'department_id' => 11] + $none];
        yield 'simple' => [self::SIMPLE, $none];
        // the account of a student whose record is gone
        yield 'student without a record' => [['type' => 'student'] + self::SIMPLE, $none];
    }

    public function test_wrong_state_is_rejected_before_any_request(): void
    {
        $provider = $this->provider($this->returnRequest(['state' => 'another-state']));

        try {
            $provider->user();
            $this->fail('The state was accepted.');
        } catch (InvalidStateException) {
            $this->assertSame([], $this->sent);
        }
    }

    public function test_rejected_code_is_an_exception(): void
    {
        $provider = $this->provider($this->returnRequest(), $this->jsonResponse([
            'error' => 'invalid_request',
            'error_description' => '[code] Недійсний параметр code',
        ], 400));

        $this->expectException(ClientException::class);
        $this->expectExceptionCode(400);

        $provider->user();
    }

    public function test_token_without_a_user_is_an_exception(): void
    {
        $provider = $this->provider($this->request(), $this->jsonResponse(['error' => 'denied'], 403));

        $this->expectException(ClientException::class);
        $this->expectExceptionCode(403);

        $provider->userFromToken('client-token');
    }

    public function test_profile_that_is_not_json_is_an_exception(): void
    {
        $provider = $this->provider($this->request(), new Response(200, [], '<html></html>'));

        $this->expectException(JsonException::class);

        $provider->userFromToken('the-token');
    }

    public function test_stateless_login_needs_no_session(): void
    {
        $query = $this->queryOf($this->provider(new Request)->stateless()->redirect()->getTargetUrl());

        $this->assertArrayNotHasKey('state', $query);
        $this->assertArrayNotHasKey('code_challenge', $query);

        $user = $this->provider(new Request(['code' => 'the-code']), $this->jsonResponse(self::TOKEN), $this->jsonResponse(self::STUDENT))
            ->stateless()
            ->user();

        $this->assertSame(2, $user->getId());
        $this->assertArrayNotHasKey('code_verifier', $this->form(0));
    }

    #[DataProvider('logoutTargets')]
    public function test_logout_redirect(string $target, string $expected): void
    {
        $url = $this->provider($this->request())->logoutRedirect($target)->getTargetUrl();

        $this->assertStringStartsWith('https://auth.kneu.edu.ua/oauth/logout?', $url);
        $this->assertSame(['client_id' => '42', 'redirect_uri' => $expected], $this->queryOf($url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function logoutTargets(): iterable
    {
        yield 'path' => ['/bye', 'http://localhost/bye'];
        yield 'full URL with a query' => ['https://app.example.com/a?b=1&c=2', 'https://app.example.com/a?b=1&c=2'];
    }

    public function test_logout_redirect_goes_to_the_main_page_by_default(): void
    {
        $url = $this->provider($this->request())->logoutRedirect()->getTargetUrl();

        $this->assertSame('http://localhost', $this->queryOf($url)['redirect_uri']);
    }

    /** The provider, as an application gets it, with the given responses in place of auth.kneu.edu.ua. */
    private function provider(Request $request, Response ...$responses): Provider
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        Socialite::forgetDrivers();

        return Socialite::driver('kneu')->setRequest($request)->setHttpClient(new Client(['handler' => $stack]));
    }

    /** @param  array<string, string>  $query */
    private function request(array $query = []): Request
    {
        $request = new Request($query);
        $request->setLaravelSession($this->app['session']->driver('array'));

        return $request;
    }

    /**
     * The return of the user from auth.kneu.edu.ua.
     *
     * @param  array<string, string>  $query
     */
    private function returnRequest(array $query = []): Request
    {
        $request = $this->request($query + ['code' => 'the-code', 'state' => 'the-state']);
        $request->session()->put(['state' => 'the-state', 'code_verifier' => 'the-verifier']);

        return $request;
    }

    /** @param  array<string, mixed>  $body */
    private function jsonResponse(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function form(int $index): array
    {
        parse_str((string) $this->sent[$index]['request']->getBody(), $fields);

        return $fields;
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }
}
