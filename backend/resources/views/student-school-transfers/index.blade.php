@extends('layouts.app')

@section('content')
    <style>
        .transfer-history { display: grid; gap: 18px; padding: 24px 0; color: #16253d; }
        .transfer-card { min-width: 0; padding: 24px; background: #fff; border: 1px solid #d1d8e5; border-radius: 20px; }
        .transfer-history h1 { margin: 0; font-size: 28px; }
        .transfer-subtitle { margin: 8px 0 0; color: #61728d; }
        .transfer-filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; align-items: end; }
        .transfer-field { display: grid; gap: 6px; font-size: 14px; }
        .transfer-field input, .transfer-field select { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid #d1d8e5; border-radius: 10px; background: #fff; color: inherit; font: inherit; }
        .transfer-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .transfer-scroll { overflow-x: auto; }
        .transfer-table { width: 100%; min-width: 850px; border-collapse: collapse; text-align: left; }
        .transfer-table th, .transfer-table td { padding: 14px 12px; border-bottom: 1px solid #e8edf5; vertical-align: top; }
        .transfer-table th { color: #4e607d; background: #f7f9fc; font-size: 13px; }
        .transfer-table td { font-size: 14px; }
        .transfer-meta { margin-top: 5px; font-size: 12px; color: #61728d; }
        .transfer-badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 12px; background: #eaf6ea; color: #22653a; }
        .transfer-badge.outgoing { background: #fff4dd; color: #9a6400; }
        .transfer-footer { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-top: 20px; }
        .transfer-empty { text-align: center; color: #61728d; padding: 28px !important; }
        .transfer-errors { margin: 0; color: #b42318; }
        .transfer-history :is(input, select, button, a):focus-visible { outline: 2px solid #2876dd; outline-offset: 3px; }
        @media (max-width: 600px) { .transfer-card { padding: 16px; } .transfer-filters { grid-template-columns: 1fr; } .transfer-history h1 { font-size: 24px; } }
    </style>
    <div class="transfer-history">
        <header class="transfer-card">
            <h1>{{ __('school_transfers.history') }}</h1>
            <p class="transfer-subtitle">{{ $selectedSchool?->display_name ?? __('school_transfers.all_schools') }}</p>
        </header>
        <section class="transfer-card" aria-label="{{ __('school_transfers.filters') }}">
            @if ($errors->any())
                <ul class="transfer-errors" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            @endif
            <form class="transfer-filters" method="GET" action="{{ route('student-school-transfers.index') }}">
                <div class="transfer-field">
                    <label for="transfer-search">{{ __('school_transfers.search') }}</label>
                    <input id="transfer-search" name="search" value="{{ $filters['search'] }}" maxlength="255" placeholder="{{ __('school_transfers.search') }}">
                </div>
                @if ($canSelectSchool)
                    <div class="transfer-field">
                        <label for="transfer-school">{{ __('school_transfers.any_school') }}</label>
                        <select id="transfer-school" name="school_id">
                            <option value="">{{ __('school_transfers.all_schools') }}</option>
                            @foreach ($schools as $school)<option value="{{ $school->id }}" @selected($filters['school_id'] === $school->id)>{{ $school->display_name }}</option>@endforeach
                        </select>
                    </div>
                @endif
                <div class="transfer-field">
                    <label for="transfer-direction">{{ __('school_transfers.direction') }}</label>
                    <select id="transfer-direction" name="direction">
                        @foreach (['all', 'incoming', 'outgoing'] as $direction)<option value="{{ $direction }}" @selected($filters['direction'] === $direction)>{{ __('school_transfers.'.$direction) }}</option>@endforeach
                    </select>
                </div>
                <div class="transfer-field">
                    <label for="transfer-from">{{ __('school_transfers.date_from') }}</label>
                    <input type="date" id="transfer-from" name="date_from" value="{{ $filters['date_from'] }}">
                </div>
                <div class="transfer-field">
                    <label for="transfer-to">{{ __('school_transfers.date_to') }}</label>
                    <input type="date" id="transfer-to" name="date_to" value="{{ $filters['date_to'] }}">
                </div>
                <div class="transfer-actions">
                    <button class="btn" type="submit">{{ __('school_transfers.apply') }}</button>
                    <a class="btn secondary" href="{{ route('student-school-transfers.index') }}">{{ __('school_transfers.reset') }}</a>
                </div>
            </form>
        </section>
        <section class="transfer-card" aria-label="{{ __('school_transfers.history') }}">
            <div class="transfer-scroll">
                <table class="transfer-table">
                    <thead><tr>
                        <th>{{ __('school_transfers.date') }}</th><th>{{ __('admin.labels.student') }}</th>
                        @if ($selectedSchool)<th>{{ __('school_transfers.direction') }}</th>@endif
                        <th>{{ __('school_transfers.from_school') }}</th><th>{{ __('school_transfers.to_school') }}</th>
                        <th>{{ __('school_transfers.changed_by') }}</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($transfers as $transfer)
                            <tr>
                                <td>{{ $transfer->transferred_at->format('d.m.Y') }}</td>
                                <td>{{ $transfer->student?->full_name ?: '#'.$transfer->student_id }}
                                    <div class="transfer-meta">{{ __('admin.labels.iin') }}: {{ $transfer->student?->iin ?: '-' }}</div>
                                </td>
                                @if ($selectedSchool)
                                    @php($direction = (int) $transfer->to_school_id === (int) $selectedSchool->id ? 'incoming' : 'outgoing')
                                    <td><span class="transfer-badge {{ $direction }}">{{ __('school_transfers.'.$direction) }}</span></td>
                                @endif
                                <td>{{ $transfer->fromSchool?->display_name ?: '-' }}<div class="transfer-meta">{{ $transfer->fromClassroom?->full_name ?: '-' }}</div></td>
                                <td>{{ $transfer->toSchool?->display_name ?: '-' }}<div class="transfer-meta">{{ $transfer->toClassroom?->full_name ?: '-' }}</div></td>
                                <td>{{ $transfer->changedByUser?->full_name ?: __('school_transfers.system') }}</td>
                            </tr>
                        @empty
                            <tr><td class="transfer-empty" colspan="{{ $selectedSchool ? 6 : 5 }}">{{ __('school_transfers.empty_results') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="transfer-footer">
                <span>{{ __('school_transfers.total', ['count' => $transfers->total()]) }}</span>
                <nav class="transfer-actions" aria-label="{{ __('school_transfers.pagination') }}">
                    @if ($transfers->previousPageUrl())<a class="btn secondary" href="{{ $transfers->previousPageUrl() }}">{{ __('ui.common.previous') }}</a>@endif
                    @if ($transfers->hasMorePages())<a class="btn" href="{{ $transfers->nextPageUrl() }}">{{ __('ui.common.next') }}</a>@endif
                </nav>
            </div>
        </section>
    </div>
@endsection
