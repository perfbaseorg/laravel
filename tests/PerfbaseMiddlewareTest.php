<?php

namespace Tests;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Orchestra\Testbench\TestCase;
use Perfbase\Laravel\Middleware\PerfbaseMiddleware;
use Perfbase\Laravel\PerfbaseServiceProvider;
use Perfbase\Laravel\Support\PerfbaseConfig;
use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Perfbase as PerfbaseClient;
use Perfbase\SDK\SubmitResult;
use Mockery;

class PerfbaseMiddlewareTest extends TestCase
{
    private PerfbaseMiddleware $middleware;
    private $perfbaseClient;

    protected function getPackageProviders($app): array
    {
        return [PerfbaseServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        PerfbaseConfig::clearCache();
        $defaultHttpExcludes = config('perfbase.exclude.http', []);

        // Mock the Perfbase config and client
        $config = Mockery::mock(Config::class);
        $this->perfbaseClient = Mockery::mock(PerfbaseClient::class);
        $this->perfbaseClient->allows('isExtensionAvailable')->andReturns(true);
        $this->perfbaseClient->allows('startTraceSpan')->andReturns(true);
        $this->perfbaseClient->allows('stopTraceSpan')->andReturns(true);
        $this->perfbaseClient->allows('setAttribute')->andReturns(true);
        $this->perfbaseClient->allows('submitTrace')->andReturns(SubmitResult::success());
        $this->perfbaseClient->allows('getTraceData')->andReturns(['trace' => 'data']);
        $this->perfbaseClient->allows('reset')->andReturns(true);

        $this->app->instance(Config::class, $config);
        $this->app->instance(PerfbaseClient::class, $this->perfbaseClient);

        // Set up basic config
        config([
            'perfbase.enabled' => true,
            'perfbase.api_key' => 'test-key',
            'perfbase.sample_rate' => 1.0,
            'perfbase.profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
            'perfbase.include.http' => ['*'],
            'perfbase.exclude.http' => $defaultHttpExcludes,
        ]);

        $this->middleware = new PerfbaseMiddleware();
    }

    protected function tearDown(): void
    {
        PerfbaseConfig::clearCache();
        Mockery::close();
        parent::tearDown();
    }

    public function testSubmitFailureThrowingDoesNotBreakTheResponse()
    {
        config(['perfbase.debug' => false, 'perfbase.log_errors' => false]);
        PerfbaseConfig::clearCache();

        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->allows('startTraceSpan');
        $client->allows('stopTraceSpan')->andReturns(true);
        $client->allows('setAttribute');
        $client->allows('submitTrace')->andThrow(new \Perfbase\SDK\Exception\PerfbaseException('Extension returned empty trace data'));
        $this->app->instance(PerfbaseClient::class, $client);

        $request = Request::create('/test', 'GET');
        $expectedResponse = new Response('ok', 200);

        $response = $this->middleware->handle($request, function () use ($expectedResponse) {
            return $expectedResponse;
        });

        $this->assertSame($expectedResponse, $response);
    }

    public function testApplicationExceptionIsRethrownEvenWhenProfilingFails()
    {
        config(['perfbase.debug' => false, 'perfbase.log_errors' => false]);
        PerfbaseConfig::clearCache();

        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->allows('startTraceSpan');
        $client->allows('stopTraceSpan')->andReturns(true);
        $client->allows('setAttribute');
        $client->allows('submitTrace')->andThrow(new \Perfbase\SDK\Exception\PerfbaseException('profiling failure'));
        $this->app->instance(PerfbaseClient::class, $client);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('application failure');

        $this->middleware->handle(Request::create('/test', 'GET'), function () {
            throw new \DomainException('application failure');
        });
    }

    public function testHandleWithProfilingDisabled()
    {
        config(['perfbase.enabled' => false]);

        $request = Request::create('/test', 'GET');
        $expectedResponse = new Response('test response', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);

        // Verify profiler was not started
        $this->perfbaseClient->shouldNotHaveReceived('startTraceSpan');
        $this->perfbaseClient->shouldNotHaveReceived('stopTraceSpan');
    }

    public function testHandleWithProfilingEnabled()
    {
        $request = Request::create('/test', 'GET');
        $expectedResponse = new Response('test response', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testHandleContinuesWhenPerfbaseClientCannotBeConstructed(): void
    {
        config([
            'perfbase.api_key' => 'test-key',
            'perfbase.flags' => 0,
            'perfbase.proxy' => null,
            'perfbase.timeout' => 5,
        ]);

        $extension = Mockery::mock(ExtensionInterface::class);
        $extension->shouldReceive('isAvailable')->andReturn(false);

        $this->app->forgetInstance(Config::class);
        $this->app->forgetInstance(PerfbaseClient::class);
        $this->app->instance(ExtensionInterface::class, $extension);

        $request = Request::create('/test', 'GET');
        $expectedResponse = new Response('ok', 200);

        $response = $this->middleware->handle($request, function () use ($expectedResponse) {
            return $expectedResponse;
        });

        $this->assertSame($expectedResponse, $response);
    }

    public function testHandleWithDifferentHttpMethods()
    {
        $methods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'];

        foreach ($methods as $method) {
            $request = Request::create('/test', $method);
            $expectedResponse = new Response('test response', 201);

            $next = function ($request) use ($expectedResponse) {
                return $expectedResponse;
            };

            $response = $this->middleware->handle($request, $next);

            $this->assertSame($expectedResponse, $response);
            $this->assertEquals(201, $response->getStatusCode());
        }
    }

    public function testHandleWithDifferentStatusCodes()
    {
        $statusCodes = [200, 201, 400, 404, 500];

        foreach ($statusCodes as $statusCode) {
            $request = Request::create('/test', 'GET');
            $expectedResponse = new Response('test response', $statusCode);

            $next = function ($request) use ($expectedResponse) {
                return $expectedResponse;
            };

            $response = $this->middleware->handle($request, $next);

            $this->assertEquals($statusCode, $response->getStatusCode());
        }
    }

    public function testHandleSkipsTraceSubmissionForDisallowedStatusCodeByDefault()
    {
        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->shouldReceive('startTraceSpan')->once()->with('http')->andReturn(true);
        $client->shouldReceive('stopTraceSpan')->once()->with('http')->andReturn(true);
        $client->allows('setAttribute')->andReturns(true);
        $client->shouldNotReceive('submitTrace');
        $client->shouldReceive('reset')->once()->andReturn(true);
        $this->app->instance(PerfbaseClient::class, $client);

        $request = Request::create('/missing', 'GET');
        $expectedResponse = new Response('missing', 404);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
    }

    public function testHandleSubmitsTraceForServerErrorStatusCodeByDefault()
    {
        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->shouldReceive('startTraceSpan')->once()->with('http')->andReturn(true);
        $client->shouldReceive('stopTraceSpan')->once()->with('http')->andReturn(true);
        $client->allows('setAttribute')->andReturns(true);
        $client->shouldReceive('submitTrace')->once()->andReturn(SubmitResult::success());
        $client->allows('reset')->andReturns(true);
        $this->app->instance(PerfbaseClient::class, $client);

        $request = Request::create('/explode', 'GET');
        $expectedResponse = new Response('boom', 503);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
    }

    public function testHandleSubmitsTraceForCustomAllowedStatusCode()
    {
        config(['perfbase.profile_http_status_codes' => [200, 404]]);
        PerfbaseConfig::clearCache();

        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->shouldReceive('startTraceSpan')->once()->with('http')->andReturn(true);
        $client->shouldReceive('stopTraceSpan')->once()->with('http')->andReturn(true);
        $client->allows('setAttribute')->andReturns(true);
        $client->shouldReceive('submitTrace')->once()->andReturn(SubmitResult::success());
        $client->allows('reset')->andReturns(true);
        $this->app->instance(PerfbaseClient::class, $client);

        $request = Request::create('/missing', 'GET');
        $expectedResponse = new Response('missing', 404);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
    }

    public function testHandleProfilesRequestWhenIncludedByRouteName()
    {
        config([
            'perfbase.include.http' => ['admin.users.*'],
            'perfbase.exclude.http' => [],
        ]);

        $request = Request::create('/admin/users', 'GET');
        $route = $this->makeRoute(['GET'], '/admin/users', 'admin.users.index');
        $request->setRouteResolver(fn() => $route);
        $expectedResponse = new Response('ok', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->perfbaseClient->shouldHaveReceived('startTraceSpan')->once();
    }

    public function testHandleSkipsRequestWhenExcludedByRouteName()
    {
        config([
            'perfbase.include.http' => ['*'],
            'perfbase.exclude.http' => ['admin.users.*'],
        ]);

        $request = Request::create('/admin/users', 'GET');
        $route = $this->makeRoute(['GET'], '/admin/users', 'admin.users.index');
        $request->setRouteResolver(fn() => $route);
        $expectedResponse = new Response('ok', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->perfbaseClient->shouldNotHaveReceived('startTraceSpan');
    }

    public function testHandleSkipsDefaultFrameworkNoiseRoute()
    {
        $request = Request::create('/up', 'GET');
        $expectedResponse = new Response('healthy', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->perfbaseClient->shouldNotHaveReceived('startTraceSpan');
    }

    public function testHandleSkipsOptionsRequestsByDefault()
    {
        $request = Request::create('/api/users', 'OPTIONS');
        $expectedResponse = new Response('', 204);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->perfbaseClient->shouldNotHaveReceived('startTraceSpan');
    }

    public function testHandleProfilesNormalApiRequestWithDefaultExcludes()
    {
        $request = Request::create('/api/users', 'GET');
        $expectedResponse = new Response('ok', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->perfbaseClient->shouldHaveReceived('startTraceSpan')->once();
    }

    public function testHandleUsesRouteUriForActionWhenRouteResolvesDuringRequest()
    {
        $request = Request::create('/media/thumbnail/190476', 'GET');
        $route = $this->makeRoute(['GET'], '/media/{variant}/{asset}');

        $expectedResponse = new Response('test response', 200);

        $next = function ($request) use ($expectedResponse, $route) {
            $request->setRouteResolver(fn() => $route);

            return $expectedResponse;
        };

        [$response, $attributeCalls] = $this->handleRequestAndCaptureAttributes($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertContains(sprintf('GET %s', $route->uri()), $attributeCalls['action'] ?? []);
        $this->assertNotContains('GET media/thumbnail/190476', $attributeCalls['action'] ?? []);
    }

    public function testHandleUsesRouteUriForNestedParameterizedRouteResolvedDuringRequest()
    {
        $request = Request::create('/libraries/main/books/42/chapters/9', 'PATCH');
        $route = $this->makeRoute(
            ['PATCH'],
            '/libraries/{library}/books/{book}/chapters/{chapter}'
        );

        $expectedResponse = new Response('patched', 202);

        $next = function ($request) use ($expectedResponse, $route) {
            $request->setRouteResolver(fn() => $route);

            return $expectedResponse;
        };

        [$response, $attributeCalls] = $this->handleRequestAndCaptureAttributes($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertContains(sprintf('PATCH %s', $route->uri()), $attributeCalls['action'] ?? []);
        $this->assertNotContains('PATCH libraries/main/books/42/chapters/9', $attributeCalls['action'] ?? []);
    }

    public function testHandleUsesRouteUriForWildcardStyleDownloadResolvedDuringRequest()
    {
        $request = Request::create('/downloads/reports/2026/q1-summary.csv', 'GET');
        $route = $this->makeRoute(['GET'], '/downloads/{path}');

        $expectedResponse = new Response('download', 200);

        $next = function ($request) use ($expectedResponse, $route) {
            $request->setRouteResolver(fn() => $route);

            return $expectedResponse;
        };

        [$response, $attributeCalls] = $this->handleRequestAndCaptureAttributes($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertContains(sprintf('GET %s', $route->uri()), $attributeCalls['action'] ?? []);
        $this->assertNotContains('GET downloads/reports/2026/q1-summary.csv', $attributeCalls['action'] ?? []);
    }

    public function testHandleFallsBackToRequestPathWhenNoRouteIsResolved()
    {
        $request = Request::create('/fallback/raw/12345', 'DELETE');
        $expectedResponse = new Response('gone', 204);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        [$response, $attributeCalls] = $this->handleRequestAndCaptureAttributes($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertContains('DELETE fallback/raw/12345', $attributeCalls['action'] ?? []);
    }

    public function testHandlePreservesOriginalResponse()
    {
        $request = Request::create('/test', 'POST');
        $headers = ['X-Custom-Header' => 'test-value'];
        $content = json_encode(['data' => 'test']);
        $expectedResponse = new Response($content, 200, $headers);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
        $this->assertEquals($content, $response->getContent());
        $this->assertEquals('test-value', $response->headers->get('X-Custom-Header'));
    }

    public function testHandleWithExceptionInNext()
    {
        $request = Request::create('/test', 'GET');
        $exception = new \Exception('Test exception');

        $next = function ($request) use ($exception) {
            throw $exception;
        };

        try {
            $this->middleware->handle($request, $next);
            $this->fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            $this->assertEquals('Test exception', $e->getMessage());
        }
    }

    public function testHandleStopsAndSubmitsTraceWhenNextThrows(): void
    {
        $attributeCalls = [];
        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->shouldReceive('startTraceSpan')->once()->with('http')->andReturn(true);
        $client->shouldReceive('stopTraceSpan')->once()->with('http')->andReturn(true);
        $client->allows('setAttribute')->andReturnUsing(
            function (string $key, string $value) use (&$attributeCalls): bool {
                $attributeCalls[$key][] = $value;

                return true;
            }
        );
        $client->shouldReceive('submitTrace')->once()->andReturn(SubmitResult::success());
        $client->allows('reset')->andReturns(true);
        $this->app->instance(PerfbaseClient::class, $client);

        $request = Request::create('/test', 'GET');
        $exception = new \Exception('Test exception');

        try {
            $this->middleware->handle($request, function () use ($exception) {
                throw $exception;
            });

            $this->fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            $this->assertSame('Test exception', $e->getMessage());
            $this->assertContains(\Exception::class, $attributeCalls['exception'] ?? []);
        }
    }

    public function testHandleWithSampleRateZero()
    {
        config(['perfbase.sample_rate' => 0.0]);

        $request = Request::create('/test', 'GET');
        $expectedResponse = new Response('test response', 200);

        $next = function ($request) use ($expectedResponse) {
            return $expectedResponse;
        };

        $response = $this->middleware->handle($request, $next);

        $this->assertSame($expectedResponse, $response);
    }

    /**
     * @return array{0: Response, 1: array<string, array<int, string>>}
     */
    private function handleRequestAndCaptureAttributes(Request $request, callable $next): array
    {
        $attributeCalls = [];
        $client = Mockery::mock(PerfbaseClient::class);
        $client->allows('isExtensionAvailable')->andReturns(true);
        $client->allows('startTraceSpan')->andReturns(true);
        $client->allows('stopTraceSpan')->andReturns(true);
        $client->allows('submitTrace')->andReturns(SubmitResult::success());
        $client->allows('getTraceData')->andReturns(['trace' => 'data']);
        $client->allows('reset')->andReturns(true);
        $client->allows('setAttribute')->andReturnUsing(
            function (string $key, string $value) use (&$attributeCalls): bool {
                $attributeCalls[$key][] = $value;

                return true;
            }
        );

        $this->app->instance(PerfbaseClient::class, $client);

        /** @var Response $response */
        $response = $this->middleware->handle($request, $next);

        return [$response, $attributeCalls];
    }

    private function makeRoute(array $methods, string $uri, ?string $name = null): Route
    {
        $route = new Route($methods, $uri, ['controller' => 'SampleAssetController@handle']);

        if ($name !== null) {
            $route->name($name);
        }

        return $route;
    }
}
