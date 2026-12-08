<?php

namespace App\Filament\Pages;

use App\Models\TeamAnnouncement;
use App\Models\User;
use App\Services\TeamCommunications;
use App\Support\BusinessTime;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Role;
use Livewire\WithFileUploads;

class Communications extends Page
{
    use WithFileUploads;

    protected static ?string $title = 'Team communications';
    protected static ?string $slug = 'communications';
    protected static bool $shouldRegisterNavigation = false;

    public string $tab = 'messages';
    #[Locked] public ?int $conversationId = null;
    #[Locked] public ?int $announcementId = null;
    #[Locked] public ?int $acknowledgmentAnnouncementId = null;
    public string $acknowledgmentFilter = 'all';
    public string $acknowledgmentSearch = '';
    public int $acknowledgmentPage = 1;
    #[Locked] public string $clientKey = '';
    public string $body = '';
    public array $attachments = [];
    public string $inboxSearch = '';
    public string $inboxFilter = 'all';
    public string $messageSearch = '';
    public string $announcementSearch = '';
    public string $announcementFilter = 'all';
    public string $kind = 'direct';
    public string $groupTitle = '';
    public array $members = [];
    public string $directMember = '';
    public string $peopleSearch = '';
    public int $threadPage = 1;
    public int $messagePage = 1;
    public int $announcementPage = 1;
    public array $announcement = [];

    public static function canAccess(): bool { return TeamCommunications::canAccess(auth()->user()); }
    public function getTitle(): string
    {
        return $this->tab === 'announcements' ? 'Announcements' : static::$title;
    }

    public function getSubheading(): ?string
    {
        return $this->tab === 'announcements' ? null : 'Conversations and updates, all in one place.';
    }
    public function getView(): string { return 'filament.pages.communications'; }
    private function actor(): User
    {
        abort_unless(static::canAccess(), 403);
        return auth()->user();
    }
    public function mount(): void
    {
        $this->actor();
        $this->tab = request()->query('tab') === 'announcements' ? 'announcements' : 'messages';
        $this->clientKey = (string) Str::uuid();
        $this->resetAnnouncement();
    }
    public function hydrate(): void { $this->actor(); }
    public function changeTab(string $tab): void
    {
        $this->actor();
        $this->tab = in_array($tab, ['messages', 'announcements'], true) ? $tab : 'messages';
        $this->resetValidation();
    }
    public function startChat(): void
    {
        $thread = app(TeamCommunications::class)->start($this->actor(), ['kind' => $this->kind, 'title' => trim($this->groupTitle), 'members' => $this->kind === 'direct' ? [$this->directMember] : $this->members]);
        $this->selectConversation($thread->id);
        $this->reset('members', 'directMember', 'groupTitle', 'peopleSearch');
        $this->threadPage = 1;
        $this->dispatch('close-modal', id: 'communication-new-chat');
        Notification::make()->title('Preview conversation opened')->body('This pilot is available only to the owner and authorized admins.')->success()->send();
    }
    public function selectConversation(int $id): void
    {
        app(TeamCommunications::class)->conversation($this->actor(), $id);
        $this->conversationId = $id;
        $this->body = '';
        $this->attachments = [];
        $this->messageSearch = '';
        $this->messagePage = 1;
        $this->clientKey = (string) Str::uuid();
        $this->resetValidation();
    }
    public function sendMessage(): void
    {
        $actor = $this->actor();
        abort_unless($this->conversationId, 404);
        app(TeamCommunications::class)->send($actor, $this->conversationId, $this->body, $this->clientKey, $this->attachments);
        $this->body = '';
        $this->attachments = [];
        $this->clientKey = (string) Str::uuid();
        $this->messagePage = 1;
        $this->resetValidation();
        $this->dispatch('communication-message-saved');
    }
    public function resetAnnouncement(): void
    {
        $this->actor();
        $this->announcementId = null;
        $streamersOnly = TeamCommunications::streamersOnly(auth()->user());
        $this->announcement = ['title' => '', 'body' => '', 'tone' => 'info', 'audience' => $streamersOnly ? 'roles' : 'all',
            'role_ids' => $streamersOnly ? [\Spatie\Permission\Models\Role::findOrCreate('streamer', 'web')->id] : [], 'user_ids' => [], 'show_banner' => true, 'in_app_requested' => true, 'dismissible' => true, 'email_requested' => true, 'push_requested' => false,
            'starts_at' => BusinessTime::local()->format('Y-m-d\TH:i'), 'ends_at' => BusinessTime::local()->addDay()->format('Y-m-d\TH:i')];
        $this->resetValidation();
    }
    public function viewAcknowledgments(int $id): void
    {
        $this->actor();
        abort_if(TeamCommunications::streamersOnly(auth()->user()) && ! TeamAnnouncement::whereKey($id)->where('created_by', auth()->id())->exists(), 403);
        TeamAnnouncement::findOrFail($id);
        $this->acknowledgmentAnnouncementId = $id;
        $this->acknowledgmentFilter = 'all';
        $this->acknowledgmentSearch = '';
        $this->acknowledgmentPage = 1;
        $this->dispatch('open-modal', id: 'communication-acknowledgments');
    }

