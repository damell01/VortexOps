<x-filament::modal id="end-of-stream-checklist" width="lg">
    <x-slot name="heading">End of Stream Checklist</x-slot>
    <x-slot name="description">Check off every item before submitting your stream report.</x-slot>
    <div class="grid gap-3">
        @foreach(\App\Support\EndOfStreamChecklist::ITEMS as $key => $label)
            <div wire:key="submission-checklist-{{ $key }}">
                <label class="flex items-start gap-3 rounded-lg border p-3" for="submission-checklist-{{ $key }}">
                    <input type="checkbox" id="submission-checklist-{{ $key }}" wire:model="submissionChecklist.{{ $key }}" class="mt-1 rounded" />
                    <span>{{ $label }}</span>
                </label>
                @error('submissionChecklist.' . $key)<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
            </div>
        @endforeach
    </div>
    <x-slot name="footerActions">
        <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: 'end-of-stream-checklist' })">Cancel</x-filament::button>
        <x-filament::button wire:click="{{ $submitAction }}" wire:loading.attr="disabled" wire:target="{{ $submitAction }}"
            x-bind:disabled="! ['restock', 'clean_desk', 'organize_inventory', 'cancellations', 'labels', 'scan_sheet', 'sanitize'].every(key => $wire.submissionChecklist?.[key] === true)">Submit report</x-filament::button>
    </x-slot>
</x-filament::modal>
