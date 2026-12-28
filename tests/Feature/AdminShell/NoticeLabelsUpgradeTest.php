<?php

namespace GP247\Shop\Tests\Feature\AdminShell;

use GP247\Shop\Admin\Database\Seeders\DataShopLanguageSeeder;
use GP247\Shop\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * Running sites get the new wording of a notice; a label the site owner changed is kept.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-right-people
 */
class NoticeLabelsUpgradeTest extends TestCase
{
    use DatabaseTransactions;

    private function migration(): object
    {
        return require dirname(__DIR__, 3) . '/src/Admin/Database/Migrations/upgrade/2026_12_28_091000_new_order_notice_wording.php';
    }

    private function table(string $code, string $location): \Illuminate\Database\Query\Builder
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages')->where('code', $code)->where('location', $location);
    }

    private function setLabel(string $code, string $location, string $text): void
    {
        $this->table($code, $location)->delete();
        DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'languages')
            ->insert(['code' => $code, 'location' => $location, 'text' => $text, 'position' => 'admin.notice']);
    }

    /** @return array<int, array{0: string, 1: string, 2: string, 3: string}> code, language, old, new */
    private function labels(): array
    {
        $rows = [];
        foreach ($this->migration()->renames() as $code => $texts) {
            foreach ($texts as $location => [$old, $new]) {
                $rows[] = [$code, $location, $old, $new];
            }
        }

        return $rows;
    }

    public function test_only_the_old_default_text_is_replaced_and_can_be_restored(): void
    {
        foreach ($this->labels() as [$code, $location, $old, $new]) {
            $this->setLabel($code, $location, $old);
            $this->migration()->up();
            $this->migration()->up();
            $this->assertSame($new, $this->table($code, $location)->value('text'));

            $this->migration()->down();
            $this->assertSame($old, $this->table($code, $location)->value('text'));

            $this->setLabel($code, $location, 'ZZ my words');
            $this->migration()->up();
            $this->assertSame('ZZ my words', $this->table($code, $location)->value('text'));
        }
    }

    public function test_a_new_site_ships_the_same_text(): void
    {
        $seeded = [];
        foreach ((new DataShopLanguageSeeder)->dataLang() as $row) {
            $seeded[$row['code'] . '|' . $row['location']] = $row['text'];
        }

        foreach ($this->labels() as [$code, $location, , $new]) {
            $this->assertSame($new, $seeded[$code . '|' . $location] ?? null, $code . ' / ' . $location);
        }
    }
}
