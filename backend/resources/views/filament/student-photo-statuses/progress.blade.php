<x-filament::section>
    <x-slot name="heading">{{ __('photo_sync.progress.title') }}</x-slot>
    <x-slot name="description">{{ __('photo_sync.progress.scope') }}</x-slot>

    <div style="display: grid; gap: 20px;" aria-live="polite" aria-atomic="true">
        @foreach ([
            ['label' => __('photo_sync.progress.dispatched'), 'value' => $progress['dispatched'], 'percent' => $progress['dispatch_percent'], 'color' => '#3b82f6'],
            ['label' => __('photo_sync.statuses.accepted'), 'value' => $progress['counts']['accepted'], 'percent' => $progress['accepted_percent'], 'color' => '#22c55e'],
        ] as $bar)
            <div>
                <div style="display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; margin-bottom: 8px; font-size: 14px;">
                    <span>{{ $bar['label'] }}</span>
                    <strong style="font-variant-numeric: tabular-nums;">{{ number_format($bar['value'], 0, '.', ' ') }} / {{ number_format($progress['total'], 0, '.', ' ') }} · {{ $bar['percent'] }}%</strong>
                </div>
                <div role="progressbar" aria-label="{{ $bar['label'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $bar['percent'] }}"
                    style="height: 10px; border-radius: 999px; overflow: hidden; background: rgba(148, 163, 184, .2);">
                    <div style="height: 100%; width: {{ $bar['percent'] }}%; background: {{ $bar['color'] }}; transition: width .5s ease;"></div>
                </div>
            </div>
        @endforeach

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px;">
            @foreach (['not_sent' => '#94a3b8', 'sent' => '#f59e0b', 'accepted' => '#22c55e', 'rejected' => '#ef4444', 'no_photo' => '#94a3b8'] as $status => $color)
                @continue($status === 'no_photo' && $progress['counts'][$status] === 0)
                <div style="border: 1px solid rgba(148, 163, 184, .25); border-radius: 10px; padding: 14px; border-top: 3px solid {{ $color }};">
                    <div style="font-size: 13px; opacity: .8;">{{ $status === 'sent' ? __('photo_sync.progress.awaiting') : __('photo_sync.statuses.'.$status) }}</div>
                    <strong style="display: block; margin-top: 6px; font-size: 24px; font-variant-numeric: tabular-nums;">{{ number_format($progress['counts'][$status], 0, '.', ' ') }}</strong>
                </div>
            @endforeach
        </div>
        <div style="font-size: 12px; opacity: .7;">{{ __('photo_sync.progress.refresh') }} · {{ now()->format('H:i:s') }}</div>
    </div>
</x-filament::section>
