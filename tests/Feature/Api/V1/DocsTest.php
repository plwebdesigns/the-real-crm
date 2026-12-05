<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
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
