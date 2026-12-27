<?php

namespace GP247\Shop\Admin\Livewire;

use GP247\Core\AdminShell\Infrastructure\ResourcePanel;
use GP247\Core\AdminShell\Infrastructure\HasValidationLabels;
use GP247\Shop\Models\ShopCurrency;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * Currency manager (shop-admin Unit) — two-panel screen (form left, list right)
 * on the shared core ResourcePanel base, matching the legacy
 * AdminCurrencyController layout (rule ui-tailadmin P1). Name, code (unique),
 * symbol, exchange rate, precision, symbol-first, thousands, status, sort. Domain
 * unchanged (ShopCurrency). Gated by `admin_currency`.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-005
 * @aidlc-adr ADR-001, ADR-005, ADR-006, ADR-007
 */
class CurrencyManager extends ResourcePanel
{
    use HasValidationLabels;

    protected ?string $permission = 'admin_currency';

    /**
     * Keep list state (page/keyword/sort) and the edited record on screen when
     * editing/saving, instead of remounting via route navigation.
     *
     * @var bool
     * @aidlc-story US-AUI-two-panel-state-preservation
     * @aidlc-adr ADR-admin-shell-rbac-two-panel-state-preservation
     */
    protected bool $keepStateOnSave = true;

    /**
     * Code of the currency the admin wants to promote to base (rebase modal).
     *
     * @var string
     */
    public string $rebaseTarget = '';

    /**
     * Base currency shown when the target was picked: the outgoing rate below is for it.
     *
     * @var string
     */
    #[Locked]
    public string $rebaseFrom = '';

    /**
     * New exchange_rate to give the OUTGOING base once it loses base status.
     * Pre-filled with the value-preserving suggestion (1 / target's current rate)
     * when a target is picked; the admin may override it deliberately.
     *
     * @var string
     */
    public string $rebaseOldRate = '';

    /**
     * Whether the admin has ticked "I understand the impact" — gates the submit.
     *
     * @var bool
     */
    public bool $rebaseConfirmed = false;

    /**
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function baseQuery()
    {
        return ShopCurrency::query();
    }

    /**
     * @return array<int, string>
     */
    protected function searchable(): array
    {
        return ['name', 'code'];
    }

