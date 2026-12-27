{{-- Phone only: where you are in the swipe row just above. --}}
<div class="vxs-dots" aria-hidden="true" x-data="{ index: 0, count: 0 }" x-on:vxs-rail="index = $event.detail.index; count = $event.detail.count" x-show="count > 1" x-cloak>
    <template x-if="count <= 8">
        <span class="vxs-dots__row">
            <template x-for="i in count" :key="i">
                <button type="button" tabindex="-1" class="vxs-dots__dot" :class="{ 'is-on': i - 1 === index }" x-on:click="Alpine.$data($el.closest('.vxs-section').querySelector('[data-vxs-rail]')).go(i - 1)"></button>
            </template>
        </span>
    </template>
    <template x-if="count > 8"><span class="vxs-dots__text" x-text="(index + 1) + ' of ' + count"></span></template>
</div>
