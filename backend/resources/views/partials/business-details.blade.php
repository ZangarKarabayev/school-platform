<div style="line-height: 1.7; overflow-wrap: anywhere;">
    <p>{{ __('business.owner', ['company' => config('business.legal_name')]) }}</p>
    <div>{{ __('business.bin') }}: {{ config('business.bin') }}</div>
    <div>{{ __('business.address') }}: {{ config('business.address') }}</div>
    <div>{{ __('business.email') }}: <a href="mailto:{{ config('business.email') }}">{{ config('business.email') }}</a></div>
    <div>{{ __('business.phone') }}: <a href="tel:{{ config('business.phone_uri') }}">{{ config('business.phone') }}</a></div>
    <div>{{ __('business.website') }}: <a href="{{ config('business.website') }}">altyn-as.kz</a></div>
</div>
