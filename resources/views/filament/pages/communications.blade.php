<x-filament-panels::page>
<div class="vxc vxc-redesign vxc-2026" data-vx-page="communications">
    <div class="vxc-preview"><span><x-filament::icon icon="heroicon-o-lock-closed" /><strong>Admin pilot</strong></span><p>Only owner, super admin and admin accounts can access this pilot. Published announcements go to the selected audience.</p></div>
    <div class="vxc-workspace">
    @if ($tab === 'messages')
    <div class="vxc-tabs" role="group" aria-label="Communication workspace">
        <button type="button" wire:click="changeTab('messages')" aria-pressed="{{ $tab === 'messages' ? 'true' : 'false' }}"><x-filament::icon icon="heroicon-o-chat-bubble-left-right" />Messages @if ($unreadTotal)<span class="vxc-unread">{{ $unreadTotal }}</span>@endif</button>
        <button type="button" wire:click="changeTab('announcements')" aria-pressed="{{ $tab === 'announcements' ? 'true' : 'false' }}"><x-filament::icon icon="heroicon-o-megaphone" />Announcements</button>
    </div>
    @endif
    @if ($tab === 'messages' && config('chatify-preview.enabled', false))
        <section class="vxc-chatify-entry" aria-label="Team messages">
            <span class="vxc-chatify-icon"><x-filament::icon icon="heroicon-o-chat-bubble-left-right" /></span>
            <h2>Team messages</h2>
            <p>Open the full messenger for direct messages, group chats, attachments and conversation search.</p>
            <a class="vxc-chatify-open" href="{{ url('/chatify') }}">Open messenger <x-filament::icon icon="heroicon-o-arrow-up-right" /></a>
        </section>
    @elseif ($tab === 'messages')
        <div class="vxc-inbox" wire:poll.visible.15s>
            <section class="vxc-threads" aria-label="Conversations">
                <div class="vxc-section-head"><h2>Inbox @if ($unreadTotal)<span class="vxc-unread">{{ $unreadTotal }}</span>@endif</h2><x-filament::button size="sm" icon="heroicon-o-pencil-square" x-on:click="$dispatch('open-modal', {id: 'communication-new-chat'})" aria-label="New conversation">New chat</x-filament::button></div>
                <div class="vxc-inbox-tools"><label class="vxc-search"><x-filament::icon icon="heroicon-o-magnifying-glass" /><input type="search" wire:model.live.debounce.300ms="inboxSearch" placeholder="Search conversations…" aria-label="Search conversations"></label><div class="vxc-filter-pills" role="group" aria-label="Inbox filter">@foreach (['all' => 'All', 'unread' => 'Unread', 'groups' => 'Groups'] as $key => $label)<button type="button" wire:click="$set('inboxFilter', '{{ $key }}')" aria-pressed="{{ $inboxFilter === $key ? 'true' : 'false' }}">{{ $label }}</button>@endforeach</div></div>
                @forelse ($threads as $thread)
                    <button type="button" wire:click="selectConversation({{ $thread->id }})" class="vxc-thread {{ $conversationId === $thread->id ? 'is-selected' : '' }}" @if ($conversationId === $thread->id) aria-current="true" @endif wire:key="thread-{{ $thread->id }}">
                        <span class="vxc-avatar">@if ($thread->kind === 'group')<x-filament::icon icon="heroicon-o-user-group" />@else{{ mb_strtoupper(mb_substr($thread->labelFor(auth()->user()), 0, 2)) }}@endif</span><span class="vxc-thread-copy"><span><b>{{ $thread->labelFor(auth()->user()) }}</b><time>{{ $thread->last_message_at ? \App\Support\BusinessTime::local($thread->last_message_at)->format('g:i a') : '' }}</time></span><span><small>{{ \Illuminate\Support\Str::limit($thread->latestMessage?->body ?: ($thread->messages_count ? 'Attachment' : 'Start the conversation'), 70) }}</small>@if ($thread->unread_count)<span class="vxc-unread" aria-label="{{ $thread->unread_count }} unread messages">{{ $thread->unread_count }}</span>@endif</span></span>
                    </button>
                @empty
                    <div class="vxc-empty"><x-filament::icon icon="heroicon-o-chat-bubble-left-right" /><h3>{{ $inboxSearch || $inboxFilter !== 'all' ? 'No matching conversations' : 'Your team inbox' }}</h3><p>Start a direct chat or create a group to try the owner preview.</p></div>
                @endforelse
                @if ($threads->hasPages())<div class="vxc-pages"><button type="button" wire:click="paginateSection('threadPage', {{ max(1, $threadPage - 1) }})" @disabled($threads->onFirstPage())>Previous</button><span>{{ $threads->currentPage() }} / {{ $threads->lastPage() }}</span><button type="button" wire:click="paginateSection('threadPage', {{ $threadPage + 1 }})" @disabled(! $threads->hasMorePages())>Next</button></div>@endif
            </section>
            <section class="vxc-conversation" aria-label="Message thread" x-data="{ infoOpen: false }">
                @if ($selected)
                    <div class="vxc-section-head vxc-chat-head"><span class="vxc-avatar">{{ mb_strtoupper(mb_substr($selected->labelFor(auth()->user()), 0, 2)) }}</span><div><h2>{{ $selected->labelFor(auth()->user()) }}</h2><p>{{ $selected->kind === 'group' ? $selected->members->count().' members · '.$selected->members->pluck('name')->implode(', ') : 'Direct message' }}</p></div><button type="button" class="vxc-info-toggle" x-on:click="infoOpen = !infoOpen" :aria-expanded="infoOpen.toString()" aria-controls="vxc-conversation-info"><x-filament::icon icon="heroicon-o-information-circle" /> Info</button><span class="vxc-badge">Admin pilot</span></div>
                    <aside id="vxc-conversation-info" class="vxc-conversation-info" x-show="infoOpen" x-cloak><div class="vxc-info-heading"><strong>Conversation information</strong><button type="button" x-on:click="infoOpen = false" aria-label="Close conversation information"><x-filament::icon icon="heroicon-o-x-mark" /></button></div><p>{{ $selected->kind === "group" ? "Group conversation" : "Direct conversation" }} · {{ $selected->members->count() }} members</p><h3>Members</h3><ul>@foreach($selected->members as $member)<li><span class="vxc-avatar">{{ mb_strtoupper(mb_substr($member->name, 0, 1)) }}</span><span>{{ $member->name }}</span>@if($member->id === auth()->id())<small>You</small>@endif</li>@endforeach</ul><p class="vxc-info-footnote">This conversation is restricted to the admin pilot. No employee notifications are sent.</p></aside>
                    <label class="vxc-search vxc-thread-search"><x-filament::icon icon="heroicon-o-magnifying-glass" /><input type="search" wire:model.live.debounce.300ms="messageSearch" placeholder="Search this conversation…" aria-label="Search this conversation"></label>
                    <div class="vxc-history" aria-label="Messages" wire:key="history-{{ $conversationId }}-{{ $messagePage }}" x-data x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)" x-on:communication-message-saved.window="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
                        @if ($messages->hasPages())<div class="vxc-pages"><button type="button" wire:click="paginateSection('messagePage', {{ $messagePage + 1 }})" @disabled(! $messages->hasMorePages())>Older messages</button><span>{{ $messages->total() }} total</span><button type="button" wire:click="paginateSection('messagePage', {{ max(1, $messagePage - 1) }})" @disabled($messages->onFirstPage())>Newer</button></div>@endif
                        @php $lastDate = null; @endphp
                        @forelse ($messages->getCollection()->reverse() as $message)
                            @php $day = \App\Support\BusinessTime::local($message->created_at)->format('M j, Y'); @endphp
                            @if ($day !== $lastDate)<div class="vxc-date-divider"><span>{{ $day }}</span></div>@php $lastDate = $day; @endphp @endif
                            <article class="vxc-message-wrap {{ $message->sender_id === auth()->id() ? 'is-own' : '' }}" wire:key="message-{{ $message->id }}"><span class="vxc-avatar">{{ mb_strtoupper(mb_substr($message->sender?->name ?? '?', 0, 1)) }}</span><div class="vxc-message-stack"><div class="vxc-message"><b>{{ $message->sender?->name ?? 'Deleted account' }}</b>@if ($message->body !== '')<p>{{ $message->body }}</p>@endif
                                @foreach ($message->attachments as $file)<a class="vxc-file" href="{{ route('communications.attachment', $file->id) }}"><x-filament::icon icon="heroicon-o-document-arrow-down" /><span><strong>{{ $file->name }}</strong><small>{{ $file->size >= 1048576 ? number_format($file->size / 1048576, 1).' MB' : number_format($file->size / 1024, 0).' KB' }} · Download</small></span></a>@endforeach
                            </div><time datetime="{{ $message->created_at->toIso8601String() }}">{{ \App\Support\BusinessTime::local($message->created_at)->format('g:i a') }}</time></div></article>
                        @empty
                            <div class="vxc-empty"><h3>{{ $messageSearch ? 'No matching messages' : 'Start the conversation' }}</h3><p>Messages are restricted to pilot accounts.</p></div>
                        @endforelse
                    </div>
                    <form wire:submit="sendMessage" class="vxc-composer">
                        <div class="vxc-compose-row"><label class="vxc-attach" title="Attach up to 3 files"><input type="file" wire:model="attachments" multiple accept=".pdf,.png,.jpg,.jpeg,.webp,.txt,.csv" class="sr-only" aria-label="Attach files"><x-filament::icon icon="heroicon-o-paper-clip" /></label><label for="vxc-message-body" class="sr-only">Write a message</label><textarea id="vxc-message-body" wire:model="body" rows="1" maxlength="5000" placeholder="Write a message…"></textarea><x-filament::button type="submit" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled" wire:target="sendMessage,attachments">Send preview</x-filament::button></div>
                        @if ($attachments)<div class="vxc-pending-files">@foreach ($attachments as $index => $file)<span>{{ $file->getClientOriginalName() }}<button type="button" wire:click="removeAttachment({{ $index }})" aria-label="Remove {{ $file->getClientOriginalName() }}">×</button></span>@endforeach</div>@endif
                        <div wire:loading wire:target="attachments" role="status" class="vxc-uploading">Uploading attachments…</div>
                        @if ($errors->any())<p class="vxc-error" role="alert">{{ $errors->first() }}</p>@endif
                        <small class="vxc-compose-note"><x-filament::icon icon="heroicon-o-lock-closed" />Preview only · Owner and admins · Up to 3 files, 10 MB each</small>
                    </form>
                @else
                    <div class="vxc-empty vxc-start"><span class="vxc-empty-orb"><x-filament::icon icon="heroicon-o-chat-bubble-left-right" /></span><h3>Your conversations, together</h3><p>Choose a conversation or start a new one. Direct messages and team groups live here.</p><x-filament::button icon="heroicon-o-plus" x-on:click="$dispatch('open-modal', {id: 'communication-new-chat'})">New conversation</x-filament::button></div>
                @endif
            </section>
        </div>
    @else
        <section class="vxc-announcements" aria-label="Announcements">
            <div class="vxc-section-head"><div><h2>Team announcements</h2><p>Keep your team informed with important updates.</p></div><x-filament::button icon="heroicon-o-plus" wire:click="newAnnouncement">New announcement</x-filament::button></div>
            <div class="vxc-notice-tools"><div class="vxc-filter-pills" role="group" aria-label="Announcement filter">@foreach (['all' => 'All', 'draft' => 'Drafts', 'scheduled' => 'Scheduled', 'active' => 'Active', 'paused' => 'Paused'] as $key => $label)<button type="button" wire:click="$set('announcementFilter', '{{ $key }}')" aria-pressed="{{ $announcementFilter === $key ? 'true' : 'false' }}">{{ $label }}</button>@endforeach</div><label class="vxc-search"><x-filament::icon icon="heroicon-o-magnifying-glass" /><input type="search" wire:model.live.debounce.300ms="announcementSearch" placeholder="Search announcements…" aria-label="Search announcements"></label></div>
            <div class="vxc-notice-columns"><span>Announcement</span><span>Audience & schedule</span><span>Status</span><span>Actions</span></div>
            @forelse ($announcements as $item)
                <article class="vxc-announcement" wire:key="announcement-{{ $item->id }}"><div class="vxc-notice-title"><span class="vxc-avatar"><x-filament::icon icon="heroicon-o-megaphone" /></span><div><h3>{{ $item->title }}</h3><p>{{ \Illuminate\Support\Str::limit($item->body, 110) }}</p></div></div><div class="vxc-announcement-meta"><span>{{ $item->audience === 'all' ? 'Everyone' : ($item->audience === 'roles' ? 'Selected roles' : 'Selected people') }} · {{ $audienceCounts[$item->id] }} intended recipients</span><button type="button" wire:click="viewAcknowledgments({{ $item->id }})" class="vxc-text-button">{{ $acknowledgmentCounts[$item->id] ?? 0 }} / {{ $audienceCounts[$item->id] }} acknowledged · View details</button><span>{{ \App\Support\BusinessTime::local($item->starts_at)->format('M j, g:i a') }} → {{ \App\Support\BusinessTime::local($item->ends_at)->format('M j, g:i a T') }}</span></div>@if($item->tracked_delivery)
                    @php $delivery = $deliveryCounts->get($item->id, collect()); @endphp
                    <div class="vxc-announcement-meta" aria-label="Notification delivery status">
                        <span>Notification channels: {{ $delivery->get('sent', 0) }} sent · {{ $delivery->get('pending', 0) }} pending · {{ $delivery->get('sending', 0) }} processing · {{ $delivery->get('skipped', 0) }} skipped</span>
                        @if($delivery->get('uncertain', 0))<strong class="text-amber-600 dark:text-amber-400">{{ $delivery->get('uncertain') }} require review — do not resend blindly.</strong>@endif
                    </div>
                @endif<span class="vxc-badge vxc-status-{{ $item->status }}">{{ $item->phase() }}</span><div class="vxc-actions">
                    <button type="button" wire:click="editAnnouncement({{ $item->id }})" class="vxc-text-button">Edit</button>
                    @if ($item->is_preview && $item->status !== 'paused')
                        @if ($item->ends_at->isFuture() && $item->status !== 'archived')
                            @if ($item->status !== 'published')
                                <button type="button" wire:click="publishPreview({{ $item->id }})" wire:loading.attr="disabled" class="vxc-text-button">Preview</button>
                            @endif
                            <button type="button" wire:click="publishAnnouncement({{ $item->id }})" wire:confirm="Publish this announcement to the selected audience?" wire:loading.attr="disabled" class="vxc-text-button">Publish</button>
                        @endif
                    @endif
                    @if ($item->status === 'published' && $item->ends_at->isFuture())
                        <button type="button" wire:click="pauseAnnouncement({{ $item->id }})" wire:loading.attr="disabled" class="vxc-text-button">Pause</button>
                    @elseif ($item->status === 'paused' && $item->ends_at->isFuture())
                        <button type="button" wire:click="resumeAnnouncement({{ $item->id }})" wire:loading.attr="disabled" class="vxc-text-button">Resume</button>
                    @endif
                    @if (in_array($item->status, ['published', 'paused'], true))
                        <button type="button" wire:click="archiveAnnouncement({{ $item->id }})" wire:loading.attr="disabled" class="vxc-text-button">Stop</button>
                    @endif
                    <button type="button" wire:click="deleteAnnouncement({{ $item->id }})" wire:confirm="Permanently delete this announcement? Any messages already sent will remain with recipients." wire:loading.attr="disabled" class="vxc-text-button">Delete</button>
                </div></article>
            @empty
                <div class="vxc-empty"><x-filament::icon icon="heroicon-o-megaphone" /><h3>No matching announcements</h3><p>Create a draft, choose who it is for, and publish when ready.</p></div>
            @endforelse
            @error('announcement')<p class="vxc-error" role="alert">{{ $message }}</p>@enderror
            @if ($announcements->hasPages())<div class="vxc-pages"><button type="button" wire:click="paginateSection('announcementPage', {{ max(1, $announcementPage - 1) }})" @disabled($announcements->onFirstPage())>Previous</button><span>{{ $announcements->currentPage() }} / {{ $announcements->lastPage() }}</span><button type="button" wire:click="paginateSection('announcementPage', {{ $announcementPage + 1 }})" @disabled(! $announcements->hasMorePages())>Next</button></div>@endif
        </section>
    @endif
    </div>
    <x-filament::modal id="communication-acknowledgments" width="2xl" teleport="body">
        <x-slot name="heading">Acknowledgements</x-slot>
        @if ($ackRecord && $ackPeople)
            <div class="space-y-4">
                <div>
                    <h3 class="font-semibold">{{ $ackRecord->title }}</h3>
                    <p class="text-sm text-gray-500">Current intended audience · An acknowledgement confirms the employee clicked Acknowledge, not that an email was delivered.</p>
                </div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <x-filament::input.wrapper>
                        <x-filament::input type="search" wire:model.live.debounce.300ms="acknowledgmentSearch" placeholder="Search employees" aria-label="Search employees" />
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="acknowledgmentFilter" aria-label="Filter acknowledgements">
                            <option value="all">Everyone</option>
                            <option value="acknowledged">Acknowledged</option>
                            <option value="pending">Pending</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>
                <div class="max-h-96 overflow-y-auto divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse ($ackPeople as $person)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-3" wire:key="ack-person-{{ $person->id }}">
                            <span class="font-medium">{{ $person->name }}</span>
                            @if ($person->acknowledged_at)
                                <span class="text-sm text-success-600">Acknowledged · {{ \App\Support\BusinessTime::local(\Illuminate\Support\Carbon::parse($person->acknowledged_at))->format('M j, g:i a T') }}</span>
                            @else
                                <span class="text-sm text-gray-500">Pending</span>
                            @endif
                        </div>
                    @empty
                        <p class="py-5 text-sm text-gray-500">No matching employees.</p>
                    @endforelse
                </div>
                <div class="flex items-center justify-between gap-2">
                    <x-filament::button color="gray" wire:click="paginateSection('acknowledgmentPage', {{ max(1, $acknowledgmentPage - 1) }})" :disabled="$ackPeople->onFirstPage()">Previous</x-filament::button>
                    <span class="text-sm">{{ $ackPeople->currentPage() }} / {{ $ackPeople->lastPage() }}</span>
                    <x-filament::button color="gray" wire:click="paginateSection('acknowledgmentPage', {{ $acknowledgmentPage + 1 }})" :disabled="! $ackPeople->hasMorePages()">Next</x-filament::button>
                </div>
            </div>
        @endif
        <x-slot name="footerActions"><x-filament::button color="gray" wire:click="closeAcknowledgments">Close</x-filament::button></x-slot>
    </x-filament::modal>
    <x-filament::modal id="communication-new-chat" width="sm">
        <x-slot name="heading">New conversation</x-slot><x-slot name="description">Private admin pilot. Only eligible pilot accounts can participate.</x-slot>
        <form wire:submit="startChat" class="vxc vxc-form vxc-picker">
            <div class="vxc-segments" role="group" aria-label="Conversation type">@foreach (['direct' => 'Direct message', 'group' => 'Group chat'] as $key => $label)<button type="button" wire:click="$set('kind', '{{ $key }}')" aria-pressed="{{ $kind === $key ? 'true' : 'false' }}">{{ $label }}</button>@endforeach</div>
            @if ($kind === 'group')<label>Group name<input wire:model="groupTitle" maxlength="120" placeholder="e.g. Stream team" required></label>@endif
            <label class="vxc-search"><x-filament::icon icon="heroicon-o-magnifying-glass" /><input wire:model.live.debounce.300ms="peopleSearch" type="search" placeholder="Search people…" aria-label="Find people"></label>
            <div class="vxc-selected-people">@foreach ($people as $person)@if (($kind === 'direct' && (string) $person->id === $directMember) || ($kind === 'group' && in_array($person->id, $members)))<span>{{ $person->name }}</span>@endif @endforeach</div>
            <fieldset class="vxc-people"><legend class="sr-only">{{ $kind === 'direct' ? 'Choose one person' : 'Choose group members' }}</legend>@foreach ($people as $person)@if ($person->id !== auth()->id())<label wire:key="chat-person-{{ $person->id }}"><input type="{{ $kind === 'direct' ? 'radio' : 'checkbox' }}" wire:model.live="{{ $kind === 'direct' ? 'directMember' : 'members' }}" value="{{ $person->id }}" @if ($kind === 'direct') name="chat-recipient" @endif><span class="vxc-avatar">{{ mb_strtoupper(mb_substr($person->name, 0, 1)) }}</span>{{ $person->name }}</label>@endif @endforeach</fieldset>
            @if ($errors->any())<div class="vxc-error" role="alert">{{ $errors->first() }}</div>@endif
            <x-filament::button type="submit" icon="heroicon-o-paper-airplane" wire:loading.attr="disabled" wire:target="startChat">Create preview</x-filament::button>
        </form>
    </x-filament::modal>
    <x-filament::modal id="communication-announcement" width="3xl" teleport="body" :autofocus="false">
        <x-slot name="heading">{{ $announcementId ? 'Edit announcement' : 'Create announcement' }}</x-slot>

        <form class="vxc vxc-form vxc-announcement-wizard" novalidate
            x-data="{
                draft: $wire.entangle('announcement'),
                step: 1,
                error: '',
                goTo(step) {
                    this.step = step;
                    this.error = '';
                    this.$nextTick(() => {
                        this.$refs.body.scrollTop = 0;
                        this.$refs['heading' + step].focus({ preventScroll: true });
                    });
                },
                advance() {
                    if (this.step === 1 && (!this.draft.title.trim() || !this.draft.body.trim())) {
                        this.error = 'Enter a title and message to continue.';
                        return;
                    }
                    if (this.step === 2) {
                        const ids = this.draft.audience === 'roles' ? this.draft.role_ids : this.draft.user_ids;
                        if (this.draft.audience !== 'all' && !ids.length) {
                            this.error = 'Choose at least one role or person.';
                            return;
                        }
                        if (!this.draft.starts_at || !this.draft.ends_at || this.draft.ends_at <= this.draft.starts_at) {
                            this.error = 'Choose a start time and a later end time.';
                            return;
                        }
                    }
                    this.goTo(this.step + 1);
                }
            }"
            x-on:open-modal.window="if ($event.detail.id === 'communication-announcement') { step = 1; error = ''; $refs.body.scrollTop = 0 }"
            x-on:submit.prevent="if (step < 3) advance()">
            <ol class="vxc-wizard-steps" aria-label="Announcement steps">
                @foreach (['Write', 'Audience & delivery', 'Review'] as $label)
                    <li :aria-current="step === {{ $loop->iteration }} ? 'step' : null">
                        <span aria-hidden="true">{{ $loop->iteration }}</span>{{ $label }}
                    </li>
                @endforeach
            </ol>

            <div class="vxc-wizard-body" x-ref="body">
                <section class="vxc-editor-main" x-show="step === 1" aria-labelledby="announcement-write">
                    <h3 id="announcement-write" x-ref="heading1" tabindex="-1">Write the announcement</h3>
                <label>Title<input x-model="draft.title" maxlength="160" required placeholder="Announcement title"></label>
                <label>Message<textarea x-model="draft.body" rows="5" maxlength="10000" required placeholder="What should your team know?"></textarea></label>
                <fieldset><legend>Style</legend><div class="vxc-style-options">@foreach (['info' => 'Info', 'success' => 'Success', 'warning' => 'Important', 'danger' => 'Urgent'] as $key => $label)<label :class="draft.tone === '{{ $key }}' ? 'is-selected' : ''"><input type="radio" x-model="draft.tone" value="{{ $key }}" name="announcement-style"><span class="vxc-tone-dot vxc-dot-{{ $key }}"></span>{{ $label }}</label>@endforeach</div></fieldset>
                </section>

                <section class="vxc-editor-main" x-show="step === 2" x-cloak aria-labelledby="announcement-delivery">
                    <h3 id="announcement-delivery" x-ref="heading2" tabindex="-1">Choose the audience and delivery</h3>
                <fieldset><legend>Audience</legend><div class="vxc-segments">@foreach ((\App\Services\TeamCommunications::streamersOnly(auth()->user()) ? ['roles' => 'All streamers', 'users' => 'Specific streamers'] : ['all' => 'Everyone', 'roles' => 'Roles', 'users' => 'Specific people']) as $key => $label)<button type="button" wire:click="$set('announcement.audience', '{{ $key }}')" :aria-pressed="draft.audience === '{{ $key }}'">{{ $label }}</button>@endforeach</div></fieldset>
                @if (($announcement['audience'] ?? '') === 'roles')<fieldset class="vxc-people vxc-role-picker"><legend class="sr-only">Choose roles</legend>@foreach ($roles as $role)<label wire:key="audience-role-{{ $role->id }}"><input type="checkbox" x-model="draft.role_ids" value="{{ $role->id }}">{{ ucwords(str_replace('_', ' ', $role->name)) }}</label>@endforeach</fieldset>@endif
                @if (($announcement['audience'] ?? '') === 'users')<label class="vxc-search"><x-filament::icon icon="heroicon-o-magnifying-glass" /><input wire:model.live.debounce.300ms="peopleSearch" type="search" placeholder="Search people…" aria-label="Find announcement recipients"></label><fieldset class="vxc-people"><legend class="sr-only">Choose people</legend>@foreach ($people as $person)<label wire:key="audience-user-{{ $person->id }}"><input type="checkbox" x-model="draft.user_ids" value="{{ $person->id }}">{{ $person->name }}</label>@endforeach</fieldset>@endif
                <fieldset><legend>Schedule</legend><div class="vxc-form-grid"><label>Starts ({{ \App\Support\BusinessTime::zone() }})<input type="datetime-local" x-model="draft.starts_at" required></label><label>Ends ({{ \App\Support\BusinessTime::zone() }})<input type="datetime-local" x-model="draft.ends_at" required></label></div></fieldset>
                <fieldset class="vxc-delivery"><legend>Placement & delivery</legend>
                    @foreach (['show_banner' => ['heroicon-o-computer-desktop', 'On-screen banner', 'Show a banner to the selected audience when published'], 'in_app_requested' => ['heroicon-o-bell', 'In-app notification', 'Add an alert to the notification inbox'], 'email_requested' => ['heroicon-o-envelope', 'Email', 'Send if email alerts are enabled'], 'push_requested' => ['heroicon-o-device-phone-mobile', 'Device push', 'Notify subscribed devices'], 'dismissible' => ['heroicon-o-cog-6-tooth', 'Allow dismissal', 'Let users dismiss the banner']] as $key => [$icon, $label, $help])
                        <label><x-filament::icon :icon="$icon" /><span><b>{{ $label }}</b><small>{{ $help }}</small></span><input type="checkbox" x-model="draft.{{ $key }}" role="switch" aria-label="{{ $label }}"></label>
                    @endforeach
                </fieldset>
                </section>

                <section class="vxc-editor-main" x-show="step === 3" x-cloak aria-labelledby="announcement-review">
                    <h3 id="announcement-review" x-ref="heading3" tabindex="-1">Review your announcement</h3>
                    <div class="vxc-banner vxc-wizard-preview" :class="'vxc-tone-' + draft.tone">
                        <x-filament::icon icon="heroicon-o-megaphone" />
                        <div><strong x-text="draft.title"></strong><p x-text="draft.body"></p></div>
                    </div>
                    <dl class="vxc-wizard-summary">
                        <div><dt>Audience</dt><dd x-text="draft.audience === 'all' ? 'Everyone' : draft.audience === 'roles' ? draft.role_ids.length + ' selected roles' : draft.user_ids.length + ' selected people'"></dd></div>
                        <div><dt>Starts</dt><dd x-text="draft.starts_at.replace('T', ' ')"></dd></div>
                        <div><dt>Ends</dt><dd x-text="draft.ends_at.replace('T', ' ')"></dd></div>
                        <div><dt>Delivery on publish</dt><dd x-text="[draft.in_app_requested && 'In-app', draft.email_requested && 'Email', draft.push_requested && 'Device push'].filter(Boolean).join(', ') || 'No channels selected'"></dd></div>
                    </dl>
                    <p class="vxc-wizard-note">Schedule uses {{ \App\Support\BusinessTime::zone() }}. Publishing uses the selected audience, channels, and start time.</p>
                </section>
            </div>

            <p class="vxc-error vxc-wizard-error" x-show="error" x-cloak x-text="error" role="alert"></p>
            @if ($errors->any())
                <p class="vxc-error vxc-wizard-error" role="alert">{{ $errors->first() }}</p>
            @endif
            <div class="vxc-editor-footer vxc-wizard-footer">
                <x-filament::button type="button" color="gray" x-show="step > 1" x-cloak x-on:click="goTo(step - 1)">Back</x-filament::button>
                <div class="vxc-actions">
                    <x-filament::button type="submit" x-show="step < 3">Continue</x-filament::button>
                    <x-filament::button type="button" color="gray" x-show="step === 3" x-cloak wire:click="saveAnnouncement" wire:loading.attr="disabled" wire:target="saveAnnouncement,saveAndPublishAnnouncement">{{ $announcementId ? 'Save changes' : 'Save draft' }}</x-filament::button>
                    <x-filament::button type="button" x-show="step === 3" x-cloak wire:click="saveAndPublishAnnouncement" wire:confirm="Publish this announcement to the selected audience?" wire:loading.attr="disabled" wire:target="saveAnnouncement,saveAndPublishAnnouncement">Save &amp; publish</x-filament::button>
                </div>
            </div>
        </form>
    </x-filament::modal>
</div>
</x-filament-panels::page>
