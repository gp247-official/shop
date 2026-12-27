<?php

namespace GP247\Shop\Tests\Feature\ShopAdmin;

use GP247\Shop\Admin\Livewire\CurrencyManager;
use GP247\Shop\Models\ShopCurrency;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Shop\Tests\TestCase;

/**
 * Shop-admin Currency screen behaviour for the explicit base + rebase flow
 * (US-SADM-currency-rebase-ui, US-CMP-base-currency-explicit):
 *   - the base currency can be edited, except its code, rate and status: those are
 *     disabled in the form and ignored by the server, also when the base changed
 *     while the form was open; it cannot be deleted;
 *   - picking a rebase target pre-fills the outgoing base's new rate with the
 *     value-preserving suggestion 1/rate(target), as a plain decimal;
 *   - rebase() requires the explicit confirmation and a real (>0, !=1) outgoing
 *     rate, and on success changes the base and redirects;
 *   - rebase() is Layer-2 authorized.
 *
 * Tier-3 (needs a real DB connection): the local CLI PHP has no pdo driver, so
 * this runs in CI regression, not the TDD inner loop.
 *
 * @aidlc-unit shop-admin
 * @aidlc-story US-SADM-currency-rebase-ui
 * @aidlc-story US-CMP-base-currency-explicit
 * @aidlc-adr currency-base-system-scope
 * @aidlc-adr currency-rebase-value-preserving
 */
class CurrencyBaseUiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    /**
     * Clear any seeded base flag so a test builds its own unambiguous base.
     *
     * @return void
     */
    private function clearBaseFlag(): void
    {
        ShopCurrency::query()->update(['is_base' => 0]);
        ShopCurrency::resetStaticCache();
    }

    /**
     * Create a currency row (defaults to an active, non-base secondary).
     *
     * @param array<string, mixed> $overrides Column overrides.
     * @return ShopCurrency
     */
    private function makeCurrency(array $overrides = []): ShopCurrency
    {
        return ShopCurrency::create(array_merge([
            'name' => 'ZZ Currency',
            'code' => 'ZC' . substr(uniqid(), -4),
            'symbol' => '$',
            'exchange_rate' => 1,
            'precision' => 2,
            'symbol_first' => 0,
            'thousands' => ',',
            'status' => 1,
            'is_base' => 0,
            'sort' => 0,
        ], $overrides));
    }

    public function test_the_base_currency_opens_in_the_edit_form_with_its_locked_fields_disabled(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $base = $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU1', 'exchange_rate' => 1, 'is_base' => 1]);

        $html = Livewire::test(CurrencyManager::class)
            ->call('editRow', $base->id)
            ->assertSet('editingId', (string) $base->id)
            ->assertSet('form.name', 'ZZ Base')
            ->assertSee('data-testid="shop-admin-currency-base-notice"', false)
            ->html();

        foreach (['form.code', 'form.exchange_rate', 'form.status'] as $field) {
            $this->assertTrue($this->isDisabled($html, $field), "$field must be disabled for the base currency");
        }
        foreach (['form.name', 'form.symbol', 'form.precision', 'form.symbol_first', 'form.thousands', 'form.sort'] as $field) {
            $this->assertFalse($this->isDisabled($html, $field), "$field must stay editable for the base currency");
        }
    }

    public function test_another_currency_keeps_every_field_editable(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU8', 'exchange_rate' => 1, 'is_base' => 1]);
        $other = $this->makeCurrency(['name' => 'ZZ Other', 'code' => 'ZOT8', 'exchange_rate' => 5]);

        $html = Livewire::test(CurrencyManager::class)
            ->call('editRow', $other->id)
            ->assertDontSee('data-testid="shop-admin-currency-base-notice"', false)
            ->html();

        foreach (['form.code', 'form.exchange_rate', 'form.status'] as $field) {
            $this->assertFalse($this->isDisabled($html, $field), "$field must stay editable for a non-base currency");
        }
    }

    public function test_the_display_settings_of_the_base_currency_can_be_changed(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $base = $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU2', 'exchange_rate' => 1, 'is_base' => 1]);

        Livewire::test(CurrencyManager::class, ['id' => (string) $base->id])
            ->set('form.name', 'ZZ Base Renamed')
            ->set('form.symbol', 'zb')
            ->set('form.symbol_first', 1)
            ->set('form.thousands', '.')
            ->set('form.precision', 0)
            ->set('form.sort', 7)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('notify', type: 'success');

        $saved = ShopCurrency::find($base->id);
        $this->assertSame('ZZ Base Renamed', $saved->name);
        $this->assertSame('zb', $saved->symbol);
        $this->assertSame(1, (int) $saved->symbol_first);
        $this->assertSame('.', $saved->thousands);
        $this->assertSame(0, (int) $saved->precision);
        $this->assertSame(7, (int) $saved->sort);
        $this->assertBaseInvariant($saved, 'ZBU2');
    }

    public function test_code_rate_and_status_sent_for_the_base_currency_are_ignored(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $base = $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU9', 'exchange_rate' => 1, 'is_base' => 1]);

        // Disabled inputs are only a hint to the browser: send the values anyway, and
        // claim the record is not the base.
        Livewire::test(CurrencyManager::class, ['id' => (string) $base->id])
            ->set('form.is_base', false)
            ->set('form.name', 'ZZ Base Renamed')
            ->set('form.code', 'ZHACK')
            ->set('form.exchange_rate', 5)
            ->set('form.status', 0)
            ->call('save')
            ->assertHasNoErrors()
            // The form shows what is stored, not what was sent.
            ->assertSet('form.code', 'ZBU9')
            ->assertSet('form.exchange_rate', 1.0);

        $saved = ShopCurrency::find($base->id);
        $this->assertSame('ZZ Base Renamed', $saved->name);
        $this->assertBaseInvariant($saved, 'ZBU9');
    }

    public function test_a_form_opened_before_the_base_changed_does_not_overwrite_the_new_rate(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $old = $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBUA', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTGA', 'exchange_rate' => 25000]);

        $form = Livewire::test(CurrencyManager::class, ['id' => (string) $old->id]);
        // Another administrator changes the base while the form is open.
        ShopCurrency::rebase('ZTGA', 0.00004);

        $form->set('form.name', 'ZZ Old Base')->call('save')->assertHasNoErrors();

        $saved = ShopCurrency::find($old->id);
        $this->assertSame('ZZ Old Base', $saved->name);
        $this->assertEqualsWithDelta(0.00004, (float) $saved->exchange_rate, 1e-9);
        $this->assertSame('ZTGA', ShopCurrency::getBaseCode());
    }

    public function test_marking_a_currency_as_base_from_the_form_has_no_effect(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBUB', 'exchange_rate' => 1, 'is_base' => 1]);
        $other = $this->makeCurrency(['name' => 'ZZ Other', 'code' => 'ZOTB', 'exchange_rate' => 5]);

        Livewire::test(CurrencyManager::class, ['id' => (string) $other->id])
            ->set('form.is_base', true)
            ->call('save');
        Livewire::test(CurrencyManager::class)
            ->set('form', ['name' => 'ZZ New', 'code' => 'ZNWB', 'symbol' => '$', 'exchange_rate' => 3, 'precision' => 2,
                'symbol_first' => 0, 'thousands' => ',', 'status' => 1, 'sort' => 0, 'is_base' => true])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['ZBUB'], ShopCurrency::where('is_base', 1)->pluck('code')->all());
        $this->assertEqualsWithDelta(5.0, (float) ShopCurrency::find($other->id)->exchange_rate, 1e-9);
        $this->assertEqualsWithDelta(3.0, (float) ShopCurrency::where('code', 'ZNWB')->value('exchange_rate'), 1e-9);
    }

    public function test_the_base_currency_still_cannot_be_deleted(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $base = $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBUC', 'exchange_rate' => 1, 'is_base' => 1]);

        Livewire::test(CurrencyManager::class)
            ->set('keyword', 'ZBUC')
            ->assertSee('data-testid="shop-admin-currency-base-delete-lock"', false)
            ->assertSee("editRow('{$base->id}')", false)
            ->assertDontSee("delete('{$base->id}')", false)
            ->call('delete', $base->id)
            ->assertDispatched('notify', type: 'error');

        $this->assertNotNull(ShopCurrency::find($base->id));
    }

    /**
     * Whether the control bound to a form field is rendered disabled.
     *
     * @param string $html  Rendered component.
     * @param string $field Livewire property the control is bound to.
     * @return bool
     */
    private function isDisabled(string $html, string $field): bool
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        foreach (['input', 'select'] as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $node) {
                if ($node->getAttribute('wire:model') === $field) {
                    return $node->hasAttribute('disabled');
                }
            }
        }
        $this->fail("No control is bound to $field");
    }

    /**
     * Assert the record is still the one base currency with its invariant values.
     *
     * @param ShopCurrency $currency Reloaded record.
     * @param string       $code     Code it must still have.
     * @return void
     */
    private function assertBaseInvariant(ShopCurrency $currency, string $code): void
    {
        $this->assertSame($code, $currency->code);
        $this->assertSame(1.0, (float) $currency->exchange_rate);
        $this->assertSame(1, (int) $currency->status);
        $this->assertSame([$code], ShopCurrency::where('is_base', 1)->pluck('code')->all());
    }

    public function test_selecting_a_target_suggests_the_inverse_rate(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU3', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTG3', 'exchange_rate' => 25000]);

        Livewire::test(CurrencyManager::class)
            ->set('rebaseConfirmed', true)
            ->set('rebaseTarget', 'ZTG3')
            // 1 / 25000 = 0.00004, rendered as a plain decimal (no scientific notation).
            ->assertSet('rebaseOldRate', '0.00004')
            // Picking a target resets a previously ticked confirmation.
            ->assertSet('rebaseConfirmed', false);
    }

    public function test_rebase_requires_confirmation(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU4', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTG4', 'exchange_rate' => 25000]);

        Livewire::test(CurrencyManager::class)
            ->set('rebaseTarget', 'ZTG4')
            ->set('rebaseOldRate', '0.00004')
            ->set('rebaseConfirmed', false)
            ->call('rebase')
            ->assertHasErrors('rebaseConfirmed');

        $this->assertSame('ZBU4', ShopCurrency::getBaseCode());
    }

    public function test_rebase_rejects_outgoing_rate_of_one(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU5', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTG5', 'exchange_rate' => 25000]);

        Livewire::test(CurrencyManager::class)
            ->set('rebaseTarget', 'ZTG5')
            ->set('rebaseOldRate', '1')
            ->set('rebaseConfirmed', true)
            ->call('rebase')
            ->assertHasErrors('rebaseOldRate');

        $this->assertSame('ZBU5', ShopCurrency::getBaseCode());
    }

    public function test_rebase_succeeds_and_changes_the_base(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU6', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTG6', 'exchange_rate' => 25000]);

        Livewire::test(CurrencyManager::class)
            ->set('rebaseTarget', 'ZTG6')
            ->set('rebaseOldRate', '0.00004')
            ->set('rebaseConfirmed', true)
            ->call('rebase')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin_currency.index'));

        $this->assertSame('ZTG6', ShopCurrency::getBaseCode());
        $this->assertEqualsWithDelta(0.00004, (float) ShopCurrency::where('code', 'ZBU6')->value('exchange_rate'), 1e-9);
    }

    public function test_rebase_is_denied_for_view_all(): void
    {
        $this->asUser(viewAll: true);
        $this->clearBaseFlag();
        $this->makeCurrency(['name' => 'ZZ Base', 'code' => 'ZBU7', 'exchange_rate' => 1, 'is_base' => 1]);
        $this->makeCurrency(['name' => 'ZZ Target', 'code' => 'ZTG7', 'exchange_rate' => 25000]);

        $component = Livewire::test(CurrencyManager::class)
            ->set('rebaseTarget', 'ZTG7')
            ->set('rebaseOldRate', '0.00004')
            ->set('rebaseConfirmed', true);

        $this->assertDenied(fn () => $component->call('rebase'));
        $this->assertSame('ZBU7', ShopCurrency::getBaseCode());
    }

    /**
     * Base ZBM (rate 1), ZTM (rate 4) and ZOM (rate 8).
     *
     * @return array{0: ShopCurrency, 1: ShopCurrency, 2: ShopCurrency}
     */
    private function threeCurrencies(): array
    {
        $this->clearBaseFlag();
        ShopCurrency::query()->delete();

        return [
            $this->makeCurrency(['code' => 'ZBM', 'exchange_rate' => 1, 'is_base' => 1]),
            $this->makeCurrency(['code' => 'ZTM', 'exchange_rate' => 4]),
            $this->makeCurrency(['code' => 'ZOM', 'exchange_rate' => 8]),
        ];
    }

    public function test_a_rate_typed_against_the_old_base_is_not_saved_after_the_base_changed(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        [, , $other] = $this->threeCurrencies();
        $screen = Livewire::test(CurrencyManager::class)->call('editRow', $other->id)->set('form.name', 'ZZ Renamed');
        ShopCurrency::rebase('ZTM', 0.25);

        $screen->call('save')->assertSet('form.exchange_rate', 2.0);

        $this->assertEquals(2, (float) $other->fresh()->exchange_rate, 'the rate the base change computed stays');
        $this->assertNotSame('ZZ Renamed', $other->fresh()->name, 'nothing is saved, so the notice is true');
        // The reloaded form is current again and can be saved.
        $screen->set('form.exchange_rate', 2.5)->call('save')->assertHasNoErrors();
        $this->assertEquals(2.5, (float) $other->fresh()->exchange_rate);
    }

    public function test_a_currency_that_became_the_base_does_not_drop_the_typed_rate_silently(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        [, $target] = $this->threeCurrencies();
        $screen = Livewire::test(CurrencyManager::class)->call('editRow', $target->id)->set('form.exchange_rate', 5);
        ShopCurrency::rebase('ZTM', 0.25);

        $screen->call('save')->assertSet('form.is_base', true)->assertSet('form.exchange_rate', 1.0);
    }

    public function test_a_new_currency_is_not_added_with_a_rate_for_the_old_base(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        $this->threeCurrencies();
        $screen = Livewire::test(CurrencyManager::class)
            ->set('form.name', 'ZZ New')->set('form.code', 'ZNM')->set('form.symbol', 'N')->set('form.exchange_rate', 3);
        ShopCurrency::rebase('ZTM', 0.25);

        $screen->call('save')->assertSet('form.exchange_rate', '')->assertSet('form.code', 'ZNM');
        $this->assertFalse(ShopCurrency::where('code', 'ZNM')->exists());

        $screen->set('form.exchange_rate', 0.75)->call('save')->assertHasNoErrors();
        $this->assertEquals(0.75, (float) ShopCurrency::where('code', 'ZNM')->value('exchange_rate'));
    }

    public function test_the_change_base_dialog_is_refused_when_someone_else_changed_the_base_first(): void
    {
        $this->asUser(slugs: ['admin_currency']);
        [$first, $target, $other] = $this->threeCurrencies();
        $screen = Livewire::test(CurrencyManager::class)->set('rebaseTarget', 'ZTM')->set('rebaseConfirmed', true);
        ShopCurrency::rebase('ZOM', 0.125);

        $screen->call('rebase')->assertSet('rebaseTarget', '')->assertSet('rebaseConfirmed', false);

        $this->assertTrue((bool) $other->fresh()->is_base);
        $this->assertEquals(1, (float) $other->fresh()->exchange_rate, 'the new base does not take the rate typed for the old one');
        $this->assertEquals(0.125, (float) $first->fresh()->exchange_rate);
    }
}
