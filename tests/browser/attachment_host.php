<?php

// Loopback-only Testbench host used by attachment_preview.py.
use Alareqi\FilamentAiAssistant\AssistantAgent;
use Alareqi\FilamentAiAssistant\Tests\AssistantPackageTest;
use Alareqi\FilamentAiAssistant\Tests\Entry;
use Alareqi\FilamentAiAssistant\Tests\EntryPolicy;
use Alareqi\FilamentAiAssistant\Tests\FixtureUser;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Responses\Data\ToolCall;

$directory = getenv('ASSISTANT_BROWSER_FIXTURE_DIR');
if (! $directory || ! is_dir($directory) || ! in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || (PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1')) {
    http_response_code(403);
    exit;
}

require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/AssistantPackageTest.php';

$app = (new AssistantPackageTest('test_it_discovers_read_and_write_capabilities_from_the_current_panel'))->createApplication();
$app->instance('env', 'local'); // Exercise the configured upload disk, including Livewire's real signed upload endpoint.
$app->usePublicPath($directory.'/public');
config([
    'app.url' => getenv('ASSISTANT_BROWSER_FIXTURE_URL'),
    'database.connections.testing.database' => $directory.'/db.sqlite',
    'filesystems.default' => 'public',
    'filesystems.disks.local.root' => $directory.'/private',
    'filesystems.disks.local.visibility' => 'private',
    'filesystems.disks.public.root' => $directory.'/public-files',
    'livewire.temporary_file_upload.disk' => 'local',
    'assistant-test.uploads' => true,
    'session.driver' => 'file',
    'session.files' => $directory.'/sessions',
]);
foreach ($app['router']->getRoutes() as $route) {
    if ($route->named('filament.package-test.*')) {
        $route->middleware('web');
    }
}

if (PHP_SAPI === 'cli') {
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('filament:assets');
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->boolean('allowed');
    });
    Schema::create('entries', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        foreach (['main_image', 'gallery', 'documents', 'search_reference_images', 'renamed_upload', 'translations', 'secret_code'] as $column) {
            $table->text($column)->nullable();
        }
    });
    FixtureUser::create(['allowed' => true]);

    return;
}

$file = realpath(public_path().parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$assetTypes = ['js' => 'application/javascript', 'css' => 'text/css', 'woff2' => 'font/woff2'];
if ($file && is_file($file) && str_starts_with($file, public_path().'/') && isset($assetTypes[pathinfo($file, PATHINFO_EXTENSION)])) {
    header('Content-Type: '.$assetTypes[pathinfo($file, PATHINFO_EXTENSION)]);
    readfile($file);

    return;
}

Gate::policy(Entry::class, EntryPolicy::class);
$user = FixtureUser::firstOrFail();
$user->name = 'Fixture admin';
Auth::setUser($user);
AssistantAgent::fake([
    new ToolCall('draft', 'prepare_change', ['resource' => 'entries', 'operation' => 'create', 'changes' => [['field' => 'name', 'value' => 'Cloud preview']]]),
    'Ready.',
])->preventStrayPrompts();

$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
