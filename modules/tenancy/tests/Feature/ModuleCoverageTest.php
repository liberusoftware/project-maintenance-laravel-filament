<?php

declare(strict_types=1);

namespace Liberu\Foundation\Tenancy\Tests\Feature;

use Filament\Events\TenantSet;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Liberu\Foundation\Tenancy\Concerns\IsTenantModel;
use Liberu\Foundation\Tenancy\Http\Middleware\SetPermissionsTeamContext;
use Liberu\Foundation\Tenancy\Http\Middleware\SetTenantContext;
use Liberu\Foundation\Tenancy\Jobs\Concerns\TenantAware;
use Liberu\Foundation\Tenancy\Jobs\Middleware\RestoreTenantContext;
use Liberu\Foundation\Tenancy\Listeners\SwitchTeam;
use Liberu\Foundation\Tenancy\TenancyServiceProvider;
use Liberu\Foundation\Tenancy\TenantContext;
use PHPUnit\Framework\TestCase;
use Spatie\Permission\PermissionRegistrar;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

final class ModuleCoverageTest extends TestCase
{
    private Application $app;

    private Container $previousContainer;

    private mixed $previousFacadeApplication;

    private mixed $previousResolver;

    private mixed $previousDispatcher;

    private Capsule $database;

    private int|string|null $permissionTeam = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();

        $this->app = new Application(sys_get_temp_dir());
        $this->app->instance('config', new Repository);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);

        $guard = $this->createStub(Guard::class);
        $guard->method('user')->willReturn(null);
        $auth = $this->createStub(Factory::class);
        $auth->method('guard')->willReturn($guard);
        $this->app->instance(Factory::class, $auth);

        $permissions = $this->createStub(PermissionRegistrar::class);
        $permissions->method('setPermissionsTeamId')->willReturnCallback(function (int|string|null $id): void {
            $this->permissionTeam = $id;
        });
        $permissions->method('getPermissionsTeamId')->willReturnCallback(fn (): int|string|null => $this->permissionTeam);
        $this->app->instance(PermissionRegistrar::class, $permissions);

        $this->database = new Capsule($this->app);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->database->setEventDispatcher(new Dispatcher($this->app));
        Model::clearBootedModels();
        $this->database->bootEloquent();
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        $this->database->getDatabaseManager()->disconnect();
        Model::clearBootedModels();

        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }

        if ($this->previousDispatcher !== null) {
            Model::setEventDispatcher($this->previousDispatcher);
        } else {
            Model::unsetEventDispatcher();
        }

        $this->app->flush();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    public function test_covers_tenancy_service_provider_context_middleware_listeners_jobs_and_is_tenant_model(): void
    {
        $provider = $this->app->register(TenancyServiceProvider::class, force: true);
        $provider->register();

        // TenantContext set / currentId / clear
        TenantContext::clear();
        $this->assertNull(TenantContext::currentId());

        TenantContext::set(77);
        $this->assertSame(77, TenantContext::currentId());

        TenantContext::clear();
        $this->assertNull(TenantContext::currentId());

        // TenantContext::forUser with null, model without currentTeam, and model with currentTeam
        $this->assertNull(TenantContext::forUser(null));

        $plainUser = new class extends Authenticatable {};
        $this->assertNull(TenantContext::forUser($plainUser));

        $teamModel = new class extends Model
        {
            protected $guarded = [];
        };
        $teamModel->setAttribute('id', 55);

        $teamUser = new class extends Authenticatable
        {
            public function currentTeam(): mixed
            {
                return null;
            }
        };
        $teamUser->setRelation('currentTeam', $teamModel);
        $this->assertSame(55, TenantContext::forUser($teamUser));

        // SetTenantContext middleware handle + terminate
        $tenantMiddleware = new SetTenantContext;
        $request = Request::create('/api/items', 'GET');
        $response = $tenantMiddleware->handle($request, static fn (Request $r): Response => new Response('ok'));
        $this->assertSame('ok', $response->getContent());
        $tenantMiddleware->terminate($request, $response);
        $this->assertNull(TenantContext::currentId());

        // SetPermissionsTeamContext middleware handle + terminate
        $permMiddleware = new SetPermissionsTeamContext;
        $requestWithUser = Request::create('/api/items', 'GET');
        $requestWithUser->setUserResolver(static fn (): object => $teamUser);
        $permResponse = $permMiddleware->handle($requestWithUser, static fn (Request $r): Response => new Response('ok'));
        $this->assertSame('ok', $permResponse->getContent());
        $this->assertSame(55, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
        $permMiddleware->terminate($requestWithUser, $permResponse);
        $this->assertNull($this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());

        // SwitchTeam listener handles TenantSet and ignores unrelated events
        $listener = new SwitchTeam;
        $listener->handle(new stdClass);
        $this->assertNull($this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());

        $listener->handle(new TenantSet($teamModel, $teamUser));
        $this->assertSame(55, $this->app->make(PermissionRegistrar::class)->getPermissionsTeamId());
        $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(null);

        // TenantAware + RestoreTenantContext
        TenantContext::set(88);
        $job = new class
        {
            use TenantAware;

            public function __construct()
            {
                $this->captureTenant();
            }
        };
        $this->assertSame(88, $job->tenantId);
        $this->assertCount(1, $job->middleware());

        TenantContext::clear();
        $seenDuringJob = null;
        (new RestoreTenantContext)->handle($job, function () use (&$seenDuringJob): string {
            $seenDuringJob = TenantContext::currentId();

            return 'done';
        });
        $this->assertSame(88, $seenDuringJob);
        $this->assertNull(TenantContext::currentId());

        // IsTenantModel global scope, creating hook, scopeByTeam, belongsToTeam
        $schema = $this->database->getConnection()->getSchemaBuilder();
        $schema->create('tenancy_test_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        try {
            $itemClass = new class extends Model
            {
                use IsTenantModel;

                protected $table = 'tenancy_test_items';

                protected $guarded = [];
            };

            TenantContext::set(10);
            $itemA = $itemClass::create(['name' => 'Alpha']);
            $this->assertSame(10, (int) $itemA->team_id);

            TenantContext::set(20);
            $itemB = $itemClass::create(['name' => 'Beta']);
            $this->assertSame(20, (int) $itemB->team_id);

            // Global scope isolates team 20
            $this->assertSame(['Beta'], $itemClass::query()->pluck('name')->all());

            // Clear tenant context and test scopeByTeam + belongsToTeam
            TenantContext::clear();
            $this->assertSame(['Alpha'], $itemClass::query()->byTeam(10)->pluck('name')->all());
            $this->assertSame(2, $itemClass::query()->byTeam(null)->count());
            $this->assertTrue($itemA->belongsToTeam(10));
            $this->assertFalse($itemA->belongsToTeam(20));
            $this->assertTrue($itemA->belongsToTeam(null));
        } finally {
            TenantContext::clear();
            $schema->dropIfExists('tenancy_test_items');
        }
    }
}
