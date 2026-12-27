<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Models\Streamer;
use App\Support\UserPayFields;
use Filament\Schemas\Components\Utilities\Get;
use Spatie\Permission\Models\Role;
use App\Support\Impersonation;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TagsInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;
use App\Filament\Concerns\HasAdminNavVisibility;

class UserResource extends Resource
{
    use HasAdminNavVisibility;

    /** Roles only the owner may grant/revoke. */
    public const PRIVILEGED_ROLES = ['admin', 'super_admin', 'fulfillment_admin', User::SHOW_SUPERVISOR_ROLE, User::ACCOUNTING_ROLE];

    /**
     * Roles nobody may grant from the UI — not even the owner. The owner
     * account's powers come from the email check (User::isOwner()), so no
     * new super admins should ever be minted here; existing holders are
     * left untouched.
     */
    public const UNGRANTABLE_ROLES = ['super_admin'];

    protected static ?string $model = User::class;

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email'];
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Admin';
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-users';
    }

    public static function getModelLabel(): string
    {
        return 'User';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Team & Members';
    }

    public static function getNavigationLabel(): string
    {
        return 'Team & Members';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['roles', 'streamer'])
            ->when(static::fulfillmentOnlyManager(auth()->user()), fn (Builder $q) => $q
                ->whereHas('roles', fn ($r) => $r->where('name', 'fulfillment'))
                ->whereDoesntHave('roles', fn ($r) => $r->where('name', '!=', 'fulfillment'))
                ->where('email', '!=', config('app.owner_email') ?: 'dbellcreations@gmail.com'));
    }

    public static function canAccess(): bool
    {
        // An explicit grant on Roles & Permissions is the answer; the rules
        // below are the fallback for roles that have no explicit list.
        if (\App\Support\RoleAccess::grants(static::class)) {
            return true;
        }

        $user = auth()->user();
        return ($user?->isAdmin() || $user?->isOwner()) ?? false;
    }

    public static function fulfillmentOnlyManager(?User $actor): bool
    {
        return (bool) ($actor && !$actor->isOwner() && $actor->isFulfillmentAdmin() && !$actor->hasAnyRole(['admin','super_admin']));
    }

    /** Existing user management grants do not authorize managing privileged peers. */
    public static function mayManageAccount(?User $actor, User $target): bool
    {
        if (! $actor) return false;
        if ($actor->isOwner()) return true;
        if ($target->isOwner()) return false;
        if (static::fulfillmentOnlyManager($actor)) return $target->getRoleNames()->sort()->values()->all() === ['fulfillment'];
        return $target->getRoleNames()->intersect(self::PRIVILEGED_ROLES)->isEmpty();
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return $record instanceof User
            && static::mayManageAccount(auth()->user(), $record)
            && parent::canEdit($record);
    }

    /**
     * Never yourself, never the owner account, and privileged-role holders
     * (admin/super_admin/fulfillment_admin) only by the owner — mirrors the
     * role-escalation protection in EditUser/CreateUser: if only the owner
     * can grant a privileged role, only the owner should be able to remove
     * the account holding one.
     */
    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        $user = auth()->user();

        // A fulfillment admin removes the fulfillment workers they manage, never anyone else.
        if (static::fulfillmentOnlyManager($user)) {
            return $record instanceof User && $record->id !== $user->id
                && static::mayManageAccount($user, $record);
        }
        if (! $user?->isAdmin()) {
            return false;
        }
        if ($record->id === $user->id) {
            return false;
        }
        if ($record->isOwner()) {
            return false;
        }
        if ($record->getRoleNames()->intersect(self::PRIVILEGED_ROLES)->isNotEmpty()) {
            return $user->isOwner();
        }

        return true;
    }

    public static function canDeleteAny(): bool
    {
        return (auth()->user()?->isAdmin() ?? false) && !static::fulfillmentOnlyManager(auth()->user());
    }

    /** 'streamer', 'fulfillment' or null, from the roles ticked on the form. */
    public static function payMemberType(Get $get): ?string
    {
        $roleIds = collect($get('roles') ?? [])->filter();
        if ($roleIds->isEmpty()) {
            return null;
        }
        $names = once(fn () => Role::query()->pluck('name', 'id'))->only($roleIds->all())->values();

        return $names->contains('streamer') ? 'streamer' : ($names->contains('fulfillment') ? 'fulfillment' : ($names->contains('streamer_assistant') ? 'assistant' : null));
    }

    /** The streamer pay model the Pay section is showing: chosen, or the business's default. */
    public static function payModel(Get $get): string
    {
        return $get(UserPayFields::MODEL) ?: UserPayFields::defaultModel($get(UserPayFields::BUSINESS));
    }

    /** Tell the admin how an invite went; when email failed, give them the link to send themselves. */
    public static function notifyInviteResult(array $result, \App\Models\User $user): void
    {
        $note = \Filament\Notifications\Notification::make();
        if ($result['sent']) {
            $note->title('Invite sent to ' . $user->email)->body('They can set their password from the email for the next ' . \App\Support\AccountInvite::DAYS . ' days.')->success();
        } else {
            $note->title('The invite email could not be sent')
                ->body('Copy this link and send it to ' . $user->name . ' yourself (good for ' . \App\Support\AccountInvite::DAYS . ' days): ' . $result['url'])
                ->warning()->persistent();
        }
        $note->send();
    }

    /** "Send invite": a fresh set-your-password link by email. */
    public static function inviteAction(): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('send_invite')
            ->label('Send invite')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(fn ($record) => auth()->user()?->isAdmin() && $record?->email && static::mayManageAccount(auth()->user(), $record))
            ->requiresConfirmation()
            ->modalHeading(fn ($record) => 'Email ' . $record->name . ' an invite?')
            ->modalDescription('They get a link to set their password. It works once, for ' . \App\Support\AccountInvite::DAYS . ' days. Their current password keeps working until they set a new one.')
            ->action(function (User $record) {
                abort_unless(auth()->user()?->isAdmin() && static::mayManageAccount(auth()->user(), $record), 403);
                static::notifyInviteResult(\App\Support\AccountInvite::send($record, auth()->user()), $record);
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            \App\Filament\Support\FormFlow::tabs('user', static::formParts()),
        ]);
    }

    /**
     * The user form in parts: tabs when editing (Account, Role & access, Pay),
     * steps when adding someone (see CreateUser).
     */
    public static function formParts(): array
    {
        return [
            ['key' => 'account', 'label' => 'Account', 'icon' => 'heroicon-o-user-circle', 'step' => 'Name and sign-in', 'columns' => ['default' => 1, 'sm' => 2],
                'schema' => [
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                TextInput::make('email')
                    ->email()
                    ->required()
                    ->unique(ignoreRecord: true)
                    ->maxLength(255),


                TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->minLength(8)
                    ->maxLength(255)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->dehydrateStateUsing(fn (string $state): string => Hash::make($state))
                    ->label(fn (string $operation): string => $operation === 'create' ? 'Temporary password (optional)' : 'Password')
                    ->helperText(fn (string $operation): string => $operation === 'edit'
                        ? 'Leave blank to keep the current password.'
                        : 'Leave blank and they choose their own from the invite email. If you set one, they must change it the first time they sign in.')
                    ->columnSpanFull(),

                \Filament\Forms\Components\Toggle::make('send_invite')
                    ->label('Email them an invite to set their password')
                    ->helperText('A sign-in link good for ' . \App\Support\AccountInvite::DAYS . ' days. It works once.')
                    ->default(true)
                    ->dehydrated(false)
                    ->visibleOn('create')
                    ->columnSpanFull(),
                ]],

            ['key' => 'access', 'label' => 'Role & access', 'icon' => 'heroicon-o-shield-check', 'step' => 'What they can do',
                'schema' => [
                Select::make('roles')
                    ->multiple()
                    ->live()
                    // Options come from the relationship (keyed by id, labelled by
                    // name). Only the owner sees the privileged roles, so other
                    // admins can manage non-privileged roles (e.g. streamer) but
                    // cannot create more admins. super_admin is never offered to
                    // anyone. Enforced again on save below.
                    ->relationship('roles', 'name', modifyQueryUsing: function ($query) {
                        if (static::fulfillmentOnlyManager(auth()->user())) $query->where('name','fulfillment');
                        else $query->whereNotIn('name', auth()->user()?->isOwner() ? UserResource::UNGRANTABLE_ROLES : UserResource::PRIVILEGED_ROLES);
                    })
                    ->getOptionLabelFromRecordUsing(fn ($record): string => match ($record->name) {
                        'admin' => 'Admin',
                        'fulfillment_admin' => 'Fulfillment Admin',
                        'fulfillment' => 'Fulfillment',
                        'streamer' => 'Streamer',
                        User::SHOW_SUPERVISOR_ROLE => 'Streamer Supervisor',
                        default => str($record->name)->replace('_', ' ')->title()->toString(),
                    })
                    ->preload()
                    ->helperText('Admin — full access. Streamer — scoped to their own inventory locations. Fulfillment — scoped to their assigned shows. Fulfillment Admin — sees every channel\'s fulfillment work. Streamer Supervisor — add with Streamer: sees and edits every show and show report, but no pay, rates or profit.'),

                Select::make('accountingBusinesses')
                    ->label('Accounting businesses')
                    ->multiple()
                    ->relationship('accountingBusinesses', 'name')
                    ->preload()
                    ->visible(fn (Get $get): bool => (auth()->user()?->isOwner() ?? false)
                        && Role::query()->where('name', User::ACCOUNTING_ROLE)->whereIn('id', $get('roles') ?? [])->exists())
                    ->helperText('Accounting users can view and export read-only reports for these businesses. Leave blank to grant no report access.'),

                TagsInput::make('streamer_aliases')
                    ->label('Streamer Aliases')
                    ->placeholder('Type an alias, then press Enter')
                    ->splitKeys(['Tab', 'Enter'])
                    ->nestedRecursiveRules(['string', 'max:255'])
                    ->afterContent(new HtmlString('<button type="button" class="mt-2 inline-flex min-h-10 items-center justify-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white shadow-sm hover:bg-primary-500" onclick="const field=this.closest(\'[data-field-wrapper]\')||this.parentElement;const input=field?.querySelector(\'input\');if(input&&input.value.trim()){input.dispatchEvent(new KeyboardEvent(\'keydown\',{key:\'Enter\',code:\'Enter\',keyCode:13,which:13,bubbles:true}));input.focus();}">+ Add alias</button>'))
                    ->dehydrated(false)
                    ->visible(function (Get $get): bool {
                        $roleIds = collect($get('roles') ?? [])->filter();
                        return $roleIds->isNotEmpty()
                            && Role::query()->whereIn('id', $roleIds)->where('name', 'streamer')->exists();
                    })
                    ->helperText('Type a handle or show name, then tap Add alias or press Enter/Tab. Each added alias appears as a removable tag and is used to match imported shows automatically.'),

                \Filament\Forms\Components\Toggle::make('inventory_location_override_enabled')
                    ->label('Override inventory locations for this streamer')
                    ->live()
                    ->dehydrated(false)
                    ->visible(fn (?User $record): bool => (bool) $record?->isStreamer())
                    ->helperText('Off uses global streamer locations. On replaces that list with the locations chosen below.'),
                Select::make('inventory_location_override_ids')
                    ->label('Allowed inventory locations')
                    ->multiple()->searchable()->preload()->native(false)
                    ->options(fn () => \App\Support\InventoryVisibility::selectableLocations())
                    ->dehydrated(false)
                    ->visible(fn (Get $get, ?User $record): bool => (bool) $record?->isStreamer() && (bool) $get('inventory_location_override_enabled'))
                    ->helperText('Choose only this person’s location to restrict them to it. An empty selection allows no locations.'),

                Select::make('streamer_type')
                    ->label('Streamer Type')
                    ->options(Streamer::streamerTypeLabels())
                    ->default('in_house')
                    ->native(false)
                    ->live()
                    ->dehydrated(false)
                    ->visible(function (Get $get): bool {
                        $roleIds = collect($get('roles') ?? [])->filter();
                        return $roleIds->isNotEmpty()
                            && Role::query()->whereIn('id', $roleIds)->where('name', 'streamer')->exists();
                    })
                    ->helperText('In-House works on site. Remote uses the same show and payroll workflow but is identified separately.'),

                Select::make('streamer_id')
                    ->label('Linked Streamer Profile')
                    ->relationship('streamer', 'name')
                    ->searchable()
                    ->preload()
                    ->nullable()
                    ->visible(fn (string $operation): bool => $operation === 'edit' && false)
                    ->helperText('Normally created and linked automatically when the Streamer role is assigned. Use this only to repair an existing account.'),

                    Select::make('assistedStreamers')
                        ->label('Assigned streamers')
                        ->multiple()->relationship('assistedStreamers', 'name')
                        ->searchable()->preload()
                        ->helperText('Assistants only: the streamers they help. Payroll and time stay on the assistant account.'),
                ]],

            ['key' => 'pay', 'label' => 'Pay', 'icon' => 'heroicon-o-banknotes', 'step' => 'How they are paid', 'columns' => ['default' => 1, 'sm' => 2],
                'intro' => 'Leave a box blank to use the team default from Rates & Adjustments; fill it in to set a different amount for this person.',
                'visible' => fn (Get $get): bool => !static::fulfillmentOnlyManager(auth()->user()) && static::payMemberType($get) !== null,
                'schema' => [
                    Select::make(UserPayFields::BUSINESS)
                        ->label('Business')
                        ->options(fn () => \App\Models\Business::ordered()->pluck('name', 'id')->all())
                        ->placeholder('Not assigned')
                        ->default(fn () => \App\Support\BusinessContext::currentId())
                        ->helperText('Who this person works for. Their pay follows that business\'s rates, and they\'re paid in its Pay Runs.')
                        ->native(false)
                        ->live()
                        ->dehydrated(false),

                    Select::make('ledger_charge_policy')
                        ->label('Ledger chargeback policy')
                        ->options(['default' => 'Use business default', 'deduct' => 'Track and deduct', 'track' => 'Track only — do not deduct'])
                        ->default('default')->required()->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'streamer'),
                    Select::make(UserPayFields::MODEL)
                        ->label('How they\'re paid')
                        ->options(['profit_share' => 'Profit share (+ hourly if in-house)', 'sales_split' => 'Sales split (the business keeps a %)', 'shift_share' => 'Hourly + shipments + profit share'])
                        ->placeholder(fn (Get $get) => 'Business default: '.match (UserPayFields::defaultModel($get(UserPayFields::BUSINESS))) { 'sales_split' => 'Sales split', 'shift_share' => 'Hourly + shipments + profit share', default => 'Profit share' })
                        ->helperText(fn (Get $get): ?string => static::payModel($get) === 'shift_share'
                            ? 'Hours × hourly rate + envelopes and packages at their rates + share % of (net sales − product cost − burden − hourly − shipment pay).'
                            : null)
                        ->native(false)
                        ->live()
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'streamer'),

                    TextInput::make(UserPayFields::key('payout_percentage'))
                        ->label('Streamer pay %')
                        ->numeric()->minValue(0)->maxValue(100)->step(0.01)->suffix('%')
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint('streamer', 'payout_percentage', $get(UserPayFields::BUSINESS)))
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'streamer' && in_array(static::payModel($get), ['profit_share', 'shift_share'], true)),

                    TextInput::make(UserPayFields::key('house_cut_percentage'))
                        ->label('Business keeps')
                        ->numeric()->minValue(0)->maxValue(100)->step(0.01)->suffix('%')
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint('streamer', 'house_cut_percentage', $get(UserPayFields::BUSINESS)))
                        ->helperText('Of what their shows earn; they get the rest.')
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'streamer' && static::payModel($get) === 'sales_split'),

                    Select::make(UserPayFields::key('payout_type'))
                        ->label('Pay type')
                        ->options(Streamer::assignablePayoutTypeLabels())
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint('fulfillment', 'payout_type', $get(UserPayFields::BUSINESS)))
                        ->native(false)
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'fulfillment'),

                    TextInput::make(UserPayFields::key('hourly_rate'))
                        ->label('Hourly rate')
                        ->numeric()->minValue(0)->step(0.01)->prefix('$')->suffix('/hr')
                        ->placeholder(fn (Get $get) => static::payMemberType($get) === 'assistant' ? 'Enter hourly rate' : UserPayFields::defaultHint(static::payMemberType($get) ?? 'streamer', 'hourly_rate', $get(UserPayFields::BUSINESS)))
                        ->helperText(fn (Get $get): ?string => static::payMemberType($get) === 'assistant' ? 'Hourly pay for approved time-clock hours.' : (static::payMemberType($get) === 'streamer'
                            ? ($get('streamer_type') === 'remote'
                                ? 'Remote streamers are not paid hourly. Set Streamer Type to In-House to pay this.'
                                : 'Paid for each show\'s hours on top of their share.')
                            : null))
                        ->dehydrated(false),

                    TextInput::make(UserPayFields::key('pwe_rate'))
                        ->label(fn (Get $get) => static::payMemberType($get) === 'fulfillment' ? 'PWE rate' : 'Pay per envelope (PWE)')
                        ->numeric()->minValue(0)->step(0.01)->prefix('$')
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint(static::payMemberType($get) ?? 'streamer', 'pwe_rate', $get(UserPayFields::BUSINESS)))
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'fulfillment' || static::payModel($get) === 'shift_share'),

                    TextInput::make(UserPayFields::key('label_rate'))
                        ->label(fn (Get $get) => static::payMemberType($get) === 'fulfillment' ? 'Label rate' : 'Pay per package')
                        ->numeric()->minValue(0)->step(0.01)->prefix('$')
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint(static::payMemberType($get) ?? 'streamer', 'label_rate', $get(UserPayFields::BUSINESS)))
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'fulfillment' || static::payModel($get) === 'shift_share'),

                    TextInput::make(UserPayFields::key('burden_rate_value'))
                        ->label('Burden per show')
                        ->numeric()->minValue(0)->step(0.01)->prefix('$')
                        ->placeholder('None')
                        ->helperText('Taken off the show before the profit share. Leave blank for none.')
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'streamer' && static::payModel($get) === 'shift_share'),

                    TextInput::make(UserPayFields::key('package_rate'))
                        ->label('Flat / package rate')
                        ->numeric()->minValue(0)->step(0.01)->prefix('$')
                        ->placeholder(fn (Get $get) => UserPayFields::defaultHint('fulfillment', 'package_rate', $get(UserPayFields::BUSINESS)))
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => static::payMemberType($get) === 'fulfillment'),
                ]],
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->contentGrid(['md' => 2, 'xl' => 3])
            ->emptyStateHeading('No team members yet')
            ->emptyStateDescription('Add a user and assign the role that matches their job.')
            ->emptyStateIcon('heroicon-o-users')
            ->deferLoading()
            ->columns([
                TextColumn::make('name')
                    ->label('Team member')
                    ->description(fn (User $record): string => $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable()
                    ->weight('semibold'),
                TextColumn::make('roles.name')
                    ->label('Role')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'super_admin' => 'warning',
                        'admin' => 'danger',
                        'fulfillment_admin' => 'success',
                        'fulfillment' => 'success',
                        'streamer' => 'info',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->title())
                    ->separator(', '),
                TextColumn::make('streamer.member_type')
                    ->label('Team profile')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === 'fulfillment' ? 'Fulfillment' : ($state === 'streamer' ? 'Streamer' : '—'))
                    ->default('—')
                    ->placeholder('—'),
                TextColumn::make('streamer.status')
                    ->label('Worker status')->badge()
                    ->visible(fn () => static::fulfillmentOnlyManager(auth()->user()))
                    ->color(fn (?string $state) => $state === 'active' ? 'success' : 'gray'),
                TextColumn::make('payroll_setup')
                    ->label('Payroll setup')->badge()
                    ->getStateUsing(fn (User $record) => !$record->streamer || $record->streamer->member_type !== 'fulfillment' ? '—' : ($record->streamer->business_id ? 'Linked to business' : 'Business needed'))
                    ->color(fn (string $state) => $state === 'Business needed' ? 'warning' : 'gray'),
                TextColumn::make('streamer.streamer_type')
                    ->label('Streamer type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state ? (Streamer::streamerTypeLabels()[$state] ?? $state) : '—')
                    ->placeholder('—'),
                TextColumn::make('created_at')
                    ->label('Joined')
                    ->date('M j, Y')
                    ->description(fn (User $record): string => $record->created_at?->diffForHumans() ?? '')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label('Member role')
                    ->options(fn (): array => Role::query()->orderBy('name')->pluck('name', 'name')->mapWithKeys(fn ($name) => [$name => str($name)->replace('_', ' ')->title()->toString()])->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereHas('roles', fn (Builder $roles) => $roles->where('name', $data['value'])) : $query),
                SelectFilter::make('profile')
                    ->label('Team profile')
                    ->options(['streamer' => 'Streamer', 'fulfillment' => 'Fulfillment', 'none' => 'No linked profile'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'streamer', 'fulfillment' => $query->whereHas('streamer', fn (Builder $profiles) => $profiles->where('member_type', $data['value'])),
                        'none' => $query->whereDoesntHave('streamer'),
                        default => $query,
                    }),
            ])
            ->persistFiltersInSession()
            ->paginationPageOptions(\App\Support\MobileTablePagination::options([8, 16, 32]))
            ->defaultPaginationPageOption(\App\Support\MobileTablePagination::defaultPageSize(8))
            ->defaultSort('name')
            ->actions([
                static::workerAccessAction(),
                static::impersonateAction(),
                ViewAction::make()->iconButton()->tooltip('View user'),
                EditAction::make()->iconButton()->tooltip('Edit user'),
                DeleteAction::make()->iconButton()->tooltip('Delete user')
                    ->visible(fn (User $record) => static::canDelete($record))
                    ->before(function (User $record, DeleteAction $action) {
                        if (! static::canDelete($record) || ($message = static::workerStillBusy($record))) {
                            \Filament\Notifications\Notification::make()->title($message ?? 'You do not have permission to delete this account.')->danger()->send();
                            $action->cancel();
                        }
                    }),
            ])
            ->bulkActions([]);
    }

    /** Admins, and fulfillment admins for their own workers. */
    public static function managesWorkers(?User $actor): bool
    {
        return (bool) ($actor?->isAdmin() || static::fulfillmentOnlyManager($actor));
    }

    /** Why a fulfillment worker can't be removed yet (unfinished or reserved shows), or null. */
    public static function workerStillBusy(User $record): ?string
    {
        if (\App\Models\FulfillmentRun::query()->whereIn('status', \App\Models\FulfillmentRun::OPEN)
            ->whereHas('show.fulfillmentUsers', fn ($q) => $q->where('users.id', $record->id))->exists()) {
            return 'Return this worker’s unfinished shows to the pool first.';
        }
        if (\App\Models\Show::query()->where('is_operational', true)->where('status', '!=', 'cancelled')
            ->whereDoesntHave('fulfillmentRuns')
            ->whereHas('fulfillmentUsers', fn ($q) => $q->where('users.id', $record->id))->exists()) {
            return 'Clear or reassign this worker’s reserved shows first.';
        }
        if (\Illuminate\Support\Facades\DB::table('fulfillment_run_packers')->where('user_id', $record->id)->exists()) {
            return 'This worker has packing history, so their account stays. Use Deactivate instead: it keeps their history and stops them signing in to pack.';
        }

        return null;
    }

    public static function workerAccessAction(): Action
    {
        return Action::make('worker_access')
            ->label(fn (User $record) => $record->streamer?->status === 'inactive' ? 'Reactivate' : 'Deactivate')
            ->icon('heroicon-o-user-minus')
            ->visible(fn (User $record) => static::managesWorkers(auth()->user()) && static::mayManageAccount(auth()->user(),$record)
                && $record->getRoleNames()->sort()->values()->all() === ['fulfillment'] && $record->id !== auth()->id())
            ->requiresConfirmation()
            ->modalDescription('Deactivation preserves the account, payroll identity and all packing history. Release any unfinished assignments first.')
            ->action(function (User $record) {
                abort_unless(static::managesWorkers(auth()->user()) && static::mayManageAccount(auth()->user(),$record)
                    && $record->getRoleNames()->sort()->values()->all() === ['fulfillment'] && $record->id !== auth()->id(),403);
                \Illuminate\Support\Facades\DB::transaction(function () use ($record) {
                    $profile = $record->streamer()->lockForUpdate()->firstOrFail();
                    $status = $profile->status === 'inactive' ? 'active' : 'inactive';
                    if ($status === 'inactive' && \App\Models\FulfillmentRun::query()
                        ->whereIn('status',\App\Models\FulfillmentRun::OPEN)
                        ->whereHas('show.fulfillmentUsers',fn ($q)=>$q->where('users.id',$record->id))->exists()) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['worker'=>'Return unfinished shows to the pool before deactivating this worker.']);
                    }
                    if ($status === 'inactive' && \App\Models\Show::query()
                        ->where('is_operational',true)->where('status','!=','cancelled')
                        ->whereDoesntHave('fulfillmentRuns')
                        ->whereHas('fulfillmentUsers',fn($q)=>$q->where('users.id',$record->id))->exists()) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['worker'=>'Clear or reassign this worker’s reserved shows before deactivation.']);
                    }
                    $profile->forceFill(['status'=>$status])->save();
                    activity('fulfillment')->causedBy(auth()->user())->performedOn($record)->withProperties(['status'=>$status])->log('Fulfillment worker access changed');
                });
            });
    }

    /** Sign in as this user to see what they see; a banner brings you back. */
    public static function impersonateAction(): Action
    {
        return Action::make('impersonate')
            ->label('Log in as')
            ->icon('heroicon-o-arrow-right-end-on-rectangle')
            ->iconButton()
            ->tooltip(fn (User $record) => 'Log in as '.$record->name)
            ->color('gray')
            ->visible(fn (User $record) => !static::fulfillmentOnlyManager(auth()->user()) && Impersonation::canImpersonate(auth()->user(), $record))
            ->requiresConfirmation()
            ->modalHeading(fn (User $record) => 'Log in as '.$record->name.'?')
            ->modalDescription('You will see the app exactly as they do. A banner at the top of every page brings you back to your own account.')
            ->modalSubmitActionLabel('Log in as user')
            ->action(function (User $record) {
                abort_if(static::fulfillmentOnlyManager(auth()->user()),403);
                Impersonation::start(auth()->user(), $record);

                return redirect()->to('/admin');
            });
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'view'   => Pages\ViewUser::route('/{record}'),
            'edit'   => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
