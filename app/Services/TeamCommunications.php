<?php

namespace App\Services;

use App\Models\TeamAnnouncement;
use App\Models\TeamConversation;
use App\Models\TeamMessage;
use App\Models\User;
use App\Notifications\TeamAnnouncementAlert;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Admin communications and announcement delivery. */
class TeamCommunications
{
    public static function canAccess(?User $user): bool
    {
        return config('chatify-preview.available', false)
            && $user !== null
            && ($user->isOwner() || (! $user->isStreamerAssistant() && $user->hasAnyRole(['super_admin', 'admin']))
                || $user->isShowSupervisor());
    }

    /**
     * A show supervisor (not an admin) uses Communications for the streamers
     * only: announcements go to streamers, and they manage only their own.
     */
    public static function streamersOnly(?User $user): bool
    {
        return $user !== null && $user->isShowSupervisor() && ! $user->isOwner() && ! $user->hasAnyRole(['super_admin', 'admin']);
    }

    /** Refuse a supervisor's change to an announcement someone else made. */
    private function authorizeAnnouncement(User $user, int $id): void
    {
        $this->authorize($user);
        if (self::streamersOnly($user)) {
            abort_unless(TeamAnnouncement::whereKey($id)->where('created_by', $user->id)->exists(), 403);
        }
    }
    /**
     * During the production pilot, only accounts that can actually open
     * messaging may be selected as recipients.
     */
    public static function previewRecipients(Builder $query): Builder
    {
        if (! config('chatify-preview.privileged_preview_enabled', false) || config('chatify-preview.team_enabled', false)) {
            return $query;
        }

        $ownerEmail = config('app.owner_email') ?: 'dbellcreations@gmail.com';

        return $query->where(function (Builder $eligible) use ($ownerEmail) {
            $eligible->where('email', $ownerEmail)
                ->orWhere(function (Builder $admin) {
                    $admin->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['super_admin', 'admin']))
                        ->whereDoesntHave('roles', fn ($roles) => $roles->where('name', \App\Support\AssistantPayrollRole::NAME));
                });
        });
    }

    public function authorize(User $user): void { abort_unless(self::canAccess($user), 403); }

    public function conversations(User $user): Builder
    {
        $this->authorize($user);
        return TeamConversation::where('is_preview', true)->whereHas('members', fn ($q) => $q->where('users.id', $user->id));
    }

    public function inbox(User $user, string $search = '', string $filter = 'all'): Builder
    {
        $query = $this->conversations($user)->with(['members:id,name', 'latestMessage' => fn ($q) => $q->select('team_messages.id', 'team_messages.conversation_id', 'team_messages.body', 'team_messages.created_at')])->withCount('messages');
        $unread = fn ($q) => $q->where(fn ($sender) => $sender->where('sender_id', '!=', $user->id)->orWhereNull('sender_id'))
            ->whereRaw('team_messages.id > COALESCE((SELECT last_read_message_id FROM team_conversation_members WHERE conversation_id = team_messages.conversation_id AND user_id = ?), 0)', [$user->id]);
        $query->withCount(['messages as unread_count' => $unread]);
        if ($filter === 'unread') $query->whereHas('messages', $unread);
        if ($filter === 'groups') $query->where('kind', 'group');
        $search = mb_substr(trim($search), 0, 100);
        if ($search !== '') $query->where(fn ($q) => $q->where('title', 'like', '%'.$search.'%')
            ->orWhereHas('members', fn ($m) => $m->where('name', 'like', '%'.$search.'%')->where('users.id', '!=', $user->id))
            ->orWhereHas('messages', fn ($m) => $m->where('body', 'like', '%'.$search.'%')));
        return $query;
    }

    public function conversation(User $user, int $id): TeamConversation
    {
        return $this->conversations($user)->with('members:id,name')->findOrFail($id);
    }

    public function start(User $user, array $data): TeamConversation
    {
        $this->authorize($user);
        if (isset($data['title']) && is_string($data['title'])) $data['title'] = trim($data['title']);
        $data = Validator::make($data, [
            'kind' => ['required', Rule::in(['direct', 'group'])],
            'title' => ['nullable', 'string', 'max:120', 'required_if:kind,group'],
            'members' => ['required', 'array', 'min:1', 'max:50'],
            'members.*' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')],
        ])->validate();
        $ids = collect($data['members'])->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === $user->id)->unique()->values();
        if ($ids->isEmpty() || ($data['kind'] === 'direct' && $ids->count() !== 1)) {
            throw ValidationException::withMessages(['members' => 'Choose one other person for a direct chat, or one or more people for a group.']);
        }
        if (config('chatify-preview.privileged_preview_enabled', false) && ! config('chatify-preview.team_enabled', false)) {
            $allowedCount = self::previewRecipients(User::query())->whereKey($ids->all())->count();
            if ($allowedCount !== $ids->count()) {
                throw ValidationException::withMessages(['members' => 'During the pilot, select only the owner or an admin account.']);
            }
        }
        $ids->push($user->id);
        $key = $data['kind'] === 'direct' ? 'preview:'.$ids->sort()->implode(':') : null;
        return DB::transaction(function () use ($data, $ids, $user, $key) {
            if ($key && ($existing = $this->conversations($user)->where('direct_key', $key)->first())) return $existing;
            // createOrFirst also handles two tabs starting the same direct chat together.
            $thread = $key ? TeamConversation::firstOrCreate(['direct_key' => $key], ['kind' => 'direct', 'created_by' => $user->id, 'is_preview' => true])
                : TeamConversation::create(['kind' => 'group', 'title' => trim($data['title']), 'created_by' => $user->id, 'is_preview' => true]);
            $thread->members()->syncWithoutDetaching($ids->all());
            return $thread;
        });
    }

    public function send(User $user, int $conversation, string $body, string $clientKey, array $uploads = []): TeamMessage
    {
        $this->authorize($user);
        $this->conversation($user, $conversation);
        $data = Validator::make(['body' => trim($body), 'client_key' => $clientKey, 'uploads' => $uploads], [
            'body' => 'required_without:uploads|string|max:5000', 'client_key' => 'required|uuid',
            'uploads' => 'array|max:3', 'uploads.*' => 'file|max:10240|mimes:pdf,png,jpg,jpeg,webp,txt,csv|extensions:pdf,png,jpg,jpeg,webp,txt,csv',
        ])->validate();
        $stored = [];
        try {
            return DB::transaction(function () use ($user, $conversation, $data, $uploads, &$stored) {
                $thread = $this->conversations($user)->lockForUpdate()->findOrFail($conversation);
                if ($existing = $thread->messages()->where('client_key', $data['client_key'])->first()) return $existing;
                $message = $thread->messages()->create(['client_key' => $data['client_key'], 'sender_id' => $user->id, 'body' => $data['body']]);
                foreach ($uploads as $upload) {
                    $path = $upload->store('communications/'.$conversation, 'local');
                    if (! is_string($path) || $path === '') throw new \RuntimeException('The attachment could not be stored. Please try again.');
                    $stored[] = $path;
                    $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', basename(str_replace('\\', '/', $upload->getClientOriginalName()))), 0, 180) ?: 'attachment';
                    $message->attachments()->create(['path' => $path, 'name' => $name, 'mime' => $upload->getMimeType() ?: 'application/octet-stream', 'size' => $upload->getSize()]);
                }
                $thread->update(['last_message_at' => now()]);
                $thread->members()->updateExistingPivot($user->id, ['last_read_message_id' => $message->id]);
                // Preview creates no recipient alerts, email, push or broadcasts.
                return $message;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        }
    }

    public function saveAnnouncement(User $user, array $data, ?int $id = null): TeamAnnouncement
    {
        $this->authorize($user);
        $data += ['in_app_requested' => true, 'dismissible' => true];
        $data['title'] = trim($data['title'] ?? '');
        $data['body'] = trim($data['body'] ?? '');
        $data = Validator::make($data, [
            'title' => 'required|string|max:160', 'body' => 'required|string|max:10000',
            'tone' => ['required', Rule::in(['info', 'success', 'warning', 'danger'])],
            'audience' => ['required', Rule::in(['all', 'roles', 'users'])],
            'role_ids' => 'present|array|max:50', 'role_ids.*' => ['integer', 'distinct', Rule::exists('roles', 'id')->where('guard_name', 'web')],
            'user_ids' => 'present|array|max:500', 'user_ids.*' => 'integer|distinct|exists:users,id',
            'in_app_requested' => 'required|boolean', 'dismissible' => 'required|boolean', 'show_banner' => 'required|boolean', 'email_requested' => 'required|boolean', 'push_requested' => 'required|boolean',
            'starts_at' => 'required|date_format:Y-m-d\TH:i', 'ends_at' => 'required|date_format:Y-m-d\TH:i|after:starts_at',
        ])->validate();
        $data['role_ids'] = $data['audience'] === 'roles' ? array_map('intval', $data['role_ids']) : [];
        $data['user_ids'] = $data['audience'] === 'users' ? array_map('intval', $data['user_ids']) : [];
        if (self::streamersOnly($user)) {
            // Streamers only: "everyone" becomes the streamer role, and any
            // other role or non-streamer picked is dropped.
            $streamerRole = \Spatie\Permission\Models\Role::findOrCreate('streamer', 'web')->id;
            if ($data['audience'] !== 'users') {
                $data['audience'] = 'roles';
                $data['role_ids'] = [$streamerRole];
            }
            $data['user_ids'] = $data['user_ids'] ? User::role('streamer')->whereIn('id', $data['user_ids'])->pluck('id')->all() : [];
            if ($id) abort_unless(TeamAnnouncement::whereKey($id)->where('created_by', $user->id)->exists(), 403);
        }
        if ($data['audience'] !== 'all' && ! $data[$data['audience'] === 'roles' ? 'role_ids' : 'user_ids']) {
            throw ValidationException::withMessages(['audience' => 'Choose at least one recipient or role.']);
        }
        foreach (['starts_at', 'ends_at'] as $field) $data[$field] = Carbon::createFromFormat('!Y-m-d\TH:i', $data[$field], BusinessTime::zone())->utc();
        return DB::transaction(function () use ($id, $user, $data) {
            $record = $id
                ? TeamAnnouncement::where(fn ($q) => $q->where('is_preview', true)->orWhereNotNull('published_at'))->lockForUpdate()->findOrFail($id)
                : new TeamAnnouncement(['created_by' => $user->id, 'is_preview' => true, 'status' => 'draft']);
            $record->fill($data);
            $materialChange = $record->isDirty(['title', 'body', 'tone', 'audience', 'role_ids', 'user_ids', 'show_banner']);
            $record->save();
            if ($materialChange) {
                $record->acknowledgments()->delete();
            }

            return $record;
        });
    }

    public function publishPreview(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        DB::transaction(function () use ($id) {
            $record = TeamAnnouncement::where('is_preview', true)->lockForUpdate()->findOrFail($id);
            if ($record->status === 'archived' || $record->ends_at->lte(now())) throw ValidationException::withMessages(['announcement' => 'Choose an end time in the future before activating this preview.']);
            $record->update(['status' => 'published', 'published_at' => now()]);
        });
        session()->forget('communications.dismissed.'.$id);
    }

    public function publishAnnouncement(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        DB::transaction(function () use ($id) {
            $record = TeamAnnouncement::lockForUpdate()->findOrFail($id);
            if (! $record->is_preview) {
                return;
            }

            if ($record->ends_at->lte(now()) || $record->status === 'archived') {
                throw ValidationException::withMessages(['announcement' => 'Only a current draft or preview can be published.']);
            }

            if (! ($record->show_banner || $record->email_requested || $record->in_app_requested || $record->push_requested)) {
                throw ValidationException::withMessages(['announcement' => 'Select at least one delivery channel before publishing.']);
            }

            // Pilot acknowledgments must never count toward real employee delivery.
            $record->acknowledgments()->delete();
            $record->update(['is_preview' => false, 'status' => 'published', 'published_at' => now(), 'tracked_delivery' => true]);
            $record->recipients()->chunkById(100, function ($recipients) use ($record) {
                $rows = [];
                foreach ($recipients as $recipient) {
                    foreach ((new TeamAnnouncementAlert($record))->via($recipient) as $channel) {
                        $rows[] = ['announcement_id' => $record->id, 'user_id' => $recipient->id,
                            'channel' => $channel === \App\Notifications\Channels\AnnouncementPush::class ? 'push' : $channel,
                            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()];
                    }
                }
                if ($rows) DB::table('team_announcement_deliveries')->insertOrIgnore($rows);
            });
            $this->queuePendingDeliveries($record);
        });
    }

    public function pauseAnnouncement(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        DB::transaction(function () use ($id) {
            $record = TeamAnnouncement::lockForUpdate()->findOrFail($id);
            if ($record->status !== 'published') {
                throw ValidationException::withMessages(['announcement' => 'Only published announcements can be paused.']);
            }
            $record->update(['status' => 'paused']);
        });
    }

    public function resumeAnnouncement(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        DB::transaction(function () use ($id) {
            $record = TeamAnnouncement::lockForUpdate()->findOrFail($id);
            if ($record->status !== 'paused' || $record->ends_at->lte(now())) {
                throw ValidationException::withMessages(['announcement' => 'Only paused announcements with a future end time can resume.']);
            }
            $record->update(['status' => 'published']);
            // Legacy announcements have no delivery ledger; never guess which emails already went out.
            if ($record->tracked_delivery) $this->queuePendingDeliveries($record);
        });
    }

    private function queuePendingDeliveries(TeamAnnouncement $record): void
    {
        $when = $record->starts_at->isFuture() ? $record->starts_at : now();
        DB::table('team_announcement_deliveries')->where('announcement_id', $record->id)
            ->where('status', 'pending')->chunkById(100, function ($rows) use ($when) {
                foreach ($rows as $row) {
                    \App\Jobs\DeliverTrackedAnnouncement::dispatch($row->id)->delay($when)->afterCommit();
                }
            });
    }

    public function archive(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        TeamAnnouncement::where(fn ($query) => $query->where('is_preview', true)->orWhereNotNull('published_at'))
            ->findOrFail($id)->update(['status' => 'archived']);
    }

    public function deleteAnnouncement(User $user, int $id): void
    {
        $this->authorizeAnnouncement($user, $id);
        TeamAnnouncement::where(fn ($query) => $query->where('is_preview', true)->orWhereNotNull('published_at'))
            ->findOrFail($id)->delete();
        session()->forget('communications.dismissed.'.$id);
    }

    public function recipientCount(User $user, TeamAnnouncement $announcement): int
    {
        $this->authorize($user);
        return $announcement->recipients()->count();
    }

    public function canViewBanners(?User $user): bool
    {
        return $user !== null && config('chatify-preview.available', false)
            ;
    }

    public function banners(User $user)
    {
        abort_unless(config('chatify-preview.available', false), 403);

        return $this->visibleBanners($user)->latest('published_at')->orderByDesc('id')->get();
    }

    private function visibleBanners(User $user): Builder
    {
        $roleIds = $user->roles()->where('roles.guard_name', 'web')->pluck('roles.id');

        return TeamAnnouncement::query()
            ->when(! self::canAccess($user), fn ($query) => $query->where('is_preview', false))
            ->where('status', 'published')->where('show_banner', true)
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->where(function ($q) use ($user, $roleIds) {
                $q->where('audience', 'all')
                    ->orWhere(fn ($target) => $target->where('audience', 'users')
                        ->where(fn ($ids) => $ids->whereJsonContains('user_ids', (int) $user->id)
                            ->orWhereJsonContains('user_ids', (string) $user->id)))
                    ->when($roleIds->isNotEmpty(), function ($audience) use ($roleIds) {
                        $audience->orWhere(function ($target) use ($roleIds) {
                            $target->where('audience', 'roles')->where(function ($roles) use ($roleIds) {
                                foreach ($roleIds as $roleId) {
                                    $roles->orWhereJsonContains('role_ids', (int) $roleId)
                                        ->orWhereJsonContains('role_ids', (string) $roleId);
                                }
                            });
                        });
                    });
            });
    }
}
