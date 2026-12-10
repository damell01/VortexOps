<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Owner-only message review</x-slot>
        <x-slot name="description">Read-only oversight of retained messages. Participants shown are current members, not historical recipients. Opening this page is logged. No read receipts or notifications are generated.</x-slot>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="source" aria-label="Message source">
                    <option value="messenger">Team messenger</option>
                    <option value="legacy">Legacy admin conversations</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input type="search" wire:model.live.debounce.500ms="search" placeholder="Search message or sender" aria-label="Search messages" />
            </x-filament::input.wrapper>
        </div>
    </x-filament::section>
    <x-filament::section>
        @if($rows)
            <div class="divide-y divide-gray-200 dark:divide-gray-700">
                @forelse($rows as $row)
                    <article class="py-4 space-y-2" wire:key="audit-{{ $source }}-{{ $row->id }}">
                        <div class="flex flex-wrap justify-between gap-2">
                            <strong>{{ $row->sender ?? 'Deleted account' }}</strong>
                            <span class="text-sm text-gray-500">{{ \App\Support\BusinessTime::local(\Illuminate\Support\Carbon::parse($row->created_at))->format('M j, Y g:i a T') }}</span>
                        </div>
                        <p class="text-sm text-gray-500">{{ $row->conversation_name ?: 'Conversation' }} · Current members: {{ $row->participants ?: 'None recorded' }}</p>
                        <p class="whitespace-pre-wrap break-words">{{ $row->body ?: '[No text — attachment or other message]' }}</p>
                    </article>
                @empty
                    <p class="py-4">No matching messages.</p>
                @endforelse
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-4">
                <x-filament::button color="gray" wire:click="goToPage({{ max(1, $auditPage - 1) }})" :disabled="$rows->onFirstPage()">Previous</x-filament::button>
                <span>Page {{ $rows->currentPage() }} of {{ $rows->lastPage() }} · {{ $rows->total() }} messages</span>
                <x-filament::button color="gray" wire:click="goToPage({{ $auditPage + 1 }})" :disabled="! $rows->hasMorePages()">Next</x-filament::button>
            </div>
        @else
            <p>This message store is unavailable.</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
