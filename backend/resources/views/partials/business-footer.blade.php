@unless(request()->routeIs('contacts'))
    <footer style="margin-top: 28px; padding: 20px; border-top: 1px solid #d4ddea; color: #4f617d; background: #fff; border-radius: 12px; font-size: 13px;">
        <a href="{{ route('contacts') }}" style="font-weight: 700;">{{ __('business.contacts') }}</a>
        @include('partials.business-details')
    </footer>
@endunless
