<?php

namespace Alareqi\FilamentAiAssistant;

use Filament\Pages\Page;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ToolRestrictionPage extends Page
{
    protected static ?string $navigationLabel = 'Assistant tool restrictions';

    protected static ?string $title = 'Assistant tool restrictions';

    protected string $view = 'filament-ai-assistant::tool-restrictions';

    public string $role = '';

    public static function canAccess(): bool
    {
        return FilamentAiAssistantPlugin::current()?->canManageTools() ?? false;
    }

    public static function restrictions(): Builder
    {
        return DB::table('filament_ai_assistant_tool_denials')->where('scope', AssistantActivityRecorder::scope());
    }

    public function setDenied(string $name, bool $denied): void
    {
        abort_unless(self::canAccess(), 403);
        $plugin = FilamentAiAssistantPlugin::current();
        abort_unless(in_array($this->role, $plugin->roleOptions(), true) && in_array($name, $plugin->toolNames(), true), 422);
        $key = ['scope' => AssistantActivityRecorder::scope(), 'role' => $this->role, 'tool' => $name];
        if ($denied) {
            DB::table('filament_ai_assistant_tool_denials')->upsert([$key], array_keys($key), ['tool']);
        } else {
            self::restrictions()->where('role', $this->role)->where('tool', $name)->delete();
        }
    }

    protected function getViewData(): array
    {
        abort_unless(self::canAccess(), 403);
        $plugin = FilamentAiAssistantPlugin::current();

        return [
            'roles' => $plugin->roleOptions(),
            'tools' => $plugin->toolNames(),
            'denied' => self::restrictions()->where('role', $this->role)->pluck('tool')->all(),
        ];
    }
}
