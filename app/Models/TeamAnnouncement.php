<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TeamAnnouncement extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['in_app_requested' => 'boolean', 'dismissible' => 'boolean', 'role_ids' => 'array', 'user_ids' => 'array', 'show_banner' => 'boolean', 'email_requested' => 'boolean', 'push_requested' => 'boolean', 'is_preview' => 'boolean', 'tracked_delivery' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'published_at' => 'datetime'];
    }
    public function acknowledgments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\TeamAnnouncementAcknowledgment::class, 'announcement_id');
    }

    public function recipients(): \Illuminate\Database\Eloquent\Builder
    {
        return User::query()
            ->when($this->audience === 'users', fn ($query) => $query->whereIn('id', $this->user_ids ?? []))
            ->when($this->audience === 'roles', fn ($query) => $query->whereHas('roles', fn ($roles) => $roles
                ->whereIn('roles.id', $this->role_ids ?? [])->where('guard_name', 'web')));
    }

    public function acknowledgmentToken(): string
    {
        return hash('sha256', json_encode($this->only(['id', 'title', 'body', 'tone', 'audience', 'role_ids', 'user_ids', 'show_banner']), JSON_THROW_ON_ERROR));
    }

    public function phase(): string
    {
        if ($this->status === 'draft') return 'Draft';
        if ($this->status === 'archived') return 'Archived';
        if ($this->status === 'paused') return 'Paused';
        if ($this->ends_at->lte(now())) return 'Expired';
        return $this->starts_at->gt(now()) ? 'Scheduled' : ($this->is_preview ? 'Active preview' : 'Published');
    }
}
