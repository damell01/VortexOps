<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OwnerMessageAudit extends Page
{
    protected static ?string $title = 'Message audit';
    protected static ?string $slug = 'owner-message-audit';
    protected static bool $shouldRegisterNavigation = false;

    public string $source = 'messenger';
    public string $search = '';
    public int $auditPage = 1;

    public static function canAccess(): bool
    {
        return (auth()->user()?->isOwner() ?? false) && ! \App\Support\Impersonation::active();
    }

    private function authorizeAudit(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->authorizeAudit();
        activity()->causedBy(auth()->user())->log('Opened owner message audit');
    }

    public function hydrate(): void { $this->authorizeAudit(); }

    public function updated(string $property): void
    {
        $this->authorizeAudit();
        if (in_array($property, ['source', 'search'], true)) $this->auditPage = 1;
    }

    public function goToPage(int $page): void
    {
        $this->authorizeAudit();
        $this->auditPage = max(1, $page);
    }

    public function getView(): string { return 'filament.pages.owner-message-audit'; }

    protected function getViewData(): array
    {
        $this->authorizeAudit();
        $legacy = $this->source === 'legacy';
        $table = $legacy ? 'team_messages' : 'ch_messages';
        if (! Schema::hasTable($table)) return ['rows' => null];
        $sender = $legacy ? 'sender_id' : 'user_id';
        $search = mb_substr(trim($this->search), 0, 100);
        $query = DB::table($table.' as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.'.$sender)
            ->leftJoin(($legacy ? 'team_conversations' : 'ch_conversations').' as c', 'c.id', '=', 'm.conversation_id')
            ->select('m.id', 'm.conversation_id', 'm.body', 'm.created_at', 'u.name as sender', 'c.'.($legacy ? 'title' : 'name').' as conversation_name')
            ->when($search !== '', fn ($q) => $q->where(fn ($s) => $s
                ->where('m.body', 'like', '%'.$search.'%')->orWhere('u.name', 'like', '%'.$search.'%')));
        if (! $legacy) $query->whereNull('m.deleted_at');
        $rows = $query->orderByDesc('m.created_at')->orderByDesc('m.id')->paginate(30, ['*'], 'auditPage', max(1, $this->auditPage));
        $members = DB::table(($legacy ? 'team_conversation_members' : 'ch_conversation_participants').' as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.conversation_id', $rows->getCollection()->pluck('conversation_id')->unique())
            ->select('p.conversation_id', 'u.name')->orderBy('u.name')->get()->groupBy('conversation_id');
        $rows->getCollection()->transform(function ($row) use ($members) {
            $row->participants = $members->get($row->conversation_id, collect())->pluck('name')->implode(', ');
            return $row;
        });
        return compact('rows');
    }
}
