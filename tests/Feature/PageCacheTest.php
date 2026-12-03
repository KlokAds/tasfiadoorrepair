<?php

namespace Tests\Feature;

use App\Http\Middleware\PageCache;
use App\Models\ServiceCategory;
use App\Models\ServiceDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PageCacheTest extends TestCase
{
    use RefreshDatabase;

    public static bool $databaseDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        self::$databaseDown = false;
        Route::middleware('web')->get('/test-busy-page', function () {
            if (self::$databaseDown) {
                throw new \PDOException('SQLSTATE[HY000] [1040] Too many connections');
            }

            return response('<p>Live page</p>');
        });
    }

    public function test_a_guest_gets_the_saved_copy_on_the_second_view(): void
    {
        ServiceDetail::create(['name' => 'Aircon Servicing', 'desc' => '<p>x</p>', 'is_active' => true]);

        $this->get('/services')->assertOk()->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/services')->assertOk()->assertHeader('X-Page-Cache', 'HIT')->assertSee('Aircon Servicing');
    }

    public function test_saving_content_throws_the_saved_copies_away(): void
    {
        $service = ServiceDetail::create(['name' => 'Aircon Servicing', 'desc' => '<p>x</p>', 'is_active' => true]);
        $this->get('/services')->assertOk();

        $service->update(['name' => 'Aircon Chemical Wash']);

        $this->get('/services')->assertOk()->assertHeader('X-Page-Cache', 'MISS')->assertSee('Aircon Chemical Wash');
    }

    public function test_signed_in_team_and_tracking_links_are_never_cached(): void
    {
        $this->get('/about?utm_source=facebook')->assertOk()->assertHeaderMissing('X-Page-Cache');

        $user = User::factory()->create();
        $this->actingAs($user)->get('/about')->assertOk()->assertHeaderMissing('X-Page-Cache');
    }

    public function test_the_in_site_json_and_the_full_page_are_kept_apart(): void
    {
        ServiceCategory::create(['name' => 'Plumbing', 'is_active' => true]);
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());
        $this->get('/about')->assertOk();

        $this->get('/about', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->assertOk()->assertHeader('X-Inertia')->assertHeader('X-Page-Cache', 'MISS');
        $this->get('/about', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
            ->assertOk()->assertHeader('X-Page-Cache', 'HIT')->assertJsonPath('component', 'Frontend/About');
    }

    public function test_a_busy_database_shows_the_friendly_page(): void
    {
        self::$databaseDown = true;

        $this->get('/test-busy-page')->assertStatus(503)->assertHeader('Retry-After')
            ->assertSee('Very busy for a moment')->assertSee('http-equiv="refresh"', false);
        $this->getJson('/test-busy-page')->assertStatus(503)->assertJsonPath('message', 'The service is busy for a moment. Please try again in a minute.');
    }

    public function test_an_older_copy_is_shown_while_the_database_is_busy(): void
    {
        $this->get('/test-busy-page')->assertOk()->assertHeader('X-Page-Cache', 'MISS');

        // The copy is past its fresh time, and now the database refuses connections.
        $store = Cache::store(PageCache::STORE);
        $key = collect((fn () => $this->storage)->call($store->getStore()))->keys()->first();
        $entry = $store->get($key);
        $store->put($key, ['at' => time() - 7200] + $entry, 86400);
        self::$databaseDown = true;

        $this->get('/test-busy-page')->assertOk()->assertHeader('X-Page-Cache', 'STALE')->assertSee('Live page');
    }

    public function test_one_visitor_cannot_open_endless_uncached_pages(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->get('/blogs?page=' . $i)->assertOk();
        }
        $this->get('/blogs?page=41')->assertStatus(429);
        // Google is not limited.
        $this->get('/blogs?page=42', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])->assertOk();
    }

    public function test_robots_slows_crawlers_and_turns_away_seo_tools(): void
    {
        $this->app['env'] = 'production';

        $robots = \App\Support\SiteSchema::robots();
        $this->assertStringContainsString('Crawl-delay: 5', $robots);
        $this->assertStringContainsString("User-agent: AhrefsBot\nDisallow: /", $robots);
        $this->assertStringNotContainsString("User-agent: Googlebot\nDisallow", $robots);
    }

    public function test_health_check_fails_when_the_database_is_down(): void
    {
        config(['app.debug' => false]);
        $this->get('/up')->assertOk();

        \Illuminate\Support\Facades\DB::shouldReceive('select')->andThrow(new \PDOException('SQLSTATE[HY000] [2002] Operation not permitted'));
        $this->get('/up')->assertStatus(500);
    }
}