    /**
     * Language keys naming the searched columns (shown in the search box).
     *
     * @return array<string, string>
     *
     * @aidlc-story US-admin-shell-list-search-scope-hint
     */
    protected function searchLabels(): array
    {
        return [
            'name' => 'admin.currency.name',
            'code' => 'admin.currency.code',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function sortableColumns(): array
    {
        return ['name', 'code', 'exchange_rate', 'sort', 'status'];
    }

    /**
     * @return string
     */
    protected function panelView(): string
    {
        return 'gp247-shop-admin::currency-manager';
    }

    /**
     * @return string
     */
    protected function pageTitle(): string
    {
        return gp247_language_render('admin.currency.title');
    }

    /**
     * @return string
     */
    protected function baseRoute(): string
    {
        return 'admin_currency.index';
    }

    /**
     * @return array<string, mixed>
     */
    protected function formDefaults(): array
    {
        return [
            'name' => '', 'code' => '', 'symbol' => '', 'exchange_rate' => 1,
            'precision' => 2, 'symbol_first' => 0, 'thousands' => ',', 'status' => 1, 'sort' => 0, 'is_base' => false,
            'rate_base' => $this->currentBase(),
        ];
    }

    /**
     * `is_base` is not an editable field: it tells the view which inputs to disable
     * and persist() that the form was opened on the base currency.
     *
     * @param ShopCurrency $model
     * @return array<string, mixed>
     */
    protected function fillForm($model): array
    {
        return [
            'name' => (string) $model->name,
            'code' => (string) $model->code,
            'symbol' => (string) $model->symbol,
            'exchange_rate' => (float) $model->exchange_rate,
            'precision' => (int) $model->precision,
            'symbol_first' => (int) $model->symbol_first,
            'thousands' => (string) $model->thousands,
            'status' => (int) $model->status,
            'sort' => (int) $model->sort,
            'is_base' => (bool) $model->is_base,
            'rate_base' => $this->currentBase(),
        ];
    }

    /**
     * @return string Code of the base currency right now ('' when none is set).
     */
    private function currentBase(): string
    {
        return (string) ShopCurrency::where('is_base', 1)->value('code');
    }

    /**
     * Save the form, unless its rate was typed against a base currency that has changed since:
     * then nothing is saved, the reason is shown and the current figures are loaded.
     *
     * @return void
     * @throws \GP247\Core\AdminShell\Domain\AuthorizationException When denied.
     * @throws \Illuminate\Validation\ValidationException When validation fails.
     *
     * @aidlc-story US-SADM-currency-rebase-ui
     * @aidlc-adr currency-rebase-value-preserving
     */
    public function save(): void
    {
        try {
            parent::save();
        } catch (\DomainException) {
            $model = $this->editingId !== null ? $this->baseQuery()->find($this->editingId) : null;
            if ($model !== null) {
                $this->form = $this->fillForm($model);
            } else {
                // A new currency: keep what was typed except the rate, which has to be looked up again.
                $this->form['exchange_rate'] = '';
                $this->form['rate_base'] = $this->currentBase();
            }
            $this->notifyBaseChanged();
        }
    }

    private function notifyBaseChanged(): void
    {
        $this->notify('error', str_replace(':code', $this->currentBase(), gp247_language_quickly(
            'admin.currency.base_changed_meanwhile',
            'Nothing was saved: the base currency was changed to :code in the meantime. Check the exchange rates and try again.'
        )));
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $table = (new ShopCurrency())->getTable();

        return [
            'form.name' => ['required', 'string', 'max:100'],
            'form.code' => ['required', 'string', 'max:10', Rule::unique($table, 'code')->ignore($this->editingId)],
            'form.symbol' => ['required', 'string', 'max:20'],
            'form.exchange_rate' => ['required', 'numeric', 'gt:0'],
            'form.precision' => ['required', 'integer', 'min:0', 'max:8'],
            'form.symbol_first' => ['required', 'in:0,1'],
            'form.thousands' => ['required', 'string', 'max:2'],
            'form.sort' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * Reuse the existing v1 currency label keys.
     *
     * @return array<string, string>
     */
    protected function attributeLabels(): array
    {
        return [
            'form.name' => 'admin.currency.name',
            'form.code' => 'admin.currency.code',
            'form.symbol' => 'admin.currency.symbol',
            'form.exchange_rate' => 'admin.currency.exchange_rate',
            'form.precision' => 'admin.currency.precision',
            'form.symbol_first' => 'admin.currency.symbol_first',
            'form.thousands' => 'admin.currency.thousands',
            'form.sort' => 'admin.sort',
        ];
    }

    /**
     * Write the form. The base currency keeps its code, rate and status whatever the
     * browser sends: orders and stores refer to the code, and every other rate is
     * measured against the base (rate 1, always active). `is_base` itself is never
     * written here — only ShopCurrency::rebase() moves it.
     *
     * A form opened on another currency is refused when the base has changed since: its rate
     * is measured against the old base. Checked under the same lock rebase() takes, so a
     * rebase cannot slip in between the check and the write.
     *
     * @param array<string, mixed> $data
     * @return void
     * @throws \DomainException When the base changed since the form was opened.
     *
     * @aidlc-story US-SADM-currency-rebase-ui
     * @aidlc-adr currency-rebase-value-preserving
     */
    protected function persist(array $data): void
    {
        $attributes = [
            'name' => $data['name'],
            'code' => $data['code'],
            'symbol' => $data['symbol'],
            'exchange_rate' => $data['exchange_rate'],
            'precision' => (int) $data['precision'],
            'symbol_first' => (int) $data['symbol_first'],
            'thousands' => $data['thousands'],
            'status' => empty($data['status']) ? 0 : 1,
            'sort' => (int) ($data['sort'] ?? 0),
        ];

        ShopCurrency::query()->getConnection()->transaction(fn () => $this->write($data, $attributes));
    }

    /**
     * @param array<string, mixed> $data       Sanitised form.
     * @param array<string, mixed> $attributes Columns to write.
     * @return void
     * @throws \DomainException When the base changed since the form was opened.
     * @throws ValidationException When the default currency of a store would be switched off.
     */
    private function write(array $data, array $attributes): void
    {
        $base = (string) ShopCurrency::query()->orderBy('code')->lockForUpdate()->get(['code', 'is_base'])->firstWhere('is_base', 1)?->code;
        if (empty($data['is_base']) && (string) ($data['rate_base'] ?? $base) !== $base) {
            throw new \DomainException('The base currency changed while the form was open.');
        }

        if ($this->editingId !== null) {
            $currency = ShopCurrency::findOrFail($this->editingId);
            // WHY also the form's own flag: if the base was changed while this form was
            // open, the record is no longer the base but the form still holds rate 1;
            // writing it would undo the rate the rebase has just computed.
            if ((bool) $currency->is_base || !empty($data['is_base'])) {
                unset($attributes['code'], $attributes['exchange_rate'], $attributes['status']);
            }
            if (($attributes['status'] ?? 1) === 0 && (int) $currency->status === 1 && $currency->isStoreDefault()) {
                throw ValidationException::withMessages(['form.status' => gp247_language_quickly(
                    'admin.currency.deactivate_blocked_default',
                    'This is the default currency of a store. Choose another default currency there first.'
                )]);
            }
            $currency->update($attributes);
        } else {
            $created = ShopCurrency::create($attributes);
            // ResourcePanel create contract: expose the new id so save() edits it in place.
            $this->editingId = (string) $created->id;
        }
    }

    /**
     * @param int|string $id
     * @return void
     */
    protected function deleteModel($id): void
    {
        $model = $this->baseQuery()->find($id);
        if ($model !== null) {
            $model->delete();
        }
    }

    /**
     * Delete a currency, first enforcing the deletion invariant and surfacing a
     * concrete reason as an error toast instead of the base success feedback.
     *
     * WHY override delete() rather than deleteModel(): the base ResourcePanel
     * unconditionally shows a success notice after deleteModel() returns, so a
     * silently-skipped delete would still look successful. Intercepting here
     * lets a blocked delete report why and skip the success path entirely; the
     * model boot guard remains the defense-in-depth backstop.
     *
     * @param int|string $id
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-currency-delete-guard
     * @aidlc-adr ADR-007
     */
    public function delete($id): void
    {
        $this->authorizeAction('delete');

        $model = $this->baseQuery()->find($id);
        if ($model !== null && ($reason = $model->deleteBlockReason()) !== null) {
            $this->notify('error', gp247_language_render('admin.currency.delete_blocked_' . $reason));

            return;
        }

        parent::delete($id);
    }

    /**
     * When the rebase target changes, pre-fill the outgoing base's new rate with
     * the value-preserving suggestion: 1 / (target's current rate). Because the
     * current base has rate 1, this equals oldRate(OLD)/oldRate(NEW) and keeps
     * every displayed price unchanged when accepted (ADR currency-rebase-value-preserving).
     *
     * @param string $value The newly selected target currency code.
     * @return void
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-currency-rebase-ui
     * @aidlc-adr currency-rebase-value-preserving
     */
    public function updatedRebaseTarget($value): void
    {
        $this->rebaseConfirmed = false;
        $this->rebaseFrom = $this->currentBase();

        $target = ShopCurrency::where('code', $value)->where('is_base', 0)->first();
        if ($target === null || (float) $target->exchange_rate <= 0) {
            $this->rebaseOldRate = '';

            return;
        }

        // Round to the exchange_rate column scale (6) so the suggestion is a value
        // the column can store exactly, then render it as a PLAIN decimal string:
        // (string) on a small float yields scientific notation ("4.0E-5" for a VND
        // target), which reads wrong to the admin and is fragile in a number input.
        // sprintf('%.6F', ...) forces fixed-point, and the rtrim drops the padding
        // zeros so "0.000040" shows as "0.00004".
        $suggested = round(1 / (float) $target->exchange_rate, 6);
        $this->rebaseOldRate = rtrim(rtrim(sprintf('%.6F', $suggested), '0'), '.');
    }

    /**
     * Change the base currency (value-preserving), driven by the rebase modal.
     *
     * Validates the target and the outgoing base's new rate, requires the explicit
     * "I understand" confirmation, then delegates the atomic rescale to
     * ShopCurrency::rebase(). A domain validation error is surfaced as a toast
     * without leaving the screen; success flashes and reloads so the list, form
     * and currency hints all read the new base.
     *
     * @return void
     * @throws \Illuminate\Validation\ValidationException When the modal input is invalid.
     *
     * @aidlc-unit shop-admin
     * @aidlc-story US-SADM-currency-rebase-ui
     * @aidlc-adr currency-rebase-value-preserving
     */
    public function rebase(): void
    {
        $this->authorizeAction('update');

        $table = (new ShopCurrency())->getTable();
        $validated = $this->validate(
            [
                // Target must be an existing, active, non-base currency.
                'rebaseTarget' => ['required', 'string', Rule::exists($table, 'code')->where('status', 1)->where('is_base', 0)],
                // The outgoing base must be given a real rate (> 0 and != 1).
                'rebaseOldRate' => ['required', 'numeric', 'gt:0', 'not_in:1'],
                'rebaseConfirmed' => ['accepted'],
            ],
            [],
            [
                'rebaseTarget' => gp247_language_render('admin.currency.rebase_target'),
                'rebaseOldRate' => gp247_language_render('admin.currency.rebase_old_rate'),
                'rebaseConfirmed' => gp247_language_render('admin.currency.rebase_confirm'),
            ]
        );

        try {
            ShopCurrency::rebase($validated['rebaseTarget'], (float) $validated['rebaseOldRate'], $this->rebaseFrom !== '' ? $this->rebaseFrom : null);
        } catch (\DomainException) {
            $this->reset(['rebaseTarget', 'rebaseOldRate', 'rebaseConfirmed', 'rebaseFrom']);
            $this->notifyBaseChanged();

            return;
        } catch (\InvalidArgumentException $e) {
            // WHY log: the message is a developer-facing invariant breach; the admin
            // only needs a generic failure notice, not the internal reason.
            Log::warning('[GP247 currency] rebase rejected: ' . $e->getMessage());
            $this->notify('error', gp247_language_render('admin.currency.rebase_failed'));

            return;
        }

        session()->flash('gp247_admin_success', gp247_language_render('admin.currency.rebase_success'));
        $this->redirect(route($this->baseRoute()), navigate: true);
    }

    /**
     * Inject the current base currency and the eligible rebase targets (active,
     * non-base) into the panel view for the "Change base" modal.
     *
     * @return \Illuminate\Contracts\View\View
     */
    public function render(): \Illuminate\Contracts\View\View
    {
        return parent::render()->with([
            'baseCurrency' => ShopCurrency::where('is_base', 1)->first(),
            'rebaseCandidates' => ShopCurrency::where('is_base', 0)->where('status', 1)->sort()->get(),
        ]);
    }
}
