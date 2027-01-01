<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
            Use Deactivate to stop a worker signing in without losing their history. Deletion is reserved for unused accounts.
        </div>
        {{ $this->table }}
    </div>
</x-filament-panels::page>
