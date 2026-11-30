<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Filament\Actions\Action;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use UnitEnum;

/**
 * @phpstan-type QuickPrompt array{label: string, prompt: string, icon?: string, requiresRecord?: bool}
 * @phpstan-type AggregateField array{label: string|Closure(): string, unit?: string, scale?: int, scope?: Closure(Builder): void}
 * @phpstan-type AggregateCategory array{label: string|Closure(): string, options: array<string, string>|Closure(): array<string, string>}
 */
final class FilamentAiAssistantPlugin implements Plugin
{
    /** @var string|Closure(): string|null */
    private string|Closure|null $instructions = null;

    /** @var list<QuickPrompt>|(Closure(): list<QuickPrompt>)|null */
    private array|Closure|null $quickPrompts = null;

    /** @var bool|(Closure(): bool)|null */
    private bool|Closure|null $liveProgress = null;

    /** @var array{daily_budget: ?int, monthly_budget: ?int, warn_at_percentage: int}|null */
    private ?array $tokenBudget = null;

    private bool|Closure|null $chatExecution = null;

    private array $confirmedActions = [];

    /** Set the panel's preferred execution mode. No integrations are enabled by this setting alone. */
    public function chatExecution(bool|Closure $enabled = true): self
    {
        $this->chatExecution = $enabled;

        return $this;
    }

    /** @internal */
    public function usesAutomaticChatExecution(): bool
    {
        return $this->chatExecutionSetting() === true;
    }

    private function chatExecutionSetting(): ?bool
    {
        if ($this->chatExecution instanceof Closure) {
            return ($this->chatExecution)();
        }

        return $this->chatExecution ?? config('filament-ai-assistant.chat_execution');
    }

    /** Register a single-record, input-free native action with an equivalent host workflow. */
    public function confirmActionFor(string $resource, string $action, string $integration, bool $destructive = false): self
    {
        if (! preg_match('/^(row|edit|view):[a-zA-Z][a-zA-Z0-9_-]*$/D', $action)
            || ! is_subclass_of($integration, ConfirmedActionIntegration::class)) {
            throw new \InvalidArgumentException('Expected a single-record native action and a ConfirmedActionIntegration class.');
        }

        $this->confirmedActions[$resource][$action] = ['class' => $integration, 'destructive' => $destructive];

        return $this;
    }

    /** @internal */
    public function confirmedActionIntegration(string $resource, string $action): ?array
    {
        return $this->chatExecutionSetting() === true ? ($this->confirmedActions[$resource][$action] ?? null) : null;
    }

    /** @var array<class-string<resource>, class-string<ConfirmedSaveIntegration>> */
    private array $confirmedSaves = [];

    public function confirmSavesFor(string $resource, string $integration): self
    {
        if (! is_subclass_of($integration, ConfirmedSaveIntegration::class)) {
            throw new \InvalidArgumentException('Expected a ConfirmedSaveIntegration class.');
        }
        $this->confirmedSaves[$resource] = $integration;

        return $this;
    }

    public function confirmedSaveIntegration(string $resource): ?string
    {
        // Existing integrations were already explicitly opted in before the panel switch existed.
        return $this->chatExecutionSetting() === false ? null : ($this->confirmedSaves[$resource] ?? null);
    }

    private array $nativeNumericFieldEdits = [];

    /**
     * Opt a field into the host page’s existing partial-save lifecycle. The host must ensure
     * omitted fields and relationships are preserved, and eligibility must be side-effect free.
     *
     * @param  class-string<resource>  $resource
     * @param  Closure(Model): bool  $eligible
     * @param  list<string>  $reviewFields
     */
    public function nativeNumericFieldEditFor(string $resource, string $field, Closure $eligible, array $reviewFields = [], int $integerDigits = 10): self
    {
        if (! preg_match('/^[a-z][a-z0-9_]*$/D', $field) || ResourceRegistry::isSensitiveField($field)
            || $integerDigits < 1 || $integerDigits > 12 || count($reviewFields) > 24) {
            throw new \InvalidArgumentException('Expected a safe top-level numeric field and a bounded review field list.');
        }
        $this->nativeNumericFieldEdits[$resource][$field] = compact('eligible', 'reviewFields', 'integerDigits');

        return $this;
    }

