<?php

namespace Alareqi\FilamentAiAssistant\Tests;

use Alareqi\FilamentAiAssistant\ActionProposalStore;
use Alareqi\FilamentAiAssistant\AssistantActivity;
use Alareqi\FilamentAiAssistant\AssistantAgent;
use Alareqi\FilamentAiAssistant\AssistantChat;
use Alareqi\FilamentAiAssistant\AssistantTool;
use Alareqi\FilamentAiAssistant\AttachmentTray;
use Alareqi\FilamentAiAssistant\ConfirmedActionIntegration;
use Alareqi\FilamentAiAssistant\ConfirmedSaveIntegration;
use Alareqi\FilamentAiAssistant\ConversationStore;
use Alareqi\FilamentAiAssistant\CurrentRecordContext;
use Alareqi\FilamentAiAssistant\DraftAttachments;
use Alareqi\FilamentAiAssistant\DraftStore;
use Alareqi\FilamentAiAssistant\FilamentAiAssistantPlugin;
use Alareqi\FilamentAiAssistant\FilamentAiAssistantServiceProvider;
use Alareqi\FilamentAiAssistant\ResourceRegistry;
use Alareqi\FilamentAiAssistant\TokenBudget;
use Alareqi\FilamentAiAssistant\ToolRestrictionPage;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ActionsServiceProvider;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\QueryBuilder\QueryBuilderServiceProvider;
use Filament\Resources\Events\RecordCreated;
use Filament\Resources\Events\RecordUpdated;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as StorageSchema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration as TemporaryStorage;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AssistantPackageTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            SchemasServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            QueryBuilderServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            AiServiceProvider::class,
            FilamentAiAssistantServiceProvider::class,
            FixturePanelProvider::class,
        ];
    }

    public function ignorePackageDiscoveriesFrom(): array
    {
        return [];
    }

    protected function defineEnvironment($app): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)),
            'database.default' => 'testing',
            'database.connections.testing.foreign_key_constraints' => true,
            'auth.providers.users.model' => FixtureUser::class,
            'session.driver' => 'array',
            'cache.default' => 'array',
            'ai.providers.gemini.key' => 'fake-key',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();

        StorageSchema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->boolean('allowed');
        });
        StorageSchema::create('entries', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('code')->nullable();
            $table->json('translations')->nullable();
            $table->string('secret_code')->nullable();
            $table->string('main_image')->nullable();
            $table->string('renamed_upload')->nullable();
            $table->json('gallery')->nullable();
            $table->json('documents')->nullable();
            $table->json('search_reference_images')->nullable();
            $table->decimal('price', 10, 2)->nullable();
            $table->boolean('published')->default(false);
        });

        StorageSchema::create('fixture_categories', function (Blueprint $table): void {
            $table->id();
            $table->json('name');
        });
        StorageSchema::create('fixture_brands', function (Blueprint $table): void {
            $table->id();
            $table->json('name');
            $table->unsignedBigInteger('category_id');
            $table->boolean('active')->default(true);
        });
        Gate::policy(Entry::class, EntryPolicy::class);
        Gate::define('view', fn (FixtureUser $user, Model $record): bool => config('assistant-test.denied-brand') !== $record->getKey()
            || ! $record instanceof FixtureBrand);
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Filament::setCurrentPanel(Filament::getPanel('package-test'));
        Filament::bootCurrentPanel();
    }

    private function relationshipTools(): array
    {
        config(['assistant-test.relationships' => true, 'assistant-test.uploads' => true, 'assistant-test.reference-editor' => true]);
        FilamentAiAssistantPlugin::current()
            ->relationshipSelectionFor(EntryResource::class, 'category_id', fn (string $name): Builder => FixtureCategory::query()->where(fn (Builder $query) => $query->where('name->ar', $name)->orWhere('name->en', $name)))
            ->relationshipSelectionFor(EntryResource::class, 'brand_id', fn (string $name): Builder => FixtureBrand::query()->where(fn (Builder $query) => $query->where('name->ar', $name)->orWhere('name->en', $name)), dependsOn: ['category_id'])
            ->confirmSavesFor(EntryResource::class, FixtureConfirmedSave::class);

        return collect(app(AssistantAgent::class)->tools())->keyBy(fn ($tool) => $tool->name())->all();
    }

    private function callFormTool(array $tools, string $tool, array $args = []): array
    {
        return json_decode($tools[$tool]->handle(new ToolRequest(['resource' => 'entries', 'operation' => 'create', ...$args])), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_form_tools_describe_upload_routes_and_stage_dependent_relationships_with_an_image(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['livewire.temporary_file_upload.disk' => 'local']);
        $tools = $this->relationshipTools();
        $categories = FixtureCategory::create(['name' => ['ar' => 'عطور', 'en' => 'Perfumes']]);
        $other = FixtureCategory::create(['name' => ['ar' => 'بخور', 'en' => 'Incense']]);
        FixtureBrand::create(['name' => ['ar' => 'ندى', 'en' => 'Nada'], 'category_id' => $other->id]);
        $brand = FixtureBrand::create(['name' => ['ar' => 'ندى', 'en' => 'Nada'], 'category_id' => $categories->id]);

        $fields = array_column($this->callFormTool($tools, 'describe_form')['fields'], null, 'key');
        $this->assertSame('relationship_name', $fields['category_id']['type']);
        $this->assertSame(['category_id'], $fields['brand_id']['depends_on']);
        $this->assertSame('draft_attachments', $fields['main_image']['upload_via']);
        $this->assertSame('draft_attachments', $fields['gallery']['upload_via']);
        $this->assertSame('native_review_form', $fields['search_reference_images']['upload_via']);
        $this->assertArrayNotHasKey('current', $fields['search_reference_images']);
        $this->assertArrayNotHasKey('protected_upload', $fields);
        $this->assertArrayNotHasKey('secret_code', $fields);

        $this->assertTrue($this->callFormTool($tools, 'prepare_change', ['changes' => [
            ['field' => 'brand_id', 'value' => 'Nada'],
            ['field' => 'name', 'value' => 'عطر الندى'],
            ['field' => 'category_id', 'value' => 'عطور'],
        ]])['prepared']);
        $drafts = session()->get('filament-ai-assistant.drafts');
        $id = array_key_first($drafts);
        $this->assertArrayNotHasKey('confirmation', $drafts[$id]);
        $this->assertDatabaseCount('entries', 0);
        $url = Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $id]);
        $response = $this->post($url, ['attachments' => ['main_image' => [$this->png('cover.png')]]])->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);

        $page = Livewire::withQueryParams($params)->test(CreateEntry::class);
        $this->assertEquals($categories->id, $page->get('data.category_id'));
        $this->assertEquals($brand->id, $page->get('data.brand_id'));
        $this->assertSame('cover.png', array_values($page->get('data.main_image'))[0]->getClientOriginalName());
        $this->assertDatabaseCount('entries', 0);
        $page->call('create')->assertHasNoFormErrors();
        $entry = Entry::sole();
        $this->assertEquals($brand->id, $entry->brand_id);
        $this->assertEquals($categories->id, $entry->category_id);
        Storage::disk('public')->assertExists($entry->main_image);
    }

    public function test_relationship_names_require_an_authorized_unambiguous_native_match_and_do_not_accept_ids(): void
    {
        $tools = $this->relationshipTools();
        $category = FixtureCategory::create(['name' => ['ar' => 'عطور', 'en' => 'Perfumes']]);
        $data = ['name' => ['ar' => 'ندى', 'en' => 'Nada'], 'category_id' => $category->id];
        $first = FixtureBrand::create($data);
        $duplicate = FixtureBrand::create($data);
        FixtureBrand::create([...$data, 'active' => false]);
        $prepare = fn (string $name): array => $this->callFormTool($tools, 'prepare_change', ['changes' => [
            ['field' => 'category_id', 'value' => 'Perfumes'], ['field' => 'brand_id', 'value' => $name],
        ]]);

        $this->assertSame('relationship_unavailable', $prepare((string) $first->id)['code']);
        $this->assertSame('relationship_ambiguous', $prepare('ندى')['code']);
        $this->assertSame([], session()->get('filament-ai-assistant.drafts', []));
        config(['assistant-test.denied-brand' => $duplicate->id]);
        $this->assertTrue($prepare('ندى')['prepared']);
        $id = array_key_first(session()->get('filament-ai-assistant.drafts'));
        config(['assistant-test.denied-brand' => $first->id]);
        Livewire::withQueryParams(['assistantDraft' => $id])->test(CreateEntry::class)->assertStatus(409);
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_changing_category_on_edit_does_not_silently_keep_or_clear_a_brand(): void
    {
        $tools = $this->relationshipTools();
        $category = FixtureCategory::create(['name' => ['en' => 'Perfumes']]);
        $different = FixtureCategory::create(['name' => ['en' => 'Incense']]);
        $brand = FixtureBrand::create(['name' => ['en' => 'Nada'], 'category_id' => $category->id]);
        $entry = Entry::create(['name' => 'Existing', 'category_id' => $category->id, 'brand_id' => $brand->id]);
        $prepare = fn (array $changes): array => $this->callFormTool($tools, 'prepare_change', [
            'operation' => 'edit', 'record_id' => (string) $entry->id, 'changes' => $changes,
        ]);
        $change = ['field' => 'category_id', 'value' => 'Incense'];
        $this->assertSame('relationship_dependent', $prepare([$change])['code']);
        $this->assertSame('relationship_unavailable', $prepare([$change, ['field' => 'brand_id', 'value' => 'Nada']])['code']);
        $this->assertTrue($prepare([$change, ['field' => 'brand_id', 'value' => null]])['prepared']);
        $id = array_key_first(session()->get('filament-ai-assistant.drafts'));
        Livewire::withQueryParams(['assistantDraft' => $id])->test(EditEntry::class, ['record' => $entry->getRouteKey()])
            ->assertSet('data.category_id', (string) $different->id)->assertSet('data.brand_id', null);
        $this->assertEquals($brand->id, $entry->fresh()->brand_id);
    }

    public function test_tool_denial_applies_to_chat_and_previously_exposed_handles(): void
    {
        $plugin = FilamentAiAssistantPlugin::current();
        $tool = new AssistantTool('cutoff', 'Shipping cutoff', fn () => [], fn () => ['hour' => 12]);
        $plugin->tool($tool, fn () => true)
            ->tool(new AssistantTool('entry_info', 'Entry info', fn () => [], fn () => []), fn () => true, EntryResource::class)
            ->withToolRestrictions(fn () => ['staff'], fn () => ['staff'], fn () => true);
        AssistantAgent::fake(['Ready.'])->preventStrayPrompts();
        Livewire::test(AssistantChat::class)->set('message', 'Which tools?')->call('send')->assertHasNoErrors();
        AssistantAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $tools = collect($prompt->agent->tools())->keyBy(fn ($tool) => $tool->name());
            $this->assertFalse($tools->has('entry_info'));
            $this->assertSame('{"hour":12}', $tools['cutoff']->handle(new ToolRequest));
            $page = Livewire::test(ToolRestrictionPage::class);
            $page->set('role', 'staff')->call('setDenied', 'cutoff', true)->assertHasNoErrors();
            $this->assertFalse(collect($prompt->agent->tools())->contains(fn ($tool) => $tool->name() === 'cutoff'));
            try {
                $tools['cutoff']->handle(new ToolRequest);
                $this->fail('A held tool must recheck role denials.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            Filament::setTenant(Entry::query()->create(['name' => 'tenant']));
            $this->assertFalse(FilamentAiAssistantPlugin::current()->restrictsTool('cutoff'));
            Filament::setTenant(null);

            return true;
        });
    }

    public function test_pending_draft_respects_revocation_and_denials_are_panel_local(): void
    {
        $plugin = FilamentAiAssistantPlugin::current()->withToolRestrictions(fn () => ['staff'], fn () => ['staff'], fn () => true);
        $draft = app(DraftStore::class)->prepare('entries', 'create', null, [['field' => 'name', 'value' => 'Pending']]);
        Livewire::test(ToolRestrictionPage::class)->set('role', 'staff')->call('setDenied', 'prepare_change', true);
        Livewire::withQueryParams(['assistantDraft' => $draft['id']])->test(CreateEntry::class)->assertForbidden();
        $this->assertDatabaseCount('entries', 0);
        Filament::setCurrentPanel(Panel::make()->id('another')->plugin(FilamentAiAssistantPlugin::make()
            ->withToolRestrictions(fn () => ['staff'], fn () => ['staff'], fn () => false)));
        $this->assertFalse(FilamentAiAssistantPlugin::current()->restrictsTool('prepare_change'));
        $this->assertFalse(ToolRestrictionPage::canAccess());
    }

    public function test_browser_dictation_is_opt_in_and_preserves_the_typed_composer(): void
    {
        Livewire::test(AssistantChat::class)->assertDontSee('Start dictation')->assertSeeHtml('wire:model="message"');
        config(['filament-ai-assistant.browser_dictation' => true, 'filament-ai-assistant.browser_dictation_locale' => 'ar-SA']);
        Livewire::test(AssistantChat::class)
            ->assertSee('Start dictation')->assertSee('Stop dictation')
            ->assertSee('Your browser may send microphone audio to its speech provider.')
            ->assertSee('ar-SA', false)->assertDontSee('Dictation language')
            ->assertSeeInOrder(['class="fia-input"', 'class="fia-message-field"', 'wire:model="message"', 'class="fia-transcript-mirror"', 'x-text="displayText($wire.message)"', 'class="fia-mic"', 'class="fia-send"'], false)
            ->assertSeeHtml('x-on:livewire:navigating.document="cancel()"')
            ->assertSeeHtml('x-on:fia-stop-dictation.window="cancel()"')
            ->assertSeeHtml('x-on:pagehide.window="cancel()"')
            ->set('message', 'Typed draft')->assertSet('message', 'Typed draft')->assertSet('history', []);
    }

    public function test_it_discovers_read_and_write_capabilities_from_the_current_panel(): void
    {
        $catalog = collect(app(ResourceRegistry::class)->catalog())->keyBy('id');

        $this->assertTrue($catalog['entries']['create']);
        $this->assertTrue($catalog['entries']['edit']);
        $this->assertFalse($catalog['read-only-entries']['create']);
        $this->assertFalse($catalog['read-only-entries']['edit']);

        $this->actingAs(FixtureUser::query()->create(['allowed' => false]));
        Livewire::test(AssistantChat::class)->assertForbidden();
    }

    public function test_chat_uses_the_instructions_configured_by_the_host(): void
    {
        $instructions = "Use the store's terminology.\nReply concisely.";
        config(['filament-ai-assistant.instructions' => $instructions]);
        AssistantAgent::fake(['Ready.'])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'What can you do?')
            ->call('send')
            ->assertHasNoErrors();

        AssistantAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent->instructions() === $instructions);
    }

    public function test_chat_uses_the_default_instructions_without_an_override(): void
    {
        $instructions = app(AssistantAgent::class)->instructions();

        $this->assertStringContainsString('Respond in the language of the user', $instructions);
        $this->assertStringContainsString('A draft is not a saved change.', $instructions);
    }

    public function test_list_records_pages_only_viewable_records_without_an_attached_selection(): void
    {
        Entry::query()->create(['name' => 'First']);
        $hidden = Entry::query()->create(['name' => 'Policy denied']);
        Entry::query()->create(['name' => 'Second']);
        Entry::query()->create(['name' => 'Third']);
        config(['assistant-test.view_denied' => $hidden->id]);
        $agent = new AssistantAgent(app(ResourceRegistry::class), app(DraftStore::class),
            currentList: ['resource' => 'entries', 'label' => 'Entries']);
        $tool = collect($agent->tools())->first(fn ($tool): bool => $tool->name() === 'list_records');

        $first = json_decode($tool->handle(new ToolRequest(['limit' => 2])), true);
        $second = json_decode($tool->handle(new ToolRequest(['limit' => 2, 'page' => $first['next_page']])), true);

        $this->assertSame(['First', 'Second'], array_column($first['records'], 'label'));
        $this->assertSame(2, $first['next_page']);
        $this->assertSame(['Third'], array_column($second['records'], 'label'));
        $this->assertNull($second['next_page']);
        $this->assertFalse($second['has_more']);
        $this->assertNull($agent->recordChoice());
        $this->assertArrayHasKey('error', json_decode($tool->handle(new ToolRequest(['resource' => 'users'])), true));
    }

    #[DataProvider('nonExactIntegerRecordIds')]
    public function test_a_targeted_list_rejects_non_exact_integer_record_ids(string $recordId): void
    {
        $entry = Entry::query()->create(['id' => 1, 'name' => 'Requested entry']);
        $registry = app(ResourceRegistry::class);

        $this->assertSame(['1'], array_column($registry->listRecords('entries', 1, 1, (string) $entry->id)['records'], 'id'));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage(__('filament-ai-assistant::assistant.errors.record_missing'));

        $registry->listRecords('entries', 1, 1, $recordId);
    }

    /** @return array<string, array{string}> */
    public static function nonExactIntegerRecordIds(): array
    {
        return [
            'trailing characters' => ['1x'],
            'decimal' => ['1.0'],
            'scientific notation' => ['1e0'],
            'leading zero' => ['01'],
            'out of range' => [(string) PHP_INT_MAX.'0'],
        ];
    }

    public function test_daily_token_budget_warns_once_near_the_limit_and_blocks_new_chats_until_the_next_day(): void
    {
        config(['filament-ai-assistant.token_budget' => ['daily_budget' => '100', 'warn_at_percentage' => '75']]);
        $this->travelTo(now()->startOfMonth()->addHours(10));
        AssistantAgent::fake([
            new TextResponse('First response.', new TextUsage(57, 20, cacheReadInputTokens: 10, reasoningTokens: 5), new Meta),
            new TextResponse('Second response.', new TextUsage(20, 12), new Meta),
            new TextResponse('Budget reset.', new TextUsage(2, 1), new Meta),
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->assertDontSee('Daily AI budget')
            ->set('message', 'First request')->call('send')->assertHasNoErrors()
            ->assertSee('77 of 100 tokens used')
            ->set('message', 'Second request')->call('send')->assertHasNoErrors()
            ->assertSee('109 of 100 tokens');

        $chat->call('clearChat')->set('message', 'Blocked request')->call('send')
            ->assertHasErrors('message')->assertSee('Daily AI budget reached');
        AssistantAgent::assertNotPrompted('Blocked request');
        $this->assertDatabaseHas('filament_ai_assistant_token_usage', ['usage_date' => today()->toDateString(), 'tokens' => 109]);

        $this->travel(1)->day();
        $chat->set('message', 'Next day request')->call('send')->assertHasNoErrors()->assertSee('Budget reset.');
        $this->assertDatabaseHas('filament_ai_assistant_token_usage', ['usage_date' => today()->toDateString(), 'tokens' => 3]);
    }

    public function test_monthly_budget_rolls_up_daily_usage_and_the_panel_can_override_the_config(): void
    {
        config(['filament-ai-assistant.token_budget.daily_budget' => 1]);
        FilamentAiAssistantPlugin::current()->tokenBudget(daily: 60, monthly: 100, warnAtPercentage: 90);
        $this->travelTo(now()->startOfMonth()->addHours(10));
        AssistantAgent::fake([
            new TextResponse('First day.', new TextUsage(25, 25), new Meta),
            new TextResponse('Next day.', new TextUsage(45, 10), new Meta),
            new TextResponse('New month.', new TextUsage(25, 20), new Meta),
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)->set('message', 'First day')->call('send')->assertHasNoErrors();
        $this->travel(1)->day();
        $chat->set('message', 'Next day')->call('send')->assertHasNoErrors()->assertSee('Monthly AI budget reached (105 of 100 tokens)');
        $chat->set('message', 'Monthly blocked')->call('send')->assertHasErrors('message');
        AssistantAgent::assertNotPrompted('Monthly blocked');

        $this->travelTo(now()->addMonthNoOverflow()->startOfMonth());
        $chat->set('message', 'New month')->call('send')->assertHasNoErrors()->assertSee('New month.');
    }

    public function test_token_budget_keeps_reported_usage_from_a_failed_turn_and_blocks_only_its_admin(): void
    {
        FilamentAiAssistantPlugin::current()->tokenBudget(daily: 100);
        $scope = FilamentAiAssistantPlugin::current()->chatScope();
        $budget = app(TokenBudget::class);

        try {
            $budget->run($scope, function (\Closure $record): never {
                $record(100);

                throw new \RuntimeException('Simulated provider failure after a completed step');
            });
            $this->fail('The simulated provider error should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated provider failure after a completed step', $exception->getMessage());
        }

        $this->assertStringContainsString('Daily AI budget reached', $budget->notice($scope));
        AssistantAgent::fake([new TextResponse('Other admin response.', new TextUsage(2, 2), new Meta)])->preventStrayPrompts();
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Livewire::test(AssistantChat::class)->set('message', 'Other admin request')->call('send')
            ->assertHasNoErrors()->assertSee('Other admin response.');
    }

    public function test_budget_admission_does_not_send_a_second_request_for_the_same_scope_while_one_is_running(): void
    {
        FilamentAiAssistantPlugin::current()->tokenBudget(daily: 100);
        $scope = FilamentAiAssistantPlugin::current()->chatScope();
        $lock = Cache::lock('filament-ai-assistant:token-budget:'.$scope, 180);
        $this->assertTrue($lock->get());
        AssistantAgent::fake()->preventStrayPrompts();

        try {
            Livewire::test(AssistantChat::class)->set('message', 'Do not send concurrently')->call('send')
                ->assertHasErrors('message')->assertSee('The assistant is answering another message.');
            AssistantAgent::assertNeverPrompted();
        } finally {
            $lock->release();
        }
    }

    public function test_aggregate_counts_across_pages_and_excludes_records_denied_by_the_policy(): void
    {
        Entry::query()->insert(array_fill(0, 252, ['name' => 'Visible record']));
        $hidden = Entry::query()->create(['name' => 'Hidden record']);
        config(['assistant-test.view_denied' => $hidden->id]);
        $agent = new AssistantAgent(app(ResourceRegistry::class), app(DraftStore::class),
            currentList: ['resource' => 'entries', 'label' => 'Entries'],
            selection: ['resource' => 'entries', 'label' => 'Entries', 'records' => [
                ['id' => '1', 'label' => 'Visible record'],
                ['id' => (string) $hidden->id, 'label' => 'Hidden record'],
            ]]);
        $tool = collect($agent->tools())->first(fn ($tool): bool => $tool->name() === 'aggregate_records');

        $this->assertSame(252, json_decode($tool->handle(new ToolRequest(['operation' => 'count'])), true)['value']);
        $this->assertSame(1, json_decode($tool->handle(new ToolRequest(['operation' => 'count', 'scope' => 'selection'])), true)['value']);
    }

    public function test_aggregate_rejects_resources_and_fields_outside_its_allowed_scope(): void
    {
        $tool = collect(app(AssistantAgent::class)->tools())->first(fn ($tool): bool => $tool->name() === 'aggregate_records');
        $requests = [
            ['resource' => 'users', 'operation' => 'count'],
            ['resource' => 'entries', 'operation' => 'sum', 'field' => 'secret_code'],
            ['resource' => 'entries', 'operation' => 'count', 'group_by' => 'secret_code'],
            ['resource' => 'entries', 'operation' => 'count', 'filters' => [['field' => 'published', 'values' => ['unknown']]]],
            ['resource' => 'entries', 'operation' => 'count', 'scope' => 'selection'],
        ];

        foreach ($requests as $request) {
            $this->assertArrayHasKey('error', json_decode($tool->handle(new ToolRequest($request)), true));
        }
    }

    public function test_aggregate_numeric_operations_keep_decimal_values_and_skip_empty_fields(): void
    {
        Entry::query()->create(['name' => 'Small', 'price' => '10.10', 'published' => true]);
        Entry::query()->create(['name' => 'Large', 'price' => '20.21', 'published' => true]);
        Entry::query()->create(['name' => 'Missing price', 'published' => true]);
        Entry::query()->create(['name' => 'Excluded', 'price' => '100.99']);
        $tool = collect(app(AssistantAgent::class)->tools())->first(fn ($tool): bool => $tool->name() === 'aggregate_records');

        foreach (['sum' => '30.31', 'avg' => '15.16', 'min' => '10.10', 'max' => '20.21'] as $operation => $expected) {
            $result = json_decode($tool->handle(new ToolRequest([
                'resource' => 'entries', 'operation' => $operation, 'field' => 'price',
                'filters' => [['field' => 'published', 'values' => ['1']]],
            ])), true);

            $this->assertSame($expected, $result['value']);
            $this->assertSame(3, $result['records']);
            $this->assertSame(2, $result['samples']);
        }
    }

    public function test_grouped_numeric_tools_apply_filters_and_record_policy_to_native_categories(): void
    {
        StorageSchema::table('entries', function (Blueprint $table): void {
            $table->integer('tenant_id')->default(1);
            $table->timestamp('created_at')->nullable();
        });
        Entry::addGlobalScope('tenant', fn ($query) => $query->where('tenant_id', 1));
        Entry::query()->create(['name' => 'First', 'code' => 'x', 'price' => '10.10', 'published' => true]);
        Entry::query()->create(['name' => 'Second', 'code' => 'y', 'price' => '20.21', 'published' => true]);
        Entry::query()->create(['name' => 'Missing price', 'code' => 'z', 'published' => true]);
        Entry::query()->create(['name' => 'No code or price', 'published' => true]);
        Entry::query()->create(['name' => 'Unpublished', 'price' => '900.00']);
        $hidden = Entry::query()->create(['name' => 'Denied', 'price' => '999.00', 'published' => true]);
        config(['assistant-test.view_denied' => $hidden->id]);
        Entry::query()->update(['created_at' => now()]);
        Entry::query()->create(['name' => 'Last month', 'price' => 700, 'published' => true, 'created_at' => now()->startOfMonth()->subDay()]);
        Entry::query()->create(['name' => 'Other tenant', 'price' => 800, 'published' => true, 'created_at' => now(), 'tenant_id' => 2]);
        $tool = collect(app(AssistantAgent::class)->tools())->first(fn ($tool): bool => $tool->name() === 'aggregate_records');
        $args = ['resource' => 'entries', 'group_by' => 'code', 'period' => 'this_month', 'filters' => [['field' => 'published', 'values' => ['1']]]];

        foreach (['sum' => '30.31', 'avg' => '15.16'] as $operation => $expected) {
            $result = json_decode($tool->handle(new ToolRequest([...$args, 'operation' => $operation, 'field' => 'price'])), true);
            $this->assertSame($expected, $result['value']);
            $this->assertSame(4, $result['records']);
            $this->assertSame(2, $result['samples']);
            $this->assertSame([
                ['label' => 'Has a code', 'count' => 3, 'samples' => 2, 'value' => $expected],
                ['label' => 'Missing code', 'count' => 1, 'samples' => 0, 'value' => null],
            ], $result['groups']);
        }

        $count = json_decode($tool->handle(new ToolRequest([...$args, 'operation' => 'count'])), true);
        $this->assertSame([['label' => 'Has a code', 'count' => 3], ['label' => 'Missing code', 'count' => 1]], $count['groups']);
    }

    public function test_configured_groups_combine_unknown_categories_and_keep_zero_distinct_from_missing(): void
    {
        FilamentAiAssistantPlugin::current()->aggregatesFor(EntryResource::class,
            fields: ['price' => ['label' => 'Price']],
            categories: ['code' => ['label' => 'Service', 'options' => ['a' => 'Standard', 'b' => 'Unused']]],
        );
        foreach ([['a', 0], ['x', 3], ['y', 9], ['y', null]] as [$code, $price]) {
            Entry::query()->create(['name' => 'Entry', 'code' => $code, 'price' => $price]);
        }
        $tool = collect(app(AssistantAgent::class)->tools())->first(fn ($tool): bool => $tool->name() === 'aggregate_records');
        foreach (['sum' => '12.00', 'avg' => '6.00'] as $operation => $other) {
            $args = ['resource' => 'entries', 'operation' => $operation, 'field' => 'price', 'group_by' => 'code'];
            $result = json_decode($tool->handle(new ToolRequest($args)), true);
            $this->assertSame([
                ['label' => 'Standard', 'count' => 1, 'samples' => 1, 'value' => '0.00'],
                ['label' => 'Unused', 'count' => 0, 'samples' => 0, 'value' => null],
                ['label' => __('filament-ai-assistant::assistant.aggregates.other'), 'count' => 3, 'samples' => 2, 'value' => $other],
            ], $result['groups']);
        }
    }

    public function test_aggregate_discovery_runs_the_native_filter_rules_and_omits_hidden_filters(): void
    {
        Entry::query()->create(['name' => 'Visible code', 'code' => 'sample']);
        Entry::query()->create(['name' => 'Missing code']);
        $tools = collect(app(AssistantAgent::class)->tools())->keyBy(fn ($tool): string => $tool->name());
        $description = json_decode($tools['describe_aggregates']->handle(new ToolRequest(['resource' => 'entries'])), true);
        $result = json_decode($tools['aggregate_records']->handle(new ToolRequest([
            'resource' => 'entries', 'operation' => 'count', 'filters' => [['field' => 'code', 'values' => ['1']]],
        ])), true);

        $this->assertArrayNotHasKey('secret_code', $description['categories']);
        $this->assertSame(['1' => 'Has a code', '0' => 'Missing code'], $description['categories']['code']['options']);
        $this->assertSame(1, $result['value']);
        $this->assertSame([['field' => 'Code availability', 'values' => ['Has a code']]], $result['filters']);
    }

    public function test_the_chat_gives_the_agent_the_authorized_current_record_for_this_message(): void
    {
        $entry = Entry::query()->create(['name' => 'Current entry', 'secret_code' => 'private']);
        $token = app(CurrentRecordContext::class)->issue(EntryResource::class, $entry)['token'];
        AssistantAgent::fake(['Ready.', 'Ready.'])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Help me edit this record')
            ->call('send', $token)
            ->assertHasNoErrors();

        AssistantAgent::assertPrompted(function (AgentPrompt $prompt) use ($entry): bool {
            $tool = collect($prompt->agent->tools())->first(fn ($tool): bool => $tool->name() === 'current_record');
            $record = $tool ? json_decode($tool->handle(new ToolRequest), true)['record'] : null;

            return $prompt->contains('this record') && $record === [
                'resource' => 'entries',
                'record_id' => (string) $entry->id,
                'resource_label' => 'entry',
                'record_label' => 'Current entry',
                'can_edit' => true,
            ];
        });

        $chat->set('message', 'This page has no record')->call('send')->assertHasNoErrors();
        AssistantAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('no record')
            && ! collect($prompt->agent->tools())->contains(fn ($tool): bool => $tool->name() === 'current_record'));
    }

    public function test_the_chat_rejects_tampered_context_and_context_from_another_admin(): void
    {
        $entry = Entry::query()->create(['name' => 'Current entry']);
        $token = app(CurrentRecordContext::class)->issue(EntryResource::class, $entry)['token'];
        AssistantAgent::fake()->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Edit this record')
            ->call('send', 'tampered-'.$token)
            ->assertHasErrors('message');

        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Livewire::test(AssistantChat::class)
            ->set('message', 'Edit this record')
            ->call('send', $token)
            ->assertHasErrors('message');

        AssistantAgent::assertNeverPrompted();
    }

    public function test_record_context_is_rechecked_when_resource_access_changes(): void
    {
        $entry = Entry::query()->create(['name' => 'Current entry']);
        $token = app(CurrentRecordContext::class)->issue(EntryResource::class, $entry)['token'];
        FilamentAiAssistantPlugin::current()->allowResourceUsing(fn (string $resource): bool => $resource !== EntryResource::class);
        AssistantAgent::fake()->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Edit this record')
            ->call('send', $token)
            ->assertSee('This record is no longer available.')
            ->assertHasErrors('message');

        AssistantAgent::assertNeverPrompted();
    }

    public function test_chat_rejects_a_list_token_when_the_resource_is_no_longer_allowed_or_the_admin_changes(): void
    {
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        $originalAdmin = Filament::auth()->user();
        AssistantAgent::fake()->preventStrayPrompts();

        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Livewire::test(AssistantChat::class)
            ->set('message', 'Find an entry')
            ->call('send', null, $token)
            ->assertHasErrors('message');

        $this->actingAs($originalAdmin);
        FilamentAiAssistantPlugin::current()->allowResourceUsing(fn (string $resource): bool => $resource !== EntryResource::class);
        Livewire::test(AssistantChat::class)
            ->set('message', 'Find an entry')
            ->call('send', null, $token)
            ->assertSee('This list is no longer available.')
            ->assertHasErrors('message');

        AssistantAgent::assertNeverPrompted();
    }

    public function test_a_panel_can_replace_the_default_quick_prompts_without_sending_a_message(): void
    {
        FilamentAiAssistantPlugin::current()->quickPrompts(fn (): array => [
            ['label' => 'Check inventory', 'prompt' => 'Help me check product inventory.'],
        ]);
        AssistantAgent::fake()->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->assertSee('Check inventory')
            ->assertSee('Help me check product inventory.')
            ->assertDontSee('What can I manage here?')
            ->assertSet('message', '');

        AssistantAgent::assertNeverPrompted();
    }

    public function test_each_panel_can_override_the_assistant_instructions(): void
    {
        config(['filament-ai-assistant.instructions' => 'Use the shared instructions.']);
        $defaultPanel = Filament::getPanel('package-test');
        $catalogPanel = Panel::make()->id('catalog-test')
            ->plugin(FilamentAiAssistantPlugin::make()
                ->authorizeUsing(fn (FixtureUser $user): bool => $user->allowed)
                ->instructions('Help with the catalog.'));
        $supportPanel = Panel::make()->id('support-test')
            ->plugin(FilamentAiAssistantPlugin::make()
                ->authorizeUsing(fn (FixtureUser $user): bool => $user->allowed)
                ->instructions(fn (): string => 'Help with customer support.'));
        AssistantAgent::fake(['Ready.', 'Ready.', 'Ready.'])->preventStrayPrompts();

        foreach ([
            [$catalogPanel, 'Help with the catalog.'],
            [$supportPanel, 'Help with customer support.'],
            [$defaultPanel, 'Use the shared instructions.'],
        ] as [$panel, $instructions]) {
            Filament::setCurrentPanel($panel);
            $question = 'What can you do on '.$panel->getId().'?';

            Livewire::test(AssistantChat::class)
                ->set('message', $question)
                ->call('send')
                ->assertHasNoErrors();

            AssistantAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains($question)
                && $prompt->agent->instructions() === $instructions);
        }
    }

    public function test_panels_can_enable_or_disable_live_progress_independently_of_the_default(): void
    {
        $defaultPanel = Filament::getCurrentPanel();
        $enabledPanel = Panel::make()->id('progress-enabled')
            ->plugin(FilamentAiAssistantPlugin::make()
                ->authorizeUsing(fn (FixtureUser $user): bool => $user->allowed)
                ->liveProgress());
        $disabledPanel = Panel::make()->id('progress-disabled')
            ->plugin(FilamentAiAssistantPlugin::make()
                ->authorizeUsing(fn (FixtureUser $user): bool => $user->allowed)
                ->liveProgress(fn (): bool => false));

        config(['filament-ai-assistant.live_progress' => false]);
        Filament::setCurrentPanel($defaultPanel);
        Livewire::test(AssistantChat::class)->assertDontSeeHtml('wire:stream="fia-progress"');

        Filament::setCurrentPanel($enabledPanel);
        Livewire::test(AssistantChat::class)->assertSeeHtml('wire:stream="fia-progress"');

        config(['filament-ai-assistant.live_progress' => true]);
        Filament::setCurrentPanel($disabledPanel);
        Livewire::test(AssistantChat::class)
            ->assertDontSeeHtml('wire:stream="fia-progress"')
            ->assertSee('Preparing a response…');

        Filament::setCurrentPanel($defaultPanel);
        Livewire::test(AssistantChat::class)->assertSeeHtml('wire:stream="fia-progress"');
    }

    public function test_wrong_form_resource_is_not_shown_as_a_permission_denial(): void
    {
        AssistantAgent::fake([
            new ToolCall('describe', 'describe_form', ['resource' => 'products-not-an-id', 'operation' => 'create']),
            'You do not have permission to create records.',
        ])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)->set('message', 'Draft a new product')
            ->call('send')->assertHasNoErrors()->assertSet('draft', null)
            ->assertSee('I couldn’t identify the requested resource')
            ->assertDontSee('You do not have permission to create records.');
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_form_tools_recover_with_the_authorized_canonical_resource(): void
    {
        $agent = new AssistantAgent(app(ResourceRegistry::class), app(DraftStore::class));
        $tools = collect($agent->tools())->keyBy(fn ($tool) => $tool->name());
        $bad = json_decode($tools['describe_form']->handle(new ToolRequest([
            'resource' => 'products-not-an-id', 'operation' => 'create',
        ])), true);
        $this->assertSame('resource_not_found', $bad['code']);
        $this->assertNotNull($agent->formIssue());

        $catalog = json_decode($tools['list_resources']->handle(new ToolRequest), true);
        $this->assertContains('entries', array_column($catalog, 'id'));
        $good = json_decode($tools['prepare_change']->handle(new ToolRequest([
            'resource' => 'entries', 'operation' => 'create', 'changes' => [['field' => 'name', 'value' => 'Preview only']],
        ])), true);
        $this->assertTrue($good['prepared']);
        $this->assertNotNull($agent->draft());
        $this->assertNull($agent->formIssue());
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_form_resource_resolution_does_not_guess_or_expose_filtered_resources(): void
    {
        config(['assistant-test.ambiguous-resource-name' => true]);
        $agent = new AssistantAgent(app(ResourceRegistry::class), app(DraftStore::class), currentList: ['resource' => 'entries', 'label' => 'Entries']);
        $tool = collect($agent->tools())->first(fn ($tool) => $tool->name() === 'describe_form');
        $call = fn (array $args): array => json_decode($tool->handle(new ToolRequest(['operation' => 'create', ...$args])), true);

        $result = $call(['resource' => ' ENTRY ']);
        $this->assertSame('resource_ambiguous', $result['code']);
        $this->assertSame(['entries', 'read-only-entries'], array_column($result['candidates'], 'id'));
        $this->assertSame('resource_not_found', $call(['resource' => 'not-a-resource'])['code']);
        $this->assertArrayHasKey('fields', $call([]));

        FilamentAiAssistantPlugin::current()->allowResourceUsing(fn (string $resource) => $resource === EntryResource::class);
        $this->assertArrayHasKey('fields', $call(['resource' => ' ENTRY ']));
        $this->assertSame('resource_not_found', $call(['resource' => 'read-only-entries'])['code']);
    }

    public function test_form_tools_distinguish_policy_denial_from_form_error(): void
    {
        $agent = new AssistantAgent(app(ResourceRegistry::class), app(DraftStore::class));
        $tool = collect($agent->tools())->first(fn ($tool) => $tool->name() === 'describe_form');
        $call = fn (): array => json_decode($tool->handle(new ToolRequest(['resource' => 'entries', 'operation' => 'create'])), true);

        config(['assistant-test.native-form-failure' => true]);
        $this->assertSame('form_unavailable', $call()['code']);
        $this->assertStringNotContainsString('Private fixture', $agent->formIssue());

        Gate::before(fn ($user, string $ability) => $ability === 'create' ? false : null);
        $this->assertSame('permission_denied', $call()['code']);
        $this->assertNull($agent->draft());
    }

    public function test_chat_prepares_a_draft_and_the_unmodified_native_page_validates_and_saves_it(): void
    {
        $entry = Entry::query()->create(['name' => 'Before', 'secret_code' => 'do-not-expose']);
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'Before']),
            new ToolCall('describe', 'describe_form', ['resource' => 'entries', 'operation' => 'edit', 'record_id' => (string) $entry->id]),
            new ToolCall('prepare', 'prepare_change', [
                'resource' => 'entries',
                'operation' => 'edit',
                'record_id' => (string) $entry->id,
                'changes' => [['field' => 'name', 'value' => 'After']],
            ]),
            'Draft prepared',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Rename Before to After')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('Review draft');

        $draft = $chat->get('draft');
        $this->assertSame('Before', $entry->fresh()->name);
        $this->assertStringNotContainsString('do-not-expose', json_encode($draft));

        Livewire::test(AssistantChat::class)
            ->assertSee('Rename Before to After')
            ->assertSee('Review draft')
            ->assertSetStrict('draft', $draft);

        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(EditEntry::class, ['record' => $entry->id])
            ->assertFormSet(['name' => 'After'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('After', $entry->fresh()->name);
        $this->assertSame('do-not-expose', $entry->fresh()->secret_code);

        Livewire::test(AssistantChat::class)
            ->assertSee('Rename Before to After')
            ->assertDontSee('Open review form');
    }

    public function test_chat_pauses_when_a_draft_targets_ambiguous_search_results_then_resumes_for_the_chosen_record(): void
    {
        $first = Entry::query()->create(['name' => 'Shared name A']);
        $second = Entry::query()->create(['name' => 'Shared name B']);
        $other = Entry::query()->create(['name' => 'Unrelated']);
        $message = 'Rename Shared name to New name';
        $prepare = fn (Entry $entry): ToolCall => new ToolCall('prepare-'.$entry->id, 'prepare_change', [
            'resource' => 'entries',
            'operation' => 'edit',
            'record_id' => (string) $entry->id,
            'changes' => [['field' => 'name', 'value' => 'New name']],
        ]);

        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'Shared name']),
            $prepare($first),
            'Draft prepared',
            new ToolCall('chosen', 'current_record', []),
            $prepare($first),
            $prepare($second),
            'Draft prepared',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', $message)
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('Choose the correct record')
            ->assertSee('Shared name A')
            ->assertSee('Shared name B')
            ->assertDontSee('Unrelated')
            ->assertSet('draft', null);
        $choiceId = $chat->get('recordChoice')['id'];

        Livewire::test(AssistantChat::class)
            ->assertSee('Choose the correct record')
            ->call('chooseRecord', 'stale-choice', (string) $second->id)
            ->assertHasErrors('message')
            ->call('chooseRecord', $choiceId, (string) $other->id)
            ->assertHasErrors('message')
            ->set('message', 'Delete something else')
            ->call('send')
            ->assertSee('Choose a record or cancel')
            ->assertSet('draft', null)
            ->call('chooseRecord', $choiceId, (string) $second->id)
            ->assertHasNoErrors()
            ->assertSet('recordChoice', null)
            ->assertSee('Review draft')
            ->assertSee('Selected Shared name B')
            ->assertSeeHtml('/entries/'.$second->id.'/edit?assistantDraft=');

        AssistantAgent::assertPrompted(function (AgentPrompt $prompt) use ($message, $second): bool {
            $tool = collect($prompt->agent->tools())->first(fn ($tool): bool => $tool->name() === 'current_record');
            $record = $tool ? json_decode($tool->handle(new ToolRequest), true)['record'] : null;

            return $prompt->contains($message) && ($record['record_id'] ?? null) === (string) $second->id;
        });
        $this->assertSame('Shared name A', $first->fresh()->name);
        $this->assertSame('Shared name B', $second->fresh()->name);
    }

    public function test_chat_can_ask_a_record_question_and_cancel_it_if_resource_access_is_revoked(): void
    {
        Entry::query()->create(['name' => 'Shared name A']);
        $second = Entry::query()->create(['name' => 'Shared name B']);
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'Shared name']),
            new ToolCall('clarify', 'ask_record_choice', ['resource' => 'entries']),
            new ToolCall('delete', 'prepare_action', ['resource' => 'entries', 'operation' => 'delete', 'record_id' => (string) $second->id]),
            'Which one?',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Delete Shared name')
            ->call('send')
            ->assertSee('Choose the correct record')
            ->assertSet('draft', null);
        $choiceId = $chat->get('recordChoice')['id'];

        FilamentAiAssistantPlugin::current()->allowResourceUsing(fn (string $resource): bool => $resource !== EntryResource::class);

        $chat->call('chooseRecord', $choiceId, (string) $second->id)
            ->assertSee('This record is no longer available.')
            ->call('cancelRecordChoice', $choiceId)
            ->assertHasNoErrors()
            ->assertSet('recordChoice', null)
            ->assertSee('Request cancelled. No changes were made.');

        Livewire::test(AssistantChat::class)
            ->call('chooseRecord', $choiceId, (string) $second->id)
            ->assertHasErrors('message')
            ->assertSet('draft', null);
        $this->assertNotNull($second->fresh());
    }

    public function test_single_record_search_requests_the_choice_tool_for_multiple_matches(): void
    {
        Entry::query()->create(['name' => 'Shared name A']);
        Entry::query()->create(['name' => 'Shared name B']);
        $agent = app(AssistantAgent::class);
        $search = collect($agent->tools())->first(fn ($tool): bool => $tool->name() === 'search_records');

        $result = json_decode($search->handle(new ToolRequest([
            'resource' => 'entries', 'query' => 'Shared name', 'purpose' => 'single_record',
        ])), true);

        $this->assertSame([
            'name' => 'ask_record_choice',
            'arguments' => ['resource' => 'entries'],
        ], $result['next_tool']);
    }

    public function test_chat_shows_buttons_if_the_model_replies_in_text_after_an_ambiguous_single_record_search(): void
    {
        $first = Entry::query()->create(['name' => 'ايمن الأول']);
        $second = Entry::query()->create(['name' => 'ايمن الثاني']);
        app()->setLocale('ar');
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'ايمن', 'purpose' => 'single_record']),
            'أرسل اسم السائق الذي تقصده.',
        ])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'هل يمكن حذف السائق ايمن؟')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('اختر السجل المقصود')
            ->assertSee($first->name)
            ->assertSee($second->name)
            ->assertDontSee('أرسل اسم السائق الذي تقصده.')
            ->assertSet('draft', null);

        $this->assertModelExists($first);
        $this->assertModelExists($second);
    }

    public function test_search_can_return_multiple_records_without_asking_the_user_to_choose(): void
    {
        Entry::query()->create(['name' => 'Shared name A']);
        Entry::query()->create(['name' => 'Shared name B']);
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'Shared name', 'purpose' => 'browse']),
            'I found Shared name A and Shared name B.',
        ])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'List records named Shared name')
            ->call('send')
            ->assertSee('I found Shared name A and Shared name B.')
            ->assertSet('recordChoice', null)
            ->assertSet('draft', null);
    }

    public function test_activity_records_the_saved_draft_record_even_when_creating_another(): void
    {
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        FilamentAiAssistantPlugin::current()->withActivity(fn (): bool => true);
        $draft = app(DraftStore::class)->prepare('entries', 'create', null, [['field' => 'name', 'value' => 'Test draft value']]);

        Livewire::withQueryParams(['assistantDraft' => $draft['id']])->test(CreateEntry::class)
            ->call('create', true)
            ->assertHasNoFormErrors();

        $record = Entry::query()->sole();
        $activity = AssistantActivity::query()->sole();
        $this->assertSame('draft:create', $activity->operation);
        $this->assertSame(AssistantActivity::SUCCEEDED, $activity->outcome);
        $this->assertSame([(string) $record->getKey()], $activity->record_ids);
        $this->assertStringNotContainsString('Test draft value', $activity->toJson());
    }

    public function test_activity_uses_the_native_action_failure_status_without_logging_form_data(): void
    {
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        config(['assistant-test.native-action-fixtures' => true]);
        FilamentAiAssistantPlugin::current()
            ->withActivity(fn (): bool => true)
            ->actionsFor(EntryResource::class, ['index:failure']);
        $proposal = app(ActionProposalStore::class)->prepare('entries', 'index:failure', null);

        Livewire::withQueryParams(['assistantAction' => $proposal['id']])->test(ListEntries::class)
            ->set('mountedActions.0.data.note', 'Private data')
            ->call('callMountedAction')
            ->assertOk();

        $activity = AssistantActivity::query()->sole();
        $this->assertSame('index:failure', $activity->operation);
        $this->assertSame(AssistantActivity::FAILED, $activity->outcome);
        $this->assertStringNotContainsString('Private data', $activity->toJson());
    }

    public function test_activity_records_failed_confirmations_without_storing_the_exception_text(): void
    {
        $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
        config(['assistant-test.native-action-fixtures' => true]);
        FilamentAiAssistantPlugin::current()
            ->withActivity(fn (): bool => true)
            ->actionsFor(EntryResource::class, ['index:exception']);
        $proposal = app(ActionProposalStore::class)->prepare('entries', 'index:exception', null);
        $this->withoutExceptionHandling();

        try {
            Livewire::withQueryParams(['assistantAction' => $proposal['id']])->test(ListEntries::class)
                ->call('callMountedAction');
            $this->fail('Expected the native action to throw.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Private internal detail', $exception->getMessage());
        }

        $activity = AssistantActivity::query()->sole();
        $this->assertSame('index:exception', $activity->operation);
        $this->assertSame(AssistantActivity::FAILED, $activity->outcome);
        $this->assertStringNotContainsString('Private internal detail', $activity->toJson());
    }

    public function test_progress_reports_actual_tool_steps_in_the_panel_language_without_record_data(): void
    {
        $entry = Entry::query()->create(['name' => 'Private record name']);
        $selection = app(ActionProposalStore::class)->selectionFor('entries', [(string) $entry->id]);
        $progress = [];
        app()->setLocale('ar');
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['query' => $entry->name, 'purpose' => 'browse']),
            new ToolCall('list', 'list_actions', ['resource' => 'entries']),
            new ToolCall('stage', 'prepare_action', ['resource' => 'entries', 'operation' => 'bulk:publish']),
            'Draft ready.',
        ])->preventStrayPrompts();
        $agent = new AssistantAgent(
            app(ResourceRegistry::class),
            app(DraftStore::class),
            currentList: ['resource' => 'entries', 'label' => 'السجلات'],
            selection: $selection,
            onProgress: function (string $message) use (&$progress): void {
                $progress[] = $message;
            },
        );

        $agent->prompt('Prepare the publish action.', provider: 'gemini');

        $this->assertSame([
            'جارٍ البحث في قائمة السجلات…',
            'جارٍ التحقق من الإجراءات المتاحة…',
            'جارٍ تجهيز الإجراء للمراجعة…',
        ], $progress);
        $this->assertNotNull($agent->draft());
        $this->assertFalse($entry->fresh()->published);
    }

    public function test_numeric_search_finds_exact_codes_and_database_ids(): void
    {
        $idMatch = Entry::query()->create(['id' => 123, 'name' => 'ID match']);
        $codeMatch = Entry::query()->create(['name' => 'Code match', 'code' => '123']);
        $leadingZeros = Entry::query()->create(['name' => 'Padded code', 'code' => '00123']);
        $longCode = Entry::query()->create(['name' => 'Long code', 'code' => '123456789012345678901']);
        $registry = app(ResourceRegistry::class);

        $this->assertEqualsCanonicalizing(['123', (string) $codeMatch->id], array_column($registry->search('entries', '123'), 'id'));
        $this->assertEqualsCanonicalizing([(string) $idMatch->id, (string) $leadingZeros->id], array_column($registry->search('entries', '00123'), 'id'));
        $this->assertSame([(string) $longCode->id], array_column($registry->search('entries', '123456789012345678901'), 'id'));
    }

    public function test_chat_validation_messages_are_localized_in_arabic(): void
    {
        app()->setLocale('ar');

        Livewire::test(AssistantChat::class)
            ->set('message', '   ')
            ->call('send')
            ->assertHasErrors(['message' => 'required'])
            ->assertSee('اكتب رسالة قبل الإرسال.')
            ->set('message', str_repeat('س', 2001))
            ->call('send')
            ->assertHasErrors(['message' => 'max'])
            ->assertSee('يجب ألا تتجاوز الرسالة 2000 حرف.');
    }

    public function test_chat_restores_messages_on_a_new_component_until_cleared(): void
    {
        AssistantAgent::fake(['The catalog is ready.'])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Check the catalog')
            ->call('send');

        Livewire::test(AssistantChat::class)
            ->assertSee('Check the catalog')
            ->assertSee('The catalog is ready.')
            ->call('clearChat');

        Livewire::test(AssistantChat::class)->assertSetStrict('history', []);
    }

    public function test_saved_chats_keep_separate_histories_and_reopen_after_a_new_session(): void
    {
        AssistantAgent::fake(['The perfume catalog is ready.', 'Review your delivery cities.'])->preventStrayPrompts();
        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Check perfumes')
            ->call('send')->assertHasNoErrors()
            ->assertDispatched('filament-ai-assistant-response', fn (string $event, array $params): bool => ! isset($params['resetScroll']));
        $first = $chat->get('conversationId');

        $chat->call('clearChat')->assertSet('conversationId', null)->assertSetStrict('history', [])
            ->set('message', 'Review cities')->call('send')->assertHasNoErrors()
            ->assertDontSee('The perfume catalog is ready.');
        $second = $chat->get('conversationId');
        $this->assertNotSame($first, $second);

        session()->forget('filament-ai-assistant');
        Livewire::test(AssistantChat::class)->assertSet('conversationId', null)
            ->call('toggleHistory')->assertSee('Check perfumes')->assertSee('Review cities')
            ->call('openConversation', $first)->assertSet('conversationId', $first)
            ->assertDispatched('filament-ai-assistant-response', resetScroll: true)
            ->assertSee('The perfume catalog is ready.')->assertDontSee('Review your delivery cities.');
        Livewire::test(AssistantChat::class)->assertSet('conversationId', $first);
    }

    public function test_pending_record_choice_stays_with_its_saved_chat(): void
    {
        $first = Entry::query()->create(['name' => 'Shared name A']);
        Entry::query()->create(['name' => 'Shared name B']);
        AssistantAgent::fake([
            new ToolCall('find', 'search_records', ['resource' => 'entries', 'query' => 'Shared name', 'purpose' => 'single_record']),
            'Choose a record.',
            'The list is ready.',
            'The selected entry is ready.',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Find the shared entry')->call('send')->assertHasNoErrors();
        $original = $chat->get('conversationId');
        $choice = $chat->get('recordChoice');
        $chat->call('clearChat')->assertSet('recordChoice', null)
            ->set('message', 'Review other entries')->call('send')->assertHasNoErrors();

        session()->forget('filament-ai-assistant');
        Livewire::test(AssistantChat::class)
            ->call('openConversation', $original)->assertSet('recordChoice', $choice)
            ->call('chooseRecord', $choice['id'], (string) $first->id)->assertHasNoErrors()
            ->assertSet('recordChoice', null)->assertSee('The selected entry is ready.');
    }

    public function test_deleting_a_saved_chat_removes_its_messages_and_leaves_other_chats_available(): void
    {
        AssistantAgent::fake(['First reply', 'Second reply'])->preventStrayPrompts();
        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Keep this chat')->call('send');
        $first = $chat->get('conversationId');
        $chat->call('clearChat')->set('message', 'Remove this chat')->call('send');
        $second = $chat->get('conversationId');
        $staleTab = Livewire::test(AssistantChat::class)->assertSet('conversationId', $second);

        $chat->call('toggleHistory')->call('deleteConversation', $second)
            ->assertSet('conversationId', null)
            ->assertSee('Keep this chat')->assertDontSee('Remove this chat');
        $this->assertDatabaseMissing('filament_ai_assistant_messages', ['conversation_id' => $second]);
        $staleTab->set('message', 'Do not recreate the deleted chat')->call('send')->assertHasErrors('message');
        $chat->call('openConversation', $first)->assertSee('First reply');
        $this->assertDatabaseCount('filament_ai_assistant_conversations', 1);
    }

    public function test_saved_chat_ids_cannot_be_opened_or_deleted_by_other_accounts_or_tenants(): void
    {
        $tenant = Entry::query()->create(['name' => 'First tenant']);
        $otherTenant = Entry::query()->create(['name' => 'Second tenant']);
        Filament::setTenant($tenant, isQuiet: true);
        AssistantAgent::fake(['Private reply'])->preventStrayPrompts();
        $id = Livewire::test(AssistantChat::class)->set('message', 'Private conversation')->call('send')->get('conversationId');

        Filament::setTenant($otherTenant, isQuiet: true);
        Livewire::test(AssistantChat::class)->call('toggleHistory')->assertDontSee('Private conversation')
            ->call('openConversation', $id)->assertNotFound();
        Livewire::test(AssistantChat::class)->call('deleteConversation', $id)->assertNotFound();

        Filament::setTenant($tenant, isQuiet: true);
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Livewire::test(AssistantChat::class)->call('openConversation', $id)->assertNotFound();
        Livewire::test(AssistantChat::class)->call('deleteConversation', $id)->assertNotFound();
        $this->assertDatabaseHas('filament_ai_assistant_conversations', ['id' => $id]);
    }

    public function test_existing_session_chat_is_saved_once_and_earlier_messages_can_be_loaded(): void
    {
        $scope = FilamentAiAssistantPlugin::current()->chatScope();
        $key = 'filament-ai-assistant.conversations.'.$scope;
        $messages = array_map(fn (int $number): array => [
            'role' => $number % 2 === 0 ? 'user' : 'assistant',
            'text' => 'Saved text number '.$number.'.',
        ], range(0, 21));
        session()->put($key, ['history' => $messages]);

        Livewire::test(AssistantChat::class)
            ->assertDontSee('Saved text number 1.')->assertSee('Show earlier messages')
            ->call('loadOlderMessages')->assertSee('Saved text number 1.')
            ->assertDontSee('Show earlier messages');
        $this->assertFalse(session()->has($key));
        Livewire::test(AssistantChat::class)->assertSee('Saved text number 21.');
        $this->assertDatabaseCount('filament_ai_assistant_conversations', 1);
        $this->assertDatabaseCount('filament_ai_assistant_messages', 22);
    }

    public function test_a_stale_conversation_write_cannot_overwrite_the_newer_turn(): void
    {
        $conversations = app(ConversationStore::class);
        $scope = FilamentAiAssistantPlugin::current()->chatScope();
        $id = $conversations->create($scope, [['role' => 'user', 'text' => 'First message']], []);
        $version = $conversations->load($scope, $id, 5)['version'];

        $this->assertTrue($conversations->append($scope, $id, $version, [['role' => 'assistant', 'text' => 'New reply']], []));
        $this->assertFalse($conversations->append($scope, $id, $version, [['role' => 'assistant', 'text' => 'Stale reply']], []));
        $this->assertSame(['First message', 'New reply'], array_column($conversations->load($scope, $id, 5)['messages'], 'text'));
    }

    public function test_chat_formats_assistant_replies_and_hides_resource_slugs_after_reload(): void
    {
        AssistantAgent::fake(["يمكنني مساعدتك في **المنتجات (`entries`)**.\nمعلومة إضافية (اختياري)."])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', '**نص المستخدم**')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('**نص المستخدم**')
            ->assertSeeHtml('<strong>المنتجات</strong>')
            ->assertDontSee('(`entries`)')
            ->assertSee('(اختياري)');

        $this->assertStringContainsString('(`entries`)', $chat->get('history')[1]['text']);

        Livewire::test(AssistantChat::class)->assertSeeHtml('<strong>المنتجات</strong>');
    }

    public function test_formatted_replies_do_not_render_raw_html_images_or_links(): void
    {
        AssistantAgent::fake([
            'هذه **إجابة** <span onclick="alert(1)">مع نص</span> ![صورة](https://example.test/image) [رابط](https://example.test/page).',
        ])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Test formatting')
            ->call('send')
            ->assertSeeHtml('<strong>إجابة</strong>')
            ->assertSee('مع نص')
            ->assertSee('رابط')
            ->assertDontSeeHtml('onclick="alert(1)"')
            ->assertDontSeeHtml('<img')
            ->assertDontSeeHtml('href="https://example.test/page"');
    }

    public function test_a_different_authorized_account_cannot_restore_or_update_the_chat(): void
    {
        AssistantAgent::fake(['This is only for the first account.'])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Check the catalog')
            ->call('send');

        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));

        Livewire::test(AssistantChat::class)->assertSetStrict('history', []);
        $chat->call('clearChat')->assertForbidden();
    }

    public function test_numeric_field_confirmation_uses_native_partial_save_and_does_not_expose_hidden_context(): void
    {
        $entry = $this->numericFieldFixture();
        $chat = $this->numericFieldChat($entry, '1100')->assertSee('Confirm and save')
            ->assertSee('Price (YER)')->assertSee('1000.00')->assertSee('1100.00')->assertDontSee('never-display-this');
        $draft = $chat->get('draft');
        $this->assertSame(['price' => '1100.00'], $draft['confirmed_input']);
        $this->assertSame('Selected entry', $draft['numeric_review']['title']);
        $this->assertSame('1000.00', $entry->fresh()->price);
        $chat->call('confirmSave', $draft['id'])->assertHasNoErrors()->assertSee('Saved the confirmed input.');
        $this->assertDatabaseHas('entries', ['id' => $entry->id, 'price' => 1100, 'name' => 'Selected entry', 'secret_code' => 'never-display-this']);
        $this->assertDatabaseHas('filament_ai_assistant_confirmations', ['id' => $draft['id']]);
    }

    public function test_numeric_field_confirmation_falls_back_on_extra_precision_or_ineligible_record_and_rechecks_staleness(): void
    {
        $entry = $this->numericFieldFixture();
        $this->numericFieldChat($entry, '1100.001')->assertSee('Review draft')->assertDontSee('Confirm and save');
        $entry->update(['published' => true]);
        $this->numericFieldChat($entry, '1100')->assertSee('Review draft')->assertDontSee('Confirm and save');
        $entry->update(['published' => false]);
        $chat = $this->numericFieldChat($entry, '1100')->assertSee('Confirm and save');
        $entry->update(['name' => 'Concurrent change']);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertStatus(409);
        $this->assertSame('1000.00', $entry->fresh()->price);
    }

    private function numericFieldFixture(): Entry
    {
        config(['assistant-test.numeric-field' => true]);
        FilamentAiAssistantPlugin::current()->chatExecution()
            ->nativeNumericFieldEditFor(EntryResource::class, 'price', fn (Entry $entry): bool => ! $entry->published, ['name', 'secret_code']);

        return Entry::create(['name' => 'Selected entry', 'price' => 1000, 'secret_code' => 'never-display-this']);
    }

    private function numericFieldChat(Entry $entry, string $price)
    {
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_change', [
                'resource' => 'entries', 'operation' => 'edit', 'record_id' => (string) $entry->id,
                'changes' => [['field' => 'price', 'value' => $price]],
            ]),
            'Ready.',
        ])->preventStrayPrompts();

        return Livewire::test(AssistantChat::class)->set('message', 'Prepare the price change')->call('send')->assertHasNoErrors();
    }

    public function test_automatic_stock_delete_runs_the_native_action_without_registration(): void
    {
        $plugin = FilamentAiAssistantPlugin::current();
        $entry = Entry::create(['name' => 'Automatic delete']);
        $other = Entry::create(['name' => 'Keep']);
        $this->directDeleteChat($entry)->assertDontSee('Confirm deletion');
        $plugin->chatExecution();
        $chat = $this->directDeleteChat($entry)->assertSee('Confirm deletion')->assertSee('This record will be permanently deleted.');
        $id = $chat->get('draft.id');
        $this->assertModelExists($entry);
        $this->assertDirectActionStatus($id, false, 403);
        $chat->call('confirmChatAction', $id, true)->assertHasNoErrors()->assertSee('Completed Delete.');
        $this->assertModelMissing($entry);
        $this->assertModelExists($other);
    }

    public function test_automatic_native_row_delete_targets_the_reviewed_record(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution()->actionsFor(EntryResource::class, ['row:delete']);
        config(['assistant-test.automatic-row-delete' => true]);
        $entry = Entry::create(['name' => 'Reviewed row']);
        $other = Entry::create(['name' => 'Other row']);
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_action', ['resource' => 'entries', 'operation' => 'row:delete', 'record_id' => (string) $entry->id]),
            'Ready.',
        ])->preventStrayPrompts();
        $chat = Livewire::test(AssistantChat::class)->set('message', 'Delete the reviewed row')->call('send')
            ->assertSee('Confirm deletion');
        $id = $chat->get('draft.id');
        $chat->call('confirmChatAction', $id, true)->assertHasNoErrors()->assertSee('Completed Delete.');
        $this->assertDirectActionStatus($id, true, 403);
        $this->assertModelMissing($entry);
        $this->assertModelExists($other);
    }

    public function test_automatic_save_rejects_stale_records_and_revoked_panel_mode(): void
    {
        $plugin = FilamentAiAssistantPlugin::current()->chatExecution();
        config(['assistant-test.automatic-scalar-form' => true]);
        $record = Entry::create(['name' => 'Original']);
        $chat = $this->automaticSaveChat('Proposed', $record)->assertSee('Confirm and save');
        $id = $chat->get('draft.id');
        $plugin->chatExecution(false);
        $chat->call('confirmSave', $id)->assertForbidden();
        $plugin->chatExecution();
        $chat = $this->automaticSaveChat('Proposed', $record)->assertSee('Confirm and save');
        $record->update(['name' => 'Changed elsewhere']);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertStatus(409);
        $this->assertSame('Changed elsewhere', $record->fresh()->name);
    }

    public function test_automatic_delete_falls_back_and_rechecks_a_custom_process(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution();
        $entry = Entry::create(['name' => 'Do not delete']);
        config(['assistant-test.automatic-custom-delete' => true]);
        $this->directDeleteChat($entry)->assertDontSee('Confirm deletion');
        config(['assistant-test.automatic-custom-delete' => false]);
        $chat = $this->directDeleteChat($entry)->assertSee('Confirm deletion');
        config(['assistant-test.automatic-custom-delete' => true]);
        $this->assertDirectActionStatus($chat->get('draft.id'), true, 409);
        $this->assertModelExists($entry);
    }

    public function test_automatic_stock_create_and_edit_use_native_save_without_registration(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution();
        config(['assistant-test.automatic-scalar-form' => true]);
        Event::fake([RecordCreated::class, RecordUpdated::class]);
        $create = $this->automaticSaveChat('New test entry');
        $create->assertSee('Confirm and save');
        $this->assertDatabaseCount('entries', 0);
        $create->call('confirmSave', $create->get('draft.id'))->assertHasNoErrors()->assertSee('Saved the confirmed input.');
        $record = Entry::query()->sole();
        $this->assertSame('New test entry', $record->name);
        Event::assertDispatched(RecordCreated::class);

        $edit = $this->automaticSaveChat('Edited test entry', $record);
        $edit->assertSee('Confirm and save');
        $this->assertSame('New test entry', $record->fresh()->name);
        $edit->call('confirmSave', $edit->get('draft.id'))->assertHasNoErrors()->assertSee('Saved the confirmed input.');
        $this->assertSame('Edited test entry', $record->fresh()->name);
        Event::assertDispatched(RecordUpdated::class);
    }

    public function test_automatic_save_falls_back_for_sensitive_forms_and_invalid_input(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution();
        $this->automaticSaveChat('Complex form')->assertSee('Review draft')->assertDontSee('Confirm and save');
        config(['assistant-test.automatic-scalar-form' => true]);
        $this->automaticSaveChat(str_repeat('a', 61))->assertSee('Review draft')->assertDontSee('Confirm and save');
        $this->assertDatabaseCount('entries', 0);
    }

    private function automaticSaveChat(string $name, ?Entry $entry = null)
    {
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_change', [
                'resource' => 'entries', 'operation' => $entry ? 'edit' : 'create',
                'record_id' => $entry ? (string) $entry->id : null,
                'changes' => [['field' => 'name', 'value' => $name]],
            ]),
            'Ready.',
        ])->preventStrayPrompts();

        return Livewire::test(AssistantChat::class)->set('message', 'Prepare the change')->call('send')->assertHasNoErrors();
    }

    private function directDeleteChat(Entry $entry)
    {
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_action', ['resource' => 'entries', 'operation' => 'edit:delete', 'record_id' => (string) $entry->id]),
            'Ready.',
        ])->preventStrayPrompts();

        return Livewire::test(AssistantChat::class)->set('message', 'Prepare to delete entry')->call('send')->assertHasNoErrors();
    }

    public function test_direct_single_delete_requires_opt_in_and_separate_exact_confirmation(): void
    {
        $plugin = FilamentAiAssistantPlugin::current()->confirmActionFor(EntryResource::class, 'edit:delete', FixtureDirectDelete::class, destructive: true);
        $entry = Entry::create(['name' => 'Selected entry']);
        $other = Entry::create(['name' => 'Other entry']);
        $this->directDeleteChat($entry)->assertDontSee('Confirm deletion');
        $plugin->chatExecution();
        $chat = $this->directDeleteChat($entry)->assertSee('Confirm deletion')->assertSee('This entry will be permanently deleted.');
        $id = $chat->get('draft.id');
        $this->assertModelExists($entry);
        $this->assertDirectActionStatus($id, false, 403);
        $chat->call('confirmChatAction', $id, true)->assertSee('Completed Delete.')
            ->assertDispatched('filament-ai-assistant-executed', resource: 'entries');
        $chat->call('confirmChatAction', $id, true)->assertHasNoErrors();
        $this->assertModelMissing($entry);
        $this->assertModelExists($other);
        $this->assertDatabaseHas('filament_ai_assistant_confirmations', ['id' => $id]);
    }

    private function assertDirectActionStatus(string $id, bool $destructive, int $status): void
    {
        try {
            app(ActionProposalStore::class)->confirmInChat($id, $destructive);
            $this->fail('Expected the direct action to be rejected.');
        } catch (HttpException $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }

    public function test_direct_delete_rechecks_mode_permissions_and_version_before_writing(): void
    {
        $plugin = FilamentAiAssistantPlugin::current()->chatExecution()
            ->confirmActionFor(EntryResource::class, 'edit:delete', FixtureDirectDelete::class, destructive: true);
        $entry = Entry::create(['name' => 'Original']);
        $chat = $this->directDeleteChat($entry);
        $id = $chat->get('draft.id');
        $plugin->chatExecution(false);
        $this->assertDirectActionStatus($id, true, 403);
        $plugin->chatExecution();
        config(['assistant-test.delete_denied' => $entry->id]);
        $this->assertDirectActionStatus($id, true, 403);
        config(['assistant-test.delete_denied' => null]);
        $entry->update(['name' => 'Changed']);
        $this->assertDirectActionStatus($id, true, 409);
        $this->assertDatabaseHas('entries', ['id' => $entry->id, 'name' => 'Changed']);
        $this->assertDatabaseCount('filament_ai_assistant_confirmations', 0);
    }

    public function test_failed_chat_action_rolls_back_and_cannot_replay_even_from_a_stale_session(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution()
            ->confirmActionFor(EntryResource::class, 'edit:delete', FixtureDirectDelete::class, destructive: true);
        $entry = Entry::create(['name' => 'Original']);
        $chat = $this->directDeleteChat($entry);
        $id = $chat->get('draft.id');
        $key = 'filament-ai-assistant.actions.'.$id;
        $stale = session()->get($key);
        config(['assistant-test.reject-direct-delete' => true]);
        $chat->call('confirmChatAction', $id, true)->assertHasErrors('message');
        $this->assertModelExists($entry);
        session()->put($key, $stale);
        config(['assistant-test.reject-direct-delete' => false]);
        try {
            app(ActionProposalStore::class)->confirmInChat($id, true);
            $this->fail('An attempted proposal must not execute twice.');
        } catch (HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertModelExists($entry);
    }

    public function test_native_review_consumes_the_eligible_chat_save_without_saving(): void
    {
        $chat = $this->confirmedDraftChat()->assertSee('Confirm and save')->assertSee('Review draft');
        $id = $chat->get('draft.id');
        $review = Livewire::withQueryParams(['assistantDraft' => $id])->test(CreateEntry::class)
            ->assertSet('data.name', 'Proposed');
        $this->assertDatabaseCount('entries', 0);
        $chat->call('confirmSave', $id)->assertForbidden();
        $review->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_explicit_native_only_mode_disables_legacy_chat_save_but_leaves_the_form(): void
    {
        FilamentAiAssistantPlugin::current()->chatExecution(false);
        $chat = $this->confirmedDraftChat()->assertDontSee('Confirm and save')->assertSee('Review draft');
        $this->assertArrayNotHasKey('confirmed_input', $chat->get('draft'));
        Livewire::withQueryParams(['assistantDraft' => $chat->get('draft.id')])->test(CreateEntry::class)
            ->assertSet('data.name', 'Proposed');
        $this->assertDatabaseCount('entries', 0);
    }

    private function confirmedDraftChat(?Entry $record = null)
    {
        FilamentAiAssistantPlugin::current()->confirmSavesFor(EntryResource::class, FixtureConfirmedSave::class);
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_change', [
                'resource' => 'entries', 'operation' => $record ? 'edit' : 'create',
                'record_id' => $record ? (string) $record->id : null,
                'changes' => [['field' => 'name', 'value' => 'Proposed']],
            ]),
            'Ready.',
        ])->preventStrayPrompts();

        return Livewire::test(AssistantChat::class)->set('message', 'Prepare the change')->call('send')->assertHasNoErrors();
    }

    public function test_confirmed_create_requires_a_click_and_retries_do_not_duplicate_it(): void
    {
        $chat = $this->confirmedDraftChat()->assertSee('Confirm and save');
        $draft = $chat->get('draft');
        $this->assertSame(['name' => 'Proposed'], $draft['confirmed_input']);
        $this->assertDatabaseCount('entries', 0);
        $chat->call('confirmSave', $draft['id'])->assertSee('Saved the confirmed input.');
        $chat->call('confirmSave', $draft['id'])->assertHasNoErrors();
        $this->assertDatabaseCount('entries', 1);
        $this->assertDatabaseHas('entries', ['name' => 'Proposed']);
    }

    public function test_confirmed_save_rolls_back_a_rejected_host_write_and_can_be_retried(): void
    {
        $chat = $this->confirmedDraftChat();
        $id = $chat->get('draft.id');
        config(['assistant-test.reject-save' => true]);
        $chat->call('confirmSave', $id)->assertHasErrors('message');
        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('filament_ai_assistant_confirmations', 0);
        config(['assistant-test.reject-save' => false]);
        $chat->call('confirmSave', $id)->assertSee('Saved the confirmed input.');
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_confirmed_save_rejects_replay_from_a_stale_session_copy(): void
    {
        $chat = $this->confirmedDraftChat();
        $id = $chat->get('draft.id');
        $key = 'filament-ai-assistant.drafts.'.$id;
        $copy = session()->get($key);
        $chat->call('confirmSave', $id)->assertHasNoErrors();
        session()->put($key, $copy);
        try {
            app(DraftStore::class)->confirm($id);
            $this->fail('Replay must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_confirmed_edit_saves_the_preview_to_the_selected_record(): void
    {
        $record = Entry::query()->create(['name' => 'Original']);
        $chat = $this->confirmedDraftChat($record);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertHasNoErrors();
        $this->assertSame('Proposed', $record->fresh()->name);
        $this->assertDatabaseCount('entries', 1);
    }

    public function test_confirmed_edit_rechecks_the_record_version(): void
    {
        $record = Entry::query()->create(['name' => 'Original']);
        $chat = $this->confirmedDraftChat($record)->assertSee('Confirm and save');
        $record->update(['name' => 'Concurrent edit']);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertStatus(409);
        $this->assertSame('Concurrent edit', $record->fresh()->name);
    }

    public function test_confirmed_edit_rechecks_record_policy(): void
    {
        $record = Entry::query()->create(['name' => 'Original']);
        $chat = $this->confirmedDraftChat($record);
        Gate::before(fn ($user, $ability) => $ability === 'update' ? false : null);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertForbidden();
        $this->assertSame('Original', $record->fresh()->name);
    }

    public function test_declined_integration_uses_the_native_form_and_rejects_chat_confirmation(): void
    {
        config(['assistant-test.native-only' => true]);
        $chat = $this->confirmedDraftChat()->assertSee('Review draft')->assertDontSee('Confirm and save');
        $chat->call('confirmSave', $chat->get('draft.id'))->assertStatus(409);
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_confirmed_save_revalidates_preview_before_persistence(): void
    {
        $chat = $this->confirmedDraftChat();
        config(['assistant-test.normalized-name' => 'Changed']);
        $chat->call('confirmSave', $chat->get('draft.id'))->assertStatus(409);
        $this->assertDatabaseCount('entries', 0);
        $this->assertDatabaseCount('filament_ai_assistant_confirmations', 0);
    }

    private function uploadDraft(): array
    {
        config(['assistant-test.uploads' => true]);
        Storage::fake('public');
        Storage::fake('local', ['visibility' => 'private']);

        return app(DraftStore::class)->prepare('entries', 'create', null, [['field' => 'name', 'value' => 'Item']]);
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jIr8AAAAASUVORK5CYII='));
    }

    public function test_generic_review_file_is_an_authorized_binary_attachment(): void
    {
        $file = UploadedFile::fake()->createWithContent('notes.txt', 'Synthetic review document');
        $page = $this->mountAttachmentReview(['documents' => [$file]]);
        $field = collect($page->instance()->getSchema('form')->getFlatFields())->first(fn ($field) => $field->getName() === 'documents');
        $page->call('callSchemaComponentMethod', $field->getKey(), 'getUploadedFiles', []);
        $metadata = array_values($page->effects['returns'][0])[0];
        $this->assertSame('notes.txt', $metadata['name']);
        $this->assertSame('application/octet-stream', $metadata['type']);
        $response = $this->get($metadata['url'])->assertOk()->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Content-Disposition', 'attachment')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($file->getContent(), $response->streamedContent());
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        $this->get($metadata['url'])->assertForbidden();
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_attachment_tray_renders_one_review_button_and_keeps_the_plain_destination(): void
    {
        $draft = $this->uploadDraft();
        $tray = Livewire::test(AttachmentTray::class, [
            'draftId' => $draft['id'],
            'reviewUrl' => $draft['url'],
        ])->assertOk()->assertSee('Review draft')->assertDontSee('Review selected files in the form');
        $this->assertSame(1, substr_count($tray->html(), 'class="fia-review"'));
        $tray->assertSeeHtml('data-review-url="'.e($draft['url']).'"');
        $tray->assertSeeHtml('x-bind:disabled=');
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_stale_tray_refresh_is_empty_after_handoff_or_expiry(): void
    {
        foreach (['consumed', 'expired'] as $reason) {
            $draft = $this->uploadDraft();
            $tray = Livewire::test(AttachmentTray::class, ['draftId' => $draft['id'], 'reviewUrl' => $draft['url']])
                ->assertSeeHtml('data-assistant-upload="documents"');
            if ($reason === 'consumed') {
                app(DraftStore::class)->attach($draft['id'], ['documents' => [UploadedFile::fake()->createWithContent('note.txt', 'Note')]]);
                session()->save();
            } else {
                $this->travel(31)->minutes();
            }
            $tray->call('$refresh')->assertOk()->assertDontSeeHtml('data-assistant-upload="documents"');
        }
    }

    public function test_filepond_initial_metadata_loads_the_owned_preview_without_saving(): void
    {
        $png = $this->png('cover.png');
        $page = $this->mountAttachmentReview(['main_image' => [$png]]);
        $field = collect($page->instance()->getSchema('form')->getFlatFields())->first(fn ($field) => $field->getName() === 'main_image');
        $page->call('callSchemaComponentMethod', $field->getKey(), 'getUploadedFiles', []);
        $metadata = array_values($page->effects['returns'][0])[0];
        $this->assertSame('cover.png', $metadata['name']);
        $this->assertSame('image/png', $metadata['type']);
        $response = $this->get($metadata['url'])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($png->getContent(), $response->streamedContent());
        $this->assertDatabaseCount('entries', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());

        $actor = Filament::auth()->user();
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        $this->get($metadata['url'])->assertForbidden();
        $this->actingAs($actor);
        $id = session()->get('filament-ai-assistant.reviews.'.$page->instance()->getId().'.id');
        Filament::setTenant(new Entry(['name' => 'Other workspace']));
        try {
            app(DraftStore::class)->previewFile($id, 'main_image', basename($metadata['url']));
            $this->fail('A different tenant must not read this draft image.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        } finally {
            Filament::setTenant(null);
        }
        $this->post(Filament::getCurrentPanel()->route('assistant-discard-attachments', ['draft' => $id]))->assertRedirect();
        $this->get($metadata['url'])->assertForbidden();
        $this->assertSame([], TemporaryStorage::storage()->files(TemporaryStorage::directory()));
    }

    public function test_chat_uploads_handoff_to_the_native_form_and_store_in_destination_order(): void
    {
        $this->uploadDraft();
        FilamentAiAssistantPlugin::current()->confirmSavesFor(EntryResource::class, FixtureConfirmedSave::class);
        $chat = $this->confirmedDraftChat()->assertSee('Assign files to fields')->assertSee('Confirm and save');
        $draft = $chat->get('draft');
        $this->assertArrayNotHasKey('protected_upload', $draft['upload_fields']);
        $this->assertArrayNotHasKey('renamed_upload', $draft['upload_fields']);
        $url = Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]);
        $response = $this->post($url, ['attachments' => [
            'gallery' => [$this->png('second.png'), $this->png('first.png')],
            'search_reference_images' => [$this->png('reference.png')],
            'documents' => [UploadedFile::fake()->createWithContent('policy.txt', 'private content')],
        ]])->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertNotSame($draft['id'], $params['assistantDraft']);
        $this->assertFalse(app(DraftStore::class)->isPending($draft['id']));
        $this->assertDatabaseCount('entries', 0);
        $page = Livewire::withQueryParams($params)->test(CreateEntry::class);
        $files = $page->get('data.gallery');
        $this->assertSame(['second.png', 'first.png'], array_values(array_map(fn ($f) => $f->getClientOriginalName(), $files)));
        $page->call('create')->assertHasNoFormErrors();
        $entry = Entry::sole();
        $this->assertCount(2, $entry->gallery);
        Storage::disk('public')->assertExists($entry->gallery);
        Storage::disk('local')->assertExists($entry->documents);
        Storage::disk('public')->assertMissing($entry->documents);
        Storage::disk('local')->assertExists($entry->search_reference_images);
        Storage::disk('public')->assertMissing($entry->search_reference_images);
        $this->assertSame('private', Storage::disk('local')->getVisibility($entry->search_reference_images[0]));
        $this->assertSame('public', Storage::disk('public')->getVisibility($entry->gallery[0]));
        $this->assertSame('private content', Storage::disk('local')->get($entry->documents[0]));
        $this->travel(2)->hours();
        app(DraftAttachments::class)->prune();
        Storage::disk('public')->assertExists($entry->gallery);
        Storage::disk('local')->assertExists($entry->documents);
    }

    private function mountAttachmentReview(array $uploads)
    {
        $draft = $this->uploadDraft();
        $response = $this->post(Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]), ['attachments' => $uploads]);
        $response->assertSessionHasNoErrors()->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $params);

        return Livewire::withQueryParams($params)->test(CreateEntry::class);
    }

    public function test_private_attachment_destinations_recheck_disk_privacy(): void
    {
        $draft = $this->uploadDraft();
        $url = Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]);
        config(['filesystems.disks.local.visibility' => 'public']);
        $current = app(DraftStore::class)->prepare('entries', 'create', null, []);
        $this->assertArrayNotHasKey('documents', $current['upload_fields']);
        $this->assertArrayHasKey('gallery', $current['upload_fields']);
        $this->post($url, ['attachments' => ['documents' => [UploadedFile::fake()->createWithContent('policy.txt', 'policy')]]])->assertSessionHasErrors();
    }

    public function test_native_attachment_save_rechecks_private_disk(): void
    {
        $page = $this->mountAttachmentReview(['documents' => [UploadedFile::fake()->createWithContent('policy.txt', 'policy')]]);
        config(['filesystems.disks.local.visibility' => 'public']);
        $page->call('create')->assertForbidden();
        $this->assertDatabaseCount('entries', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function attachmentRemovalCases(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('attachmentRemovalCases')]
    public function test_attachment_review_requires_its_session_entry_even_after_file_removal(bool $removeFile): void
    {
        $page = $this->mountAttachmentReview(['gallery' => [$this->png('cover.png')]]);
        if ($removeFile) {
            $page->set('data.gallery', []);
        }
        session()->forget('filament-ai-assistant.reviews');
        session()->save();
        $page->call('create')->assertStatus(410);
        $this->assertDatabaseCount('entries', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_native_gallery_reorder_preserves_the_authorized_attachment_membership(): void
    {
        $page = $this->mountAttachmentReview(['gallery' => [$this->png('one.png'), $this->png('two.png')]]);
        $field = collect($page->instance()->getSchema('form')->getFlatFields())->first(fn ($field) => $field->getName() === 'gallery');
        $keys = array_reverse(array_keys($page->get('data.gallery')));
        $page->call('callSchemaComponentMethod', $field->getKey(), 'reorderUploadedFiles', [$keys]);
        $this->assertSame($keys, array_keys($page->get('data.gallery')));
        $page->call('create')->assertHasNoFormErrors();
        $this->assertCount(2, Entry::sole()->gallery);
    }

    public function test_attachment_only_edit_preserves_existing_files_and_can_be_discarded(): void
    {
        $this->uploadDraft();
        Storage::disk('public')->put('covers/original.png', 'original');
        Storage::disk('public')->put('gallery/existing.png', 'existing');
        $entry = Entry::create(['name' => 'Existing', 'main_image' => 'covers/original.png', 'gallery' => ['gallery/existing.png']]);
        $draft = app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, []);
        $this->assertArrayNotHasKey('main_image', $draft['upload_fields']);
        $url = $this->post(Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]), [
            'attachments' => ['gallery' => [$this->png('addition.png')]],
        ])->assertSessionHasNoErrors()->assertRedirect()->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $page = Livewire::withQueryParams($params)->test(EditEntry::class, ['record' => $entry->id]);
        $this->assertSame('gallery/existing.png', array_values($page->get('data.gallery'))[0]);
        $this->post(Filament::getCurrentPanel()->route('assistant-discard-attachments', ['draft' => $params['assistantDraft']]))->assertRedirect();
        $this->assertSame([], TemporaryStorage::storage()->files(TemporaryStorage::directory()));
        $page->call('save')->assertStatus(410);
        $this->assertSame(['gallery/existing.png'], $entry->fresh()->gallery);
        Storage::disk('public')->assertExists(['covers/original.png', 'gallery/existing.png']);
    }

    public function test_upload_rejects_stale_and_expired_drafts_before_creating_files(): void
    {
        $original = $this->uploadDraft();
        $entry = Entry::create(['name' => 'Original']);
        $draft = app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, []);
        $entry->update(['name' => 'Changed']);
        $files = ['attachments' => ['main_image' => [$this->png('cover.png')]]];
        $route = fn ($id) => Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $id]);
        $this->post($route($draft['id']), $files)->assertStatus(409);
        $this->travel(31)->minutes();
        $this->post($route($original['id']), $files)->assertStatus(410);
        $this->assertSame([], TemporaryStorage::storage()->files(TemporaryStorage::directory()));
    }

    public function test_invalid_upload_sets_leave_no_staging_files(): void
    {
        $draft = $this->uploadDraft();
        $url = Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]);
        foreach ([
            ['main_image' => [UploadedFile::fake()->createWithContent('looks.png', 'plain text')]],
            ['main_image' => [$this->png('one.png'), $this->png('two.png')]],
            ['gallery' => [$this->png('a.png'), $this->png('b.png'), $this->png('c.png')]],
            ['protected_upload' => [$this->png('one.png')]],
        ] as $uploads) {
            $this->post($url, ['attachments' => $uploads])->assertSessionHasErrors();
            $this->assertSame([], TemporaryStorage::storage()->files(TemporaryStorage::directory()));
        }
    }

    public function test_abandoned_upload_expiry_and_scope_checks(): void
    {
        $draft = $this->uploadDraft();
        $url = Filament::getCurrentPanel()->route('assistant-attachments', ['draft' => $draft['id']]);
        $files = ['attachments' => ['main_image' => [$this->png('abandoned.png')]]];
        $actor = Filament::auth()->user();
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        $this->post($url, $files)->assertForbidden();
        $this->actingAs($actor);
        Filament::setTenant(Entry::query()->create(['name' => 'tenant']));
        try {
            app(DraftStore::class)->attach($draft['id'], $files['attachments']);
            $this->fail('Tenant mismatch must be denied');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Filament::setTenant(null);
        $this->post($url, $files)->assertRedirect();
        $storage = TemporaryStorage::storage();
        $this->assertCount(1, $storage->files(TemporaryStorage::directory()));
        $other = TemporaryStorage::path('ordinary-livewire-upload.bin', false);
        $storage->put($other, 'unrelated');
        $this->travel(31)->minutes();
        app(DraftAttachments::class)->prune();
        $this->assertSame([$other], $storage->files(TemporaryStorage::directory()));
    }

    public function test_a_create_draft_does_not_write_until_native_create_is_clicked(): void
    {
        $draft = app(DraftStore::class)->prepare('entries', 'create', null, [['field' => 'name', 'value' => 'News']]);

        $this->assertDatabaseCount('entries', 0);
        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(CreateEntry::class)
            ->assertFormSet(['name' => 'News'])
            ->set('data.name', '')
            ->call('create')->assertHasFormErrors(['name' => 'required'])
            ->set('data.name', 'News')
            ->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('entries', ['name' => 'News']);
    }

    public function test_a_create_draft_audits_the_saved_translated_field(): void
    {
        Log::spy();
        $draft = app(DraftStore::class)->prepare('entries', 'create', null, [
            ['field' => 'name', 'value' => 'News'],
            ['field' => 'translations.ar', 'value' => 'أخبار'],
        ]);

        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(CreateEntry::class)
            ->call('create')->assertHasNoFormErrors();

        $this->assertSame('أخبار', Entry::sole()->translations['ar']);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Filament AI assistant draft reviewed and saved.'
            && $context['operation'] === 'create' && $context['saved_fields'] === ['name', 'translations.ar']);
    }

    public function test_an_edit_draft_only_audits_the_saved_translations_that_actually_changed(): void
    {
        $entry = Entry::query()->create(['name' => 'Before', 'translations' => ['ar' => 'قبل', 'en' => 'Before']]);
        Log::spy();
        $draft = app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, [
            ['field' => 'translations.ar', 'value' => 'بعد'],
            ['field' => 'translations.en', 'value' => 'After'],
            ['field' => 'name', 'value' => 'Renamed'],
        ]);

        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(EditEntry::class, ['record' => $entry->id])
            ->set('data.translations.en', 'Before')
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(['ar' => 'بعد', 'en' => 'Before'], $entry->fresh()->translations);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Filament AI assistant draft reviewed and saved.'
            && $context['operation'] === 'edit' && $context['saved_fields'] === ['translations.ar', 'name']);
    }

    public function test_it_rejects_a_draft_if_the_record_changed_after_it_was_opened(): void
    {
        $entry = Entry::query()->create(['name' => 'Before']);
        $draft = app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, [['field' => 'name', 'value' => 'Proposed']]);

        $form = Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(EditEntry::class, ['record' => $entry->id])
            ->assertFormSet(['name' => 'Proposed']);

        $entry->update(['name' => 'Concurrent edit']);
        $form->call('save')->assertStatus(409);
        $this->assertSame('Concurrent edit', $entry->fresh()->name);
    }

    public function test_drafts_are_bound_to_the_chosen_record(): void
    {
        $entry = Entry::query()->create(['name' => 'Original']);
        $other = Entry::query()->create(['name' => 'Other']);
        $draft = app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, [['field' => 'name', 'value' => 'Proposed']]);

        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(EditEntry::class, ['record' => $other->id])
            ->assertForbidden();
    }

    public function test_a_different_authorized_user_cannot_open_someone_elses_draft(): void
    {
        $draft = app(DraftStore::class)->prepare('entries', 'create', null, [['field' => 'name', 'value' => 'News']]);
        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));

        Livewire::withQueryParams(['assistantDraft' => $this->draftId($draft)])
            ->test(CreateEntry::class)
            ->assertForbidden();
        $this->assertDatabaseCount('entries', 0);
    }

    public function test_it_excludes_secret_fields_and_rejects_unsupported_patches(): void
    {
        $entry = Entry::query()->create(['name' => 'Safe', 'secret_code' => 'do-not-expose']);
        $registry = app(ResourceRegistry::class);
        $form = $registry->form(EntryResource::class, 'edit', (string) $entry->id)['form'];
        $this->assertSame(['name', 'translations.ar', 'translations.en'], array_column($registry->describe($form), 'key'));

        $this->expectException(ValidationException::class);
        app(DraftStore::class)->prepare('entries', 'edit', (string) $entry->id, [['field' => 'secret_code', 'value' => 'Replaced']]);
    }

    private function draftId(array $draft): string
    {
        parse_str(parse_url($draft['url'], PHP_URL_QUERY), $parameters);

        return $parameters['assistantDraft'];
    }

    public function test_action_choice_only_offers_available_toolbar_actions_and_prepares_the_exact_picked_action(): void
    {
        $first = Entry::query()->create(['name' => 'First']);
        $second = Entry::query()->create(['name' => 'Second']);
        $ids = [(string) $first->id, (string) $second->id];
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake([
            new ToolCall('list', 'list_actions', ['resource' => 'entries']),
            new ToolCall('ask', 'ask_action_choice', [
                'resource' => 'entries', 'operations' => ['bulk:publish', 'bulk:unpublish', 'bulk:missing'],
            ]),
            new ToolCall('premature', 'prepare_action', ['resource' => 'entries', 'operation' => 'bulk:publish']),
            'Which action?',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Change the status of the checked entries')
            ->call('send', null, $token, $ids)
            ->assertSee('Choose an action')
            ->assertSee('Or type your answer…')
            ->assertSet('draft', null);
        $choice = $chat->get('actionChoice');
        $this->assertSame(['bulk:publish', 'bulk:unpublish'], array_column($choice['options'], 'id'));

        $resumed = Livewire::test(AssistantChat::class)
            ->assertSee('Choose an action')
            ->call('chooseAction', $choice['id'], 'bulk:missing')->assertHasErrors('message')
            ->call('chooseAction', $choice['id'], 'bulk:publish')
            ->assertHasNoErrors()
            ->assertSet('actionChoice', null)
            ->assertSee('Review action');

        $this->assertSame('bulk:publish', $resumed->get('draft')['operation']);
        $this->assertSame($ids, array_column($resumed->get('draft')['records'], 'id'));
        $this->assertFalse($first->fresh()->published);
        $this->assertFalse($second->fresh()->published);
    }

    public function test_typed_action_clarification_keeps_the_original_selection_and_cannot_change_its_scope(): void
    {
        $entry = Entry::query()->create(['name' => 'Checked', 'published' => true]);
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake([
            new ToolCall('ask', 'ask_action_choice', ['resource' => 'entries', 'operations' => ['bulk:publish', 'bulk:unpublish']]),
            'Which action?',
            new ToolCall('wrong-target', 'prepare_action', [
                'resource' => 'entries', 'operation' => 'edit:delete', 'record_id' => (string) $entry->id,
            ]),
            new ToolCall('correct-target', 'prepare_action', ['resource' => 'entries', 'operation' => 'bulk:unpublish']),
            'Draft prepared',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Change the status of the checked entry')
            ->call('send', null, $token, [(string) $entry->id])
            ->assertSee('Choose an action');

        $chat->set('message', 'Please hide it from the catalog')
            ->call('answerActionChoice', $chat->get('actionChoice')['id'])
            ->assertHasNoErrors()
            ->assertSet('actionChoice', null)
            ->assertSee('Review action');
        $this->assertSame('bulk:unpublish', $chat->get('draft')['operation']);
        $this->assertTrue($entry->fresh()->published);
    }

    public function test_a_pending_action_choice_rechecks_availability_and_can_be_cancelled(): void
    {
        $entry = Entry::query()->create(['name' => 'Checked']);
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake([
            new ToolCall('ask', 'ask_action_choice', ['resource' => 'entries', 'operations' => ['bulk:publish', 'bulk:unpublish']]),
            'Which action?',
        ])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Change the checked entry')
            ->call('send', null, $token, [(string) $entry->id]);
        $choiceId = $chat->get('actionChoice')['id'];
        FilamentAiAssistantPlugin::current()->allowActionUsing(fn (Action $action): bool => $action->getName() !== 'publish');

        $chat->call('chooseAction', $choiceId, 'bulk:publish')
            ->assertHasErrors('message')
            ->assertSet('draft', null)
            ->assertSee('Choose an action')
            ->call('cancelActionChoice', $choiceId)
            ->assertHasNoErrors()
            ->assertSet('actionChoice', null)
            ->assertSee('Request cancelled. No changes were made.');
        $this->assertFalse($entry->fresh()->published);
    }

    public function test_assistant_bulk_actions_only_apply_to_the_explicit_selection_after_native_confirmation(): void
    {
        $one = Entry::query()->create(['name' => 'First item']);
        $two = Entry::query()->create(['name' => 'Second item']);
        $other = Entry::query()->create(['name' => 'Not selected']);
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];

        foreach (['publish' => true, 'unpublish' => false] as $operation => $published) {
            AssistantAgent::fake([
                new ToolCall('prepare', 'prepare_action', ['resource' => 'entries', 'operation' => $operation]),
                'Action proposed',
            ])->preventStrayPrompts();

            $proposal = Livewire::withQueryParams([])->test(AssistantChat::class)
                ->set('message', 'Please '.$operation.' the selected entries')
                ->call('send', null, $token, [(string) $one->id, (string) $two->id])
                ->assertHasNoErrors()
                ->assertSee('Review action')
                ->assertSee('First item')
                ->assertSee('Second item')
                ->get('draft');

            $this->assertSame([$one->id, $two->id], array_map('intval', array_column($proposal['records'], 'id')));
            $this->assertSame(! $published, $one->fresh()->published);

            $review = Livewire::withQueryParams(['assistantAction' => $proposal['id']])->test(ListEntries::class);
            $this->assertSame($operation, $review->instance()->getMountedAction()?->getName());
            $this->assertSame(! $published, $two->fresh()->published);
            $review->call('callMountedAction')->assertOk();

            $this->assertSame($published, $one->fresh()->published);
            $this->assertSame($published, $two->fresh()->published);
            $this->assertFalse($other->fresh()->published);
            $this->assertFalse(app(ActionProposalStore::class)->isPending($proposal['id']));
        }
    }

    public function test_assistant_single_delete_uses_the_existing_confirmation_and_does_not_run_on_open(): void
    {
        $entry = Entry::query()->create(['name' => 'Delete target']);
        $other = Entry::query()->create(['name' => 'Other record']);
        $proposal = app(ActionProposalStore::class)->prepare('entries', 'delete', (string) $entry->id);

        Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(EditEntry::class, ['record' => $other->id])->assertForbidden();

        $review = Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(EditEntry::class, ['record' => $entry->id]);

        $this->assertModelExists($entry);
        $this->assertSame('delete', $review->instance()->getMountedAction()?->getName());
        $review->call('callMountedAction')->assertOk();
        $this->assertModelMissing($entry);
        $this->assertModelExists($other);
    }

    public function test_native_row_action_opens_its_form_and_can_be_retried_after_native_validation(): void
    {
        config(['assistant-test.native-action-fixtures' => true]);
        FilamentAiAssistantPlugin::current()->actionsFor(EntryResource::class, ['row:rename']);
        $entry = Entry::query()->create(['name' => 'Original']);
        AssistantAgent::fake([
            new ToolCall('list', 'list_actions', ['resource' => 'entries', 'record_id' => (string) $entry->id]),
            new ToolCall('prepare', 'prepare_action', ['resource' => 'entries', 'operation' => 'row:rename', 'record_id' => (string) $entry->id]),
            'Action proposed',
        ])->preventStrayPrompts();

        $draft = Livewire::test(AssistantChat::class)
            ->set('message', 'Open the Rename entry action')
            ->call('send')
            ->assertHasNoErrors()
            ->assertSee('Rename entry')
            ->get('draft');

        $review = Livewire::withQueryParams(['assistantAction' => $draft['id']])->test(ListEntries::class)->assertOk();
        $this->assertSame('rename', $review->instance()->getMountedAction()?->getName());
        $this->assertSame('Original', $entry->fresh()->name);

        $review->call('callMountedAction')->assertHasErrors(['mountedActions.0.data.name' => 'required']);
        $this->assertTrue(app(ActionProposalStore::class)->isPending($draft['id']));
        $review->set('mountedActions.0.data.name', 'Renamed')
            ->call('callMountedAction')
            ->assertHasNoErrors();

        $this->assertSame('Renamed', $entry->fresh()->name);
        $this->assertFalse(app(ActionProposalStore::class)->isPending($draft['id']));
    }

    public function test_discovery_only_lists_native_actions_that_can_be_reviewed(): void
    {
        config(['assistant-test.native-action-fixtures' => true]);
        FilamentAiAssistantPlugin::current()->actionsFor(EntryResource::class, [
            'row:rename', 'row:hidden', 'row:denied', 'row:immediate', 'row:link', 'index:notice', 'bulk:publish',
        ]);
        $entry = Entry::query()->create(['name' => 'Original']);
        $store = app(ActionProposalStore::class);
        $selection = $store->selectionFor('entries', [(string) $entry->id]);

        $actions = collect($store->describeActions('entries', (string) $entry->id, $selection))->keyBy('id');

        $this->assertEqualsCanonicalizing(['row:rename', 'index:notice', 'bulk:publish'], $actions->keys()->all());
        $this->assertTrue($actions['row:rename']['input']);
        $this->assertFalse($actions['index:notice']['input']);
        $this->assertSame('Rename entry', $actions['row:rename']['label']);

        $this->expectException(ValidationException::class);
        $store->prepare('entries', 'row:immediate', (string) $entry->id);
    }

    public function test_a_checked_row_is_current_record_for_that_message_only(): void
    {
        $entry = Entry::query()->create(['name' => 'Checked row']);
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake(['Found.', 'Not selected.'])->preventStrayPrompts();

        $chat = Livewire::test(AssistantChat::class)
            ->set('message', 'Which record is checked?')
            ->call('send', null, $token, [(string) $entry->id])
            ->assertHasNoErrors()
            ->set('message', 'Is there still a selection?')
            ->call('send', null, $token, [])
            ->assertHasNoErrors();

        AssistantAgent::assertPrompted(function (AgentPrompt $prompt) use ($entry): bool {
            if (! $prompt->contains('Which record')) {
                return false;
            }

            $tool = collect($prompt->agent->tools())->first(fn ($tool): bool => $tool->name() === 'current_record');

            return $tool !== null && json_decode($tool->handle(new ToolRequest), true)['record']['record_id'] === (string) $entry->id;
        });
        AssistantAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('still a selection')
            && ! collect($prompt->agent->tools())->contains(fn ($tool): bool => $tool->name() === 'current_record'));
        $chat->assertSet('draft', null);
    }

    public function test_the_assistant_cannot_guess_one_of_several_checked_rows(): void
    {
        $first = Entry::query()->create(['name' => 'Blue entry']);
        $second = Entry::query()->create(['name' => 'Green entry']);
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake([
            new ToolCall('prepare', 'prepare_change', [
                'resource' => 'entries',
                'operation' => 'edit',
                'record_id' => (string) $first->id,
                'changes' => [['field' => 'name', 'value' => 'New name']],
            ]),
            'Draft prepared',
        ])->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Rename this entry')
            ->call('send', null, $token, [(string) $first->id, (string) $second->id])
            ->assertHasNoErrors()
            ->assertSee('Choose the correct record')
            ->assertSee('Blue entry')
            ->assertSee('Green entry')
            ->assertSet('draft', null);
    }

    public function test_chat_rejects_select_all_and_nonexistent_checked_ids_before_prompting(): void
    {
        $token = app(CurrentRecordContext::class)->issueList(EntryResource::class)['token'];
        AssistantAgent::fake()->preventStrayPrompts();

        Livewire::test(AssistantChat::class)
            ->set('message', 'Publish the checked rows')
            ->call('send', null, $token, [], true)
            ->assertSee('Selecting all matching records is not supported.')
            ->call('send', null, $token, ['9999'])
            ->assertHasErrors('message')
            ->assertSet('draft', null);

        AssistantAgent::assertNeverPrompted();
    }

    public function test_assistant_rejects_changed_records_and_tampered_bulk_selections(): void
    {
        $entry = Entry::query()->create(['name' => 'Selected']);
        $other = Entry::query()->create(['name' => 'Other']);
        $store = app(ActionProposalStore::class);
        $selection = $store->selectionFor('entries', [(string) $entry->id]);
        $proposal = $store->prepare('entries', 'publish', null, $selection);

        Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(ListEntries::class)->set('selectedTableRecords', [(string) $other->id])
            ->call('callMountedAction')->assertStatus(409);
        $this->assertFalse($other->fresh()->published);

        $review = Livewire::withQueryParams(['assistantAction' => $proposal['id']])->test(ListEntries::class);
        $entry->update(['name' => 'Changed']);
        $review->call('callMountedAction')->assertStatus(409);
        $this->assertFalse($entry->fresh()->published);
    }

    public function test_explicit_action_allowlists_can_restrict_native_bulk_delete_and_keep_its_description(): void
    {
        $entry = Entry::query()->create(['name' => 'Selected']);
        $store = app(ActionProposalStore::class);

        $selection = $store->selectionFor('entries', [(string) $entry->id]);
        $this->assertNotContains('bulk:delete', array_column($store->describeActions('entries', null, $selection), 'id'));

        FilamentAiAssistantPlugin::current()->actionsFor(EntryResource::class, ['bulk_delete']);
        $proposal = $store->prepare('entries', 'bulk_delete', null, $selection);
        $this->assertSame('Native toolbar delete description.', $proposal['warning']);
        $review = Livewire::withQueryParams(['assistantAction' => $proposal['id']])->test(ListEntries::class);

        $this->assertModelExists($entry);
        $review->call('callMountedAction')->assertOk();
        $this->assertModelMissing($entry);
    }

    public function test_action_proposals_require_a_table_selection_and_are_bound_to_the_admin(): void
    {
        $entry = Entry::query()->create(['name' => 'Selected']);
        $store = app(ActionProposalStore::class);
        try {
            $store->prepare('entries', 'publish', null);
            $this->fail('A bulk proposal was prepared without a selection.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Check the specific rows', $exception->getMessage());
        }
        $proposal = $store->prepare('entries', 'delete', (string) $entry->id);

        $this->actingAs(FixtureUser::query()->create(['allowed' => true]));
        Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(EditEntry::class, ['record' => $entry->id])->assertForbidden();
        $this->assertModelExists($entry);
    }

    public function test_confirmation_rechecks_record_permissions_and_an_expired_proposal_cannot_run(): void
    {
        $entry = Entry::query()->create(['name' => 'Selected']);
        $store = app(ActionProposalStore::class);
        $proposal = $store->prepare('entries', 'delete', (string) $entry->id);
        $review = Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(EditEntry::class, ['record' => $entry->id]);

        config(['assistant-test.delete_denied' => $entry->id]);
        $review->call('callMountedAction')->assertForbidden();
        $this->assertModelExists($entry);

        config(['assistant-test.delete_denied' => null]);
        $this->travel(31)->minutes();
        Livewire::withQueryParams(['assistantAction' => $proposal['id']])
            ->test(EditEntry::class, ['record' => $entry->id])->assertStatus(410);
        $this->assertModelExists($entry);
    }
}

final class FixturePanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->id('package-test')
            ->path('package-test')
            ->resources([EntryResource::class, ReadOnlyEntryResource::class])
            ->plugin(FilamentAiAssistantPlugin::make()
                ->actionsFor(EntryResource::class, ['publish', 'unpublish', 'delete'])
                ->aggregatesFor(EntryResource::class,
                    fields: ['price' => ['label' => 'Price']],
                )
                ->authorizeUsing(fn (FixtureUser $user): bool => (bool) $user->allowed));
    }
}