    public function closeAcknowledgments(): void
    {
        $this->actor();
        $this->acknowledgmentAnnouncementId = null;
        $this->dispatch('close-modal', id: 'communication-acknowledgments');
    }

    public function newAnnouncement(): void
    {
        $this->resetAnnouncement();
        $this->dispatch('open-modal', id: 'communication-announcement');
    }
    public function editAnnouncement(int $id): void
    {
        $this->actor();
        abort_if(TeamCommunications::streamersOnly(auth()->user()) && ! TeamAnnouncement::whereKey($id)->where('created_by', auth()->id())->exists(), 403);
        $record = TeamAnnouncement::where(fn ($q) => $q->where('is_preview', true)->orWhereNotNull('published_at'))->findOrFail($id);
        $this->announcementId = $record->id;
        $this->announcement = $record->only(['title', 'body', 'tone', 'audience', 'role_ids', 'user_ids', 'show_banner', 'in_app_requested', 'dismissible', 'email_requested', 'push_requested']);
        foreach (['starts_at', 'ends_at'] as $field) $this->announcement[$field] = BusinessTime::local($record->$field)->format('Y-m-d\TH:i');
        $this->resetValidation();
        $this->dispatch('open-modal', id: 'communication-announcement');
    }
    public function saveAnnouncement(bool $activate = false): void
    {
        $record = app(TeamCommunications::class)->saveAnnouncement($this->actor(), $this->announcement, $this->announcementId);
        if ($activate) {
            app(TeamCommunications::class)->publishPreview($this->actor(), $record->id);
            $this->dispatch('announcement-preview-changed');
        }
        $this->finishAnnouncementEditor();
        $this->dispatch('announcement-preview-changed');
        Notification::make()->title($activate ? 'Admin pilot preview activated' : ($record->is_preview ? 'Announcement draft saved' : 'Announcement updated'))->body('No employee email or push notifications were sent.')->success()->send();
    }

    public function saveAndPublishAnnouncement(): void
    {
        $actor = $this->actor();
        $service = app(TeamCommunications::class);

        DB::transaction(function () use ($actor, $service) {
            $record = $service->saveAnnouncement($actor, $this->announcement, $this->announcementId);
            $service->publishAnnouncement($actor, $record->id);
        });

        $this->finishAnnouncementEditor();
        $this->dispatch('announcement-preview-changed');
        Notification::make()->title('Announcement published')->body('Delivery follows the start time and selected channels.')->success()->send();
    }

    private function finishAnnouncementEditor(): void
    {
        $this->resetAnnouncement();
        $this->announcementPage = 1;
        $this->dispatch('close-modal', id: 'communication-announcement');
    }

    public function publishPreview(int $id): void
    {
        app(TeamCommunications::class)->publishPreview($this->actor(), $id);
        Notification::make()->title('Admin pilot preview activated')->body('The banner follows its schedule and is visible only to eligible pilot accounts.')->success()->send();
        $this->dispatch('announcement-preview-changed');
    }
    public function publishAnnouncement(int $id): void
    {
        app(TeamCommunications::class)->publishAnnouncement($this->actor(), $id);
        Notification::make()->title('Announcement published')->body('Delivery follows the start time and selected channels.')->success()->send();
        $this->dispatch('announcement-preview-changed');
    }

    public function pauseAnnouncement(int $id): void
    {
        app(TeamCommunications::class)->pauseAnnouncement($this->actor(), $id);
        $this->dispatch('announcement-preview-changed');
        Notification::make()->title('Announcement paused')->success()->send();
    }

    public function resumeAnnouncement(int $id): void
    {
        app(TeamCommunications::class)->resumeAnnouncement($this->actor(), $id);
        $this->dispatch('announcement-preview-changed');
        Notification::make()->title('Announcement resumed')->success()->send();
    }