    /** @internal */
    public function nativeNumericFieldEdit(string $resource, string $field): ?array
    {
        return $this->usesAutomaticChatExecution() ? ($this->nativeNumericFieldEdits[$resource][$field] ?? null) : null;
    }

    private array $resourceRelationshipSelections = [];

    /**
     * Register an exact-name Eloquent query for a single native BelongsTo field.
     * Register prerequisite fields first. The query must preserve application and tenant scope.
     */
    public function relationshipSelectionFor(string $resource, string $field, Closure $query, array $dependsOn = []): self
    {
        $registered = $this->resourceRelationshipSelections[$resource] ?? [];
        if (! preg_match('/^[a-z][a-z0-9_]*$/D', $field) || isset($registered[$field])
            || array_diff($dependsOn, array_keys($registered))) {
            throw new \InvalidArgumentException('Register relationship fields once, after all their prerequisites.');
        }
        $this->resourceRelationshipSelections[$resource][$field] = ['query' => $query, 'depends_on' => $dependsOn];

        return $this;
    }

    /** @internal */
    public function relationshipSelections(string $resource): array
    {
        return $this->resourceRelationshipSelections[$resource] ?? [];
    }

    private array $tools = [];

    private ?Closure $roleOptions = null;

    private ?Closure $userRoles = null;

    private ?Closure $manageTools = null;

