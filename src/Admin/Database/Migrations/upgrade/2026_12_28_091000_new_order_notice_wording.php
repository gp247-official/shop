<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The notice of a new order said the order was completed; it now says there is a new order and
 * names it. Only rows still holding the exact old default text are changed — a label the site
 * owner edited is kept.
 *
 * Idempotent: a second run finds no old text left. down() restores the old text only where the
 * row still holds the text written here.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-right-people
 */
return new class extends Migration
{
    /**
     * Code => location => [old default text, new default text].
     *
     * @return array<string, array<string, array{0: string, 1: string}>>
     */
    public function renames(): array
    {
        return [
            'admin.notice.gp247_new_order_success' => [
                'vi' => ['Một đơn hàng đã hoàn thành', 'Có đơn hàng mới :name'],
                'en' => ['New order success', 'New order :name'],
                'ja' => ['新しい注文が完了しました', '新しい注文があります :name'],
            ],
        ];
    }

    /**
     * Replace the untouched old texts with the new ones.
     *
     * @return void
     */
    public function up(): void
    {
        $this->swap(0, 1);
    }

    /**
     * Put the old texts back where the new ones are untouched.
     *
     * @return void
     */
    public function down(): void
    {
        $this->swap(1, 0);
    }

    /**
     * @param int $from Index of the text to look for.
     * @param int $to   Index of the text to write.
     * @return void
     */
    private function swap(int $from, int $to): void
    {
        $table = GP247_DB_PREFIX . 'languages';
        if (!Schema::connection(GP247_DB_CONNECTION)->hasTable($table)) {
            return;
        }
        foreach ($this->renames() as $code => $locations) {
            foreach ($locations as $location => $texts) {
                $query = DB::connection(GP247_DB_CONNECTION)->table($table)->where('code', $code)->where('location', $location);
                // WHY compare in PHP: the column collation is case-insensitive, so a label the
                // owner changed only in letter case would match the old default in SQL.
                if ((clone $query)->value('text') === $texts[$from]) {
                    $query->update(['text' => $texts[$to]]);
                }
            }
        }
    }
};
