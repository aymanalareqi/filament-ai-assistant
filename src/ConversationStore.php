<?php

namespace Alareqi\FilamentAiAssistant;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ConversationStore
{
    private const CONVERSATIONS = 'filament_ai_assistant_conversations';

    private const MESSAGES = 'filament_ai_assistant_messages';

    /** @return list<array{id: string, title: string, updated_at: string}> */
    public function recent(string $scope, int $limit): array
    {
        return $this->conversations($scope)
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)
            ->get(['id', 'title', 'updated_at'])
            ->map(fn (object $row): array => [
                'id' => $row->id,
                'title' => Crypt::decryptString($row->title),
                'updated_at' => $row->updated_at,
            ])->all();
    }

    /** @return array{title: string, version: int, state: array<string, mixed>, messages: list<array{role: string, text: string}>}|null */
    public function load(string $scope, string $id, int $limit): ?array
    {
        $row = $this->conversations($scope)->where('id', $id)->first();
        if ($row === null) {
            return null;
        }

        $messages = DB::table(self::MESSAGES)->where('conversation_id', $id)
            ->orderByDesc('id')->limit($limit)->get(['role', 'content'])
            ->map(fn (object $message): array => ['role' => $message->role, 'text' => Crypt::decryptString($message->content)])
            ->reverse()->values()->all();

        return [
            'title' => Crypt::decryptString($row->title),
            'version' => (int) $row->version,
            'state' => json_decode(Crypt::decryptString($row->state), true, flags: JSON_THROW_ON_ERROR),
            'messages' => $messages,
        ];
    }

    /**
     * @param  list<array{role: string, text: string}>  $messages
     * @param  array<string, mixed>  $state
     */
    public function create(string $scope, array $messages, array $state, ?string $importId = null): string
    {
        $id = $importId ?? (string) Str::uuid7();
        $title = Str::limit(Str::squish($messages[0]['text']), 64);
        $now = now()->format('Y-m-d H:i:s.u');
        $attributes = [
            'id' => $id,
            'scope' => $scope,
            'title' => Crypt::encryptString($title),
            'state' => $this->encodeState($state),
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::transaction(function () use ($attributes, $messages, $id, $importId): void {
            $conversations = DB::table(self::CONVERSATIONS);
            $inserted = $importId === null ? $conversations->insert($attributes) : $conversations->insertOrIgnore($attributes);

            if ($inserted) {
                $this->insertMessages($id, $messages);
            }
        });

        return $id;
    }

    /**
     * @param  list<array{role: string, text: string}>  $messages
     * @param  array<string, mixed>  $state
     */
    public function append(string $scope, string $id, int $version, array $messages, array $state): bool
    {
        return DB::transaction(function () use ($scope, $id, $version, $messages, $state): bool {
            $updated = $this->conversations($scope)->where('id', $id)->where('version', $version)->update([
                'state' => $this->encodeState($state),
                'version' => $version + 1,
                'updated_at' => now()->format('Y-m-d H:i:s.u'),
            ]);

            if ($updated === 0) {
                return false;
            }

            $this->insertMessages($id, $messages);

            return true;
        });
    }

    public function delete(string $scope, string $id): bool
    {
        return $this->conversations($scope)->where('id', $id)->delete() === 1;
    }

    private function conversations(string $scope): Builder
    {
        return DB::table(self::CONVERSATIONS)->where('scope', $scope);
    }

    /** @param  list<array{role: string, text: string}>  $messages */
    private function insertMessages(string $id, array $messages): void
    {
        DB::table(self::MESSAGES)->insert(array_map(fn (array $message): array => [
            'conversation_id' => $id,
            'role' => $message['role'],
            'content' => Crypt::encryptString($message['text']),
        ], $messages));
    }

    /** @param array<string, mixed> $state */
    private function encodeState(array $state): string
    {
        return Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR));
    }
}
