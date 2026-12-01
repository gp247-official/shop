<?php

namespace GP247\Shop\Search;

/**
 * Optional addition to a product search driver: be told when a full rebuild (every product of the site, from the
 * "Search" tab or `gp247:shop-search-index` without `--store`) starts and finishes, so the engine can drop the documents
 * that were not sent again — products deleted while the engine was unreachable, or deleted straight in the database.
 *
 * `rebuildStarted()` runs before the first batch of `sync()`, `rebuildFinished()` after the last one. A rebuild left
 * unfinished (closed tab, stopped command) resumes later without calling `rebuildStarted()` again. When
 * `rebuildFinished()` throws, the external index is reported out of sync like a failed `sync()`.
 * Public API, kept compatible within a major version.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-product-search-driver-contract
 * @aidlc-adr compat-foundation_product-search-driver-contract
 */
interface RebuildAwareSearchDriver extends ProductSearchDriver
{
    /**
     * A full rebuild starts: documents sent from now on are the complete, current set.
     *
     * @return void
     */
    public function rebuildStarted(): void;

    /**
     * Every product was sent: remove what was not sent since rebuildStarted().
     *
     * @return void
     */
    public function rebuildFinished(): void;
}