    public function tool(AssistantTool $tool, Closure $authorize, ?string $resource = null): self
    {
        $name = $tool->name();
        if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) || isset($this->tools[$name]) || in_array($name, AssistantTool::BUILT_INS, true)) {
            throw new \InvalidArgumentException("Invalid or duplicate assistant tool name [$name].");
        }
        $this->tools[$name] = compact('tool', 'authorize', 'resource');

        return $this;
    }

    public function withToolRestrictions(Closure $roles, Closure $rolesForUser, Closure $authorize): self
    {
        $this->roleOptions = $roles;
        $this->userRoles = $rolesForUser;
        $this->manageTools = $authorize;

        return $this;
    }

    public function toolNames(): array
    {
        return [...AssistantTool::BUILT_INS, ...array_keys($this->tools)];
    }

    public function roleOptions(): array
    {
        return ($this->roleOptions)();
    }

    public function canManageTools(): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = $panel?->auth()->user();

        return $user && $this->manageTools && ($this->manageTools)($user, $panel);
    }

    public function restrictsTool(string $name): bool
    {
        if ($this->userRoles === null) {
            return false;
        }

        $panel = Filament::getCurrentPanel();
        $roles = ($this->userRoles)($panel->auth()->user(), $panel);

        return ToolRestrictionPage::restrictions()->where('tool', $name)->whereIn('role', $roles)->exists();
    }

    public function availableTools(array $builtIns, ?string $pageResource): array
    {
        if (! $this->canUse()) {
            return [];
        }
        $scope = $this->chatScope();
        $tools = [];
        foreach ([...$builtIns, ...array_column($this->tools, 'tool')] as $tool) {
            $name = $tool->name();
            $guard = function () use ($scope, $name, $pageResource): bool {
                if (self::current() !== $this || ! $this->canUse() || $this->chatScope() !== $scope || $this->restrictsTool($name)) {
                    return false;
                }
                $definition = $this->tools[$name] ?? null;
                if ($definition === null) {
                    return true;
                }
                $resource = $definition['resource'];
                $panel = Filament::getCurrentPanel();

                return ($resource === null || (app(ResourceRegistry::class)->contains($resource) && $resource::getSlug($panel) === $pageResource))
                    && ($definition['authorize'])($panel->auth()->user(), $panel);
            };
            if ($guard()) {
                $tools[] = $tool->guardedBy($guard);
            }
        }

        return $tools;
    }

    private ?Closure $authorizer = null;

    private ?Closure $activityAuthorizer = null;

    private string|UnitEnum|null $activityNavigationGroup = null;

    private ?Closure $resourceFilter = null;

    private ?Closure $fieldFilter = null;

    private bool $discoversActions = false;

    private ?Closure $actionFilter = null;

    /** @var array<class-string<resource>, list<string>> */
    private array $resourceActions = [];

    /** @var array<class-string<resource>, array{fields: array<string, AggregateField>, categories: array<string, AggregateCategory>}> */
    private array $resourceAggregates = [];

    public static function make(): self
    {
        return new self;
    }

    public static function current(): ?self
    {
        $panel = Filament::getCurrentPanel();

        if (! $panel?->hasPlugin('filament-ai-assistant')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-ai-assistant');

        return $plugin instanceof self ? $plugin : null;
    }

    public function getId(): string
    {
        return 'filament-ai-assistant';
    }

    public function register(Panel $panel): void
    {
        $panel->authenticatedTenantRoutes(static function (): void {
            Route::get('assistant-drafts/{draft}/preview/{field}/{token}', [DraftAttachmentController::class, 'preview'])
                ->whereUuid('draft')->where('field', '[a-z][a-z0-9_]*')->where('token', '[a-f0-9]{64}')->name('assistant-attachment-preview');
            Route::post('assistant-drafts/{draft}/attachments', DraftAttachmentController::class)
                ->whereUuid('draft')->middleware('throttle:20,1')->block()->name('assistant-attachments');
            Route::post('assistant-drafts/{draft}/discard-attachments', [DraftAttachmentController::class, 'discard'])
                ->whereUuid('draft')->middleware('throttle:20,1')->block()->name('assistant-discard-attachments');
        });

        if ($this->manageTools !== null) {
            $panel->pages([ToolRestrictionPage::class]);
        }

        if ($this->recordsActivity()) {
            $panel->pages([AssistantActivityPage::class]);
        }

        $panel->renderHook(
            PanelsRenderHook::BODY_END,
            fn (): View|string => $this->canUse()
                ? view('filament-ai-assistant::launcher', ['chatScope' => $this->chatScope()])
                : '',
        );
    }

    public function boot(Panel $panel): void {}

    /** @param Closure(Authenticatable, Panel): bool $authorize */
    public function withActivity(Closure $authorize, string|UnitEnum|null $navigationGroup = null): self
    {
        $this->activityAuthorizer = $authorize;
        $this->activityNavigationGroup = $navigationGroup;

        return $this;
    }

    public function recordsActivity(): bool
    {
        return $this->activityAuthorizer !== null;
    }

    public function canViewActivity(): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = $panel?->auth()->user();

        return $this->activityAuthorizer !== null && $user !== null
            && ($this->activityAuthorizer)($user, $panel);
    }

    public function getActivityNavigationGroup(): string|UnitEnum|null
    {
        return $this->activityNavigationGroup;
    }

    /** @param string|Closure(): string $instructions */
    public function instructions(string|Closure $instructions): self
    {
        $this->instructions = $instructions;

        return $this;
    }

    public function getInstructions(): ?string
    {
        return $this->instructions instanceof Closure ? ($this->instructions)() : $this->instructions;
    }

    /** @param bool|(Closure(): bool) $enabled */
    public function liveProgress(bool|Closure $enabled = true): self
    {
        $this->liveProgress = $enabled;

        return $this;
    }

    public function hasLiveProgress(): bool
    {
        return $this->liveProgress instanceof Closure
            ? ($this->liveProgress)()
            : ($this->liveProgress ?? (bool) config('filament-ai-assistant.live_progress', true));
    }

    public function tokenBudget(?int $daily = null, ?int $monthly = null, int $warnAtPercentage = 80): self
    {
        $this->tokenBudget = ['daily_budget' => $daily, 'monthly_budget' => $monthly, 'warn_at_percentage' => $warnAtPercentage];

        return $this;
    }

    /** @return array{daily_budget: ?int, monthly_budget: ?int, warn_at_percentage: int} */
    public function getTokenBudget(): array
    {
        $settings = $this->tokenBudget ?? config('filament-ai-assistant.token_budget', []);
        $positive = static fn (mixed $value): ?int => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;

        return [
            'daily_budget' => $positive($settings['daily_budget'] ?? null),
            'monthly_budget' => $positive($settings['monthly_budget'] ?? null),
            'warn_at_percentage' => min(100, $positive($settings['warn_at_percentage'] ?? null) ?? 80),
        ];
    }

    /** @param list<QuickPrompt>|(Closure(): list<QuickPrompt>) $prompts */
    public function quickPrompts(array|Closure $prompts): self
    {
        $this->quickPrompts = $prompts;

        return $this;
    }

    /** @return list<QuickPrompt> */
    public function getQuickPrompts(): array
    {
        if ($this->quickPrompts instanceof Closure) {
            return ($this->quickPrompts)();
        }

        return $this->quickPrompts ?? [
            [
                'label' => __('filament-ai-assistant::assistant.examples.manage'),
                'prompt' => __('filament-ai-assistant::assistant.examples.manage'),
                'icon' => 'heroicon-o-chat-bubble-left-right',
            ],
            [
                'label' => __('filament-ai-assistant::assistant.examples.find'),
                'prompt' => __('filament-ai-assistant::assistant.examples.find'),
                'icon' => 'heroicon-o-magnifying-glass',
            ],
        ];
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  list<string>  $actions
     */
    public function actionsFor(string $resource, array $actions): self
    {
        $this->resourceActions[$resource] = $actions;

        return $this;
    }

    /** @return list<string> */
    public function getResourceActions(string $resource): array
    {
        return $this->resourceActions[$resource] ?? [];
    }

    public function discoverActions(bool $enabled = true): self
    {
        $this->discoversActions = $enabled;

        return $this;
    }

    /** @param Closure(Action, class-string<resource>, string): bool $callback */
    public function allowActionUsing(Closure $callback): self
    {
        $this->actionFilter = $callback;

        return $this;
    }

    public function hasActionDiscovery(string $resource): bool
    {
        return $this->discoversActions || $this->getResourceActions($resource) !== [];
    }

    public function allowsNativeAction(string $resource, string $key, Action $action): bool
    {
        if ($this->actionFilter !== null && ! ($this->actionFilter)($action, $resource, $key)) {
            return false;
        }

        if (array_key_exists($resource, $this->resourceActions)) {
            $actions = array_map(app(NativeResourceActions::class)->canonical(...), $this->getResourceActions($resource));

            return in_array($key, $actions, true);
        }

        return $this->discoversActions;
    }

    /** @param Closure(Authenticatable, Panel): bool $callback */
    public function authorizeUsing(Closure $callback): self
    {
        $this->authorizer = $callback;

        return $this;
    }

    /** @param Closure(class-string<resource>): bool $callback */
    public function allowResourceUsing(Closure $callback): self
    {
        $this->resourceFilter = $callback;

        return $this;
    }

    /** @param class-string<resource> $resource */
    public function allowsResource(string $resource): bool
    {
        return $this->resourceFilter === null || ($this->resourceFilter)($resource);
    }

    /** @param Closure(class-string<resource>, string): bool $callback */
    public function allowFieldUsing(Closure $callback): self
    {
        $this->fieldFilter = $callback;

        return $this;
    }

    /** @param class-string<resource> $resource */
    public function allowsField(string $resource, string $path): bool
    {
        return $this->fieldFilter === null || ($this->fieldFilter)($resource, $path);
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  array<string, AggregateField>  $fields
     * @param  array<string, AggregateCategory>  $categories
     */
    public function aggregatesFor(string $resource, array $fields = [], array $categories = []): self
    {
        $this->resourceAggregates[$resource] = ['fields' => $fields, 'categories' => $categories];

        return $this;
    }

    /**
     * @param  class-string<resource>  $resource
     * @return array{fields: array<string, AggregateField>, categories: array<string, AggregateCategory>}
     */
    public function getResourceAggregates(string $resource): array
    {
        return $this->resourceAggregates[$resource] ?? ['fields' => [], 'categories' => []];
    }

    public function canUse(): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = $panel?->auth()->user();

        return $user !== null && ($this->authorizer !== null
            ? ($this->authorizer)($user, $panel)
            : Gate::forUser($user)->allows('use-filament-ai-assistant'));
    }

    public function chatScope(): string
    {
        $panel = Filament::getCurrentPanel();
        $tenant = Filament::getTenant();

        return hash('sha256', serialize([
            $panel->getId(),
            $panel->getAuthGuard(),
            (string) $panel->auth()->id(),
            $tenant === null ? null : [$tenant::class, (string) $tenant->getKey()],
        ]));
    }
}
