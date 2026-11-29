<x-filament-panels::page>
    <label>Role
        <select wire:model.live="role">
            <option value="">Choose a role</option>
            @foreach ($roles as $option)
                <option value="{{ $option }}">{{ $option }}</option>
            @endforeach
        </select>
    </label>
    @if (in_array($role, $roles, true))
        <fieldset wire:key="restrictions-{{ $role }}">
            <legend>Block tools for this role</legend>
            @foreach ($tools as $tool)
                <label class="block">
                    <input type="checkbox" @checked(in_array($tool, $denied, true))
                        wire:change="setDenied('{{ $tool }}', $event.target.checked)" />
                    {{ $tool }}
                </label>
            @endforeach
        </fieldset>
    @endif
</x-filament-panels::page>
