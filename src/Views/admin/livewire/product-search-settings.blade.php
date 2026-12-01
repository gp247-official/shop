{{--
    "Search" tab of the Configuration hub (ProductSearchSettings): state of the product search index, rebuild in the
    browser slice by slice (polls tickSearchIndex while building), and the search driver picker shown only when a
    plugin registered an engine, with the sync state of the chosen external engine. Only classes already in the built
    admin.css of core.

    @aidlc-unit shop-admin
    @aidlc-story US-SADM-product-search-settings
--}}
@php
    $inputCls = 'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:outline-none focus:ring-2 focus:ring-blue-500 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100';
    $state = $status['state'];
    $badge = ['ready' => 'green', 'building' => 'blue', 'empty' => 'amber'][$state] ?? 'gray';
@endphp
<div class="space-y-4" data-testid="shop-config-search" @if ($building && $isRoot) wire:poll.1s="tickSearchIndex" @endif>
    <x-gp247::card>
        <div class="space-y-4">
            <div>
                <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">{{ gp247_language_render('admin.shop_config.search.heading') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.shop_config.search.lead') }}</p>
            </div>

            @if ($isRoot)
            <div class="space-y-2" data-testid="shop-config-search-state">
                <div class="flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <x-gp247::badge :color="$badge">
                        @if ($status['rebuilding'])
                            {{ gp247_language_render('admin.shop_config.search.state_rebuilding', ['percent' => $percent]) }}
                        @elseif ($state === 'building')
                            {{ gp247_language_render('admin.shop_config.search.state_building', ['percent' => $percent]) }}
                        @else
                            {{ gp247_language_render('admin.shop_config.search.state_' . $state) }}
                        @endif
                    </x-gp247::badge>
                    <span>{{ gp247_language_render('admin.shop_config.search.indexed', ['indexed' => number_format($status['indexed']), 'total' => number_format($status['products'])]) }}</span>
                    @if ($status['stale'] > 0)
                        <span class="text-gray-400">·</span>
                        <span>{{ gp247_language_render('admin.shop_config.search.stale', ['count' => number_format($status['stale'])]) }}</span>
                    @endif
                </div>
                @if ($state === 'building' || $status['rebuilding'])
                    <div class="h-2 w-full rounded-full bg-gray-200 dark:bg-gray-700">
                        <div class="h-2 rounded-full bg-blue-600" style="width: {{ max(2, min(100, $percent)) }}%"></div>
                    </div>
                @endif
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    {{ gp247_language_render('admin.shop_config.search.built_at') }}: {{ $status['built_at'] !== '' ? $status['built_at'] : '—' }}
                    @if ($status['size_mb'] !== null)
                        · {{ gp247_language_render('admin.shop_config.search.size', ['mb' => $status['size_mb']]) }}
                    @endif
                </p>
                @if ($state !== 'ready')
                    <x-gp247::alert type="warning">{{ gp247_language_render('admin.shop_config.search.not_ready_help') }}</x-gp247::alert>
                @endif
                @if (!$status['available'])
                    <x-gp247::alert type="error">{{ gp247_language_render('admin.shop_config.search.alert_tables') }}</x-gp247::alert>
                @endif
            </div>
            @endif

            @if ($isRoot && $status['available'])
                <div class="flex flex-wrap items-center gap-3">
                    <x-gp247::button type="button" wire:click="rebuild" wire:loading.attr="disabled" :disabled="$building" data-testid="shop-config-search-rebuild">
                        <i class="fas fa-sync-alt"></i> {{ gp247_language_render($building ? 'admin.shop_config.search.rebuild_running' : 'admin.shop_config.search.rebuild') }}
                    </x-gp247::button>
                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.shop_config.search.rebuild_help') }}</span>
                </div>
            @elseif (!$isRoot)
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.shop_config.search.root_only') }}</p>
            @endif
        </div>
    </x-gp247::card>

    @if ($isRoot && count($drivers) > 1)
        <x-gp247::card>
            <div class="space-y-3">
                <h3 class="text-base font-semibold text-gray-800 dark:text-gray-100">{{ gp247_language_render('admin.shop_config.search.driver') }}</h3>
                @if ($driverMissing !== null)
                    <x-gp247::alert type="warning">{{ gp247_language_render('admin.shop_config.search.driver_missing', ['driver' => $driverMissing]) }}</x-gp247::alert>
                @endif
                <div class="flex flex-wrap items-center gap-3">
                    <div class="w-full max-w-xs">
                        <select class="{{ $inputCls }}" wire:model="driver" data-testid="shop-config-search-driver">
                            @foreach ($drivers as $key => $entry)
                                <option value="{{ $key }}">{{ gp247_language_render($entry['label']) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-gp247::button type="button" wire:click="saveDriver">{{ gp247_language_render('action.save') }}</x-gp247::button>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ gp247_language_render('admin.shop_config.search.driver_help', ['driver' => gp247_language_render($drivers[$activeDriver]['label'] ?? $activeDriver)]) }}</p>
                @if ($driverSync !== null)
                    <div data-testid="shop-config-search-driver-sync">
                        @if ($driverSync['state'] === 'ok')
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ gp247_language_render('admin.shop_config.search.driver_sync_ok') }}</p>
                        @elseif ($driverSync['state'] === 'drift')
                            <x-gp247::alert type="warning">{{ gp247_language_render('admin.shop_config.search.driver_sync_drift', ['at' => $driverSync['at']]) }}</x-gp247::alert>
                        @else
                            <x-gp247::alert type="warning">{{ gp247_language_render('admin.shop_config.search.driver_sync_pending') }}</x-gp247::alert>
                        @endif
                    </div>
                @endif
            </div>
        </x-gp247::card>
    @endif
</div>
