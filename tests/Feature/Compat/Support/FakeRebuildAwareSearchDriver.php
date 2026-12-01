<?php

namespace GP247\Shop\Tests\Feature\Compat\Support;

use GP247\Shop\Search\RebuildAwareSearchDriver;

/**
 * External search engine stand-in that also wants to know when a full rebuild starts and finishes.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 */
class FakeRebuildAwareSearchDriver extends FakeSearchDriver implements RebuildAwareSearchDriver
{
    /** @var array<int, string> Calls in order: 'started', 'sync', 'finished'. */
    public static array $events = [];

    /** @var bool rebuildFinished() throws. */
    public static bool $throwFinished = false;

    /**
     * Forget the recorded calls (and those of the base stand-in).
     *
     * @return void
     */
    public static function reset(): void
    {
        parent::reset();
        self::$events = [];
        self::$throwFinished = false;
    }

    /**
     * Record the start of a full rebuild.
     *
     * @return void
     */
    public function rebuildStarted(): void
    {
        self::$events[] = 'started';
    }

    /**
     * Record a batch of documents.
     *
     * @param array<int, \GP247\Shop\Search\SearchDocument> $documents
     * @return void
     */
    public function sync(array $documents): void
    {
        parent::sync($documents);
        if (end(self::$events) !== 'sync') {
            self::$events[] = 'sync';
        }
    }

    /**
     * Record the end of a full rebuild.
     *
     * @return void
     */
    public function rebuildFinished(): void
    {
        if (self::$throwFinished) {
            throw new \RuntimeException('engine down');
        }
        self::$events[] = 'finished';
    }
}
