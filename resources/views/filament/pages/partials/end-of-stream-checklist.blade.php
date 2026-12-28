@php($checklistKeys = json_encode(array_keys(\App\Support\EndOfStreamChecklist::ITEMS), JSON_THROW_ON_ERROR))
<x-filament::modal id="end-of-stream-checklist" width="lg">
    <x-slot name="heading">End of Stream Checklist</x-slot>
    <x-slot name="description">Confirm every task before submitting your stream report.</x-slot>
    <div class="vx-checklist" x-data="{ keys: {{ $checklistKeys }} }">
        <div class="vx-checklist-toolbar">
            <p class="vx-checklist-progress" aria-live="polite" x-text="keys.filter(key => $wire.submissionChecklist?.[key] === true).length + ' of ' + keys.length + ' complete'">0 of {{ count(\App\Support\EndOfStreamChecklist::ITEMS) }} complete</p>
            <button type="button" class="vx-checklist-mark-all"
                x-on:click="$wire.$set('submissionChecklist', Object.fromEntries(keys.map(key => [key, ! keys.every(item => $wire.submissionChecklist?.[item] === true)])), false)"
                x-text="keys.every(key => $wire.submissionChecklist?.[key] === true) ? 'Clear all' : 'Mark all complete'">Mark all complete</button>
        </div>
        <div class="vx-checklist-items">
            @foreach(\App\Support\EndOfStreamChecklist::ITEMS as $key => $label)
                <div wire:key="submission-checklist-{{ $key }}">
                    <label class="vx-checklist-row" for="submission-checklist-{{ $key }}">
                        <input type="checkbox" id="submission-checklist-{{ $key }}" wire:model="submissionChecklist.{{ $key }}" class="vx-checklist-checkbox" />
                        <span>{{ $label }}</span>
                    </label>
                    @error('submissionChecklist.' . $key)<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
                </div>
            @endforeach
        </div>
    </div>
    <x-slot name="footerActions">
        <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'end-of-stream-checklist' })">Cancel</x-filament::button>
        <x-filament::button wire:click="{{ $submitAction }}" wire:loading.attr="disabled" wire:target="{{ $submitAction }}"
            x-bind:disabled="! ({{ $checklistKeys }}).every(key => $wire.submissionChecklist?.[key] === true)">Submit report</x-filament::button>
    </x-slot>
</x-filament::modal>