    public function archiveAnnouncement(int $id): void
    {
        app(TeamCommunications::class)->archive($this->actor(), $id);
        Notification::make()->title('Announcement stopped')->success()->send();
        $this->dispatch('announcement-preview-changed');
    }
    public function deleteAnnouncement(int $id): void
    {
        app(TeamCommunications::class)->deleteAnnouncement($this->actor(), $id);
        if ($this->announcementId === $id) {
            $this->resetAnnouncement();
            $this->dispatch('close-modal', id: 'communication-announcement');
        }

        $this->announcementPage = 1;
        $this->dispatch('announcement-preview-changed');
        Notification::make()->title('Announcement deleted')->success()->send();
    }

    public function paginateSection(string $section, int $page): void
    {
        $this->actor();
        if (in_array($section, ['threadPage', 'messagePage', 'announcementPage', 'acknowledgmentPage'], true)) $this->$section = max(1, $page);
    }
    public function updated(string $property): void
    {
        $this->actor();
        if (in_array($property, ['inboxSearch', 'inboxFilter'], true)) $this->threadPage = 1;
        if (in_array($property, ['acknowledgmentSearch', 'acknowledgmentFilter'], true)) $this->acknowledgmentPage = 1;
        if ($property === 'messageSearch') $this->messagePage = 1;
        if (in_array($property, ['announcementSearch', 'announcementFilter'], true)) $this->announcementPage = 1;
    }
    public function removeAttachment(int $index): void
    {
        $this->actor();
        unset($this->attachments[$index]);
        $this->attachments = array_values($this->attachments);
    }
    public function updatedAttachments(): void
    {
        $this->actor();
        $this->validate(['attachments' => 'array|max:3', 'attachments.*' => 'file|max:10240|mimes:pdf,png,jpg,jpeg,webp,txt,csv|extensions:pdf,png,jpg,jpeg,webp,txt,csv']);
    }
    protected function getViewData(): array
    {
        $actor = $this->actor();
        $service = app(TeamCommunications::class);
        $previewMessages = $this->tab === 'messages' && ! config('chatify-preview.enabled', false);
        $showAnnouncements = $this->tab === 'announcements';

        // Livewire refreshes the visible tab regularly. Don't query the hidden tab.
        $selected = $previewMessages && $this->conversationId
            ? $service->conversation($actor, $this->conversationId) : null;
        $messages = null;
        if ($selected) {
            $messageSearch = mb_substr(trim($this->messageSearch), 0, 100);
            $messages = $selected->messages()->with(['sender:id,name', 'attachments'])
                ->when($messageSearch !== '', fn ($q) => $q->where('body', 'like', '%'.addcslashes($messageSearch, '%_\\').'%'))
                ->latest('id')->paginate(40, ['*'], 'messagePage', max(1, $this->messagePage));
            if ($messages->count() && $this->messagePage === 1 && $messageSearch === '') {
                $newestId = (int) $messages->getCollection()->max('id');
                $lastReadId = (int) ($selected->members->firstWhere('id', $actor->id)?->pivot?->last_read_message_id ?? 0);
                if ($newestId > $lastReadId) {
                    DB::table('team_conversation_members')->where('conversation_id', $selected->id)->where('user_id', $actor->id)
                        ->where(fn ($q) => $q->whereNull('last_read_message_id')->orWhere('last_read_message_id', '<', $newestId))
                        ->update(['last_read_message_id' => $newestId]);
                }
            }
        }

        $threads = $previewMessages ? $service->inbox($actor, $this->inboxSearch, $this->inboxFilter)
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->paginate(12, ['*'], 'threadPage', max(1, $this->threadPage)) : null;
        $unreadTotal = $service->inbox($actor, '', 'unread')->count();

        $announcements = null;
        $audienceCounts = collect();
        $deliveryCounts = collect();
        $acknowledgmentCounts = collect();
        $ackRecord = null;
        $ackPeople = null;
        if ($showAnnouncements) {
            $announcementSearch = mb_substr(trim($this->announcementSearch), 0, 100);
            $announcements = TeamAnnouncement::where(fn ($query) => $query->where('is_preview', true)->orWhereNotNull('published_at'))
                ->when(TeamCommunications::streamersOnly($actor), fn ($q) => $q->where('created_by', $actor->id))
                ->when($announcementSearch !== '', fn ($q) => $q->where(fn ($s) => $s
                    ->where('title', 'like', '%'.addcslashes($announcementSearch, '%_\\').'%')
                    ->orWhere('body', 'like', '%'.addcslashes($announcementSearch, '%_\\').'%')))
                ->when($this->announcementFilter === 'paused', fn ($q) => $q->where('status', 'paused'))
                 ->when($this->announcementFilter === 'draft', fn ($q) => $q->where('status', 'draft'))
                ->when($this->announcementFilter === 'scheduled', fn ($q) => $q->where('status', 'published')->where('starts_at', '>', now())->where('ends_at', '>', now()))
                ->when($this->announcementFilter === 'active', fn ($q) => $q->where('status', 'published')->where('starts_at', '<=', now())->where('ends_at', '>', now()))
                ->latest('id')->paginate(10, ['*'], 'announcementPage', max(1, $this->announcementPage));
            $deliveryCounts = DB::table('team_announcement_deliveries')
                ->whereIn('announcement_id', $announcements->getCollection()->where('tracked_delivery', true)->pluck('id'))
                ->selectRaw('announcement_id, status, COUNT(*) as total')
                ->groupBy('announcement_id', 'status')->get()->groupBy('announcement_id')
                ->map(fn ($rows) => $rows->pluck('total', 'status'));
            $acknowledgmentCounts = $announcements->getCollection()->mapWithKeys(fn ($a) => [
                $a->id => $a->acknowledgments()->whereIn('user_id', $a->recipients()->select('users.id'))->count(),
            ]);
            if ($this->acknowledgmentAnnouncementId) {
                $ackRecord = TeamAnnouncement::find($this->acknowledgmentAnnouncementId);
                if ($ackRecord) {
                    $ackIds = $ackRecord->acknowledgments()->getQuery()->select('user_id');
                    $ackPeople = $ackRecord->recipients()
                        ->select('users.id', 'users.name')
                        ->selectSub($ackRecord->acknowledgments()->getQuery()->select('acknowledged_at')->whereColumn('user_id', 'users.id')->limit(1), 'acknowledged_at')
                        ->when($this->acknowledgmentFilter === 'acknowledged', fn ($q) => $q->whereIn('users.id', $ackIds))
                        ->when($this->acknowledgmentFilter === 'pending', fn ($q) => $q->whereNotIn('users.id', $ackIds))
                        ->when(trim($this->acknowledgmentSearch) !== '', fn ($q) => $q->where('users.name', 'like', '%'.mb_substr(trim($this->acknowledgmentSearch), 0, 100).'%'))
                        ->orderBy('users.name')->orderBy('users.id')
                        ->paginate(20, ['*'], 'acknowledgmentPage', max(1, $this->acknowledgmentPage));
                }
            }
            $audienceCounts = $announcements->getCollection()
                ->mapWithKeys(fn ($announcement) => [$announcement->id => $service->recipientCount($actor, $announcement)]);
        }

        // Only the preview chat picker or targeted announcement editor needs the people list.
        $needsPeople = $previewMessages || ($showAnnouncements && ($this->announcement['audience'] ?? '') === 'users');
        $people = collect();
        if ($needsPeople) {
            $search = mb_substr(trim($this->peopleSearch), 0, 100);
            $people = ($showAnnouncements ? User::select('id', 'name')->when(TeamCommunications::streamersOnly($actor), fn ($q) => $q->role('streamer')) : TeamCommunications::previewRecipients(User::select('id', 'name')))
                ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
                ->orderBy('name')->limit(60)->get();
            $chosenIds = array_slice(array_unique(array_merge($this->members, [$this->directMember], $this->announcement['user_ids'] ?? [])), 0, 500);
            $chosenPeople = ($showAnnouncements ? User::select('id', 'name') : TeamCommunications::previewRecipients(User::select('id', 'name')))->whereIn('id', $chosenIds)->get();
            $people = $people->merge($chosenPeople)->unique('id')->sortBy('name');
        }

        return compact('threads', 'selected', 'messages', 'announcements', 'audienceCounts', 'deliveryCounts', 'acknowledgmentCounts', 'ackRecord', 'ackPeople', 'people', 'unreadTotal')
            + ['roles' => $showAnnouncements ? Role::where('guard_name', 'web')->when(TeamCommunications::streamersOnly($actor), fn ($q) => $q->where('name', 'streamer'))->orderBy('name')->get(['id', 'name']) : collect()];
    }
}