final class FixtureUser extends User
{
    protected $table = 'users';

    public $timestamps = false;

    protected $guarded = [];
}

final class Entry extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function category(): BelongsTo
    {
        return $this->belongsTo(FixtureCategory::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(FixtureBrand::class);
    }

    protected $casts = ['gallery' => 'array', 'search_reference_images' => 'array', 'documents' => 'array', 'translations' => 'array', 'published' => 'boolean', 'price' => 'decimal:2'];
}

final class FixtureCategory extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['name' => 'array'];
}

final class FixtureBrand extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['name' => 'array'];
}

final class EntryPolicy
{
    public function viewAny(FixtureUser $user): bool
    {
        return true;
    }

    public function view(FixtureUser $user, Entry $entry): bool
    {
        return config('assistant-test.view_denied') !== $entry->id;
    }

    public function create(FixtureUser $user): bool
    {
        return (bool) $user->allowed;
    }

    public function update(FixtureUser $user, Entry $entry): bool
    {
        return (bool) $user->allowed;
    }

    public function delete(FixtureUser $user, Entry $entry): bool
    {
        return $user->allowed && config('assistant-test.delete_denied') !== $entry->id;
    }

    public function deleteAny(FixtureUser $user): bool
    {
        return (bool) $user->allowed;
    }
}

