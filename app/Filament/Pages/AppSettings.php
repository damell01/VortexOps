<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\WhatnotScraper;
use App\Support\AdminModules;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;
use Livewire\WithFileUploads;

class AppSettings extends Page
{
    // Without this, Filament registers the link regardless of canAccess() and
    // every non-admin got a Settings link that 403'd on click.
    use \App\Filament\Concerns\HasAdminNavVisibility;
    use WithFileUploads;

    protected static ?string $title = 'Settings';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return 'Settings';
    }

    public static function getNavigationSort(): ?int
    {
        return 1;
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return 'heroicon-o-cog-6-tooth';
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        return ($user?->isAdmin() || $user?->isOwner()) ?? false;
    }

    public function getView(): string
    {
        return 'filament.pages.app-settings';
    }

    // ── Branding ──────────────────────────────────────────────────────────────

    public string  $brand_name    = 'VortexOps';
    public string  $primary_color = '#7c3aed';
    public ?string $logo_path     = null;
    /** @var mixed */
    public $logo_upload = null;

    // ── Show Import ──────────────────────────────────────────────────────────

    public string $show_import_mode                = 'manual';

    // ── Whatnot connection test ──────────────────────────────────────────────

    public string $whatnotTestResult = '';
    public string $whatnotTestStatus = ''; // 'success' | 'error' | ''

    // ── Whatnot import ───────────────────────────────────────────────────────

    public string $whatnotImportResult = '';
    public string $whatnotImportStatus = ''; // 'success' | 'error' | ''
    public string $whatnotLastImport   = '';

    // ── Receiving ────────────────────────────────────────────────────────────
    // Where a scanned pallet line lands when nothing more specific is known.
    // A pallet is unloaded into one place and sorted afterwards, so being asked
    // per line while holding a box is the same answer typed over and over.

    public ?string $default_receiving_location_id = null;

    /**
     * Locations a streamer may see stock in, beyond their own.
     *
     * @var array<int, int|string>
     */
    public array $streamer_visible_location_ids = [];

    // ── Post-Show Workflow ───────────────────────────────────────────────────
    //
    // These lived on the dashboard, as a panel of radio buttons above the work.
    // They are settings — chosen once and then left alone for months — and the
    // dashboard is read many times a day by people who cannot change them, so
    // they took the top of the screen from the numbers that are the reason to
    // open it.

    public string $show_inventory_posting_policy = 'on_submit';

    public string $show_report_review_policy = 'required';
    public string $show_reports_required_from = '';

    /** Streamer profile IDs requiring a post-show log (all others use Whatnot analytics). */
    public array $streamer_log_required_ids = [];
    public array $inventory_repurchase_streamer_ids = [];
    public string $inventory_repurchase_account_label = 'Ty & Luna';

    // ── Shipping Surcharge ───────────────────────────────────────────────────

    public string $shipping_surcharge_rate      = '4.00';

    /**
     * The burden rate the streamer profit-share formula deducts.
     *
     * Taken from the Calculations tab everybody uses after a show, where cell
     * H998 reads ROUND(shipments * 2.1 + 80 * hours, 2) and the cell beside it
     * is labelled "Burden Rate". Global rather than per person because that one
     * sheet is what every streamer fills in.
     *
     * Exposed here so the rate can be changed without editing code — the
     * spreadsheet's constants were invisible to everyone who was not reading
     * its formulas.
     */
    public string $payroll_burden_per_shipment = '';
    public string $payroll_burden_per_hour     = '';
    public string $shipping_surcharge_threshold = '500.00';

    // ── Vortex Fee (default) ─────────────────────────────────────────────────
    // Applied to a streamer's payout when that streamer doesn't have their own
    // fee override set on their profile — set here once instead of on every
    // streamer individually. A streamer-level override always wins.

    public ?string $default_owner_fee_type             = null; // null|'percentage'|'flat'
    public string  $default_owner_fee_value             = '';
    public bool    $default_owner_fee_deduct_from_payout = true;

    // ── AI / Ollama ──────────────────────────────────────────────────────────

    public string $ai_provider              = 'ollama';
    public string $ollama_base_url          = '';
    public string $ollama_model             = ''; // legacy — kept for backward compat
    public string $ollama_chat_model        = '';
    public string $ollama_fast_model        = '';
    public string $ollama_reasoning_model   = '';
    public string $ollama_vision_model      = '';
    public string $ollama_embedding_model   = '';
    public string $ollama_json_model        = '';
    // Generation defaults (ModelRouter reads these; per-call overrides win).
    public string $ai_temperature           = '';
    public string $ai_max_tokens            = '';
    public bool   $ai_streaming             = true;
    public string $ollamaTestResult         = '';
    public string $ollamaTestStatus         = ''; // 'success' | 'error' | ''

    // ── Demo / Showcase Mode ─────────────────────────────────────────────────

    public bool $demo_mode = false;

    // ── Maintenance ──────────────────────────────────────────────────────────

    public string $lastCommandOutput = '';
    public string $backupResult      = '';
    public string $backupStatus      = ''; // 'success' | 'error' | ''

    public array  $enabled_modules  = [];


    public function mount(): void
    {
        $this->brand_name    = Setting::get('brand_name',    'VortexOps');
        $this->primary_color = Setting::get('primary_color', '#7c3aed');
        $this->logo_path     = Setting::get('logo_path');

        $this->show_import_mode              = Setting::get('show_import_mode', 'manual');
        $this->whatnotLastImport             = Setting::get('whatnot_last_import_at', '');

        $this->enabled_modules  = AdminModules::enabledSlugs();

        $this->demo_mode = (bool) Setting::get('demo_mode', false);

        $this->default_receiving_location_id = Setting::get('default_receiving_location_id') ?: null;
        $this->streamer_visible_location_ids = \App\Support\InventoryVisibility::configuredForStreamers();

        $this->show_inventory_posting_policy = (string) Setting::get('show_inventory_posting_policy', 'on_submit');
        $this->show_report_review_policy     = (string) Setting::get('show_report_review_policy', 'required');
        $this->show_reports_required_from    = (string) Setting::get(\App\Support\ShowReportingGoLive::SETTING, '');
        if (auth()->user()?->isOwner()) {
            $this->inventory_repurchase_streamer_ids = \App\Support\InventoryRepurchaseTransfer::ids();
            $this->inventory_repurchase_account_label = (string) Setting::get(\App\Support\InventoryRepurchaseTransfer::LABEL,'Ty & Luna');
        }
        $configuredLogIds = json_decode((string) Setting::get('streamer_log_required_ids', '[]'), true);
        $this->streamer_log_required_ids = is_array($configuredLogIds) ? array_map('intval', $configuredLogIds) : [];

        $this->shipping_surcharge_rate      = Setting::get('shipping_surcharge_rate', '4.00');
        // No default — an unset rate stays unset, and unset means no burden.
        $this->payroll_burden_per_shipment  = (string) Setting::get('payroll_burden_per_shipment', '');
        $this->payroll_burden_per_hour      = (string) Setting::get('payroll_burden_per_hour', '');
        $this->shipping_surcharge_threshold = Setting::get('shipping_surcharge_threshold', '500.00');

        $defaultOwnerFeeType = Setting::get('default_owner_fee_type', '');
        $this->default_owner_fee_type              = in_array($defaultOwnerFeeType, ['percentage', 'flat'], true) ? $defaultOwnerFeeType : null;
        $this->default_owner_fee_value              = Setting::get('default_owner_fee_value', '');
        $this->default_owner_fee_deduct_from_payout = (bool) Setting::get('default_owner_fee_deduct_from_payout', true);

        if (! $this->canSeeModuleToggles) return;

        $this->ai_provider             = Setting::get('ai_provider', config('ai.default_provider', 'ollama'));
        $this->ollama_base_url         = Setting::get('ollama_base_url', config('services.ollama.url', 'http://localhost:11434'));
        $this->ollama_model            = Setting::get('ollama_model', config('services.ollama.model', 'llama3.2:3b'));
        $this->ollama_chat_model       = Setting::get('ollama_chat_model', $this->ollama_model);
        // Fast/reasoning/json default to the chat model until tuned separately.
        $this->ollama_fast_model       = Setting::get('ollama_fast_model', config('ai.tasks.fast.default', $this->ollama_chat_model));
        $this->ollama_reasoning_model  = Setting::get('ollama_reasoning_model', config('ai.tasks.reasoning.default', $this->ollama_chat_model));
        $this->ollama_vision_model     = Setting::get('ollama_vision_model', config('services.ollama.vision_model', 'moondream'));
        $this->ollama_embedding_model  = Setting::get('ollama_embedding_model', config('services.ollama.embedding_model', 'nomic-embed-text'));
        $this->ollama_json_model       = Setting::get('ollama_json_model', config('ai.tasks.json.default', $this->ollama_chat_model));
        $this->ai_temperature          = (string) Setting::get('ai_temperature', (string) config('ai.generation.temperature.default', '0.7'));
        $this->ai_max_tokens           = (string) Setting::get('ai_max_tokens', (string) config('ai.generation.max_tokens.default', '1024'));
        $this->ai_streaming            = (bool) Setting::get('ai_streaming', config('ai.streaming.default', true));
    }

    public function getStreamerLogProfileOptionsProperty(): \Illuminate\Support\Collection
    {
        return \App\Models\Streamer::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'business_id'])
            ->mapWithKeys(fn ($member) => [$member->id => $member->name . ' (#' . $member->id . ')']);
    }

    public function getAllUsersProperty(): \Illuminate\Support\Collection
    {
        return User::orderBy('name')->get()->mapWithKeys(fn ($u) => [$u->id => $u->name . ' (' . $u->email . ')']);
    }

    /**
     * @return array<string, array{label: string, description: string, group: string, order: int}>
     */
    public function getAvailableModulesProperty(): array
    {
        return AdminModules::definitions();
    }

    public function getCanSeeModuleTogglesProperty(): bool
    {
        $user = auth()->user();
        return ($user?->isOwner() || $user?->isSuperAdmin()) ?? false;
    }

    /**
     * @return array<string, array{label: string, description: string, slugs: array<int,string>}>
     */
    public function getModulePresetsProperty(): array
    {
        return AdminModules::presets();
    }

    /**
     * Jump the (unsaved) enabled_modules selection to a named preset — still
     * requires hitting Save Changes to persist, same as hand-checking boxes.
     */
    public function applyModulePreset(string $preset): void
    {
        if (! (auth()->user()?->isOwner())) {
            Notification::make()->title('Access denied')->danger()->send();
            return;
        }

        $slugs = AdminModules::presets()[$preset]['slugs'] ?? null;

        if ($slugs === null) {
            return;
        }

        $this->enabled_modules = AdminModules::normalizeEnabledSlugs($slugs);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save Changes')
                ->icon('heroicon-o-check')
                ->action('saveSettings'),
        ];
    }

    /** Owner-only, saved at once (not part of the form): see App\Support\TeamMessagingSwitch. */
    public function setTeamMessaging(bool $on): void
    {
        abort_unless(auth()->user()?->isOwner(), 403);

        Setting::set(\App\Support\TeamMessagingSwitch::ENABLED, $on ? '1' : '0');
        if (! $on) {
            Setting::set(\App\Support\TeamMessagingSwitch::ALERTS, '0');
        }

        activity('settings')->causedBy(auth()->user())->log($on ? 'Team messaging turned on' : 'Team messaging turned off');

        \Filament\Notifications\Notification::make()
            ->title($on ? 'Team messaging is on' : 'Team messaging is off')
            ->body($on ? 'Teammates see chat on their next page load.' : 'Chat is back to admins only. Messages are kept.')
            ->success()
            ->send();
    }

    public function setTeamMessageAlerts(bool $on): void
    {
        abort_unless(auth()->user()?->isOwner(), 403);

        Setting::set(\App\Support\TeamMessagingSwitch::ALERTS, $on ? '1' : '0');
        activity('settings')->causedBy(auth()->user())->log($on ? 'Message alerts turned on' : 'Message alerts turned off');

        \Filament\Notifications\Notification::make()
            ->title($on ? 'Message alerts are on' : 'Message alerts are off')
            ->success()
            ->send();
    }

    public function saveSettings(): void
    {
        abort_unless(static::canAccess(), 403);
        $isOwner = auth()->user()?->isOwner() ?? false;
        $systemAccess = $this->canSeeModuleToggles;

        if ($isOwner) {
            $this->enabled_modules = AdminModules::normalizeEnabledSlugs($this->enabled_modules);
        }

        $rules = [
            'brand_name'                       => 'required|string|max:60',
            'primary_color'                    => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo_upload'                      => 'nullable|image|max:2048',
            'show_import_mode'                 => 'required|in:manual,auto_whatnot',
            // The recipient lists only mean anything while their mode is
            // "custom" — that is the only mode whose checkboxes are rendered.
            // Validated unconditionally, a list left behind by a mode that has
            // since changed blocked the whole page, and the message named a
            // field with nothing on screen to fix. exclude_unless drops them
            // from validation, and from the validated payload, when the mode
            // is not custom.
            'default_receiving_location_id'    => 'nullable|integer|exists:inventory_locations,id',
            'streamer_visible_location_ids'    => 'array',
            'streamer_visible_location_ids.*'  => 'integer|exists:inventory_locations,id',
            'show_inventory_posting_policy'    => 'required|in:on_submit,clean_only,on_approval',
            'show_report_review_policy'        => 'required|in:required,exceptions_only,auto',
            'show_reports_required_from'       => 'nullable|date_format:Y-m-d',
            'streamer_log_required_ids'        => 'array',
            'streamer_log_required_ids.*'      => 'integer|distinct|exists:streamers,id',
            'shipping_surcharge_rate'          => 'required|numeric|min:0',
            // Nullable on purpose: blank means "we don't charge for this",
            // and required would have forced a burden onto every operation.
            'payroll_burden_per_shipment'      => 'nullable|numeric|min:0',
            'payroll_burden_per_hour'          => 'nullable|numeric|min:0',
            'shipping_surcharge_threshold'     => 'required|numeric|min:0',
            'default_owner_fee_type'           => 'nullable|in:percentage,flat',
            'default_owner_fee_value'          => 'nullable|numeric|min:0',
            'ai_temperature'                   => 'required|numeric|min:0|max:2',
            'ai_max_tokens'                    => 'required|integer|min:1|max:32768',
            'ai_provider'                      => 'required|in:ollama,openai',
        ];

        if ($isOwner) {
            $rules['enabled_modules']   = 'required|array|min:1';
            $rules['enabled_modules.*'] = 'in:' . implode(',', array_keys(AdminModules::definitions()));
        }

        if (! $systemAccess) {
            foreach (['show_import_mode', 'ai_temperature', 'ai_max_tokens', 'ai_provider'] as $field) unset($rules[$field]);
        }
        $this->validate($rules);

        if ($this->logo_upload) {
            $path = $this->logo_upload->store('brand', 'public');
            Setting::set('logo_path', $path);
            $this->logo_path   = $path;
            $this->logo_upload = null;
        }

        Setting::set('brand_name',    $this->brand_name);
        Setting::set('primary_color', $this->primary_color);
        if ($systemAccess) Setting::set('show_import_mode', $this->show_import_mode);


        Setting::set('default_receiving_location_id', $this->default_receiving_location_id ?: '');
        // Encoded even when empty. An empty array is a decision — "their own
        // shelf and nothing else" — and storing '' instead would read back as
        // "nobody has chosen yet" and silently reopen the main store.
        Setting::set(
            \App\Support\InventoryVisibility::SETTING_KEY,
            json_encode(array_values(array_map('intval', $this->streamer_visible_location_ids))),
        );

        Setting::set('show_inventory_posting_policy', $this->show_inventory_posting_policy);
        Setting::set('show_report_review_policy',     $this->show_report_review_policy);
        if ($isOwner) {
            $this->validate([
                'inventory_repurchase_streamer_ids'=>'array',
                'inventory_repurchase_streamer_ids.*'=>'integer|distinct|exists:streamers,id',
                'inventory_repurchase_account_label'=>'required|string|max:100',
            ]);
            $ids = array_values(array_unique(array_map('intval',$this->inventory_repurchase_streamer_ids)));
            Setting::set(\App\Support\InventoryRepurchaseTransfer::IDS,json_encode($ids));
            Setting::set(\App\Support\InventoryRepurchaseTransfer::LABEL,trim($this->inventory_repurchase_account_label));
            activity('settings')->causedBy(auth()->user())->withProperties(['streamer_ids'=>$ids,'label'=>$this->inventory_repurchase_account_label])->log('Inventory repurchase account configuration saved');
        }
        Setting::set('streamer_log_required_ids', json_encode(array_values(array_unique(array_map('intval', $this->streamer_log_required_ids)))));
        Setting::set(\App\Support\ShowReportingGoLive::SETTING, trim($this->show_reports_required_from));

        Setting::set('shipping_surcharge_rate',      $this->shipping_surcharge_rate);
        Setting::set('payroll_burden_per_shipment',  trim($this->payroll_burden_per_shipment));
        Setting::set('payroll_burden_per_hour',      trim($this->payroll_burden_per_hour));
        Setting::set('shipping_surcharge_threshold', $this->shipping_surcharge_threshold);

        Setting::set('default_owner_fee_type',              $this->default_owner_fee_type ?? '');
        Setting::set('default_owner_fee_value',              $this->default_owner_fee_type ? $this->default_owner_fee_value : '');
        Setting::set('default_owner_fee_deduct_from_payout', $this->default_owner_fee_deduct_from_payout ? '1' : '0');

        if ($systemAccess) {
        Setting::set('ai_provider',             in_array($this->ai_provider, ['ollama', 'openai'], true) ? $this->ai_provider : 'ollama');
        Setting::set('ollama_base_url',         rtrim(trim($this->ollama_base_url), '/') ?: 'http://localhost:11434');
        Setting::set('ollama_chat_model',       trim($this->ollama_chat_model) ?: 'llama3.2:3b');
        // Fall back to the chat model when a task-specific model is left blank.
        Setting::set('ollama_fast_model',       trim($this->ollama_fast_model) ?: (trim($this->ollama_chat_model) ?: 'llama3.2:3b'));
        Setting::set('ollama_reasoning_model',  trim($this->ollama_reasoning_model) ?: (trim($this->ollama_chat_model) ?: 'llama3.2:3b'));
        Setting::set('ollama_vision_model',     trim($this->ollama_vision_model) ?: 'moondream');
        Setting::set('ollama_embedding_model',  trim($this->ollama_embedding_model) ?: 'nomic-embed-text');
        Setting::set('ollama_json_model',       trim($this->ollama_json_model) ?: (trim($this->ollama_chat_model) ?: 'llama3.2:3b'));
        Setting::set('ollama_model',            trim($this->ollama_chat_model) ?: 'llama3.2:3b'); // keep legacy key in sync
        // Generation defaults, clamped to sane ranges.
        Setting::set('ai_temperature', (string) max(0, min(2, (float) $this->ai_temperature)));
        Setting::set('ai_max_tokens',  (string) max(1, (int) $this->ai_max_tokens));
        Setting::set('ai_streaming',   $this->ai_streaming ? '1' : '0');
        }
        if (auth()->user()?->isSuperAdmin() || auth()->user()?->isOwner()) {
            Setting::set('demo_mode', $this->demo_mode ? '1' : '0');
        }

        if ($isOwner) {
            Setting::set('enabled_admin_modules', json_encode(AdminModules::normalizeEnabledSlugs($this->enabled_modules)));
            AdminModules::flushMemo();
        }

        Notification::make()
            ->title('Settings saved')
            ->body('Changes take effect on the next page load.')
            ->success()
            ->send();
    }

    public function removeLogo(): void
    {
        abort_unless(static::canAccess(), 403);
        Setting::set('logo_path', '');
        $this->logo_path = null;

        Notification::make()->title('Logo removed')->success()->send();
    }

    public function getWhatnotConfiguredProperty(): bool
    {
        return ! empty(config('vortex.whatnot.email')) && ! empty(config('vortex.whatnot.password'));
    }

    public function testWhatnotConnection(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $this->whatnotTestResult = '';
        $this->whatnotTestStatus = '';

        try {
            $result = app(WhatnotScraper::class)->testConnection();

            $this->whatnotTestResult = "Connected as {$result['email']}. Seller dashboard accessible.";
            $this->whatnotTestStatus = 'success';

            Notification::make()
                ->title('Whatnot connection OK')
                ->body($this->whatnotTestResult)
                ->success()
                ->send();
        } catch (\RuntimeException $e) {
            $this->whatnotTestResult = $e->getMessage();
            $this->whatnotTestStatus = 'error';

            Notification::make()
                ->title('Whatnot connection failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function testOllamaConnection(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $this->ollamaTestResult = '';
        $this->ollamaTestStatus = '';

        $url = rtrim(trim($this->ollama_base_url) ?: 'http://localhost:11434', '/');

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(5)->get("{$url}/api/tags");

            if (! $response->successful()) {
                throw new \RuntimeException("HTTP {$response->status()}: {$response->body()}");
            }

            $models = collect($response->json('models', []))
                ->pluck('name')
                ->filter()
                ->values()
                ->toArray();

            if (empty($models)) {
                $this->ollamaTestResult = 'Connected — no models found. Pull a model with: ollama pull llama3.2';
            } else {
                $this->ollamaTestResult = 'Connected. Available models: ' . implode(', ', $models);
            }
            $this->ollamaTestStatus = 'success';

            Notification::make()
                ->title('Ollama connected')
                ->body($this->ollamaTestResult)
                ->success()
                ->send();
        } catch (\Throwable $e) {
            $this->ollamaTestResult = 'Connection failed: ' . $e->getMessage();
            $this->ollamaTestStatus = 'error';

            Notification::make()
                ->title('Ollama connection failed')
                ->body($this->ollamaTestResult)
                ->danger()
                ->send();
        }
    }

    /**
     * How many active products currently have an embedding vector — shown next
     * to the generate button so you can see semantic-matching coverage.
     *
     * @return array{embedded:int, total:int}
     */
    public function getEmbeddingCoverageProperty(): array
    {
        return [
            // Embeddings live in their own table now — count via the relation.
            'embedded' => \App\Models\Product::where('is_active', true)->whereHas('embedding')->count(),
            'total'    => \App\Models\Product::where('is_active', true)->count(),
        ];
    }

    /**
     * Generate embeddings for every active product synchronously against the
     * configured Ollama — so semantic (stage-3) matching can be tested without
     * standing up an `ai` queue worker.
     */
    public function generateEmbeddingsNow(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $this->ollamaTestResult = '';
        $this->ollamaTestStatus = '';

        $embedding = app(\App\Services\EmbeddingService::class);

        if (! $embedding->isAvailable()) {
            $this->ollamaTestResult = 'Ollama is not reachable at ' . ($this->ollama_base_url ?: 'the configured URL') . '. Save your settings and Test connection first.';
            $this->ollamaTestStatus = 'error';
            Notification::make()->title('Ollama not reachable')->body($this->ollamaTestResult)->danger()->send();

            return;
        }

        $products = \App\Models\Product::where('is_active', true)->whereDoesntHave('embedding')->get();

        if ($products->isEmpty()) {
            Notification::make()->title('All products already embedded')->success()->send();

            return;
        }

        $embedded = 0;
        $failed   = 0;
        foreach ($products as $product) {
            $embedding->embedProduct($product) ? $embedded++ : $failed++;
        }
        $embedding->flushCatalogCache();

        $body = "Embedded {$embedded} product(s)" . ($failed > 0 ? ", {$failed} failed (check the embedding model is pulled)." : '.');
        $this->ollamaTestResult = $body;
        $this->ollamaTestStatus = $failed > 0 ? 'error' : 'success';

        Notification::make()
            ->title('Embeddings generated')
            ->body($body . ' Semantic matching is now active for the receiving flow.')
            ->success()
            ->send();
    }

    public function importWhatnotShows(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $this->whatnotImportResult = '';
        $this->whatnotImportStatus = '';

        try {
            $result = app(WhatnotScraper::class)->importAllEnabledChannels(
                limit: (int) config('vortex.whatnot.limit', 50),
            );

            $channelNote = $result['channels'] > 1 ? " across {$result['channels']} channels" : '';
            $this->whatnotImportResult = "Import complete — {$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped{$channelNote}.";
            if (! empty($result['errors'])) {
                $this->whatnotImportResult .= ' Errors: ' . implode(' | ', $result['errors']);
                $this->whatnotImportStatus = 'error';
                Notification::make()->title('Whatnot import finished with errors')->body($this->whatnotImportResult)->warning()->send();
                return;
            }
            $this->whatnotImportStatus = 'success';

            $this->whatnotLastImport = now()->toDateTimeString();
            Setting::set('whatnot_last_import_at', $this->whatnotLastImport);

            Notification::make()
                ->title('Whatnot import complete')
                ->body($this->whatnotImportResult)
                ->success()
                ->send();
        } catch (\RuntimeException $e) {
            $this->whatnotImportResult = $e->getMessage();
            $this->whatnotImportStatus = 'error';

            Notification::make()
                ->title('Whatnot import failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * Deletes real production data just as readily as seeded demo rows — the
     * name is a holdover from when this only ran in demo environments. A
     * native browser confirm() is too easy to click through on reflex, so
     * this requires typing DELETE into a form field before it'll run.
     */
    public function clearDemoDataAction(): Action
    {
        return Action::make('clearDemoData')
            ->label('Clear Demo Data')
            ->icon('heroicon-o-fire')
            ->color('danger')
            ->visible(fn () => auth()->user()?->isOwner() ?? false)
            ->requiresConfirmation()
            ->modalHeading('Clear ALL operational data?')
            ->modalDescription('This permanently deletes every show, order, deduction request, payout, pay run, ledger entry, time entry, and inventory record — real data included, not just seeded demo rows. Users, streamers, vendors, Whatnot channels, and settings are kept. This cannot be undone.')
            ->modalSubmitActionLabel('Delete everything')
            ->form([
                TextInput::make('confirm')
                    ->label('Type DELETE to confirm')
                    ->required()
                    ->rules(['in:DELETE'])
                    ->validationMessages(['confirm.in' => 'You must type DELETE exactly to confirm.'])
                    ->autocomplete('off'),
            ])
            ->action(function () {
                abort_unless(auth()->user()?->isOwner(), 403);
                try {
                    Artisan::call('demo:clear', ['--force' => true]);
                    $output = trim(Artisan::output());
                    $this->lastCommandOutput = $output ?: 'Demo data cleared.';
                    Notification::make()
                        ->title('Demo data cleared')
                        ->body('All shows, inventory, pallets, and payouts have been removed.')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    $this->lastCommandOutput = $e->getMessage();
                    Notification::make()->title('Clear failed')->body($e->getMessage())->danger()->send();
                }
            });
    }

    public function runMigrations(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        try {
            $exitCode = Artisan::call('migrate', ['--force' => true]);
            $output   = trim(Artisan::output());

            $this->lastCommandOutput = $output ?: 'Nothing to migrate — database is already up to date.';

            $exitCode === 0
                ? Notification::make()->title('Migrations completed')->body($this->lastCommandOutput)->success()->send()
                : Notification::make()->title('Migration failed')->body($this->lastCommandOutput)->danger()->send();
        } catch (\Throwable $e) {
            $this->lastCommandOutput = $e->getMessage();
            Notification::make()->title('Migration error')->body($e->getMessage())->danger()->send();
        }
    }

    public function optimizeApp(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        try {
            Artisan::call('optimize');
            $out = trim(Artisan::output());
            Artisan::call('filament:optimize');
            $out .= "\n" . trim(Artisan::output());

            $this->lastCommandOutput = trim($out);

            Notification::make()
                ->title('Application optimized')
                ->body('Config, routes, views, and Filament components are now cached.')
                ->success()
                ->send();
        } catch (\Throwable $e) {
            $this->lastCommandOutput = $e->getMessage();
            Notification::make()->title('Optimize failed')->body($e->getMessage())->danger()->send();
        }
    }

    public function runBackup(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $this->backupResult = '';
        $this->backupStatus = '';

        try {
            $exitCode = Artisan::call('db:backup');
            $output   = trim(Artisan::output());

            $this->backupResult = $output ?: 'Backup complete.';
            $this->backupStatus = $exitCode === 0 ? 'success' : 'error';

            $exitCode === 0
                ? Notification::make()->title('Backup complete')->body($this->backupResult)->success()->send()
                : Notification::make()->title('Backup failed')->body($this->backupResult)->danger()->send();
        } catch (\Throwable $e) {
            $this->backupResult = $e->getMessage();
            $this->backupStatus = 'error';
            Notification::make()->title('Backup error')->body($e->getMessage())->danger()->send();
        }
    }

    public function clearCaches(): void
    {
        abort_unless($this->canSeeModuleToggles, 403);
        $lines = [];

        $run = function (string $command) use (&$lines): void {
            try {
                Artisan::call($command);
                $out = trim(Artisan::output());
                if ($out) {
                    $lines[] = $out;
                }
            } catch (\Throwable $e) {
                // Non-fatal: log and continue so one missing command doesn't block the rest
                $lines[] = "[{$command}] skipped: " . $e->getMessage();
            }
        };

        $run('optimize:clear');
        $run('filament:clear-cached-components');
        $run('view:clear');
        $run('route:clear');
        $run('config:clear');
        // icons:clear may not be registered on all environments — best-effort only
        $run('icons:clear');

        $this->lastCommandOutput = trim(implode("\n", array_filter($lines)));

        Notification::make()
            ->title('Caches cleared')
            ->body('Config, route, view, and Filament component caches flushed.')
            ->success()
            ->send();
    }
}
