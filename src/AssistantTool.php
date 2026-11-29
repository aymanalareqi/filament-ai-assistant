<?php

namespace Alareqi\FilamentAiAssistant;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final class AssistantTool implements Tool
{
    public const BUILT_INS = ['current_record', 'list_resources', 'list_records', 'search_records', 'ask_record_choice', 'describe_form', 'prepare_change', 'table_selection', 'list_actions', 'ask_action_choice', 'prepare_action', 'describe_aggregates', 'count_related_records', 'aggregate_records'];

    private ?Closure $guard = null;

    public function guardedBy(Closure $guard): self
    {
        $tool = clone $this;
        $tool->guard = $guard;

        return $tool;
    }

    public function __construct(
        private string $name,
        private string $description,
        private Closure $properties,
        private Closure $execute,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function schema(JsonSchema $schema): array
    {
        return ($this->properties)($schema);
    }

    public function handle(Request $request): string
    {
        abort_if($this->guard !== null && ! ($this->guard)(), 403);

        try {
            $result = ($this->execute)($request);
        } catch (ValidationException $exception) {
            $result = ['error' => $exception->getMessage()];
        }

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