final class EntryResource extends Resource
{
    protected static ?string $model = Entry::class;

    protected static ?string $recordTitleAttribute = 'name';

    public static function table(Table $table): Table
    {
        $publishActions = collect(['publish' => true, 'unpublish' => false])
            ->map(fn (bool $published, string $name): BulkAction => BulkAction::make($name)
                ->requiresConfirmation()
                ->authorizeIndividualRecords('update')
                ->action(fn (Collection $records) => $records->each->update(['published' => $published])))
            ->values()->all();

        if (config('assistant-test.native-action-fixtures')) {
            $table->recordActions([
                ActionGroup::make([
                    Action::make('rename')->label('Rename entry')->authorize('update')
                        ->schema([TextInput::make('name')->required()])
                        ->action(fn (Entry $record, array $data): bool => $record->update(['name' => $data['name']])),
                    Action::make('hidden')->hidden()->requiresConfirmation()->action(fn () => null),
                    Action::make('denied')->authorize(false)->requiresConfirmation()->action(fn () => null),
                    Action::make('immediate')->action(fn () => null),
                    Action::make('link')->url('/elsewhere')->requiresConfirmation()->action(fn () => null),
                ]),
            ]);
        }

        if (config('assistant-test.automatic-row-delete')) {
            $table->recordActions([DeleteAction::make()]);
        }

        return $table
            ->filters([
                TernaryFilter::make('published')->label('Visibility'),
                TernaryFilter::make('code')->label('Code availability')->nullable()
                    ->trueLabel('Has a code')->falseLabel('Missing code'),
                TernaryFilter::make('secret_code')->hidden(),
            ])
            ->toolbarActions([
                ...$publishActions,
                DeleteBulkAction::make()->authorizeIndividualRecords('delete')->modalDescription('Native toolbar delete description.'),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        if (config('assistant-test.native-form-failure')) {
            throw new \RuntimeException('Private fixture');
        }

        if (config('assistant-test.automatic-scalar-form')) {
            return $schema->components([TextInput::make('name')->required()->maxLength(60)]);
        }

        return $schema->components([
            TextInput::make('name')->required()->maxLength(60),
            ...(config('assistant-test.numeric-field') ? [TextInput::make('price')->numeric()->minValue(0)->label('Price (YER)')] : []),
            ...(config('assistant-test.relationships') ? [
                Select::make('category_id')->relationship('category', 'name')->getOptionLabelFromRecordUsing(fn (FixtureCategory $record): string => $record->name['en'])->required(),
                Select::make('brand_id')->relationship('brand', 'name', modifyQueryUsing: fn (Builder $query, Get $get): Builder => $query->where('category_id', $get('category_id'))->where('active', true))->getOptionLabelFromRecordUsing(fn (FixtureBrand $record): string => $record->name['en']),
            ] : []),
            ...(config('assistant-test.uploads') ? [
                FileUpload::make('main_image')->image()->disk('public')->directory('covers')->visibility('public'),
                FileUpload::make('gallery')->image()->multiple()->reorderable()->maxFiles(2)->disk('public')->directory('gallery')->visibility('public'),
                FileUpload::make('documents')->acceptedFileTypes(['text/plain'])->multiple()->maxFiles(2)->disk('local')->directory('documents')->visibility('private'),
                FileUpload::make('search_reference_images')->image()->multiple()->disk('local')->directory('references')->visibility('private')->imageEditor((bool) config('assistant-test.reference-editor')),
                FileUpload::make('protected_upload')->disabled(),
                FileUpload::make('renamed_upload')->getUploadedFileNameForStorageUsing(fn () => 'fixed.png'),
            ] : []),
            TextInput::make('translations.ar'),
            TextInput::make('translations.en'),
            TextInput::make('secret_code')->password(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEntries::route('/'),
            'create' => CreateEntry::route('/create'),
            'edit' => EditEntry::route('/{record}/edit'),
        ];
    }
}

final class ReadOnlyEntryResource extends Resource
{
    protected static ?string $slug = 'read-only-entries';

    protected static ?string $model = Entry::class;

    public static function getModelLabel(): string
    {
        return config('assistant-test.ambiguous-resource-name') ? 'entry' : parent::getModelLabel();
    }
}

final class ListEntries extends ListRecords
{
    protected static string $resource = EntryResource::class;

    protected function getHeaderActions(): array
    {
        return config('assistant-test.native-action-fixtures')
            ? [
                Action::make('notice')->requiresConfirmation()->action(fn () => null),
                Action::make('failure')->schema([TextInput::make('note')->required()])
                    ->action(fn (Action $action) => $action->failure()),
                Action::make('exception')->requiresConfirmation()
                    ->action(fn () => throw new \RuntimeException('Private internal detail')),
            ]
            : [];
    }
}

final class CreateEntry extends CreateRecord
{
    protected static string $resource = EntryResource::class;
}

final class EditEntry extends EditRecord
{
    protected static string $resource = EntryResource::class;

    protected function getHeaderActions(): array
    {
        $delete = DeleteAction::make();
        if (config('assistant-test.automatic-custom-delete')) {
            $delete->using(fn (): bool => false);
        }

        return [$delete];
    }
}

final class FixtureConfirmedSave implements ConfirmedSaveIntegration
{
    public function preview(CreateRecord|EditRecord $page, array $patch): ?array
    {
        return config('assistant-test.native-only') ? null : ['name' => config('assistant-test.normalized-name', $patch['name'])];
    }

    public function save(CreateRecord|EditRecord $page, array $input): void
    {
        $record = $page instanceof EditRecord ? $page->getRecord() : new Entry;
        $record->fill($input)->saveOrFail();
        if (config('assistant-test.reject-save')) {
            throw ValidationException::withMessages(['name' => 'Host rejected this change.']);
        }
    }
}

final class FixtureDirectDelete implements ConfirmedActionIntegration
{
    public function preview(Page $page, Model $record): ?string
    {
        return 'This entry will be permanently deleted.';
    }

    public function execute(Page $page, Model $record): void
    {
        $record->delete();
        if (config('assistant-test.reject-direct-delete')) {
            throw ValidationException::withMessages(['assistant' => 'Host rejected this deletion.']);
        }
    }
}
