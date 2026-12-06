<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_docs_are_public_on_local_and_staging_and_require_auth_in_production(): void
    {
        $this->app['env'] = 'local';
        $this->get('/docs/api')->assertOk();

        $this->app['env'] = 'staging';
        $this->get('/docs/api')->assertOk();

        $this->app['env'] = 'production';
        $this->get('/docs/api')->assertRedirect();

        $user = User::factory()->create();
        $this->actingAs($user)->get('/docs/api')->assertOk();
    }

    public function test_postman_collection_includes_every_v1_route(): void
    {
        $path = base_path('docs/api/The-Real-CRM-API-v1.postman_collection.json');
        $this->assertFileExists($path);

        $collection = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        $documented = $this->documentedRequests($collection['item'] ?? []);

        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD'], true)) {
                    continue;
                }

                $key = $method.' /'.$uri;
                $normalized = str_replace(['{', '}'], ['{{', '}}'], $key);

                if (! isset($documented[$key]) && ! isset($documented[$normalized])) {
                    $missing[] = $key;
                }
            }
        }

        $this->assertSame([], $missing, 'Postman collection is missing: '.implode(', ', $missing));
    }

    public function test_openapi_document_requires_bearer_auth_only_on_authenticated_routes(): void
    {
        $this->app['env'] = 'local';

        $document = $this->getJson('/docs/api.json')->assertOk()->json();

        $this->assertDocumentDeclaresSanctumBearer($document);

        $checked = $this->assertSecurityMatchesRoutes($document);

        $this->assertContains('GET api/v1/me', $checked);
        $this->assertNotContains('POST api/intake/{endpoint}', $checked);
    }

    public function test_lead_intake_is_public_when_the_openapi_document_includes_it(): void
    {
        $document = app(Generator::class)(
            Scramble::configure()->cloneWithoutExposing()->useConfig(array_replace(config('scramble'), [
                'api_path' => 'api',
            ])),
        );

        $this->assertDocumentDeclaresSanctumBearer($document);

        $checked = $this->assertSecurityMatchesRoutes($document);

        $this->assertContains('GET api/v1/me', $checked);
        $this->assertContains('POST api/intake/{endpoint}', $checked);
    }

    public function test_committed_openapi_document_lists_the_v1_paths(): void
    {
        $path = base_path('docs/api/openapi.yaml');
        $this->assertFileExists($path);
        $yaml = File::get($path);

        foreach (['/leads', '/tasks', '/sales', '/me', 'bearer'] as $needle) {
            $this->assertStringContainsString($needle, $yaml);
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function assertDocumentDeclaresSanctumBearer(array $document): void
    {
        $this->assertSame([['http' => []]], $document['security'] ?? null);
        $this->assertSame([
            'type' => 'http',
            'scheme' => 'bearer',
            'bearerFormat' => 'Sanctum personal access token',
        ], $document['components']['securitySchemes']['http'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function assertSecurityMatchesRoutes(array $document): array
    {
        $checked = [];

        foreach ($document['paths'] as $path => $item) {
            if (! is_array($item)) {
                continue;
            }

            foreach ($item as $method => $operation) {
                if (! is_string($method) || ! in_array(strtolower($method), ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }

                if (! is_array($operation)) {
                    continue;
                }

                $uri = $this->documentedUri($document, (string) $path);
                $route = $this->routeFor($uri, $method);
                $label = strtoupper($method).' '.$uri;
                $security = array_key_exists('security', $operation)
                    ? $operation['security']
                    : ($document['security'] ?? null);

                $this->assertNotNull($route, $label.' is not a registered route.');

                if ($this->routeRequiresBearer($route)) {
                    $this->assertSame([['http' => []]], $security, $label.' should require the Sanctum bearer scheme.');
                } else {
                    $this->assertSame([], $security, $label.' should have no security requirement.');
                }

                $checked[] = $label;
            }
        }

        return $checked;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function documentedUri(array $document, string $path): string
    {
        $server = $document['servers'][0]['url'] ?? '';
        $prefix = parse_url(is_string($server) ? $server : '', PHP_URL_PATH) ?: '';

        return trim(trim((string) $prefix, '/').'/'.trim($path, '/'), '/');
    }

    private function routeFor(string $uri, string $method): ?RoutingRoute
    {
        $method = strtoupper($method);

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }

    private function routeRequiresBearer(RoutingRoute $route): bool
    {
        return collect($route->gatherMiddleware())
            ->contains(fn (string $middleware): bool => Str::is(['auth', 'auth:*'], $middleware));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, true>
     */
    private function documentedRequests(array $items): array
    {
        $documented = [];

        foreach ($items as $item) {
            if (isset($item['item']) && is_array($item['item'])) {
                $documented += $this->documentedRequests($item['item']);
            }

            if (! isset($item['request']['method'], $item['request']['url'])) {
                continue;
            }

            $url = $item['request']['url'];
            $raw = is_array($url) ? (string) ($url['raw'] ?? '') : (string) $url;
            $path = str_replace(['{{baseUrl}}', '{{', '}}'], ['', '{', '}'], $raw);
            $path = '/'.ltrim($path, '/');
            $method = strtoupper((string) $item['request']['method']);
            $documented[$method.' '.$path] = true;
        }

        return $documented;
    }
}
