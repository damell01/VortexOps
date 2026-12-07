<div>
    @if($item)
        @teleport('body')
            <div data-vx-dialog data-inventory-item-history role="dialog" aria-modal="true" aria-labelledby="vx-item-history-title"
                style="position:fixed;inset:0;z-index:2147482500;display:flex;align-items:center;justify-content:center;padding:max(1rem,env(safe-area-inset-top)) max(1rem,env(safe-area-inset-right)) max(1rem,env(safe-area-inset-bottom)) max(1rem,env(safe-area-inset-left));box-sizing:border-box;background:rgba(15,23,42,.65)"
                x-data="{ visible: true, dismiss() { if (!this.visible) return; this.visible = false; this.$wire.close(); } }"
                x-show="visible" x-cloak x-trap.inert.noscroll="visible"
                x-init="$nextTick(() => $refs.closeHistory.focus())" x-on:keydown.escape.window="dismiss()" x-on:click.self="dismiss()">
                <section class="rounded-2xl bg-white text-gray-950 shadow-2xl dark:bg-gray-900 dark:text-white" style="display:flex;flex-direction:column;width:min(90rem,100%);max-height:100%;min-width:0;overflow:hidden">
                    <header class="flex shrink-0 items-center justify-between gap-3 border-b border-gray-200 p-4 dark:border-gray-700">
                        <h2 id="vx-item-history-title" class="text-xl font-semibold">Stock history</h2>
                        <button type="button" x-ref="closeHistory" x-on:click="dismiss()" aria-label="Close stock history" class="rounded-lg border border-gray-300 px-3 py-2 dark:border-gray-700">✕</button>
                    </header>
                    <div style="flex:1 1 auto;min-height:0;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain" class="p-4 sm:p-6">
                        @include('filament.components.inventory-history')
                    </div>
                    <footer class="shrink-0 border-t border-gray-200 p-4 dark:border-gray-700">
                        <button type="button" x-on:click="dismiss()" class="rounded-lg border border-gray-300 px-4 py-2 font-semibold dark:border-gray-700">Close</button>
                    </footer>
                </section>
            </div>
        @endteleport
    @endif
</div>
